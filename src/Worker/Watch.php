<?php

declare(strict_types=1);

namespace GetStream\Agents\Worker;

use Amp\Cancellation;
use Amp\Future;
use GetStream\Agents\Json;
use GetStream\Agents\Session;
use GetStream\Agents\ToolCallContext;
use GetStream\Agents\Tools;
use Generator;
use IteratorAggregate;
use Throwable;
use WeakMap;

use function Amp\async;

/**
 * A session's socket: what the conversation does as it does it, and the model's calls to the
 * caller's own tools, answered as they arrive.
 *
 *     foreach ($session->watch() as $event) {
 *         if ($event->kind === 'responded') { echo $event->text(), "\n"; }
 *     }
 *
 * Reading the watch or one of its response handles runs the tools.
 *
 * @implements IteratorAggregate<int, SessionEvent>
 */
final class Watch implements IteratorAggregate
{
    /** @var array<string, Future<mixed>> tool calls still running, by id */
    private array $running = [];

    /** @var array<string, ToolCallContext> the calls those are running for, by id */
    private array $calls = [];

    private readonly Holds $holds;
    private readonly EventBuffer $events;
    private int $cursor = 0;
    private bool $ended = false;
    /** @var Future<void>|null */
    private ?Future $reading = null;
    // The socket orders answers but does not name their HTTP ids. Even a discarded handle
    // takes one place, without retaining its events.
    private int $asked = 0;
    private int $answered = 0;
    /** @var WeakMap<TurnWatcher, int> */
    private readonly WeakMap $turns;

    private function __construct(private readonly Socket $socket, private readonly Session $session)
    {
        $this->holds = new Holds();
        $this->events = new EventBuffer();
        $this->turns = new WeakMap();
        $session->responses->attach($this);
    }

    public static function open(Session $session, bool $interim = false, bool $decisions = true): self
    {
        $socket = Socket::open($session->client, "/v1/agents/sessions/{$session->id()}/events", [
            'interim' => $interim,
            'decisions' => $decisions,
        ]);
        return new self($socket, $session);
    }

    /**
     * @return Generator<int, SessionEvent>
     */
    public function getIterator(): Generator
    {
        while (true) {
            while (($event = $this->events->read($this->cursor)) !== null) {
                yield $event;
            }
            if ($this->ended) {
                return;
            }
            $this->read();
        }
    }

    /** @internal */
    public function startTurn(): TurnWatcher
    {
        $turn = new TurnWatcher($this);
        $this->turns[$turn] = ++$this->asked;
        return $turn;
    }

    /** @internal A failed POST has no answer. */
    public function cancelTurn(TurnWatcher $turn): void
    {
        if (!isset($this->turns[$turn])) {
            return;
        }
        $position = $this->turns[$turn];
        unset($this->turns[$turn]);
        --$this->asked;
        foreach ($this->turns as $later => $number) {
            if ($number > $position) {
                $this->turns[$later] = $number - 1;
            }
        }
    }

    /** @internal All readers share one receive. A timeout cancels only that caller's wait. */
    public function read(?Cancellation $cancellation = null): void
    {
        $this->reading ??= async($this->receive(...));
        $this->reading->await($cancellation);
    }

