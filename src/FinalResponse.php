<?php

declare(strict_types=1);

namespace GetStream\Agents;

/** One answer, including the steps before and after its tools ran. */
final readonly class FinalResponse
{
    public function __construct(
        public string $text,
        public string $reasoning,
        public bool $blocked,
        public bool $interrupted,
        public Items $items,
    ) {
    }
}
