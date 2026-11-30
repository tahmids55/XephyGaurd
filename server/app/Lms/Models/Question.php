<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\QuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    public const TYPES = ['mcq', 'code'];

    /** Languages the code runner offers. */
    public const LANGUAGES = ['c', 'cpp', 'python', 'java'];

    protected $table = 'lms_questions';

    protected $fillable = ['exam_id', 'type', 'body', 'points', 'language', 'starter_code', 'position'];

    protected $casts = ['points' => 'float', 'position' => 'integer'];

    protected static function newFactory(): QuestionFactory
    {
        return QuestionFactory::new();
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return HasMany<Option, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(Option::class);
    }

    /** @return HasMany<CodeTestCase, $this> */
    public function testCases(): HasMany
    {
        return $this->hasMany(CodeTestCase::class);
    }
}
