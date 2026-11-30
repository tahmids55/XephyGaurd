<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\AnswerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Answer extends Model
{
    /** @use HasFactory<AnswerFactory> */
    use HasFactory;

    protected $table = 'lms_answers';

    protected $fillable = ['attempt_id', 'question_id', 'option_id', 'language', 'code', 'final_code', 'auto_score'];

    protected $casts = ['auto_score' => 'float'];

    protected static function newFactory(): AnswerFactory
    {
        return AnswerFactory::new();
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

    /** @return BelongsTo<Option, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(Option::class);
    }
}
