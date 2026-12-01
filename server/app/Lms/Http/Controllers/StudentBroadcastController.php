<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use App\Lms\Models\Attempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reverb channel sign-in for a student's exam page (LMS P5). The staff endpoint (/broadcasting/auth) needs a
 * staff login, so students get this one, behind the same middleware as every other student route. It signs
 * only the channel of the attempt this session was opened for. Students have no user account (an open exam has
 * no roster entry), so the Pusher-protocol signature is made here: HMAC-SHA256 of "socket_id:channel" with the
 * app secret. routes/channels.php refuses this channel to everyone else, staff included.
 */
class StudentBroadcastController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Attempt $attempt */
        $attempt = $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE);
        $channel = 'private-lms.attempt.'.$attempt->id;
        if ($request->input('channel_name') !== $channel) {
            throw new AccessDeniedHttpException;
        }
        $socket = (string) $request->input('socket_id');
        abort_unless(preg_match('/^\d+\.\d+$/', $socket) === 1, 422, 'Invalid socket id.');
        $connection = (array) config('broadcasting.connections.'.config('broadcasting.default'));
        $key = (string) ($connection['key'] ?? '');
        $secret = (string) ($connection['secret'] ?? '');
        // no Reverb configured: the page keeps polling its state instead
        abort_if($key === '' || $secret === '', 503, 'Live updates are off.');

        return response()->json(['auth' => $key.':'.hash_hmac('sha256', $socket.':'.$channel, $secret)]);
    }
}
