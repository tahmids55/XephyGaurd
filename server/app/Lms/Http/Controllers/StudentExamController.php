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

/** The signed-in student's exam paper: show it, autosave one MCQ answer, choose a code language, submit. */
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

    /**
     * Lock, time left and submit state, polled by the exam page every few seconds: the fallback when the push on
     * the attempt's channel (P5) does not arrive.
     */
    public function state(Request $request)
    {
        $attempt = $this->attempt($request);
        if ($attempt->submitted_at === null && $attempt->isOverdue()) {
            $attempt = $this->submitter->submit($attempt, 'deadline');
        }

        return response()->json($attempt->state());
    }

    /**
     * Autosave of one answer; `option_id: null` clears it. Refused while locked by the teacher (423), once
     * submitted or past the deadline (409).
     */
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
            if ($locked->locked) {
                return null;
            }
            Answer::query()->updateOrCreate(['attempt_id' => $locked->id, 'question_id' => $question->id],
                ['option_id' => $optionId]);

            return true;
        });
        if ($saved === null) {
            return response()->json(['message' => 'Your exam is locked by the teacher. The answer was not saved.'], 423);
        }
        if (! $saved) {
            // Past the deadline nothing more can change, so grade now instead of waiting for the scheduler.
            if ($attempt->isOverdue()) {
                $this->submitter->submit($attempt, 'deadline');
            }

            return response()->json(['message' => 'This exam is over. The answer was not saved.'], 409);
        }

        return response()->json(['saved' => true, 'remaining_s' => $attempt->remainingSeconds()]);
    }

    /**
     * The student's language for one code question, from the exam's allowed list. The code is kept as it is:
     * only the highlighting and the language Run uses change. Refused while locked (423), once over (409).
     */
    public function saveLanguage(Request $request)
    {
        $attempt = $this->attempt($request);
        $data = $request->validate(['question_id' => 'required|integer', 'language' => 'required|string']);
        $question = Question::query()->where('exam_id', $attempt->exam_id)->where('type', 'code')->find($data['question_id']);
        if (! $question) {
            throw ValidationException::withMessages(['question_id' => 'This question is not a code question of your exam.']);
        }
        if (! in_array($data['language'], $attempt->exam->languagesFor($question), true)) {
            throw ValidationException::withMessages(['language' => 'This language is not allowed for this question.']);
        }
        if ($attempt->locked) {
            return response()->json(['message' => 'Your exam is locked by the teacher.'], 423);
        }
        $saved = DB::transaction(function () use ($attempt, $question, $data) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $locked->acceptsAnswers()) {
                return false;
            }
            Answer::query()->updateOrCreate(['attempt_id' => $locked->id, 'question_id' => $question->id],
                ['language' => $data['language']]);

            return true;
        });
        if (! $saved) {
            if ($attempt->isOverdue()) {
                $this->submitter->submit($attempt, 'deadline');
            }

            return response()->json(['message' => 'This exam is over.'], 409);
        }

        return response()->json(['language' => $data['language']]);
    }

    /** The student's own submit is refused while locked (423); the deadline submit and the teacher's are not. */
    public function submit(Request $request)
    {
        $attempt = $this->attempt($request);
        if ($attempt->locked && $attempt->submitted_at === null && ! $attempt->isOverdue()) {
            $message = 'Your exam is locked by the teacher, so it cannot be submitted now.';

            return $request->expectsJson() ? response()->json(['message' => $message], 423)
                : redirect()->route('lms.exam')->withErrors(['exam' => $message]);
        }
        $this->submitter->submit($attempt, $attempt->isOverdue() ? 'deadline' : 'student');

        return $request->expectsJson() ? response()->json(['submitted' => true]) : redirect()->route('lms.exam');
    }

    /**
     * Where each code editor starts: the document the server has replayed so far (else the starter code) and
     * the next tick seq, so a reloaded page continues the same chain of hashes.
     *
     * @param  Collection<int, Question>  $questions
     * @return array<int, array{doc: string, seq: int, language: ?string, languages: list<string>}>
     */
    private function editors(Attempt $attempt, Collection $questions): array
    {
        if ($questions->isEmpty()) {
            return [];
        }
        $answers = $attempt->answers()->whereIn('question_id', $questions->pluck('id'))->get()->keyBy('question_id');
        $seqs = AttemptEvent::query()->where('attempt_id', $attempt->id)->groupBy('question_id')
            ->selectRaw('question_id, max(seq_to) as seq')->pluck('seq', 'question_id');
        $editors = [];
        foreach ($questions as $question) {
            $answer = $answers[$question->id] ?? null;   // no answer row until the student saves something
            $editors[$question->id] = [
                'doc' => $answer->code ?? EditorReplay::normalize((string) $question->starter_code),
                'seq' => (int) $seqs->get($question->id, 0) + 1,
                'language' => $attempt->exam->languageFor($question, $answer?->language),
                'languages' => $attempt->exam->languagesFor($question),
            ];
        }

        return $editors;
    }

    private function attempt(Request $request): Attempt
    {
        return $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
    }
}
