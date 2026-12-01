<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\RunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One execution of student code (`student`: the Run button; `grade`: a test case). */
class Run extends Model
{
    /** @use HasFactory<RunFactory> */
    use HasFactory;

    public const KINDS = ['student', 'grade'];

    protected $table = 'lms_runs';

    protected $fillable = ['attempt_id', 'question_id', 'test_case_id', 'language', 'code_hash', 'stdin', 'stdout', 'stderr',
        'exit_code', 'time_ms', 'status', 'kind', 'passed'];

    protected $attributes = ['kind' => 'student'];

    protected $casts = ['exit_code' => 'integer', 'time_ms' => 'integer', 'passed' => 'boolean', 'test_case_id' => 'integer'];

    protected static function newFactory(): RunFactory
    {
        return RunFactory::new();
    }

    /** @return BelongsTo<Attempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /** @return BelongsTo<CodeTestCase, $this> */
    public function testCase(): BelongsTo
    {
        return $this->belongsTo(CodeTestCase::class, 'test_case_id');
    }
}
