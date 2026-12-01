<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use App\Lms\Services\AttemptControl;
use App\Models\LabSession;
use App\Models\Setting;
use App\Services\Audit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff exam builder: the exam list, and one exam's settings and status. */
class ExamController extends Controller
{
    private const LOCAL_FORMAT = 'Y-m-d\TH:i';   // <input type="datetime-local">

    public function index()
    {
        return view('lms.manage.index', [
            'exams' => Exam::query()->withCount(['questions', 'attempts',
                'attempts as submitted_count' => fn ($q) => $q->whereNotNull('submitted_at')])->latest('id')->paginate(30),
            'sessions' => $this->sessions(null),
            'tz' => $this->timezone(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + [
            'type' => ['required', Rule::in(Exam::TYPES)],
            'pin' => 'required|string|min:4|max:64',
        ], ['type.required' => 'Choose the exam type: code playground or multiple choice.']);
        $exam = new Exam($this->attributes($data) + ['type' => $data['type'], 'shuffle' => $request->boolean('shuffle'),
            'status' => 'draft']);
        $exam->setPin($data['pin'])->save();
        Audit::log('lms.exam.create', $exam, ['title' => $exam->title]);

        return redirect()->route('lms.exams.show', $exam)->with('status', 'Exam created. Add its questions, then open it.');
    }

    public function show(Exam $exam)
    {
        return view('lms.manage.show', [
            'exam' => $exam,
            'questions' => $exam->questions()->with(['options' => fn ($q) => $q->orderBy('id'),
                'testCases' => fn ($q) => $q->orderBy('id')])->get(),
            'editable' => $exam->isEditable(),
            'entered' => $exam->attempts()->count(),
            'writing' => $exam->attempts()->whereNull('submitted_at')->count(),   // closing submits these
            'sessions' => $this->sessions($exam->lab_session_id),
            'tz' => $this->timezone(),
        ]);
    }

    public function update(Request $request, Exam $exam, AttemptControl $control)
    {
        $data = $request->validate($this->rules() + [
            'type' => ['sometimes', 'required', Rule::in(Exam::TYPES)],
            'status' => ['required', Rule::in(Exam::STATUSES)],
            'pin' => 'nullable|string|min:4|max:64',
        ]);
        $exam->fill($this->attributes($data));
        if (isset($data['type']) && $data['type'] !== $exam->type) {
            if ($exam->questions()->exists()) {
                throw ValidationException::withMessages(['type' => 'Delete the questions first: an exam with questions keeps its type.']);
            }
            $exam->type = $data['type'];
        }
        if ($request->has('shuffle')) {
            $exam->shuffle = $request->boolean('shuffle');
        }
        // Changing either would reorder a paper in progress or grade students of one exam differently.
        if ($exam->isDirty(['shuffle', 'negative_mark']) && $exam->attempts()->exists()) {
            throw ValidationException::withMessages(['negative_mark' => 'Students have already entered this exam: shuffle and negative marking are frozen.']);
        }
        // Switching to roster-only would shut out typed rolls already writing; the other way would unbind PCs.
        if ($exam->isDirty('sign_in') && $exam->attempts()->exists()) {
            throw ValidationException::withMessages(['sign_in' => 'Students have already entered this exam: who can sign in is frozen.']);
        }
        // A student's chosen language must stay allowed until the exam ends.
        if ($exam->isDirty(['language_choice', 'languages']) && $exam->attempts()->exists()) {
            throw ValidationException::withMessages(['languages' => 'Students have already entered this exam: the language choice is frozen.']);
        }
        if ($data['status'] === 'open' && ! $exam->isOpen() && ($problems = $exam->problems()) !== []) {
            throw ValidationException::withMessages(['status' => 'The exam cannot be opened. '.implode(' ', $problems)]);
        }
        $closing = $data['status'] === 'closed' && $exam->status !== 'closed';
        $exam->status = $data['status'];
        // "Empty = when opened": the moment it opens is kept, so the exam's end (start + duration) is known.
        if ($exam->isOpen() && $exam->starts_at === null) {
            $exam->starts_at = now();
        }
        if (isset($data['pin'])) {
            $exam->setPin($data['pin']);
        }
        // Field names only: neither the PIN nor its hash reaches the audit log.
        $changed = array_map(fn (string $f) => $f === 'pin_hash' ? 'pin' : $f, array_keys($exam->getDirty()));
        $exam->save();
        Audit::log('lms.exam.update', $exam, ['status' => $exam->status, 'changed' => $changed]);
        // Closing ends the exam for everyone still writing: submitted and graded now (audited by=teacher), not
        // left "in progress" until each student's own deadline.
        $submitted = $closing ? $control->forceSubmit($exam, null) : 0;

        return back()->with('status', $submitted > 0
            ? "Exam closed. $submitted ".($submitted === 1 ? 'student was' : 'students were').' still writing: their answers were submitted.'
            : 'Exam saved.');
    }

    /**
     * "Start now": students may sign in from this moment, whatever start time was set. A draft is opened too (with
     * the same checks as opening it by hand); a closed exam is not reopened this way.
     */
    public function start(Exam $exam)
    {
        if ($exam->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'This exam is closed. Set it to open first.']);
        }
        if (! $exam->isOpen() && ($problems = $exam->problems()) !== []) {
            throw ValidationException::withMessages(['status' => 'The exam cannot be opened. '.implode(' ', $problems)]);
        }
        $before = ['status' => $exam->status, 'starts_at' => $exam->starts_at?->toIso8601String()];
        $exam->status = 'open';
        $exam->starts_at = now();
        $exam->save();
        Audit::log('lms.exam.start', $exam, ['before' => $before]);

        return back()->with('status', 'Exam started: students can sign in now.');
    }

