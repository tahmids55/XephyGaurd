<?php

declare(strict_types=1);

namespace App\Lms\Services;

/** What EditorReplay found. `doc` is the document after the last tick that replayed cleanly. */
final readonly class ReplayResult
{
    /** @param  list<array<string, mixed>>  $flags */
    public function __construct(
        public string $doc,
        public string $hash,
        public bool $broken,
        public bool $gap,
        public array $flags,
    ) {}

    /** The batch replayed to the hashes the browser sent, with no tick missing. */
    public function hashOk(): bool
    {
        return ! $this->broken && ! $this->gap;
    }
}
