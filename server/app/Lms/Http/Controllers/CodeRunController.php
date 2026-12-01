<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use App\Lms\Services\AttemptSubmitter;
use App\Lms\Services\PistonClient;
use App\Lms\Services\PistonFailed;
use App\Lms\Services\RunnerBusy;
use App\Lms\Services\RunnerSlots;
use App\Lms\Services\RunResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The Run button of a code question: runs the student's code in Piston on the CCC with the student's stdin.
 * Refused while the attempt is locked (423), once submitted or from the deadline on (409), and more often than
 * once per 3 s per attempt (429). Every run that reached the runner is stored in lms_runs (kind `student`).
 */
class CodeRunController extends Controller
{
    public const RUN_INTERVAL_S = 3;

    /** Largest code and stdin accepted, in characters. */
    public const MAX_INPUT_CHARS = 64 * 1024;

    public function __construct(
        private readonly PistonClient $piston,
        private readonly RunnerSlots $slots,
        private readonly AttemptSubmitter $submitter,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var Attempt $attempt */
        $attempt = $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
        $data = $request->validate([
            'question_id' => 'required|integer',
            'code' => 'required|string|max:'.self::MAX_INPUT_CHARS,
            'stdin' => 'nullable|string|max:'.self::MAX_INPUT_CHARS,
        ]);
        $question = Question::query()->where('exam_id', $attempt->exam_id)->where('type', 'code')->find($data['question_id']);
        if (! $question) {
            throw ValidationException::withMessages(['question_id' => 'This question is not a code question of your exam.']);
        }
        // the student's chosen language while the exam allows it, else the question's own
        $chosen = Answer::query()->where('attempt_id', $attempt->id)->where('question_id', $question->id)->value('language');
        $language = $attempt->exam->languageFor($question, $chosen);
        if ($language === null) {
            throw ValidationException::withMessages(['question_id' => 'This question has no language to run.']);
        }

        if ($attempt->locked) {
            return response()->json(['message' => 'Your exam is locked by the teacher. The code was not run.'], 423);
        }
        if (! $attempt->acceptsAnswers()) {
            if ($attempt->submitted_at === null && $attempt->isOverdue()) {
                $this->submitter->submit($attempt, 'deadline');
            }

            return response()->json(['message' => 'This exam is over. The code was not run.'], 409);
        }
        $key = 'lms-run:'.$attempt->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            $wait = RateLimiter::availableIn($key);

            return response()->json(['message' => "Wait {$wait} s before the next run.", 'retry_after' => $wait], 429)
                ->header('Retry-After', (string) $wait);
        }
        RateLimiter::hit($key, self::RUN_INTERVAL_S);

        $code = $data['code'];
        $stdin = (string) ($data['stdin'] ?? '');
        try {
            $slot = $this->slots->acquire();
        } catch (RunnerBusy) {
            // Nothing ran, so nothing is stored.
            return response()->json(['message' => 'The code runner is busy. Try again in a few seconds.', 'retry_after' => 5], 503)
                ->header('Retry-After', '5');
        }
        try {
            $result = $this->piston->execute($language, $code, $stdin);
        } catch (PistonFailed $e) {
            Log::warning('lms.run failed: '.$e->getMessage(), ['attempt_id' => $attempt->id, 'question_id' => $question->id]);
            $run = $this->store($attempt, $question, $language, $code, $stdin,
                new RunResult('', 'The code runner failed; the code did not run.', null, null, 'runner_error'));

            return response()->json(['message' => 'The code runner is not available. Try again.', 'run_id' => $run->id], 503);
        } finally {
            $slot->release();
        }
        $run = $this->store($attempt, $question, $language, $code, $stdin, $result);

        return response()->json([
            'run_id' => $run->id,
            'language' => $language,
            'status' => $result->status,
            'stdout' => $result->stdout,
            'stderr' => $result->stderr,
            'exit_code' => $result->exitCode,
            'time_ms' => $result->timeMs,
            'truncated' => $result->truncated,
            'remaining_s' => $attempt->remainingSeconds(),
        ]);
    }

    private function store(Attempt $attempt, Question $question, string $language, string $code, string $stdin, RunResult $result): Run
    {
        return Run::query()->create([
            'attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'language' => $language,
            'code_hash' => hash('sha256', $code),
            'stdin' => $stdin,
            'stdout' => $result->stdout,
            'stderr' => $result->stderr,
            'exit_code' => $result->exitCode,
            'time_ms' => $result->timeMs,
            'status' => $result->status,
            'kind' => 'student',
        ]);
    }
}
