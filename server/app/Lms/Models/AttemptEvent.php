<?php

declare(strict_types=1);

namespace App\Lms\Models;

use Database\Factories\Lms\AttemptEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One uploaded batch of editor ticks and pastes of one code question, with the flags the server's replay raised. */
class AttemptEvent extends Model
{
    /** @use HasFactory<AttemptEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'lms_attempt_events';

    protected $fillable = ['attempt_id', 'question_id', 'seq_from', 'seq_to', 'batch', 'hash_ok', 'flags', 'paste_count',
        'flag_count', 'received_at'];

    protected $casts = ['seq_from' => 'integer', 'seq_to' => 'integer', 'batch' => 'array', 'hash_ok' => 'boolean', 'flags' => 'array',
        'paste_count' => 'integer', 'flag_count' => 'integer', 'received_at' => 'datetime'];

    protected static function newFactory(): AttemptEventFactory
    {
        return AttemptEventFactory::new();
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
}
