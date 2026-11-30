<?php

declare(strict_types=1);

namespace App\Lms\Services;

use RuntimeException;
use Throwable;

/** The code runner (Piston) could not run the code: unreachable, timed out, or refused the request. */
class PistonFailed extends RuntimeException
{
    public static function because(string $message, ?Throwable $previous = null): self
    {
        return new self($message, 0, $previous);
    }
}
