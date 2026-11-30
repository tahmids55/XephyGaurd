<?php

declare(strict_types=1);

namespace App\Lms\Services;

/**
 * Replays the editor ticks of one code question on the server and checks them.
 *
 * A tick is the browser's record of one second: its edit ops `{at, del, ins, kind}` (applied in order, each
 * against the document left by the one before), and the document's length and SHA-256 (of its UTF-8 text)
 * before and after. Positions and lengths count UTF-16 code units, as CodeMirror does. Line breaks are `\n`.
 *
 * Flags: `seq_gap` (a tick missing or out of order), `hash_mismatch` (prev_hash, doc_hash or doc_len differ from
 * the replayed document), `bad_op` (an op outside the document or splitting a character), `bulk_insert` (more
 * than 15 non-blank characters inserted without a matching paste or drop record, or by a line move or copy whose
 * text was not already in the document), `paste_not_blocked` (a paste
 * or drop changed the document under the `block_log` policy). After a hash mismatch or a bad op the chain is
 * broken: later ticks of the batch are not replayed, and the caller decides which document to keep.
 */
final class EditorReplay
{
    public const OP_KINDS = ['type', 'delete', 'paste', 'drop', 'move', 'undo', 'redo', 'other'];

    /** Inserted characters (not counting whitespace) above which an insert without a paste event is flagged. */
    public const BULK_CHARS = 15;

    /** Line breaks as CodeMirror keeps them, so the server and the editor hash the same text. */
    public static function normalize(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    public static function hash(string $doc): string
    {
        return hash('sha256', $doc);
    }

    /** Length in UTF-16 code units, the unit of every editor position. */
    public static function length(string $text): int
    {
        return intdiv(strlen(self::utf16($text)), 2);
    }

    /**
     * @param  list<array{seq: int, ops: list<array{at: int, del: int, ins: ?string, kind: string}>, doc_len: int, doc_hash: string, prev_hash: string}>  $ticks  in the order sent
     * @param  list<array{seq: int, text: ?string, via: string, blocked: bool}>  $pastes
     */
    public function replay(string $doc, int $lastSeq, array $ticks, array $pastes, bool $blockPaste): ReplayResult
    {
        $units = self::utf16($doc);
        $hash = self::hash($doc);
        $flags = [];
        $gap = false;
        $broken = false;
        $expected = $lastSeq + 1;

        foreach ($ticks as $tick) {
            $seq = (int) $tick['seq'];
            if ($seq !== $expected) {
                $flags[] = ['type' => 'seq_gap', 'seq' => $seq, 'expected' => $expected];
                $gap = true;
            }
            $expected = max($expected, $seq + 1);

            if (! $broken && ! hash_equals($hash, (string) $tick['prev_hash'])) {
                $flags[] = ['type' => 'hash_mismatch', 'seq' => $seq, 'field' => 'prev_hash'];
                $broken = true;
            }
            foreach ($tick['ops'] as $op) {
                // a line move or copy re-inserts text that is already there: checked against the document
                // just before it, which is known only while the chain holds
                $before = ! $broken && $op['kind'] === 'move' ? self::utf8($units) : null;
                $flag = $this->insertFlag($seq, $op, $pastes, $blockPaste, $before);
                if ($flag !== null) {
                    $flags[] = $flag;
                }
                if ($broken) {
                    continue;
                }
                $next = $this->apply($units, (int) $op['at'], (int) $op['del'], (string) ($op['ins'] ?? ''));
                if ($next === null) {
                    $flags[] = ['type' => 'bad_op', 'seq' => $seq, 'at' => (int) $op['at'], 'del' => (int) $op['del']];
                    $broken = true;

                    continue;
                }
                $units = $next;
            }
            if ($broken) {
                continue;
            }
            if ($tick['ops'] !== []) {
                $hash = self::hash(self::utf8($units));
            }
            if (! hash_equals($hash, (string) $tick['doc_hash']) || intdiv(strlen($units), 2) !== (int) $tick['doc_len']) {
                $flags[] = ['type' => 'hash_mismatch', 'seq' => $seq, 'field' => 'doc_hash'];
                $broken = true;
            }
        }

        return new ReplayResult(self::utf8($units), $hash, $broken, $gap, $flags);
    }

    /**
     * The bulk-insert and paste-policy checks of one op. Undo and redo are not checked: they restore text the
     * student wrote or pasted before, which was checked then. A move must re-insert text found in `$before`,
     * the document before the tick (null when the replay is already broken, so it cannot be checked).
     *
     * @param  array{at: int, del: int, ins: ?string, kind: string}  $op
     * @param  list<array{seq: int, text: ?string, via: string, blocked: bool}>  $pastes
     * @return array<string, mixed>|null
     */
    private function insertFlag(int $seq, array $op, array $pastes, bool $blockPaste, ?string $before): ?array
    {
        $ins = (string) ($op['ins'] ?? '');
        $kind = $op['kind'];
        if (in_array($kind, ['paste', 'drop'], true)) {
            if ($blockPaste) {
                return ['type' => 'paste_not_blocked', 'seq' => $seq, 'kind' => $kind];
            }
            $needle = self::normalize($ins);
            foreach ($pastes as $paste) {
                if ((int) $paste['seq'] === $seq && $paste['via'] === $kind && ! $paste['blocked']
                    && str_contains(self::normalize((string) ($paste['text'] ?? '')), $needle)) {
                    return null;
                }
            }
        } elseif (in_array($kind, ['undo', 'redo'], true)) {
            return null;
        } elseif ($kind === 'move' && ($before === null || self::linesIn($ins, $before))) {
            return null;
        }
        $chars = mb_strlen((string) preg_replace('/\s+/u', '', $ins));

        return $chars > self::BULK_CHARS ? ['type' => 'bulk_insert', 'seq' => $seq, 'kind' => $kind, 'chars' => $chars] : null;
    }

    /** Every line of `$text` is a line, or part of one, already in `$doc` (a line swap re-orders whole lines). */
    private static function linesIn(string $text, string $doc): bool
    {
        foreach (explode("\n", $text) as $line) {
            if ($line !== '' && ! str_contains($doc, $line)) {
                return false;
            }
        }

        return true;
    }

    /** Replaces `$del` code units at `$at` with `$ins`; null when that is outside the text or splits a surrogate pair. */
    private function apply(string $units, int $at, int $del, string $ins): ?string
    {
        $length = intdiv(strlen($units), 2);
        $end = $at + $del;
        if ($at < 0 || $del < 0 || $end > $length || self::splitsPair($units, $at) || self::splitsPair($units, $end)) {
            return null;
        }

        return substr($units, 0, $at * 2).self::utf16($ins).substr($units, $end * 2);
    }

    /** True when the code unit at `$pos` is the low half of a surrogate pair. */
    private static function splitsPair(string $units, int $pos): bool
    {
        if ($pos * 2 >= strlen($units)) {
            return false;
        }
        $unit = unpack('v', $units, $pos * 2)[1];

        return $unit >= 0xDC00 && $unit <= 0xDFFF;
    }

    private static function utf16(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    private static function utf8(string $units): string
    {
        return mb_convert_encoding($units, 'UTF-8', 'UTF-16LE');
    }
}
