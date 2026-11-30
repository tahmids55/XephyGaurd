<?php

declare(strict_types=1);

namespace App\Lms\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use Illuminate\Http\Request;

class StudentExamController extends Controller
{
    public function show(Request $request)
    {
        return view('lms.exam', ['attempt' => $request->attributes->get(EnsureStudentAttempt::ATTRIBUTE)]);
    }
}
