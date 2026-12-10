<?php

declare(strict_types=1);

namespace GetStream\Agents\Exception;

use Throwable;

/**
 * Everything this SDK throws on purpose implements this, so one catch covers it.
 */
interface AgentsException extends Throwable
{
}
