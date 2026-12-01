<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Jobs\GradeAttempt;
use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Exam;
use App\Lms\Services\AttemptReview;
use App\Lms\Services\CodeGrader;
use App\Models\Setting;
use App\Services\Audit;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Evaluation and review of an exam (LMS P6), staff only (assistant and up): the results table, one attempt's
 * review page, the teacher's score override and comment, "Grade again" and the CSV export of scores. Scores
 * are for human review: the automatic score is a suggestion, the teacher's override wins (Attempt::finalScore).
 */
class ResultsController extends Controller
{
    /** The CSV's fixed leading columns; one `q<N>` column per question and the trailing ones follow. */
    public const CSV_COLUMNS = ['student_number', 'student_name', 'pc', 'started_at', 'submitted_at', 'graded',
        'auto_score', 'teacher_score', 'final_score', 'max_score'];

    public const CSV_TRAILING = ['pastes', 'flags', 'comment'];

    public function __construct(private readonly AttemptReview $review) {}

    public function index(Exam $exam)
    {
        $questions = $exam->questions()->with('testCases')->get();

        return view('lms.manage.results', [
            'exam' => $exam,
            'attempts' => $this->attempts($exam),
            'counts' => $this->counts($exam),
            'max' => $questions->sum(fn ($q) => $this->review->maxPoints($q)),
            'tz' => $this->timezone(),
        ]);
    }

    public function show(Exam $exam, Attempt $attempt)
    {
        $this->ensureOf($exam, $attempt);
        // paste text and the student's code are shown: every view is audited
        Audit::log('lms.review.view', $attempt, ['exam_id' => $exam->id]);

        return view('lms.manage.review', ['exam' => $exam, 'attempt' => $attempt, 'tz' => $this->timezone()]
            + $this->review->build($attempt));
    }

    /** The teacher's score (empty clears it, so the automatic score counts again) and comment. */
    public function override(Request $request, Exam $exam, Attempt $attempt)
    {
        $this->ensureOf($exam, $attempt);
        $data = $request->validate([
            'teacher_score' => 'nullable|numeric|decimal:0,2|min:0|max:99999',
            'comment' => 'nullable|string|max:2000',
        ]);
        if ($attempt->submitted_at === null) {
            throw ValidationException::withMessages(['teacher_score' => 'The student has not submitted yet.']);
        }
        $from = $attempt->teacher_score;
        $attempt->update([
            'teacher_score' => isset($data['teacher_score']) ? round((float) $data['teacher_score'], 2) : null,
            'comment' => $data['comment'] ?? null,
        ]);
        // the comment's text is kept on the attempt, not copied into the audit log
        Audit::log('lms.score.override', $attempt, ['from' => $from, 'to' => $attempt->teacher_score,
            'auto' => $attempt->score, 'comment_changed' => $attempt->wasChanged('comment')]);

        return back()->with('status', 'Score saved.');
    }

    /** Grades again from scratch: one submitted attempt (`attempt_id`) or every submitted attempt of the exam. */
    public function regrade(Request $request, Exam $exam, CodeGrader $grader)
    {
        $data = $request->validate(['attempt_id' => 'nullable|integer']);
        if (! $exam->isCode()) {
            throw ValidationException::withMessages(['exam' => 'Multiple-choice answers are graded when the student submits.']);
        }
        $attempts = Attempt::query()->where('exam_id', $exam->id)->whereNotNull('submitted_at')
            ->when(isset($data['attempt_id']), fn ($q) => $q->whereKey((int) $data['attempt_id']))->get();
        foreach ($attempts as $attempt) {
            $grader->reset($attempt);
            GradeAttempt::dispatchSafely($attempt->id);
        }
        Audit::log('lms.grade.again', $exam, ['attempts' => $attempts->count(), 'scope' => isset($data['attempt_id']) ? 'one' : 'all']);

        return back()->with('status', $attempts->count() === 1 ? 'Grading queued for 1 student.' : "Grading queued for {$attempts->count()} students.");
    }

    public function csv(Exam $exam): StreamedResponse
    {
        Audit::log('lms.export_csv', $exam);
        $questions = $exam->questions()->with('testCases')->get();
        $max = $questions->sum(fn ($q) => $this->review->maxPoints($q));
        $attempts = $this->attempts($exam);
        $counts = $this->counts($exam);
        $scores = $attempts->isEmpty() ? collect() : Answer::query()->whereIn('attempt_id', $attempts->pluck('id'))
            ->get(['attempt_id', 'question_id', 'auto_score'])->groupBy('attempt_id');

        return response()->streamDownload(function () use ($questions, $attempts, $counts, $scores, $max) {
            $out = fopen('php://output', 'w');
            $header = self::CSV_COLUMNS;
            foreach ($questions->values() as $i => $question) {
                $header[] = 'q'.($i + 1);
            }
            fputcsv($out, [...$header, ...self::CSV_TRAILING]);
            foreach ($attempts as $attempt) {
                $mine = $scores->get($attempt->id, collect())->keyBy('question_id');
                $row = [
                    self::cell($attempt->student?->student_number), self::cell($attempt->student?->name),
                    self::cell($attempt->pc?->name ?: $attempt->pc?->hostname),
                    $attempt->started_at?->toIso8601String(), $attempt->submitted_at?->toIso8601String(),
                    $attempt->graded_at ? 'yes' : 'no',
                    $attempt->score, $attempt->teacher_score, $attempt->finalScore(), $max,
                ];
                foreach ($questions as $question) {
                    $row[] = $mine->get($question->id)?->auto_score;
                }
                $count = $counts->get($attempt->id);
                fputcsv($out, [...$row, (int) ($count->pastes ?? 0), (int) ($count->flags ?? 0), self::cell($attempt->comment)]);
            }
            fclose($out);
        }, 'xephyguard-exam-'.$exam->id.'-scores.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A spreadsheet runs a cell that starts with = + - @ (or a tab / CR) as a formula: such text gets a leading '. */
    public static function cell(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        return in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    private function ensureOf(Exam $exam, Attempt $attempt): void
    {
        abort_if((int) $attempt->exam_id !== (int) $exam->id, 404);
    }

    /** @return EloquentCollection<int, Attempt> */
    private function attempts(Exam $exam): EloquentCollection
    {
        return Attempt::query()->where('exam_id', $exam->id)->with(['student:id,name,student_number', 'pc:id,name,hostname'])
            ->get()->sortBy(fn (Attempt $a) => (string) $a->student?->student_number)->values();
    }

    /** @return Collection<int, AttemptEvent> pastes and flags summed per attempt */
    private function counts(Exam $exam): Collection
    {
        return AttemptEvent::query()->whereIn('attempt_id', Attempt::query()->where('exam_id', $exam->id)->select('id'))
            ->groupBy('attempt_id')->selectRaw('attempt_id, sum(paste_count) as pastes, sum(flag_count) as flags')
            ->get()->keyBy('attempt_id');
    }

    private function timezone(): string
    {
        return (string) (Setting::get('timezone') ?: config('app.timezone', 'UTC'));
    }
}
