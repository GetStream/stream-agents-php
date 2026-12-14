<?php

declare(strict_types=1);

namespace GetStream\Agents\Tests\Unit;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Amp\Websocket\WebsocketClient;
use GetStream\Agents\Agent;
use GetStream\Agents\Exception\ConfigurationException;
use GetStream\Agents\Exception\RealtimeException;
use GetStream\Agents\Exception\RouterException;
use GetStream\Agents\Generated\Session as SessionRow;
use GetStream\Agents\Session;
use GetStream\Agents\Tests\Support\LocalSocketServer;
use GetStream\Agents\Tests\Support\Rows;
use GetStream\Agents\Worker\Watch;
use PHPUnit\Framework\TestCase;

use function Amp\async;

final class ResponseHelperTest extends TestCase
{
    private const string CREATE = 'POST /v1/agents/sessions/ses_1/responses';
    private LocalSocketServer $server;
    private Session $session;
    private Watch $watch;
    private WebsocketClient $socket;

    protected function setUp(): void
    {
        /** @var DeferredFuture<WebsocketClient> $connected */
        $connected = new DeferredFuture();
        $this->server = new LocalSocketServer(static function (WebsocketClient $socket, LocalSocketServer $server) use ($connected): void {
            $connected->complete($socket);
            while (($frame = $server->next($socket)) !== null) {
                if (($frame['type'] ?? null) === 'tool_result') {
                    LocalSocketServer::send($socket, ['type' => 'tool_ran', 'tool' => 'status']);
                    LocalSocketServer::send($socket, ['type' => 'response_delta', 'text' => $frame['output'] ?? null]);
                    LocalSocketServer::send($socket, ['type' => 'responded']);
                    LocalSocketServer::send($socket, ['type' => 'left']);
                    $socket->close();
                    return;
                }
            }
        });
        $this->server->answers[self::CREATE] = [202];
        $this->server->bodies[self::CREATE] = Rows::response('resp_1', 'running');
        $client = $this->server->client();
        $agent = new Agent(name: 'support', client: $client);
        $agent->tools->register('status', 'Order status', [], static fn (array $args): string => 'Shipped.');
        $this->session = new Session($client, SessionRow::fromArray(Rows::session()), $agent);
        $this->watch = $this->session->watch();
        $this->socket = $connected->getFuture()->await(new TimeoutCancellation(2));
    }

    protected function tearDown(): void
    {
        $this->watch->close();
        $this->server->stop();
    }

    public function testStreamRunsToolsAndPreservesAllWatchEvents(): void
    {
        $response = $this->session->responses->create('Where is my order?');
        LocalSocketServer::send($this->socket, ['type' => 'reasoning_delta', 'text' => 'Check ']);
        LocalSocketServer::send($this->socket, ['type' => 'reasoning_delta', 'text' => 'order']);
        LocalSocketServer::send($this->socket, ['type' => 'responded', 'pending_work' => true, 'text' => 'Checking.']);
        $chunks = $response->textStream();
        self::assertSame('Checking.', $chunks->current());

        LocalSocketServer::send($this->socket, ['type' => 'tool_call', 'id' => 't1', 'name' => 'status', 'arguments' => '{}']);
        self::assertSame(['Checking.', 'Shipped.'], iterator_to_array($chunks, false));
        $final = $response->wait(2);
        self::assertSame("Checking.\nShipped.", $final->text);
        self::assertSame('Check order', $final->reasoning);
        self::assertSame($response->items, $final->items);
        self::assertFalse($final->blocked);
        self::assertFalse($final->interrupted);
        self::assertSame($final, $response->wait());
        self::assertSame($final->text, $response->text());

        $turn = iterator_to_array($response->events(), false);
        self::assertSame(['reasoning_delta', 'reasoning_delta', 'responded', 'tool_ran', 'response_delta', 'responded'], array_column($turn, 'kind'));
        self::assertTrue($turn[2]->pendingWork());
        self::assertSame([...array_column($turn, 'kind'), 'left'], array_column(iterator_to_array($this->watch), 'kind'));
    }

