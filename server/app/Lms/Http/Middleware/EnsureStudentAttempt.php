<?php

declare(strict_types=1);

namespace App\Lms\Http\Middleware;

use App\Lms\Models\Attempt;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits a signed-in student to the one attempt the session was opened for, while its exam is open.
 * A PIN only proves access to its own exam, so student routes must take the attempt from here.
 * It does not call Auth::shouldUse(), so the default guard (and the audit log's user_id) stays staff-only.
 */
class EnsureStudentAttempt
{
    public const ATTRIBUTE = 'lms_attempt';

    public function handle(Request $request, Closure $next): Response
    {
        $studentId = Auth::guard('student')->id();
        $attempt = $studentId === null ? null : Attempt::query()->with(['exam', 'student'])
            ->whereKey($request->session()->get('lms.attempt_id'))->where('student_id', $studentId)->first();

        if (! $attempt || ! $attempt->exam->isOpen()) {
            abort_if($request->expectsJson(), 401, 'Sign in to the exam again.');
            $redirect = redirect()->route('lms.login');

            return $attempt ? $redirect->withErrors(['exam_id' => 'This exam is not open.']) : $redirect;
        }
        // A URL that names an attempt must name this one (a stale tab of an earlier sign-in is refused).
        $named = $request->route('attempt');
        abort_if($named !== null && (string) $named !== (string) $attempt->id, 403, 'This is not your attempt.');
        $request->attributes->set(self::ATTRIBUTE, $attempt);

        return $next($request);
    }
}
