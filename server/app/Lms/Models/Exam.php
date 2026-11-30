<?php

declare(strict_types=1);

namespace App\Lms\Models;

use App\Models\LabSession;
use Database\Factories\Lms\ExamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class Exam extends Model
{
    /** @use HasFactory<ExamFactory> */
    use HasFactory;

    public const STATUSES = ['draft', 'open', 'closed'];

    public const PASTE_POLICIES = ['allow_log', 'block_log'];

    protected $table = 'lms_exams';

    // pin_hash is not fillable: the PIN is only set through setPin().
    protected $fillable = ['title', 'lab_session_id', 'starts_at', 'duration_min', 'paste_policy', 'shuffle', 'negative_mark', 'status'];

    protected $attributes = ['status' => 'draft', 'paste_policy' => 'allow_log', 'shuffle' => true, 'negative_mark' => 0];

    protected $hidden = ['pin_hash'];

    protected $casts = ['starts_at' => 'datetime', 'duration_min' => 'integer', 'shuffle' => 'boolean', 'negative_mark' => 'float'];

    protected static function newFactory(): ExamFactory
    {
        return ExamFactory::new();
    }

    /** @return BelongsTo<LabSession, $this> */
    public function labSession(): BelongsTo
    {
        return $this->belongsTo(LabSession::class);
    }

    /** @return HasMany<Question, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<Attempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function setPin(string $pin): static
    {
        $this->pin_hash = Hash::make($pin);

        return $this;
    }

    public function checkPin(string $pin): bool
    {
        return Hash::check($pin, $this->pin_hash);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function hasStarted(): bool
    {
        return $this->starts_at === null || ! $this->starts_at->isFuture();
    }

    /**
     * Questions, options and test cases may change only in a draft nobody has entered: students then never
     * see an exam change under them, and their saved answers and shuffled order stay valid.
     */
    public function isEditable(): bool
    {
        return $this->status === 'draft' && ! $this->attempts()->exists();
    }

    public function ensureEditable(): void
    {
        if (! $this->isEditable()) {
            throw ValidationException::withMessages(['exam' => $this->attempts()->exists()
                ? 'Students have already entered this exam, so its questions are frozen.'
                : 'Set the exam back to draft to change its questions.']);
        }
    }

    /**
     * What stops the exam from being opened.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $questions = $this->questions()->with('options')->get();
        if ($questions->isEmpty()) {
            return ['The exam has no questions.'];
        }
        $problems = [];
        foreach ($questions->values() as $i => $question) {
            if ($question->type !== 'mcq') {
                continue;
            }
            $number = $i + 1;
            if ($question->options->count() < 2) {
                $problems[] = "Question $number needs at least two options.";
            }
            if ($question->options->where('is_correct', true)->count() !== 1) {
                $problems[] = "Question $number needs exactly one correct option.";
            }
        }

        return $problems;
    }
}
