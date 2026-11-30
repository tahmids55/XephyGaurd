<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // An exam is either an MCQ paper or a code playground (chosen by the teacher). A code exam may let the
    // student choose the language from the teacher's list; the student's choice is kept per answer.
    public function up(): void
    {
        Schema::table('lms_exams', function (Blueprint $t) {
            $t->string('type', 8)->default('mcq')->after('title');           // mcq | code
            $t->boolean('language_choice')->default(false)->after('paste_policy');
            $t->json('languages')->nullable()->after('language_choice');     // allowed when language_choice
        });
        Schema::table('lms_answers', function (Blueprint $t) {
            $t->string('language', 16)->nullable()->after('option_id');      // the student's choice (code)
        });
        // exams made before the type existed: one with a code question is a code exam
        DB::table('lms_exams')->whereExists(fn ($q) => $q->from('lms_questions')
            ->whereColumn('lms_questions.exam_id', 'lms_exams.id')->where('lms_questions.type', 'code'))
            ->update(['type' => 'code']);
    }

    public function down(): void
    {
        Schema::table('lms_answers', function (Blueprint $t) {
            $t->dropColumn('language');
        });
        Schema::table('lms_exams', function (Blueprint $t) {
            $t->dropColumn(['type', 'language_choice', 'languages']);
        });
    }
};
