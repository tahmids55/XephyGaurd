<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // LMS P6: a grade run belongs to one test case and passed or not; every run keeps the runner's status
    // (ok, time_limit, compile_error, ...). An attempt records when its grading finished, or why it failed.
    public function up(): void
    {
        Schema::table('lms_runs', function (Blueprint $t) {
            $t->foreignId('test_case_id')->nullable()->after('question_id')->constrained('lms_test_cases')->nullOnDelete();
            $t->boolean('passed')->nullable()->after('kind');                 // grade runs only
            $t->string('status', 16)->nullable()->after('time_ms');
        });
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->timestamp('graded_at')->nullable()->after('score');
            $t->string('grade_error', 255)->nullable()->after('graded_at');
        });
    }

    public function down(): void
    {
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->dropColumn(['graded_at', 'grade_error']);
        });
        Schema::table('lms_runs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('test_case_id');
            $t->dropColumn(['passed', 'status']);
        });
    }
};
