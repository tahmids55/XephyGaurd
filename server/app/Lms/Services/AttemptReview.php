<?php

declare(strict_types=1);

namespace App\Lms\Services;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Models\Alert;
use Illuminate\Support\Collection;

/**
 * Everything the teacher's review page shows for one attempt (LMS P6), per question: the answer, the grade
 * results, the editor timeline for the replay slider, the pastes and where their lines ended up in the final
 * code, the student's runs and the replay flags; plus the XephyGuard alerts of the same PC during the exam.
 * Only staff see this (paste text and code are exam work, see docs/ETHICS.md).
 */
final class AttemptReview
{
    /** A pasted line shorter than this (without spaces), such as `}` or `else:`, says nothing about its origin. */
    public const TRACE_MIN_CHARS = 4;

    /** Most frames sent to the replay slider per question; ticks without edits are never sent. */
    public const MAX_FRAMES = 20000;

    /** @return array<string, mixed> */
    public function build(Attempt $attempt): array
    {
        $attempt->loadMissing(['exam', 'student', 'pc']);
        $questions = $attempt->exam->questions()->with([
            'options' => fn ($q) => $q->orderBy('id'),
            'testCases' => fn ($q) => $q->orderBy('id'),
        ])->get();
        $answers = $attempt->answers()->get()->keyBy('question_id');
        $events = AttemptEvent::query()->where('attempt_id', $attempt->id)->orderBy('seq_from')->orderBy('id')->get()
            ->groupBy('question_id');
        $runs = Run::query()->where('attempt_id', $attempt->id)->orderBy('id')->get()->groupBy('question_id');

        $items = [];
        foreach ($questions->values() as $i => $question) {
            $answer = $answers->get($question->id);
            $item = ['number' => $i + 1, 'question' => $question, 'answer' => $answer, 'max' => $this->maxPoints($question)];
            if ($question->type === 'code') {
                $item += $this->code($attempt, $question, $answer, $events->get($question->id, collect()), $runs->get($question->id, collect()));
            }
            $items[] = $item;
        }

        return [
            'items' => $items,
            'max' => array_sum(array_column($items, 'max')),
            'alerts' => $this->alerts($attempt),
        ];
    }

    public function maxPoints(Question $question): float
    {
        return $question->type === 'code' ? (float) $question->testCases->sum('points') : (float) $question->points;
    }

    /**
     * @param  Collection<int, AttemptEvent>  $events
     * @param  Collection<int, Run>  $runs
     * @return array<string, mixed>
     */
    private function code(Attempt $attempt, Question $question, ?Answer $answer, Collection $events, Collection $runs): array
    {
        $final = EditorReplay::normalize((string) ($answer->final_code ?? $answer->code ?? ''));
        $language = $attempt->exam->languageFor($question, $answer?->language);
        $hash = hash('sha256', $final);
        $grades = $runs->where('kind', 'grade')->filter(fn (Run $run) => $run->code_hash === $hash && $run->language === $language)
            ->keyBy('test_case_id');

        $pastes = [];
        $flags = [];
        foreach ($events as $event) {
            // a paste's `at` is its position in the document; its time is its tick's
            $times = [];
            foreach ((array) ($event->batch['ticks'] ?? []) as $tick) {
                $times[(int) ($tick['seq'] ?? 0)] = (int) ($tick['t'] ?? 0);
            }
            foreach ((array) ($event->batch['pastes'] ?? []) as $paste) {
                $pastes[] = $paste + ['t' => $times[(int) ($paste['seq'] ?? 0)] ?? null,
                    'trace' => $this->trace((string) ($paste['text'] ?? ''), $final)];
            }
            foreach ((array) $event->flags as $flag) {
                $flags[] = (array) $flag + ['received_at' => $event->received_at?->toIso8601String()];
            }
        }

        return [
            'final' => $final,
            'language' => $language,
            'tests' => $question->testCases->map(fn ($case) => ['case' => $case, 'run' => $grades->get($case->id)])->all(),
            'runs' => $runs->where('kind', 'student')->values()->all(),
            'pastes' => $pastes,
            'flags' => $flags,
            'timeline' => $this->timeline($question, $events),
        ];
    }

