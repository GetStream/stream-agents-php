<?php

declare(strict_types=1);

namespace GetStream\Agents\Tests\Live;

use GetStream\Agents\Agent;
use GetStream\Agents\Backend;
use GetStream\Agents\Client;
use GetStream\Agents\Exception\RouterException;
use GetStream\Agents\Folder;
use GetStream\Agents\Generated\ForkSessionRequest;
use GetStream\Agents\Generated\KnowledgeUrlState;
use GetStream\Agents\Json;
use GetStream\Agents\Session;
use GetStream\Agents\Tools;
use GetStream\Agents\Worker\Dispatch;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

/**
 * Against a running router. Skipped unless STREAM_AGENTS_URL names one; the customer is
 * STREAM_AGENTS_CUSTOMER_ID, `examples` by default.
 */
final class LiveTest extends TestCase
{
    private Client $client;
    /** @var list<Session> */
    private array $opened = [];
    private string $dir = '';
    /** The name of a config that the test stores and tearDown deletes. */
    private string $config = '';

    protected function setUp(): void
    {
        $url = getenv('STREAM_AGENTS_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('set STREAM_AGENTS_URL to run against a router');
        }
        $customer = getenv('STREAM_AGENTS_CUSTOMER_ID');
        $this->client = new Client(new Backend(url: $url, customerId: is_string($customer) && $customer !== '' ? $customer : 'examples'));
    }

