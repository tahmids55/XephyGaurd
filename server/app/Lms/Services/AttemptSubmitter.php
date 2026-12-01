<?php

declare(strict_types=1);

namespace App\Lms\Services;

use App\Lms\Events\AttemptChanged;
use App\Lms\Jobs\GradeAttempt;
use App\Lms\Models\Attempt;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Closes an attempt and auto-grades its MCQ answers. A correct option earns the question's points, a wrong
 * one loses the exam's negative mark, no answer counts 0; the total never goes below 0. Code questions are
 * not graded here: their last saved code is kept as final_code and GradeAttempt runs their test cases in the
 * background (P6); until it finishes, graded_at stays null.
 */
final class AttemptSubmitter
{
    /**
     * Submits once: a later call returns the attempt unchanged. `$by` is audited: student | deadline | teacher.
     * The student's page and the teacher's live grid are told (P5).
     */
    public function submit(Attempt $attempt, string $by): Attempt
    {
        $submitted = false;
        $result = DB::transaction(function () use ($attempt, $by, &$submitted) {
            // The row lock serializes this with answer saves, so no answer can change after it was graded.
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($locked->submitted_at !== null) {
                return $locked;
            }
            $penalty = $locked->exam->negative_mark;
            $answers = $locked->answers()->with('option')->get()->keyBy('question_id');
            $total = 0.0;
            foreach ($locked->exam->questions()->where('type', 'mcq')->get() as $question) {
                $answer = $answers->get($question->id);
                if (! $answer) {
                    continue;
                }
                $score = match (true) {
                    $answer->option === null => 0.0,
                    $answer->option->is_correct => $question->points,
                    default => 0.0 - $penalty,
                };
                $answer->update(['auto_score' => $score]);
                $total += $score;
            }
            // the code as the server replayed it from the editor events (P4)
            $locked->answers()->whereNotNull('code')->update(['final_code' => DB::raw('code')]);
            // A late submit (the scheduler, a returning browser) is dated at the deadline.
            $locked->update([
                'submitted_at' => $locked->isOverdue() ? $locked->deadline_at : now(),
                'score' => max(0.0, round($total, 2)),
                'graded_at' => $locked->exam->isCode() ? null : now(),
            ]);
            Audit::log('lms.submit', $locked, ['by' => $by, 'score' => $locked->score]);
            $submitted = true;

            return $locked;
        });
        if ($submitted) {
            AttemptChanged::send($result);
            if ($result->exam->isCode()) {
                GradeAttempt::dispatchSafely($result->id);
            }
        }

        return $result;
    }

    /** Submits every attempt past its deadline, so a closed browser still gets graded. Returns how many. */
    public function submitOverdue(): int
    {
        $count = 0;
        foreach (Attempt::query()->whereNull('submitted_at')->where('deadline_at', '<=', now())->lazyById() as $attempt) {
            $this->submit($attempt, 'deadline');
            $count++;
        }

        return $count;
    }
}