    public function testWatchAndResponseReadConcurrentlyWithoutDuplicatingDeltas(): void
    {
        $events = async(fn (): array => iterator_to_array($this->watch));
        $response = $this->session->responses->create('Hello');
        LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'Draft']);
        LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'Hello', 'replace' => true]);
        LocalSocketServer::send($this->socket, ['type' => 'responded', 'pending_work' => true]);
        LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'world']);
        LocalSocketServer::send($this->socket, ['type' => 'responded', 'text' => 'World!', 'interrupted' => true]);
        $final = $response->wait(2);
        self::assertSame("Hello\nWorld!", $final->text);
        self::assertTrue($final->interrupted);
        self::assertSame(['Draft', 'Hello', 'world'], iterator_to_array($response->textStream()));
        $this->socket->close();
        self::assertSame(iterator_to_array($response->events()), $events->await(new TimeoutCancellation(2)));
    }

    public function testOnlyTheCurrentResponseSettlesAndARefusedCreateLeavesNoListener(): void
    {
        $this->server->answers[self::CREATE] = [400, 202];
        try {
            $this->session->responses->create('Invalid');
            self::fail('expected a refusal');
        } catch (RouterException $failed) {
            self::assertSame(400, $failed->status);
        }
        $first = $this->session->responses->create('Blocked');
        $second = $this->session->responses->create('Interrupted');
        LocalSocketServer::send($this->socket, ['type' => 'blocked']);
        LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'Half']);
        LocalSocketServer::send($this->socket, ['type' => 'interrupted']);
        $interrupted = $second->wait(2);
        self::assertTrue($interrupted->interrupted);
        self::assertFalse($interrupted->blocked);
        self::assertSame('Half', $interrupted->text);
        self::assertTrue($first->wait(2)->blocked);
        self::assertFalse($first->wait()->interrupted);
        self::assertSame(['blocked'], array_column(iterator_to_array($first->events()), 'kind'));
    }

    public function testTimeoutCanResumeAndSocketClosureKeepsPartialText(): void
    {
        $response = $this->session->responses->create('Hi');
        try {
            $response->wait(0.01);
            self::fail('expected the wait to time out');
        } catch (CancelledException) {
            LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'Part']);
            $this->socket->close();
        }
        self::assertSame('Part', $response->text(2));
        self::assertTrue($response->wait()->interrupted);
    }

    public function testDiscardedHandleDoesNotGiveItsAnswerToTheNextQuestion(): void
    {
        $this->session->responses->create('First');
        $second = $this->session->responses->create('Second');
        LocalSocketServer::send($this->socket, ['type' => 'responded', 'text' => 'One']);
        LocalSocketServer::send($this->socket, ['type' => 'responded', 'text' => 'Two']);
        self::assertSame('Two', $second->text(2));
        $this->socket->close();
        self::assertSame(['One', 'Two'], array_column(array_column(iterator_to_array($this->watch), 'data'), 'text'));
    }

    public function testFallingBehindCannotSilentlyTruncateTheAnswer(): void
    {
        $response = $this->session->responses->create('Long answer');
        $sent = async(function (): void {
            for ($i = 0; $i < 4096; ++$i) {
                LocalSocketServer::send($this->socket, ['type' => 'response_delta', 'text' => 'a']);
            }
            LocalSocketServer::send($this->socket, ['type' => 'responded']);
        });
        self::assertSame(str_repeat('a', 4096), $response->text(5));
        $sent->await();
        foreach ([$response->events(), $this->watch] as $reader) {
            try {
                foreach ($reader as $event) {
                    self::fail('a late reader silently skipped the first event');
                }
                self::fail('expected an overflow');
            } catch (RealtimeException $failed) {
                self::assertStringContainsString('buffer', $failed->getMessage());
            }
        }
    }

    public function testAnErrorFailsTheStreamAndWaitButRemainsAWatchEvent(): void
    {
        $response = $this->session->responses->create('Hi');
        $frame = ['type' => 'error', 'error' => 'provider timed out', 'code' => 'provider_timeout', 'error_type' => 'server_error'];
        LocalSocketServer::send($this->socket, $frame);
        foreach ([static fn () => iterator_to_array($response->events()), static fn () => $response->wait(2)] as $read) {
            try {
                $read();
                self::fail('expected a session error');
            } catch (RealtimeException $failed) {
                self::assertSame('session', $failed->modality);
                self::assertStringContainsString('provider timed out', $failed->getMessage());
                self::assertSame($frame, $failed->frame);
            }
        }
        self::assertSame($frame, $this->watch->getIterator()->current()->data);
    }

    public function testClosingWatchInterruptsTheTurnAndLeavesNewResponsesHttpOnly(): void
    {
        $response = $this->session->responses->create('First');
        $this->watch->close();
        self::assertTrue($response->wait(2)->interrupted);
        $next = $this->session->responses->create('Second');
        self::assertSame('running', $next->status());
        foreach ([
            static fn () => $next->wait(2),
            static fn () => $next->text(2),
            static fn () => iterator_to_array($next->textStream()),
            static fn () => iterator_to_array($next->events()),
        ] as $read) {
            try {
                $read();
                self::fail('expected an unwatched response to refuse streaming');
            } catch (ConfigurationException $failed) {
                self::assertStringContainsString('watch', $failed->getMessage());
            }
        }
    }
}