    public function destroy(Exam $exam)
    {
        if ($exam->attempts()->exists()) {
            throw ValidationException::withMessages(['exam' => 'Students have entered this exam, so it cannot be deleted. Close it instead.']);
        }
        Audit::log('lms.exam.delete', $exam, ['title' => $exam->title]);
        $exam->delete();

        return redirect()->route('lms.exams.index')->with('status', 'Exam deleted.');
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'title' => 'required|string|max:160',
            'lab_session_id' => 'nullable|integer|exists:lab_sessions,id',
            'starts_at' => 'nullable|date_format:'.self::LOCAL_FORMAT,
            'duration_min' => 'required|integer|min:1|max:'.Exam::MAX_DURATION_MIN,
            'paste_policy' => ['required', Rule::in(Exam::PASTE_POLICIES)],
            'sign_in' => ['sometimes', 'required', Rule::in(Exam::SIGN_IN)],
            'shuffle' => 'sometimes|boolean',
            'language_choice' => 'sometimes|boolean',
            'languages' => 'nullable|array',
            'languages.*' => ['string', Rule::in(Question::LANGUAGES)],
            'negative_mark' => 'sometimes|required|numeric|decimal:0,2|min:0|max:999',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = [
            'title' => $data['title'],
            'lab_session_id' => isset($data['lab_session_id']) ? (int) $data['lab_session_id'] : null,
            // typed in the lab's timezone, stored in the application's
            'starts_at' => isset($data['starts_at'])
                ? Carbon::parse($data['starts_at'], $this->timezone())->setTimezone((string) config('app.timezone'))
                : null,
            'duration_min' => (int) $data['duration_min'],
            'paste_policy' => $data['paste_policy'],
        ];
        if (isset($data['sign_in'])) {
            $attributes['sign_in'] = $data['sign_in'];
        }
        if (array_key_exists('language_choice', $data)) {
            $attributes['language_choice'] = (bool) $data['language_choice'];
            // kept in Question::LANGUAGES order (null when students do not choose), so an unchanged form never
            // looks like a change
            $attributes['languages'] = $attributes['language_choice']
                ? array_values(array_intersect(Question::LANGUAGES, (array) ($data['languages'] ?? []))) : null;
        }
        if (isset($data['negative_mark'])) {
            $attributes['negative_mark'] = (float) $data['negative_mark'];
        }

        return $attributes;
    }

    /**
     * The recent lab sessions an exam can be linked to, plus the one it already has.
     *
     * @return Collection<int, LabSession>
     */
    private function sessions(?int $selected): Collection
    {
        $columns = ['id', 'course', 'status', 'starts_at'];
        $recent = LabSession::query()->latest('id')->limit(30)->get($columns);
        if ($selected !== null && ! $recent->contains('id', $selected)) {
            $recent = $recent->merge(LabSession::query()->whereKey($selected)->get($columns));
        }

        return $recent;
    }

    private function timezone(): string
    {
        return (string) (Setting::get('timezone') ?: config('app.timezone', 'UTC'));
    }
}
