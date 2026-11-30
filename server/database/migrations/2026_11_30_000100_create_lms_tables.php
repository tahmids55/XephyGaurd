<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// LMS module (docs/plan/LMS_PLAN.md): code editor + MCQ exams. `json`, not `jsonb`: MySQL 8.4 and SQLite.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lms_exams', function (Blueprint $t) {
            $t->id();
            $t->string('title', 160);
            $t->foreignId('lab_session_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('starts_at')->nullable();                       // null: as soon as it is open
            $t->unsignedSmallInteger('duration_min');
            $t->string('pin_hash');
            $t->string('paste_policy', 16)->default('allow_log');         // allow_log | block_log
            $t->boolean('shuffle')->default(true);
            $t->decimal('negative_mark', 6, 2)->default(0);
            $t->string('status', 16)->default('draft')->index();          // draft | open | closed
            $t->timestamps();
        });

        Schema::create('lms_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('lms_exams')->cascadeOnDelete();
            $t->string('type', 8);                                        // mcq | code
            $t->text('body');
            $t->decimal('points', 6, 2)->default(1);
            $t->string('language', 16)->nullable();
            $t->text('starter_code')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->index(['exam_id', 'position']);
        });

        Schema::create('lms_options', function (Blueprint $t) {
            $t->id();
            $t->foreignId('question_id')->constrained('lms_questions')->cascadeOnDelete();
            $t->text('body');
            $t->boolean('is_correct')->default(false);
            $t->timestamps();
        });

        Schema::create('lms_test_cases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('question_id')->constrained('lms_questions')->cascadeOnDelete();
            $t->text('stdin')->nullable();
            $t->mediumText('expected_stdout');
            $t->boolean('hidden')->default(true);
            $t->decimal('points', 6, 2)->default(1);
            $t->timestamps();
        });

        Schema::create('lms_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('exam_id')->constrained('lms_exams')->cascadeOnDelete();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pc_id')->nullable()->constrained('pcs')->nullOnDelete();
            $t->timestamp('started_at')->index();
            $t->timestamp('deadline_at');                                 // server time only
            $t->timestamp('submitted_at')->nullable();
            $t->boolean('locked')->default(false);
            $t->decimal('score', 8, 2)->nullable();
            $t->decimal('teacher_score', 8, 2)->nullable();
            $t->text('comment')->nullable();
            $t->timestamps();
            $t->unique(['exam_id', 'student_id']);
        });

        Schema::create('lms_answers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('lms_attempts')->cascadeOnDelete();
            $t->foreignId('question_id')->constrained('lms_questions')->cascadeOnDelete();
            $t->foreignId('option_id')->nullable()->constrained('lms_options')->nullOnDelete();
            $t->mediumText('code')->nullable();                           // latest
            $t->mediumText('final_code')->nullable();
            $t->decimal('auto_score', 8, 2)->nullable();
            $t->timestamps();
            $t->unique(['attempt_id', 'question_id']);
            $t->index('updated_at');
        });

        Schema::create('lms_attempt_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('lms_attempts')->cascadeOnDelete();
            $t->foreignId('question_id')->constrained('lms_questions')->cascadeOnDelete();
            $t->unsignedInteger('seq_from');
            $t->unsignedInteger('seq_to');
            $t->json('batch');                                            // 1 s ticks + pastes + runs
            $t->boolean('hash_ok')->nullable();                           // null until the server has replayed it
            $t->timestamp('received_at')->index();
            $t->index(['attempt_id', 'question_id', 'seq_from']);
        });

        Schema::create('lms_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('lms_attempts')->cascadeOnDelete();
            $t->foreignId('question_id')->constrained('lms_questions')->cascadeOnDelete();
            $t->string('language', 16);
            $t->string('code_hash', 64);
            $t->mediumText('stdin')->nullable();
            $t->mediumText('stdout')->nullable();
            $t->mediumText('stderr')->nullable();
            $t->integer('exit_code')->nullable();
            $t->unsignedInteger('time_ms')->nullable();
            $t->string('kind', 8)->default('student');                    // student | grade
            $t->timestamps();
            $t->index(['attempt_id', 'question_id']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        foreach (['lms_runs', 'lms_attempt_events', 'lms_answers', 'lms_attempts', 'lms_test_cases', 'lms_options',
            'lms_questions', 'lms_exams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
