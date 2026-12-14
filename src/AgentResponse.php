<?php

declare(strict_types=1);

namespace GetStream\Agents;

use Generator;
use GetStream\Agents\Exception\ConfigurationException;
use GetStream\Agents\Generated\AgentResponse as ResponseRow;
use GetStream\Agents\Worker\SessionEvent;
use GetStream\Agents\Worker\TurnWatcher;

/**
 * One turn, and a way to read what it was made of.
 *
 * `items` reads what has been written down so far. With a watch open before `create`,
 * the handle can also wait for the answer or stream it as it arrives.
 */
final readonly class AgentResponse
{
    public Items $items;

    public function __construct(
        Client $client,
        public ResponseRow $created,
        private ?TurnWatcher $turn = null,
    ) {
        $this->items = new Items($client, $created->sessionId, $created->id);
    }

    /**
     * The backend's id for this turn, empty for a session that records nothing. It is not the
     * `turn_id` socket events carry.
     */
    public function id(): string
    {
        return $this->created->id;
    }

    public function status(): string
    {
        return $this->created->status;
    }

    /** Waits up to `$timeout` seconds, or returns the already settled answer. */
    public function wait(?float $timeout = null): FinalResponse
    {
        return $this->live()->wait($this->items, $timeout);
    }

    public function text(?float $timeout = null): string
    {
        return $this->wait($timeout)->text;
    }

    /** @return Generator<int, SessionEvent> */
    public function events(): Generator
    {
        yield from $this->live()->events();
    }

    /** @return Generator<int, string> Deltas, or the whole text of a step that sent none. */
    public function textStream(): Generator
    {
        $streamed = false;
        foreach ($this->events() as $event) {
            if ($event->kind === 'response_delta' && $event->text() !== '') {
                $streamed = true;
                yield $event->text();
            } elseif ($event->kind === 'responded') {
                if (!$streamed && $event->text() !== '') {
                    yield $event->text();
                }
                $streamed = false;
            }
        }
    }

    private function live(): TurnWatcher
    {
        return $this->turn ?? throw new ConfigurationException(
            'waiting for or streaming a response needs a live watch; open $session->watch() before create(), or read $response->items',
        );
    }
}
