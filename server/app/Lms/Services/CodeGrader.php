<?php

declare(strict_types=1);

namespace App\Lms\Services;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Grades the code questions of a submitted attempt (LMS P6). Every test case of a question, hidden or not, is
 * run through Piston with the student's final code in the language they wrote it in, and stored as a run of
 * kind `grade` with its test case and whether it passed (OutputMatch). A question scores the sum of the points
 * of its passing test cases; the attempt's score is the sum of all its answers' auto scores (never below 0).
 *
 * Resumable: a test case already graded for the same code and language is not run again, so a grading cut
 * short (time budget, runner down) continues where it stopped. Question order is fixed (position, id).
 */
final class CodeGrader
{
    public function __construct(
        private readonly PistonClient $piston,
        private readonly RunnerSlots $slots,
    ) {}

    /**
     * Runs the test cases not yet graded, stopping once `$budgetS` seconds have passed (null: no limit).
     * Returns true when every test case was graded and the scores are written.
     *
     * @throws PistonFailed|RunnerBusy when the runner cannot be used (the caller retries later)
     */
    public function grade(Attempt $attempt, ?int $budgetS = null): bool
    {
        $started = hrtime(true);
        foreach ($this->work($attempt) as [$question, $answer, $language, $code]) {
            if ($language === null || $code === null) {
                continue;   // nothing to run: every test case of it fails
            }
            $hash = hash('sha256', $code);
            foreach ($question->testCases as $case) {
                if ($this->graded($attempt, $case, $language, $hash)) {
                    continue;
                }
                if ($budgetS !== null && (hrtime(true) - $started) / 1e9 >= $budgetS) {
                    return false;
                }
                $this->run($attempt, $question, $case, $language, $code, $hash);
            }
        }
        $this->score($attempt);

        return true;
    }

    /**
     * Each code question with the student's answer, the language it runs in and the code (null when blank).
     *
     * @return list<array{0: Question, 1: ?Answer, 2: ?string, 3: ?string}>
     */
    private function work(Attempt $attempt): array
    {
        $answers = $attempt->answers()->get()->keyBy('question_id');
        $work = [];
        foreach ($attempt->exam->questions()->where('type', 'code')->with(['testCases' => fn ($q) => $q->orderBy('id')])->get() as $question) {
            $answer = $answers->get($question->id);
            $code = EditorReplay::normalize((string) ($answer->final_code ?? $answer->code ?? ''));
            $work[] = [$question, $answer, $attempt->exam->languageFor($question, $answer?->language),
                trim($code) === '' ? null : $code];
        }

        return $work;
    }

    private function graded(Attempt $attempt, CodeTestCase $case, string $language, string $hash): bool
    {
        return Run::query()->where('attempt_id', $attempt->id)->where('kind', 'grade')->where('test_case_id', $case->id)
            ->where('language', $language)->where('code_hash', $hash)->exists();
    }

    private function run(Attempt $attempt, Question $question, CodeTestCase $case, string $language, string $code, string $hash): void
    {
        $stdin = EditorReplay::normalize((string) $case->stdin);
        $slot = $this->slots->acquire();
        try {
            $result = $this->piston->execute($language, $code, $stdin);
        } finally {
            $slot->release();
        }
        Run::query()->create([
            'attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'test_case_id' => $case->id,
            'language' => $language,
            'code_hash' => $hash,
            'stdin' => $stdin,
            'stdout' => $result->stdout,
            'stderr' => $result->stderr,
            'exit_code' => $result->exitCode,
            'time_ms' => $result->timeMs,
            'status' => $result->status,
            'kind' => 'grade',
            'passed' => OutputMatch::passes($result, (string) $case->expected_stdout),
        ]);
    }

    /** Writes each code answer's auto score and the attempt's total from the grade runs of the current code. */
    private function score(Attempt $attempt): void
    {
        DB::transaction(function () use ($attempt) {
            foreach ($this->work($attempt) as [$question, $answer, $language, $code]) {
                if (! $answer) {
                    continue;   // never written: scores 0
                }
                $points = 0.0;
                if ($language !== null && $code !== null) {
                    $passed = Run::query()->where('attempt_id', $attempt->id)->where('kind', 'grade')->where('passed', true)
                        ->where('language', $language)->where('code_hash', hash('sha256', $code))->pluck('test_case_id')->all();
                    $points = (float) $question->testCases->whereIn('id', $passed)->sum('points');
                }
                $answer->update(['auto_score' => round($points, 2)]);
            }
            $total = (float) $attempt->answers()->sum('auto_score');
            $attempt->update(['score' => max(0.0, round($total, 2)), 'graded_at' => now(), 'grade_error' => null]);
        });
        Audit::log('lms.grade', $attempt, ['score' => $attempt->score]);
    }

    /** Forgets the grade runs, so the next grading runs every test case again (the teacher's "Grade again"). */
    public function reset(Attempt $attempt): void
    {
        Run::query()->where('attempt_id', $attempt->id)->where('kind', 'grade')->delete();
        $attempt->update(['graded_at' => null, 'grade_error' => null]);
    }
}
