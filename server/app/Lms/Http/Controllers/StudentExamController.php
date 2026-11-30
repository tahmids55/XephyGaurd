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
use App\Lms\Services\ExamPaper;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The signed-in student's exam paper: show it, autosave one MCQ answer, submit. */
class StudentExamController extends Controller
{
    public function __construct(private readonly AttemptSubmitter $submitter) {}

    public function show(Request $request)
    {
        $attempt = $this->attempt($request);
        if ($attempt->submitted_at === null && $attempt->isOverdue()) {
            $this->submitter->submit($attempt, 'deadline');
            $attempt->refresh();
        }
        $open = $attempt->submitted_at === null;
        $questions = $open ? ExamPaper::for($attempt) : collect();

        return view('lms.exam', [
            'attempt' => $attempt,
            'questions' => $questions,
            'chosen' => $open ? $attempt->answers()->pluck('option_id', 'question_id') : collect(),
            'editors' => $this->editors($attempt, $questions->where('type', 'code')),
            'tz' => (string) (Setting::get('timezone') ?: config('app.timezone', 'UTC')),
        ]);
    }

    /** Autosave of one answer; `option_id: null` clears it. Refused (409) once submitted or past the deadline. */
    public function saveAnswer(Request $request)
    {
        $attempt = $this->attempt($request);
        $data = $request->validate([
            'question_id' => 'required|integer',
            'option_id' => 'present|nullable|integer',
        ]);
        $question = Question::query()->where('exam_id', $attempt->exam_id)->where('type', 'mcq')->find($data['question_id']);
        if (! $question) {
            throw ValidationException::withMessages(['question_id' => 'This question is not part of your exam.']);
        }
        $optionId = $data['option_id'] === null ? null : (int) $data['option_id'];
        if ($optionId !== null && ! $question->options()->whereKey($optionId)->exists()) {
            throw ValidationException::withMessages(['option_id' => 'This option does not belong to the question.']);
        }

        $saved = DB::transaction(function () use ($attempt, $question, $optionId) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $locked->acceptsAnswers()) {
                return false;
            }
            Answer::query()->updateOrCreate(['attempt_id' => $locked->id, 'question_id' => $question->id],
                ['option_id' => $optionId]);

            return true;
        });
        if (! $saved) {
            // Past the deadline nothing more can change, so grade now instead of waiting for the scheduler.
            if ($attempt->isOverdue()) {
                $this->submitter->submit($attempt, 'deadline');
            }

            return response()->json(['message' => 'This exam is over. The answer was not saved.'], 409);
        }

        return response()->json(['saved' => true, 'remaining_s' => $attempt->remainingSeconds()]);
    }

    public function submit(Request $request)
    {
        $attempt = $this->attempt($request);
        $this->submitter->submit($attempt, $attempt->isOverdue() ? 'deadline' : 'student');

        return $request->expectsJson() ? response()->json(['submitted' => true]) : redirect()->route('lms.exam');
    }

    /**
     * Where each code editor starts: the document the server has replayed so far (else the starter code) and
     * the next tick seq, so a reloaded page continues the same chain of hashes.
     *
     * @param  Collection<int, Question>  $questions
     * @return array<int, array{doc: string, seq: int, language: ?string}>
     */
    private function editors(Attempt $attempt, Collection $questions): array
    {
        if ($questions->isEmpty()) {
            return [];
        }
        $codes = $attempt->answers()->whereIn('question_id', $questions->pluck('id'))->pluck('code', 'question_id');
        $seqs = AttemptEvent::query()->where('attempt_id', $attempt->id)->groupBy('question_id')
            ->selectRaw('question_id, max(seq_to) as seq')->pluck('seq', 'question_id');
        $editors = [];
        foreach ($questions as $question) {
            $editors[$question->id] = [
                'doc' => $codes->get($question->id) ?? EditorReplay::normalize((string) $question->starter_code),
                'seq' => (int) $seqs->get($question->id, 0) + 1,
                'language' => $question->language,
            ];
        }

        return $editors;
    }

    private function attempt(Request $request): Attempt
    {
        return $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
    }
}
