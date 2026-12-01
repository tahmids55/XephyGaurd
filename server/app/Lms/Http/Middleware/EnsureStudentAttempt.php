<?php

declare(strict_types=1);

namespace App\Lms\Http\Middleware;

use App\Lms\Models\Attempt;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits a signed-in student to the one attempt the session was opened for (`lms.attempt_id`, set by the sign-in
 * after a session id change), while its exam is open. A PIN only proves access to its own exam, so student routes
 * must take the attempt from here. There is no student login: the default guard (and the audit log's user_id)
 * stays staff-only.
 */
class EnsureStudentAttempt
{
    public const ATTRIBUTE = 'lms_attempt';

    public function handle(Request $request, Closure $next): Response
    {
        $attemptId = $request->session()->get('lms.attempt_id');
        $attempt = is_int($attemptId) ? Attempt::query()->with(['exam', 'student'])->find($attemptId) : null;

        if (! $attempt || ! $attempt->exam->isOpen()) {
            abort_if($request->expectsJson(), 401, 'Sign in to the exam again.');
            $redirect = redirect()->route('lms.login');

            return $attempt ? $redirect->withErrors(['exam_id' => 'This exam is not open.']) : $redirect;
        }
        // Open exam: once the teacher moved the attempt and another PC took it, this PC's session ends.
        if ($attempt->exam->isOpenSignIn() && $attempt->entry_ip !== null && $attempt->entry_ip !== $request->ip()) {
            $request->session()->forget('lms.attempt_id');
            abort_if($request->expectsJson(), 401, 'Your exam continues on another PC.');

            return redirect()->route('lms.login')->withErrors(['student_number' => 'Your exam continues on another PC.']);
        }
        // A URL that names an attempt must name this one (a stale tab of an earlier sign-in is refused).
        $named = $request->route('attempt');
        abort_if($named !== null && (string) $named !== (string) $attempt->id, 403, 'This is not your attempt.');
        $request->attributes->set(self::ATTRIBUTE, $attempt);

        return $next($request);
    }
}
