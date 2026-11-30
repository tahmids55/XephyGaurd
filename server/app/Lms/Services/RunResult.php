<?php

declare(strict_types=1);

namespace App\Lms\Services;

/**
 * What one Piston execution produced. `status`: ok, runtime_error, compile_error, time_limit, output_limit,
 * killed (a signal, e.g. the memory limit). stdout and stderr are each cut to PistonClient::OUTPUT_MAX_BYTES.
 */
final class RunResult
{
    public function __construct(
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly ?int $exitCode,
        public readonly ?int $timeMs,
        public readonly string $status,
        public readonly bool $truncated = false,
    ) {}
}
