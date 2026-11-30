<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\OptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Option extends Model
{
    /** @use HasFactory<OptionFactory> */
    use HasFactory;

    protected $table = 'lms_options';

    protected $fillable = ['question_id', 'body', 'is_correct'];

    // The correct answer must never reach a student page through serialization.
    protected $hidden = ['is_correct'];

    protected $casts = ['is_correct' => 'boolean'];

    protected static function newFactory(): OptionFactory
    {
        return OptionFactory::new();
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
