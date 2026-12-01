<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\LmsNotice;
use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Models\Pc;
use App\Models\Student;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Student sign-in with the exam's PIN and a roll number. A roster exam lets in only roster student numbers; an open
 * exam lets in any roll the student types (linked to the roster student when it matches one) and binds the attempt
 * to the PC it started on. The session then holds that one attempt (`lms.attempt_id`); there is no account.
 */
class StudentAuthController extends Controller
{
    private const MAX_FAILURES = 5;

    private const LOCKOUT_SECONDS = 300;

    public function show()
    {
        return view('lms.login', [
            'exams' => Exam::forSignIn(),
            // shown before the student enters: what the exam editor records (ETHICS "LMS exams")
            'noticeTitle' => LmsNotice::TITLE,
            'notice' => LmsNotice::text(),
        ]);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'exam_id' => 'required|integer',
            'student_number' => 'required|string|max:32',
            'pin' => 'required|string|max:64',
        ]);
        $exam = Exam::query()->find($data['exam_id']);
        if (! $exam?->isOpen()) {
            throw ValidationException::withMessages(['exam_id' => 'This exam is not open.']);
        }
        if (! $exam->hasStarted()) {
            $minutes = (int) ceil($exam->secondsToStart() / 60);
            throw ValidationException::withMessages(['exam_id' => "This exam has not started yet. It starts in {$minutes} min."]);
        }

        // A typed roll: letters, digits, space . _ - / only (shown on staff pages, in the CSV and the audit log).
        if ($exam->isOpenSignIn() && ! preg_match('/^[\pL\pN ._\/-]+$/u', trim($data['student_number']))) {
            throw ValidationException::withMessages(['student_number' => 'Type your roll number with letters, digits, spaces, dots, dashes or slashes only.']);
        }

        // Keyed by PC address, not by student number: the PIN is shared, so guesses must not get a fresh
        // allowance by switching numbers.
        $key = 'lms-login:'.$exam->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            throw ValidationException::withMessages(['pin' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' s.']);
        }
        $typed = trim($data['student_number']);
        $roll = $exam->isOpenSignIn() ? Attempt::normalizeRoll($typed) : $typed;
        // roster exam: the exact roster number; open exam: linked when the roll matches a roster number
        $student = Student::query()->where('student_number', $typed)->first()
            ?? ($exam->isOpenSignIn() ? Student::query()->where('student_number', $roll)->first() : null);
        // The PIN is checked even for an unknown number, so both failures take the same time.
        if (! $exam->checkPin($data['pin']) || (! $student && ! $exam->isOpenSignIn())) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            throw ValidationException::withMessages(['pin' => $exam->isOpenSignIn()
                ? 'The PIN is wrong.' : 'The student number or PIN is wrong.']);
        }
        RateLimiter::clear($key);
        // Once start + duration has passed only a roll that already started may come back (to finish or see it).
        if ($exam->hasEnded() && ! Attempt::query()->where('exam_id', $exam->id)->where('roll', $roll)->exists()) {
            throw ValidationException::withMessages(['exam_id' => 'This exam has ended. Ask your teacher.']);
        }

        $ip = (string) $request->ip();
        $pcId = Pc::query()->active()->where('ip', $ip)->value('id');
        $attempt = Attempt::enter($exam, $roll, $student, $pcId, $ip);
        if ($exam->isOpenSignIn() && ! $attempt->wasRecentlyCreated && ! $this->bindToPc($attempt, $ip, $pcId)) {
            // A typed roll proves nothing, so it re-enters only from its own PC; the teacher can move it.
            Audit::log('lms.login.refused', $attempt, ['exam_id' => $exam->id, 'roll' => $roll, 'pc_id' => $pcId, 'ip' => $ip]);
            throw ValidationException::withMessages(['student_number' => 'This roll number is already writing this exam on another PC. Ask your teacher.']);
        }
        // Every entry is audited with its address, so a second PC using the same number is visible.
        Audit::log('lms.login', $attempt, ['exam_id' => $exam->id, 'roll' => $roll, 'student_id' => $student?->id,
            'pc_id' => $pcId, 'ip' => $ip, 'sign_in' => $exam->sign_in]);

        $request->session()->regenerate();
        $request->session()->put('lms.attempt_id', $attempt->id);

        return redirect()->route('lms.exam');
    }

    /** True when the attempt may be entered from this address: its own, or a free one (moved by the teacher). */
    private function bindToPc(Attempt $attempt, string $ip, ?int $pcId): bool
    {
        if ($attempt->entry_ip === $ip) {
            return true;
        }
        $claimed = Attempt::query()->whereKey($attempt->id)->whereNull('entry_ip')
            ->update(['entry_ip' => $ip, 'pc_id' => $pcId]);

        return $claimed === 1 || Attempt::query()->whereKey($attempt->id)->value('entry_ip') === $ip;
    }

    public function logout(Request $request)
    {
        $request->session()->forget('lms.attempt_id');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('lms.login');
    }
}
