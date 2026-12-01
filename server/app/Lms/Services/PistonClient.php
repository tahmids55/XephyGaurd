<?php

declare(strict_types=1);

namespace App\Lms\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Runs student code in Piston on the CCC (docs/plan/LMS_PLAN.md P3), never on the student PC.
 * Every request carries the run limits below. The process count, output size and job networking are
 * container settings (ccc-deploy `piston` service) because Piston takes no per-request value for them;
 * output is cut here again, so a misconfigured container cannot hand the browser more than 64 KB per stream.
 */
class PistonClient
{
    public const RUN_CPU_MS = 3000;

    public const RUN_WALL_MS = 5000;

    public const RUN_MEMORY_BYTES = 256 * 1024 * 1024;

    /** PISTON_MAX_PROCESS_COUNT of the container. */
    public const MAX_PROCESSES = 64;

    public const OUTPUT_MAX_BYTES = 64 * 1024;

    /** Compiling C++ or Java takes longer than the run limit allows; the compiler gets its own limits. */
    public const COMPILE_CPU_MS = 10000;

    public const COMPILE_WALL_MS = 10000;

    public const COMPILE_MEMORY_BYTES = 512 * 1024 * 1024;

    /** HTTP timeout: compile + run wall time plus margin for Piston's own queue and job setup. */
    public const HTTP_TIMEOUT_S = 30;

    /** Question::LANGUAGES => [Piston language, source file name]. Java needs the file named after its class. */
    private const RUNTIMES = [
        'c' => ['c', 'main.c'],
        'cpp' => ['c++', 'main.cpp'],
        'python' => ['python', 'main.py'],
        'java' => ['java', 'Main.java'],
    ];

    /** Required runtimes for doctor / health checks: config key => [Piston language, display label]. */
    public const REQUIRED_LANGUAGES = [
        'c' => ['c', 'C'],
        'cpp' => ['c++', 'C++'],
        'python' => ['python', 'Python'],
        'java' => ['java', 'Java'],
    ];

    /**
     * Queries GET /api/v2/runtimes on the configured code runner.
     *
     * @return array<string, list<string>>|null Piston language => installed versions, or null if unreachable / invalid
     */
    public function runtimes(): ?array
    {
        try {
            $response = Http::timeout(3)->connectTimeout(2)->acceptJson()->get($this->url('/api/v2/runtimes'));
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful() || ! str_starts_with(ltrim($response->body()), '[')) {
            return null;
        }
        $rows = $response->json();
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }
        $found = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['language'] ?? null) || $row['language'] === '') {
                continue;
            }
            $lang = strtolower($row['language']);
            $ver = is_string($row['version'] ?? null) ? $row['version'] : '';
            $found[$lang][] = $ver;
        }

        return $found;
    }

    /** @throws PistonFailed */
    public function execute(string $language, string $code, string $stdin = ''): RunResult
    {
        $runtime = self::RUNTIMES[$language] ?? null;
        if ($runtime === null) {
            throw PistonFailed::because("unsupported language '{$language}'");
        }
        [$runtime, $file] = $runtime;
        $started = hrtime(true);
        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_S)->connectTimeout(3)->acceptJson()
                ->post($this->url('/api/v2/execute'), [
                    'language' => $runtime,
                    'version' => (string) (config("xephyguard.piston_versions.{$language}") ?: '*'),
                    'files' => [['name' => $file, 'content' => $code]],
                    'stdin' => $stdin,
                    'run_timeout' => self::RUN_WALL_MS,
                    'run_cpu_time' => self::RUN_CPU_MS,
                    'run_memory_limit' => self::RUN_MEMORY_BYTES,
                    'compile_timeout' => self::COMPILE_WALL_MS,
                    'compile_cpu_time' => self::COMPILE_CPU_MS,
                    'compile_memory_limit' => self::COMPILE_MEMORY_BYTES,
                ]);
        } catch (ConnectionException $e) {
            throw PistonFailed::because('code runner unreachable: '.mb_substr($e->getMessage(), 0, 200), $e);
        }
        $elapsedMs = intdiv(hrtime(true) - $started, 1_000_000);

        if (! $response->successful()) {
            $message = $response->json('message');

            throw PistonFailed::because("code runner answered HTTP {$response->status()}"
                .(is_string($message) ? ': '.mb_substr($message, 0, 200) : ''));
        }
        $compile = $response->json('compile');
        $run = $response->json('run');
        // A failed compile has no run stage worth showing: its output is the compiler's.
        if (is_array($compile) && ($compile['code'] ?? 0) !== 0) {
            return $this->result($compile, 'compile_error', $elapsedMs);
        }
        if (! is_array($run)) {
            throw PistonFailed::because('code runner sent no run result');
        }
        if (($run['status'] ?? null) === 'XX') {
            throw PistonFailed::because('code runner internal error: '.mb_substr((string) ($run['message'] ?? ''), 0, 200));
        }

        return $this->result($run, $this->status($run), $elapsedMs);
    }

    /** @param array<string, mixed> $stage */
    private function result(array $stage, string $status, int $elapsedMs): RunResult
    {
        // Native Windows runner programs emit CRLF; normalize to LF so stored runs and comparisons match Linux Piston.
        [$stdout, $cutOut] = self::cut(EditorReplay::normalize((string) ($stage['stdout'] ?? '')));
        [$stderr, $cutErr] = self::cut(EditorReplay::normalize((string) ($stage['stderr'] ?? '')));
        $message = $stage['message'] ?? null;
        if ($status !== 'ok' && $status !== 'runtime_error' && is_string($message) && $message !== '') {
            $message = EditorReplay::normalize($message);
            [$stderr] = self::cut($stderr === '' ? $message : rtrim($stderr)."\n".$message);
        }
        $wall = $stage['wall_time'] ?? null;

        return new RunResult($stdout, $stderr, is_int($stage['code'] ?? null) ? $stage['code'] : null,
            is_int($wall) ? $wall : $elapsedMs, $status, $cutOut || $cutErr);
    }

    /** @param array<string, mixed> $run */
    private function status(array $run): string
    {
        return match ($run['status'] ?? null) {
            'TO' => 'time_limit',
            'OL', 'EL' => 'output_limit',
            'SG' => 'killed',
            'RE' => 'runtime_error',
            default => match (true) {
                ($run['signal'] ?? null) !== null => 'killed',
                ($run['code'] ?? 0) !== 0 => 'runtime_error',
                default => 'ok',
            },
        };
    }

    /** @return array{0: string, 1: bool} the text cut to the output limit without splitting a UTF-8 character */
    private static function cut(string $text): array
    {
        if (strlen($text) <= self::OUTPUT_MAX_BYTES) {
            return [$text, false];
        }

        return [mb_strcut($text, 0, self::OUTPUT_MAX_BYTES, 'UTF-8'), true];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('xephyguard.piston_url'), '/').$path;
    }
}