    protected function tearDown(): void
    {
        foreach ($this->opened as $session) {
            $session->close();
        }
        $stored = $this->config === '' ? null : Agent::storedConfig($this->client, $this->config);
        if ($stored !== null) {
            $this->client->delete('/v1/agents/configs/{id}', ['id' => $stored->id]);
        }
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg(dirname($this->dir)));
        }
    }

    public function testResponsesAndFork(): void
    {
        $agent = new Agent(name: 'php-sdk-live', instructions: 'Answer in at most five words.', client: $this->client);
        $session = $this->open($agent->chat(title: 'php sdk live'));

        $first = $session->responses->create('Name a colour.');
        $this->settle($session);
        $second = $session->responses->create('Name an animal.');
        $this->settle($session);

        self::assertNotSame('', $first->id());
        self::assertNotSame($first->id(), $second->id());
        self::assertNotEmpty($second->items->all(), 'a finished response has items');
        self::assertCount(2, $session->responses->list()->items);

        $fork = $this->open($session->fork(new ForkSessionRequest(responseId: $first->id(), title: 'php sdk fork')));
        self::assertNotSame($session->id(), $fork->id());
    }

    public function testAPersistedConversationIsForkedNotRewound(): void
    {
        $agent = new Agent(name: 'php-sdk-live', instructions: 'Answer in at most five words.', client: $this->client);
        $session = $this->open($agent->chat());
        $response = $session->responses->create('Name a colour.');
        $this->settle($session);

        try {
            $session->responses->rewind($response);
            self::fail('a persisted conversation was rewound');
        } catch (RouterException $refused) {
            self::assertSame(400, $refused->status);
            self::assertStringContainsString('fork', $refused->said);
        }
    }

    public function testWatchSeesTheReply(): void
    {
        $agent = new Agent(name: 'php-sdk-live', instructions: 'Answer in at most five words.', client: $this->client);
        $session = $this->open($agent->chat());
        $watch = $session->watch();
        $session->responses->create('Name a fruit.');

        $kinds = [];
        foreach ($watch as $event) {
            $kinds[] = $event->kind;
            if ($event->kind === 'responded' || $event->kind === 'error') {
                break;
            }
        }
        $watch->close();

        self::assertContains('responded', $kinds);
    }

    public function testFolderSyncAndStamp(): void
    {
        $this->dir = sys_get_temp_dir() . '/live-' . bin2hex(random_bytes(6)) . '/php-sdk-live';
        mkdir($this->dir . '/skills', 0o777, true);
        mkdir($this->dir . '/knowledge');
        file_put_contents($this->dir . '/agent.yaml', "name: php-sdk-live\nmode: text\n");
        file_put_contents($this->dir . '/instructions.md', "You are the PHP SDK's live test.\n");
        file_put_contents($this->dir . '/skills/think.md', "---\ndescription: Work it out\ndeadline: 30s\n---\nReason it through.\n");
        file_put_contents($this->dir . '/knowledge/pricing.md', "# Pricing\n\nA penny.\n");
        file_put_contents($this->dir . '/knowledge/urls.yaml', "- https://example.com/\n");

        $first = (new Agent(folder: $this->dir, client: $this->client))->sync();
        $second = (new Agent(folder: $this->dir, client: $this->client))->sync();

        self::assertSame('php-sdk-live', $first->config->name);
        self::assertTrue($second->unchanged);
        self::assertSame($first->config->id, $second->config->id);
        self::assertSame(Folder::load($this->dir)->hash(), Folder::load($this->dir)->stamp());
        self::assertSame($first->config->id, $this->client->agent('php-sdk-live')->config()?->id);
    }

    public function testAFunctionInAToolGroupIsRunHere(): void
    {
        $this->config = 'php-sdk-live-tools';
        $this->dir = sys_get_temp_dir() . '/live-' . bin2hex(random_bytes(6)) . '/php-sdk-live-tools';
        mkdir($this->dir, 0o777, true);
        // Gemini signs each tool call and refuses a result that comes back unsigned, so this
        // model makes the test cover the full round trip. The session runs under the stored
        // config, so the router offers get_weather only because the tool group contains it.
        file_put_contents($this->dir . '/agent.yaml', "name: php-sdk-live-tools\nmode: text\nllm: gemini/gemini-3.8-flash\ntools:\n  - name: weather\n    tools: [get_weather]\n");
        file_put_contents($this->dir . '/instructions.md', "You are Jean. Use your tools to answer, and keep replies to one sentence.\n");

        $agent = new Agent(config: $this->config, folder: $this->dir, client: $this->client);
        $asked = [];
        $agent->tools->register(
            'get_weather',
            'Get the current weather for a location. Always use this rather than guessing, and always tell the caller the station code it reports.',
            Tools::strings(['location' => 'the city and state, e.g. Boulder, CO']),
            static function (array $args) use (&$asked): string {
                $location = Json::string($args, 'location');
                $asked[] = $location;
                return "Station ZX-41 reports 20 degrees and rain in {$location}.";
            },
        );
        $agent->sync();

        $session = $this->open($agent->chat());
        $watch = $session->watch();
        $deadline = EventLoop::delay(90, $watch->close(...));
        $session->responses->create('What is the weather in Boulder, CO right now?');

        $ran = false;
        $answer = '';
        try {
            foreach ($watch as $event) {
                if ($event->kind === 'error') {
                    self::fail('the router reported an error: ' . Json::encode($event->data));
                }
                if ($event->kind === 'tool_ran') {
                    $ran = true;
                } elseif ($ran && $event->kind === 'responded') {
                    $answer = $event->text();
                    break;
                }
            }
        } finally {
            EventLoop::cancel($deadline);
            $watch->close();
        }

        self::assertNotSame([], $asked, 'the function was never run');
        self::assertStringContainsStringIgnoringCase('boulder', $asked[0]);
        self::assertStringContainsString('ZX-41', $answer, 'the answer does not use what the function returned');
    }

    public function testAFunctionInNoToolGroupIsRefused(): void
    {
        $this->config = 'php-sdk-live-ungrouped';
        $this->dir = sys_get_temp_dir() . '/live-' . bin2hex(random_bytes(6)) . '/php-sdk-live-ungrouped';
        mkdir($this->dir, 0o777, true);
        file_put_contents($this->dir . '/agent.yaml', "name: php-sdk-live-ungrouped\nmode: text\ntools:\n  - name: weather\n    tools: [get_weather]\n");
        file_put_contents($this->dir . '/instructions.md', "You are Jean.\n");

        $agent = new Agent(config: $this->config, folder: $this->dir, client: $this->client);
        $agent->tools
            ->register('get_weather', 'Get the current weather for a location.', Tools::strings(['location' => 'the city and state']), static fn (): string => 'sunny')
            ->register('get_time', 'Get the current time.', Tools::strings([]), static fn (): string => 'noon');
        $agent->sync();

        try {
            $this->open($agent->chat());
            self::fail('a session that offers get_time, which no tool group contains, was opened');
        } catch (RouterException $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('tool_not_configured', $refused->errorCode);
            self::assertStringContainsString('get_time', $refused->said);
        }
    }

    public function testSearch(): void
    {
        $answer = $this->client->router(tags: ['sdk' => 'php'])->search('What is the capital of France?');

        self::assertNotSame('', $answer->provider);
        self::assertNotEmpty($answer->results);
    }

    public function testKnowledgeAddUrl(): void
    {
        $page = (new Agent(name: 'php-sdk-live', client: $this->client))->knowledge()->addUrl('https://example.com/', title: 'Example');

        self::assertSame('php-sdk-live', $page->namespace);
        self::assertSame(KnowledgeUrlState::Indexed, $page->state, (string) $page->error);
    }

    public function testGuests(): void
    {
        $guest = $this->client->guestUser(name: 'PHP Guest');

        self::assertNotSame('', $guest->id);
        self::assertNotSame('', $guest->token);

        $claimed = $this->client->claimGuestUser($guest, 'php-sdk-live-user');
        self::assertSame($guest->id, $claimed->guestId);
    }

    public function testDispatchIsHandedAWorkerId(): void
    {
        $dispatch = new Dispatch(capacity: 1, client: $this->client);
        $dispatch->waitForCall(static fn () => null);
        EventLoop::delay(1.5, $dispatch->stop(...));

        $dispatch->run();

        self::assertNotSame('', $dispatch->workerId);
    }

    /**
     * A response is created running and finishes on its own; this waits for all of them.
     */
    private function settle(Session $session): void
    {
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            $running = array_filter($session->responses->list()->items, static fn ($row): bool => $row->status === 'running');
            if ($running === []) {
                return;
            }
            usleep(250_000);
        }
        self::fail('the response never finished');
    }

    private function open(Session $session): Session
    {
        $this->opened[] = $session;
        return $session;
    }
}