    private function receive(): void
    {
        try {
            while (($frame = $this->socket->receive()) !== null) {
                if (is_string($frame)) {
                    continue;
                }
                $kind = Json::string($frame, 'type');
                if ($kind === 'tool_call') {
                    // Every watcher is sent every call and the first answer wins: answering a
                    // tool held elsewhere would beat whoever runs it, with an error. One the
                    // router addresses to another watcher says so with `run` false.
                    $tools = $this->session->toolsFor(Json::string($frame, 'name'));
                    if ($tools === null || ($frame['run'] ?? true) === false) {
                        continue;
                    }
                    $id = Json::string($frame, 'id');
                    $toolCallContext = ToolCallContext::fromFrame($frame, $this->session->id(), $this->socket->send(...), $this->holds, $id);
                    $this->calls[$id] = $toolCallContext;
                    // Each call in its own fiber, so a slow tool does not hold up the events
                    // behind it or the other calls the model made in the same turn.
                    $this->running[$id] = async(function () use ($frame, $tools, $id, $toolCallContext): void {
                        try {
                            $this->runTool($frame, $tools, $toolCallContext);
                        } finally {
                            unset($this->running[$id], $this->calls[$id]);
                            $this->holds->forget($id);
                        }
                    });
                    continue;
                }
                if ($kind === 'tool_cancel') {
                    // A held call is not cancelled by an interruption: only its timeout and the
                    // end of the socket stop it. A PHP callable cannot be stopped from outside;
                    // its answer is dropped instead.
                    $id = Json::string($frame, 'id');
                    if (!$this->holds->held($id)) {
                        ($this->calls[$id] ?? null)?->stop();
                        unset($this->running[$id], $this->calls[$id]);
                    }
                    $this->holds->answer($id, false);
                    continue;
                }
                if ($kind === 'tool_held') {
                    $this->holds->answer(Json::string($frame, 'id'), true);
                }
                $event = SessionEvent::fromFrame($frame);
                $this->events->push($event);
                $last = $event->endsTurn();
                foreach ($this->turns as $turn => $number) {
                    if ($number !== $this->answered + 1) {
                        break;
                    }
                    $turn->push($event);
                    if ($last) {
                        $turn->finish($event);
                        unset($this->turns[$turn]);
                    }
                    break;
                }
                if ($last && $this->answered < $this->asked) {
                    ++$this->answered;
                }
                return;
            }
            $this->end();
            Future\awaitAll($this->running);
        } finally {
            $this->reading = null;
        }
    }

    /**
     * Reads until the conversation ends, answering tool calls, for a caller that wants the tools
     * run and nothing else.
     */
    public function wait(): void
    {
        foreach ($this as $event) {
            unset($event);
        }
    }

    public function say(string $text): void
    {
        $this->socket->send(['type' => 'say', 'text' => $text]);
    }

    public function interrupt(): void
    {
        $this->socket->send(['type' => 'interrupt']);
    }

    /**
     * Stops watching. The session goes on; `Session::close()` ends it.
     */
    public function close(): void
    {
        $this->end();
        $this->socket->close();
    }

    private function end(): void
    {
        $this->ended = true;
        $this->session->responses->detach($this);
        foreach ($this->turns as $turn => $_) {
            $turn->finish(null);
            unset($this->turns[$turn]);
        }
        foreach ($this->calls as $toolCallContext) {
            $toolCallContext->stop();
        }
        $this->holds->release();
    }

    /**
     * Runs one tool and answers the model. A failure is reported rather than dropped: the model
     * is waiting on this, and can only say something useful about a tool that did not work if
     * it is told so.
     *
     * @param array<string, mixed> $frame
     */
    private function runTool(array $frame, Tools $tools, ToolCallContext $toolCallContext): void
    {
        $id = Json::string($frame, 'id');
        $name = Json::string($frame, 'name');
        $result = ['type' => 'tool_result', 'tool_call_id' => $id];
        // A durable command's result has to name the request and turn it answers, so it cannot
        // be adopted by another.
        foreach (['request_id', 'turn_id'] as $key) {
            if (Json::string($frame, $key) !== '') {
                $result[$key] = $frame[$key];
            }
        }
        try {
            $arguments = $frame['arguments'] ?? '';
            $result['output'] = $tools->call($name, is_string($arguments) ? $arguments : Json::encode($arguments), $toolCallContext);
        } catch (Throwable $failed) {
            $result['error'] = $failed->getMessage();
        }
        if (isset($this->running[$id]) && !$this->socket->closed()) {
            $this->socket->send($result);
        }
    }
}
