<?php

declare(strict_types=1);

namespace GetStream\Agents\Worker;

use GetStream\Agents\Exception\RealtimeException;

/** @internal A slow reader cannot hold up the tools on the same socket. */
final class EventBuffer
{
    private const int CAPACITY = 4096;
    /** @var array<int, SessionEvent> */
    private array $events = [];
    private int $next = 0;

    public function push(SessionEvent $event): void
    {
        $this->events[$this->next++ % self::CAPACITY] = $event;
    }

    public function read(int &$cursor): ?SessionEvent
    {
        if ($cursor < $this->next - self::CAPACITY) {
            $cursor = $this->next - self::CAPACITY;
            throw new RealtimeException('session', 'the reader fell behind the session event buffer');
        }
        return $cursor < $this->next ? $this->events[$cursor++ % self::CAPACITY] : null;
    }
}
