<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\CodeTestCaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A stdin / expected stdout pair of a code question. Not named TestCase, to stay apart from PHPUnit's. */
class CodeTestCase extends Model
{
    /** @use HasFactory<CodeTestCaseFactory> */
    use HasFactory;

    protected $table = 'lms_test_cases';

    protected $fillable = ['question_id', 'stdin', 'expected_stdout', 'hidden', 'points'];

    protected $casts = ['hidden' => 'boolean', 'points' => 'float'];

    protected static function newFactory(): CodeTestCaseFactory
    {
        return CodeTestCaseFactory::new();
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
