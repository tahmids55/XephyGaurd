<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Dashboard users: live lab view.
Broadcast::channel('lab.{labId}', fn ($user) => $user->active && $user->hasRole('assistant', 'instructor'));

// Agent channels (private-pc.{id}) are authorized by /api/agent/v1/broadcasting/auth with the
// agent's own credentials; dashboard users never subscribe to them.
Broadcast::channel('pc.{pcId}', fn () => false);

// LMS live control (P5). Staff: the exam's live grid (assistant and up, as the exam builder).
Broadcast::channel('lms.exam.{examId}', fn ($user) => $user instanceof User && $user->active
    && $user->hasRole('assistant', 'instructor'), ['guards' => ['web']]);

// LMS: one student's exam page. Signed only by POST /lms/broadcasting/auth for the session's own attempt
// (StudentBroadcastController); refused here to everyone, staff included.
Broadcast::channel('lms.attempt.{attemptId}', fn () => false);
