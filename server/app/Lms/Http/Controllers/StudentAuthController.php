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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Student sign-in: roster student number + the exam's PIN, on the `student` guard. No staff account. */
class StudentAuthController extends Controller
{
    private const MAX_FAILURES = 5;

    private const LOCKOUT_SECONDS = 300;

    public function show()
    {
        return view('lms.login', [
            'exams' => Exam::query()->where('status', 'open')->orderBy('title')->get(['id', 'title']),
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
            throw ValidationException::withMessages(['exam_id' => 'This exam has not started yet.']);
        }

        // Keyed by PC address, not by student number: the PIN is shared, so guesses must not get a fresh
        // allowance by switching numbers.
        $key = 'lms-login:'.$exam->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            throw ValidationException::withMessages(['pin' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' s.']);
        }
        $student = Student::query()->where('student_number', $data['student_number'])->first();
        // The PIN is checked even for an unknown number, so both failures take the same time.
        if (! $exam->checkPin($data['pin']) || ! $student) {
            RateLimiter::hit($key, self::LOCKOUT_SECONDS);
            throw ValidationException::withMessages(['pin' => 'The student number or PIN is wrong.']);
        }
        RateLimiter::clear($key);

        $pcId = Pc::query()->active()->where('ip', $request->ip())->value('id');
        $attempt = Attempt::enter($exam, $student, $pcId);
        // Every entry is audited with its address, so a second PC using the same number is visible.
        Audit::log('lms.login', $attempt, ['exam_id' => $exam->id, 'student_id' => $student->id, 'pc_id' => $pcId]);

        Auth::guard('student')->login($student);   // regenerates the session id
        $request->session()->put('lms.attempt_id', $attempt->id);

        return redirect()->route('lms.exam');
    }

    public function logout(Request $request)
    {
        Auth::guard('student')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('lms.login');
    }
}
