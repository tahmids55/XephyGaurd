<?php

use App\Lms\Models\Attempt;
use App\Models\Student;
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

// LMS: one student's exam page, signed by POST /lms/broadcasting/auth. Only the attempt's own student.
Broadcast::channel('lms.attempt.{attemptId}', fn ($student, $attemptId) => $student instanceof Student
    && Attempt::query()->whereKey((int) $attemptId)->where('student_id', $student->id)->exists(), ['guards' => ['student']]);
