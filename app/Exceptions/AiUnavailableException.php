<?php

namespace App\Exceptions;

use RuntimeException;

/** Thrown when the AI provider is unreachable, rate-limited, misconfigured or returns garbage. */
class AiUnavailableException extends RuntimeException
{
}
