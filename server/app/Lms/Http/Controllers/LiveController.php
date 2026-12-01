<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Exam;
use App\Lms\Services\AttemptControl;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The teacher's live view of one exam (LMS P5): a grid of every student who entered, with their last activity,
 * paste count, replay flags and lock state, and the controls lock / unlock, extend time and force submit, for
 * one student (`attempt_id`) or for everyone still writing (no `attempt_id`). Staff only (assistant and up).
 */
class LiveController extends Controller
{
    public function __construct(private readonly AttemptControl $control) {}

    public function show(Exam $exam)
    {
        return view('lms.manage.live', [
            'exam' => $exam,
            'grid' => $this->grid($exam),
            'tz' => (string) (Setting::get('timezone') ?: config('app.timezone', 'UTC')),
        ]);
    }

    public function feed(Exam $exam): JsonResponse
    {
        return response()->json($this->grid($exam));
    }

    public function lock(Request $request, Exam $exam): JsonResponse
    {
        $data = $request->validate(['locked' => 'required|boolean', 'attempt_id' => 'nullable|integer']);
        $count = $this->control->setLocked($exam, $this->only($exam, $data), (bool) $data['locked']);

        return $this->done($exam, $count);
    }

    /**
     * One student: that attempt's deadline. Everyone (live view "Extend all", the exam page's "Extend time"): the
     * whole exam, at any time (AttemptControl::extendExam). The exam page posts a plain form and goes back.
     */
    public function extend(Request $request, Exam $exam): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'minutes' => 'required|integer|min:1|max:'.AttemptControl::MAX_EXTEND_MIN,
            'attempt_id' => 'nullable|integer',
        ]);
        $minutes = (int) $data['minutes'];
        $only = $this->only($exam, $data);
        $count = $only ? $this->control->extend($exam, $only, $minutes) : $this->control->extendExam($exam, $minutes);
        if (! $request->expectsJson()) {
            $tz = (string) (Setting::get('timezone') ?: config('app.timezone', 'UTC'));
            $ends = $exam->endsAt()?->copy()->setTimezone($tz)->format('H:i');

            return back()->with('status', "Exam extended by $minutes min".($ends ? ", now ends at $ends" : '')
                .". $count ".($count === 1 ? 'student' : 'students').' still writing got the extra time.');
        }

        return $this->done($exam, $count);
    }

    public function submit(Request $request, Exam $exam): JsonResponse
    {
        $data = $request->validate(['attempt_id' => 'nullable|integer']);
        $count = $this->control->forceSubmit($exam, $this->only($exam, $data));

        return $this->done($exam, $count);
    }

    /** Open exam: lets the student's roll sign in again from another PC (theirs broke, or they changed seat). */
    public function move(Request $request, Exam $exam): JsonResponse
    {
        $data = $request->validate(['attempt_id' => 'required|integer']);
        $count = $this->control->moveToAnotherPc($exam, $this->only($exam, $data));

        return $this->done($exam, $count);
    }

    /** @param array<string, mixed> $data */
    private function only(Exam $exam, array $data): ?Attempt
    {
        if (! isset($data['attempt_id'])) {
            return null;
        }
        $attempt = Attempt::query()->where('exam_id', $exam->id)->find((int) $data['attempt_id']);
        if (! $attempt) {
            throw ValidationException::withMessages(['attempt_id' => 'This student has not entered this exam.']);
        }

        return $attempt;
    }

    private function done(Exam $exam, int $count): JsonResponse
    {
        return response()->json(['changed' => $count] + $this->grid($exam));
    }

    /**
     * One row per attempt. `last_seen_at` is the later of the last editor batch received and the last answer
     * saved; pastes and flags are summed from the counts stored with each batch (P4).
     *
     * @return array{exam: array<string, mixed>, attempts: list<array<string, mixed>>, at: string}
     */
    private function grid(Exam $exam): array
    {
        $attempts = Attempt::query()->where('exam_id', $exam->id)->with(['student:id,name,student_number', 'pc:id,name,hostname'])
            ->orderBy('id')->get();
        $ids = $attempts->pluck('id');
        $events = AttemptEvent::query()->whereIn('attempt_id', $ids)->groupBy('attempt_id')
            ->selectRaw('attempt_id, sum(paste_count) as pastes, sum(flag_count) as flags, max(received_at) as last_at')
            ->get()->keyBy('attempt_id');
        $answered = Attempt::query()->whereIn('lms_attempts.id', $ids)
            ->join('lms_answers', 'lms_answers.attempt_id', '=', 'lms_attempts.id')->groupBy('lms_attempts.id')
            ->selectRaw('lms_attempts.id as id, max(lms_answers.updated_at) as last_at')->pluck('last_at', 'id');
        // the kinds of flag per attempt, read only from the batches that have any
        $kinds = [];
        AttemptEvent::query()->whereIn('attempt_id', $ids)->where('flag_count', '>', 0)->select(['id', 'attempt_id', 'flags'])
            ->lazyById(200)->each(function (AttemptEvent $event) use (&$kinds) {
                foreach ((array) $event->flags as $flag) {
                    $type = is_array($flag) ? (string) ($flag['type'] ?? 'other') : 'other';
                    $kinds[$event->attempt_id][$type] = ($kinds[$event->attempt_id][$type] ?? 0) + 1;
                }
            });

        $rows = [];
        foreach ($attempts as $attempt) {
            $event = $events->get($attempt->id);
            $seen = collect([$event?->last_at, $answered->get($attempt->id)])->filter()
                ->map(fn ($at) => Carbon::parse($at))->max();
            $rows[] = $attempt->state() + [
                'student' => $attempt->student?->name,
                'student_number' => $attempt->roll,
                'pc' => $attempt->pc?->name ?: ($attempt->pc?->hostname ?: $attempt->entry_ip),
                // open exam: bound to its PC until the teacher moves it
                'movable' => $exam->isOpenSignIn() && $attempt->submitted_at === null && $attempt->entry_ip !== null,
                'started_at' => $attempt->started_at->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'overdue' => $attempt->submitted_at === null && $attempt->isOverdue(),
                'last_seen_at' => $seen?->toIso8601String(),
                'pastes' => (int) ($event->pastes ?? 0),
                'flags' => (int) ($event->flags ?? 0),
                'flag_kinds' => $kinds[$attempt->id] ?? (object) [],
            ];
        }

        return [
            'exam' => ['id' => $exam->id, 'title' => $exam->title, 'status' => $exam->status, 'type' => $exam->type],
            'attempts' => $rows,
            'at' => now()->toIso8601String(),
        ];
    }
}
