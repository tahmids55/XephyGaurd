<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use App\Lms\Models\Attempt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reverb channel sign-in for a student's exam page (LMS P5). The staff endpoint (/broadcasting/auth) needs a
 * staff login, so students get this one, behind the same middleware as every other student route. It signs
 * only the channel of the attempt this session was opened for; routes/channels.php checks the owner again.
 */
class StudentBroadcastController extends Controller
{
    public function __invoke(Request $request)
    {
        /** @var Attempt $attempt */
        $attempt = $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
        if ($request->input('channel_name') !== 'private-lms.attempt.'.$attempt->id) {
            throw new AccessDeniedHttpException;
        }

        return Broadcast::auth($request);
    }
}
