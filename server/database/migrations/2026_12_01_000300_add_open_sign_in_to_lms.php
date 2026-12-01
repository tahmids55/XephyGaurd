<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LMS sign-in without a roster: an exam lets either roster students in (`roster`, as before) or anyone with the
 * PIN who types a roll number (`open`). An attempt is now keyed by the roll typed at sign-in; it is linked to a
 * roster student only when the roll matches one. `entry_ip` is the address the attempt is bound to in an open
 * exam (null after the teacher moves it to another PC).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lms_exams', function (Blueprint $t) {
            $t->string('sign_in', 8)->default('roster')->after('paste_policy');   // roster | open
        });
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->string('roll', 32)->nullable()->after('student_id');
            $t->string('entry_ip', 45)->nullable()->after('pc_id');
        });
        // existing attempts are roster attempts: their roll is the student number
        DB::table('lms_attempts')->orderBy('id')->each(function (object $attempt) {
            DB::table('lms_attempts')->where('id', $attempt->id)->update(['roll' => DB::table('students')
                ->where('id', $attempt->student_id)->value('student_number') ?? 'id-'.$attempt->student_id]);
        });
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->foreignId('student_id')->nullable()->change();
            $t->unique(['exam_id', 'roll']);
        });
    }

    public function down(): void
    {
        DB::table('lms_attempts')->whereNull('student_id')->delete();
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->dropUnique(['exam_id', 'roll']);
            $t->dropColumn(['roll', 'entry_ip']);
        });
        Schema::table('lms_attempts', function (Blueprint $t) {
            $t->foreignId('student_id')->nullable(false)->change();
        });
        Schema::table('lms_exams', function (Blueprint $t) {
            $t->dropColumn('sign_in');
        });
    }
};
