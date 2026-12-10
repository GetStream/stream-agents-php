<?php

declare(strict_types=1);

namespace GetStream\Agents\Router;

use GetStream\Agents\Generated\StsOptions;
use GetStream\Agents\Router;
use GetStream\Agents\Worker\Realtime;

/**
 * A conversation with one native audio model. There is no recording: a conversation is live or
 * it is not one.
 */
final readonly class SpeechToSpeech
{
    public function __construct(private Router $router)
    {
    }

    /**
     * Needs amphp/websocket-client.
     */
    public function realtime(?StsOptions $options = null): Realtime
    {
        return Realtime::open($this->router->client, 'sts', Jobs::start($this->router, 'sts', $options?->toArray()));
    }
}
