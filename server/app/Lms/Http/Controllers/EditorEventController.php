<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Question;
use App\Lms\Services\AttemptSubmitter;
use App\Lms\Services\EditorReplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Receives the code editor's per-second ticks and pastes of one code question (sent every 5 s, in seq order).
 * The server replays the ops onto its copy of the document (lms_answers.code), checks every tick's hashes, and
 * stores the batch with what it found (lms_attempt_events.flags). A batch sent again (its reply was lost) is
 * acknowledged without being stored twice. Refused while locked (423), once submitted or from the deadline on (409).
 */
class EditorEventController extends Controller
{
    /** Ticks per request: two minutes of backlog after a network outage. */
    public const MAX_TICKS = 120;

    public const MAX_OPS = 200;

    public const MAX_PASTES = 20;

    public function __construct(
        private readonly EditorReplay $replay,
        private readonly AttemptSubmitter $submitter,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var Attempt $attempt */
        $attempt = $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
        $max = CodeRunController::MAX_INPUT_CHARS;
        $data = $request->validate([
            'question_id' => 'required|integer',
            'doc' => "present|nullable|string|max:$max",
            'ticks' => 'required|array|min:1|max:'.self::MAX_TICKS,
            'ticks.*.seq' => 'required|integer|min:1|max:4000000000',
            'ticks.*.t' => 'required|integer|min:0',
            'ticks.*.ops' => 'present|array|max:'.self::MAX_OPS,
            'ticks.*.ops.*.at' => 'required|integer|min:0',
            'ticks.*.ops.*.del' => 'required|integer|min:0',
            'ticks.*.ops.*.ins' => "present|nullable|string|max:$max",
            'ticks.*.ops.*.kind' => 'required|in:'.implode(',', EditorReplay::OP_KINDS),
            'ticks.*.keys' => 'required|integer|min:0',
            'ticks.*.backspaces' => 'required|integer|min:0',
            'ticks.*.idle_ms' => 'required|integer|min:0',
            'ticks.*.focus' => 'required|boolean',
            'ticks.*.cursor' => 'required|integer|min:0',
            'ticks.*.doc_len' => "required|integer|min:0|max:$max",
            'ticks.*.doc_hash' => 'required|string|regex:/^[0-9a-f]{64}$/',
            'ticks.*.prev_hash' => 'required|string|regex:/^[0-9a-f]{64}$/',
            'pastes' => 'nullable|array|max:'.self::MAX_PASTES,
            'pastes.*.seq' => 'required|integer|min:1',
            'pastes.*.at' => 'required|integer|min:0',
            'pastes.*.text' => "present|nullable|string|max:$max",
            'pastes.*.via' => 'required|in:paste,drop',
            'pastes.*.source' => 'required|in:internal,external',
            'pastes.*.blocked' => 'required|boolean',
        ]);
        $question = Question::query()->where('exam_id', $attempt->exam_id)->where('type', 'code')->find($data['question_id']);
        if (! $question) {
            throw ValidationException::withMessages(['question_id' => 'This question is not a code question of your exam.']);
        }
        if ($attempt->locked) {
            return response()->json(['message' => 'Your exam is locked by the teacher. Your work was not saved.'], 423);
        }

        $acked = DB::transaction(function () use ($attempt, $question, $data) {
            // Serializes with other batches, answer saves and the submit, so seq and document stay in step.
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($locked->locked || ! $locked->acceptsAnswers()) {
                return null;
            }

            return $this->store($locked, $question, $data);
        });
        if ($acked === null) {
            if ($attempt->submitted_at === null && $attempt->isOverdue()) {
                $this->submitter->submit($attempt, 'deadline');
            }

            return $attempt->refresh()->locked && $attempt->acceptsAnswers()
                ? response()->json(['message' => 'Your exam is locked by the teacher. Your work was not saved.'], 423)
                : response()->json(['message' => 'This exam is over. Your work was not saved.'], 409);
        }

        // The flags are for staff only: telling the browser would help a tampered client to adjust.
        return response()->json(['acked_seq' => $acked, 'remaining_s' => $attempt->remainingSeconds()]);
    }

    /**
     * Replays and stores the ticks after the last stored seq. Returns the last seq now stored.
     *
     * @param  array<string, mixed>  $data
     */
    private function store(Attempt $attempt, Question $question, array $data): int
    {
        $lastSeq = (int) AttemptEvent::query()->where('attempt_id', $attempt->id)
            ->where('question_id', $question->id)->max('seq_to');
        $ticks = array_values(array_filter($data['ticks'], fn (array $tick) => (int) $tick['seq'] > $lastSeq));
        if ($ticks === []) {
            return $lastSeq;    // all of it was stored before
        }
        foreach ($ticks as &$tick) {
            foreach ($tick['ops'] as &$op) {
                $op['ins'] = (string) ($op['ins'] ?? '');
            }
            unset($op);
        }
        unset($tick);
        $seqs = array_map(fn (array $tick) => (int) $tick['seq'], $ticks);
        $first = min($seqs);
        $last = max($seqs);
        // chars and lines are counted here; the browser's own count is not trusted
        $pastes = [];
        foreach ($data['pastes'] ?? [] as $paste) {
            if ($paste['seq'] < $first || $paste['seq'] > $last) {
                continue;
            }
            $text = (string) ($paste['text'] ?? '');
            $pastes[] = [...$paste, 'text' => $text, 'chars' => EditorReplay::length($text),
                'lines' => $text === '' ? 0 : substr_count(EditorReplay::normalize($text), "\n") + 1];
        }

        $answer = Answer::query()->firstOrNew(['attempt_id' => $attempt->id, 'question_id' => $question->id]);
        $base = $answer->code ?? EditorReplay::normalize((string) $question->starter_code);
        $result = $this->replay->replay($base, $lastSeq, $ticks, $pastes, $attempt->exam->paste_policy === 'block_log');

        $flags = $result->flags;
        $batch = ['ticks' => $ticks, 'pastes' => $pastes];
        $clientDoc = (string) ($data['doc'] ?? '');
        $lastHash = (string) $ticks[array_key_last($ticks)]['doc_hash'];
        if ($result->broken) {
            // The server's copy no longer follows the editor. Keep what the student sees on screen, so no work is
            // lost and later batches replay from it; the flags and the document sent stay for the teacher.
            $doc = EditorReplay::normalize($clientDoc);
            $batch['doc'] = $clientDoc;
            if (! hash_equals(EditorReplay::hash($doc), $lastHash)) {
                $flags[] = ['type' => 'doc_mismatch', 'seq' => $last];
            }
        } else {
            $doc = $result->doc;
            if (! hash_equals($result->hash, EditorReplay::hash($clientDoc))) {
                $flags[] = ['type' => 'doc_mismatch', 'seq' => $last];
                $batch['doc'] = $clientDoc;
            }
        }

        AttemptEvent::query()->create([
            'attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'seq_from' => $first,
            'seq_to' => $last,
            'batch' => $batch,
            'hash_ok' => $result->hashOk(),
            'flags' => $flags === [] ? null : $flags,
            'paste_count' => count($pastes),
            'flag_count' => count($flags),
            'received_at' => now(),
        ]);
        $answer->code = $doc;
        $answer->save();

        return $last;
    }
}
