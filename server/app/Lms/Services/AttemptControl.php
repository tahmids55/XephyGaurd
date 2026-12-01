<?php

declare(strict_types=1);

namespace App\Lms\Services;

use App\Lms\Events\AttemptChanged;
use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Services\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The teacher's live controls of an exam (LMS P5): lock or unlock, extend the time, force the submit, for one
 * student or for every student still writing. Submitted attempts are never touched. Each change is audited
 * per attempt (`scope` one | all) and pushed to the student's page and the live grid.
 *
 * A lock does not stop the clock: the server refuses saves, runs and the student's submit while it holds, and
 * the deadline still applies (extend the time to give the minutes back).
 */
final class AttemptControl
{
    public const MAX_EXTEND_MIN = 240;

    public function __construct(private readonly AttemptSubmitter $submitter) {}

    /** Returns how many attempts changed. */
    public function setLocked(Exam $exam, ?Attempt $only, bool $locked): int
    {
        return $this->each($exam, $only, function (Attempt $attempt) use ($locked, $only) {
            if ($attempt->locked === $locked) {
                return false;
            }
            $attempt->update(['locked' => $locked]);
            Audit::log($locked ? 'lms.attempt.lock' : 'lms.attempt.unlock', $attempt, ['scope' => $only ? 'one' : 'all']);

            return true;
        });
    }

    /**
     * Moves the deadline later by `$minutes`. An attempt past its deadline that the scheduler has not submitted
     * yet is reopened by this, which is what a teacher extending the time wants.
     */
    public function extend(Exam $exam, ?Attempt $only, int $minutes): int
    {
        return $this->each($exam, $only, function (Attempt $attempt) use ($minutes, $only) {
            $from = $attempt->deadline_at;
            $attempt->update(['deadline_at' => $from->copy()->addMinutes($minutes)]);
            Audit::log('lms.attempt.extend', $attempt, ['scope' => $only ? 'one' : 'all', 'minutes' => $minutes,
                'from' => $from->toIso8601String(), 'to' => $attempt->deadline_at->toIso8601String()]);

            return true;
        });
    }

    /**
     * Makes the whole exam `$minutes` longer, at any time: the duration grows (so the exam ends later, students who
     * sign in from now on get the longer time, and the sign-in page keeps it), and every attempt still being
     * written gets the same minutes. Submitted attempts stay submitted. Returns how many attempts got the time.
     */
    public function extendExam(Exam $exam, int $minutes): int
    {
        $from = (int) $exam->duration_min;
        if ($from + $minutes > Exam::MAX_DURATION_MIN) {
            throw ValidationException::withMessages(['minutes' => 'An exam can last at most '.Exam::MAX_DURATION_MIN
                .' minutes; it is '.$from.' now.']);
        }
        $exam->update(['duration_min' => $from + $minutes]);
        Audit::log('lms.exam.extend', $exam, ['minutes' => $minutes, 'duration_from' => $from, 'duration_to' => $exam->duration_min]);

        return $this->extend($exam, null, $minutes);
    }

    /**
     * Open exam: frees the attempt from its PC, so the next sign-in with its roll (from any PC) takes it over and
     * the old PC's session ends there (EnsureStudentAttempt). One attempt at a time; submitted ones are left alone.
     */
    public function moveToAnotherPc(Exam $exam, Attempt $attempt): int
    {
        return $this->each($exam, $attempt, function (Attempt $target) {
            if (! $target->exam->isOpenSignIn() || $target->entry_ip === null) {
                return false;
            }
            Audit::log('lms.attempt.move', $target, ['from_ip' => $target->entry_ip, 'from_pc_id' => $target->pc_id]);
            $target->update(['entry_ip' => null]);

            return true;
        });
    }

    /** Submits and grades now, whatever the lock (AttemptSubmitter audits it with by=teacher and pushes it). */
    public function forceSubmit(Exam $exam, ?Attempt $only): int
    {
        $count = 0;
        foreach ($this->targets($exam, $only) as $attempt) {
            if ($this->submitter->submit($attempt, 'teacher')->wasChanged('submitted_at')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Runs `$change` on each target under its row lock (serialized with the student's saves and the submit),
     * then pushes every attempt that changed.
     *
     * @param  callable(Attempt): bool  $change
     */
    private function each(Exam $exam, ?Attempt $only, callable $change): int
    {
        $count = 0;
        foreach ($this->targets($exam, $only) as $target) {
            $changed = DB::transaction(function () use ($target, $change) {
                $attempt = Attempt::query()->lockForUpdate()->findOrFail($target->id);

                return $attempt->submitted_at === null && $change($attempt) ? $attempt : null;
            });
            if ($changed) {
                AttemptChanged::send($changed);
                $count++;
            }
        }

        return $count;
    }

    /** @return Collection<int, Attempt> */
    private function targets(Exam $exam, ?Attempt $only): Collection
    {
        return Attempt::query()->where('exam_id', $exam->id)->whereNull('submitted_at')
            ->when($only, fn ($q) => $q->whereKey($only->id))->orderBy('id')->get();
    }
}