    /**
     * The edits as the replay slider applies them in the browser, from the question's starter code. A batch the
     * server could not replay (hash mismatch, bad op) was stored with the editor's own document, which the server
     * then kept (EditorEventController): the slider jumps to it at that batch's last tick, as the server did.
     *
     * @param  Collection<int, AttemptEvent>  $events
     * @return array{base: string, frames: list<array<string, mixed>>, cut: bool}
     */
    private function timeline(Question $question, Collection $events): array
    {
        $frames = [];
        $cut = false;
        foreach ($events as $event) {
            $ticks = (array) ($event->batch['ticks'] ?? []);
            $pasteSeqs = array_map(fn ($p) => (int) ($p['seq'] ?? 0), (array) ($event->batch['pastes'] ?? []));
            $broken = collect((array) $event->flags)->contains(fn ($f) => in_array($f['type'] ?? null, ['hash_mismatch', 'bad_op'], true));
            foreach ($ticks as $n => $tick) {
                $last = $n === array_key_last($ticks);
                $reset = $broken && $last && array_key_exists('doc', (array) $event->batch) ? EditorReplay::normalize((string) $event->batch['doc']) : null;
                $ops = array_map(fn ($op) => [(int) $op['at'], (int) $op['del'], (string) ($op['ins'] ?? ''), (string) ($op['kind'] ?? '')],
                    (array) ($tick['ops'] ?? []));
                if ($ops === [] && $reset === null) {
                    continue;
                }
                if (count($frames) >= self::MAX_FRAMES) {
                    $cut = true;
                    break 2;
                }
                $frames[] = ['seq' => (int) $tick['seq'], 't' => (int) $tick['t'], 'ops' => $ops,
                    'paste' => in_array((int) $tick['seq'], $pasteSeqs, true), 'reset' => $reset];
            }
        }

        return ['base' => EditorReplay::normalize((string) $question->starter_code), 'frames' => $frames, 'cut' => $cut];
    }

    /**
     * Which lines of a paste are still in the final code: each pasted line (spaces trimmed, at least
     * TRACE_MIN_CHARS long) is looked up among the final code's lines.
     *
     * @return array{lines: list<int>, kept: int, total: int}
     */
    public function trace(string $pasted, string $final): array
    {
        $finalLines = [];
        foreach (explode("\n", EditorReplay::normalize($final)) as $i => $line) {
            $finalLines[$i + 1] = trim($line);
        }
        $lines = [];
        $kept = 0;
        $total = 0;
        foreach (explode("\n", EditorReplay::normalize($pasted)) as $line) {
            $line = trim($line);
            if (mb_strlen((string) preg_replace('/\s+/u', '', $line)) < self::TRACE_MIN_CHARS) {
                continue;
            }
            $total++;
            $found = array_keys($finalLines, $line, true);
            if ($found !== []) {
                $kept++;
                array_push($lines, ...$found);
            }
        }
        $lines = array_values(array_unique($lines));
        sort($lines);

        return ['lines' => $lines, 'kept' => $kept, 'total' => $total];
    }

    /**
     * The XephyGuard alerts of the attempt's PC: those of the exam's lab session when it has one, else those
     * raised between the student's start and submit (or deadline).
     *
     * @return Collection<int, Alert>
     */
    private function alerts(Attempt $attempt): Collection
    {
        if ($attempt->pc_id === null) {
            return collect();
        }
        $query = Alert::query()->where('pc_id', $attempt->pc_id);
        if ($attempt->exam->lab_session_id !== null) {
            $query->where('lab_session_id', $attempt->exam->lab_session_id);
        } else {
            $query->whereBetween('occurred_at', [$attempt->started_at, $attempt->submitted_at ?? $attempt->deadline_at]);
        }

        return $query->orderBy('occurred_at')->limit(200)->get();
    }
}
