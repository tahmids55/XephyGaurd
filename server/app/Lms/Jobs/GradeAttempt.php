<?php

declare(strict_types=1);

namespace App\Lms\Jobs;

use App\Lms\Models\Attempt;
use App\Lms\Services\CodeGrader;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Grades a submitted code attempt in the background (LMS P6), dispatched by AttemptSubmitter and the teacher's
 * "Grade again". Every run can take a compile plus a run, so a long paper is graded in slices of BUDGET_S
 * seconds: the job puts itself back on the queue and CodeGrader skips the test cases already graded. A runner
 * that is down or busy is retried with backoff until RETRY_FOR_MIN; then the attempt shows the error.
 * Unique per attempt: a second dispatch while one is queued or running is dropped.
 */
class GradeAttempt implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds of grading per slice; one more run (at most PistonClient::HTTP_TIMEOUT_S) still ends before $timeout. */
    public const BUDGET_S = 50;

    public const RETRY_FOR_MIN = 30;

    /** Below the queue's `retry_after` (90 s), so no slice runs twice at once. */
    public int $timeout = 85;

    public array $backoff = [15, 60, 120];

    public int $uniqueFor = 2400;

    public function __construct(public int $attemptId) {}

    /**
     * Dispatches without ever failing the caller (a submit, a teacher's click): with a sync queue the job runs
     * right here, and a runner problem is recorded by failed() in grade_error. The PendingDispatch is a statement
     * of its own, so it is sent (on its destruction) inside rescue(); its unique check still applies. Not named
     * queue(): the bus dispatcher calls a job's queue() method to push it.
     */
    public static function dispatchSafely(int $attemptId): void
    {
        rescue(function () use ($attemptId) {
            self::dispatch($attemptId);
        });
    }

    public function uniqueId(): string
    {
        return (string) $this->attemptId;
    }

    /** Time-bound instead of a try count: slices that release themselves are not failures. */
    public function retryUntil(): Carbon
    {
        return now()->addMinutes(self::RETRY_FOR_MIN);
    }

    public function handle(CodeGrader $grader): void
    {
        $attempt = Attempt::query()->with('exam')->find($this->attemptId);
        if (! $attempt || $attempt->submitted_at === null) {
            return;
        }
        if (! $grader->grade($attempt, self::BUDGET_S)) {
            $this->release(1);
        }
    }

    public function failed(?Throwable $e): void
    {
        $reason = $e ? mb_substr($e->getMessage(), 0, 200) : 'unknown error';
        Attempt::query()->whereKey($this->attemptId)->update(['grade_error' => 'Grading failed: '.$reason]);
    }
}
