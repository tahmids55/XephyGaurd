<?php

declare(strict_types=1);

namespace App\Lms\Services;

/**
 * How a test case's output is compared (LMS P6, owner's choice 2026-12-01): line breaks CRLF / CR become LF,
 * spaces and tabs at the end of each line and blank lines at the end are ignored; everything else must match.
 */
final class OutputMatch
{
    public static function normalize(string $text): string
    {
        $lines = explode("\n", EditorReplay::normalize($text));
        $lines = array_map(fn (string $line) => rtrim($line, " \t"), $lines);
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return implode("\n", $lines);
    }

    public static function equal(string $expected, string $actual): bool
    {
        return self::normalize($expected) === self::normalize($actual);
    }

    /** A test case passes when the program ran without error (status ok) and printed the expected output. */
    public static function passes(RunResult $result, string $expected): bool
    {
        return $result->status === 'ok' && ! $result->truncated && self::equal($expected, $result->stdout);
    }
}
