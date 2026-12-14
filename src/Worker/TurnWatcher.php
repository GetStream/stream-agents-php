<?php

declare(strict_types=1);

namespace GetStream\Agents\Worker;

use Amp\TimeoutCancellation;
use Generator;
use GetStream\Agents\Exception\RealtimeException;
use GetStream\Agents\FinalResponse;
use GetStream\Agents\Items;
use GetStream\Agents\Json;

/** @internal One response, from before the POST until its last step finishes. */
final class TurnWatcher
{
    private readonly EventBuffer $events;
    /** @var list<string> */
    private array $steps = [];
    private string $deltas = '';
    private string $reasoning = '';
    private bool $blocked = false;
    private bool $interrupted = false;
    private ?RealtimeException $error = null;
    private ?FinalResponse $final = null;

    public function __construct(private ?Watch $watch)
    {
        $this->events = new EventBuffer();
    }

    public function wait(Items $items, ?float $timeout): FinalResponse
    {
        $cancellation = $timeout === null ? null : new TimeoutCancellation($timeout);
        while ($this->watch !== null) {
            $this->watch->read($cancellation);
        }
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->final ??= new FinalResponse(implode("\n", $this->steps), $this->reasoning, $this->blocked, $this->interrupted, $items);
    }

    /** @return Generator<int, SessionEvent> */
    public function events(): Generator
    {
        $cursor = 0;
        while (true) {
            while (($event = $this->events->read($cursor)) !== null) {
                yield $event;
            }
            if ($this->error !== null) {
                throw $this->error;
            }
            if ($this->watch === null) {
                return;
            }
            $this->watch->read();
        }
    }

    public function push(SessionEvent $event): void
    {
        if ($event->kind === 'error') {
            $message = $event->error();
            $this->error = new RealtimeException('session', $message !== '' ? $message : 'the router reported an error', $event->data);
            return;
        }
        $this->events->push($event);
        switch ($event->kind) {
            case 'response_delta':
                if (Json::bool($event->data, 'replace')) {
                    $this->deltas = '';
                }
                $this->deltas .= $event->text();
                break;
            case 'reasoning_delta':
                $this->reasoning .= $event->text();
                break;
            case 'responded':
                if ($event->text() !== '') {
                    $this->deltas = $event->text();
                }
                $this->finishStep();
                break;
        }
    }

    public function finish(?SessionEvent $last): void
    {
        $this->blocked = $last?->kind === 'blocked';
        $this->interrupted = $last === null || $last->kind === 'interrupted' || $last->interrupted();
        $this->finishStep();
        $this->watch = null;
    }

    private function finishStep(): void
    {
        if ($this->deltas !== '') {
            $this->steps[] = $this->deltas;
            $this->deltas = '';
        }
    }
}
