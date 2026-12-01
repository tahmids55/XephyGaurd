<?php

declare(strict_types=1);

namespace App\Lms\Models;

use App\Models\LabSession;
use Carbon\Carbon;
use Database\Factories\Lms\ExamFactory;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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

    /** mcq: multiple-choice paper; code: code playground (one editor per question). */
    public const TYPES = ['mcq', 'code'];

    public const PASTE_POLICIES = ['allow_log', 'block_log'];

    /** Longest exam, extensions included (the settings form and "Extend time" both keep to it). */
    public const MAX_DURATION_MIN = 720;

    /** Who may sign in: roster students only, or anyone with the PIN who types a roll number. */
    public const SIGN_IN = ['roster', 'open'];

    protected $table = 'lms_exams';

    // pin_hash is not fillable: the PIN is only set through setPin().
    protected $fillable = ['title', 'type', 'lab_session_id', 'starts_at', 'duration_min', 'paste_policy', 'sign_in', 'language_choice',
        'languages', 'shuffle', 'negative_mark', 'status'];

    protected $attributes = ['status' => 'draft', 'type' => 'mcq', 'paste_policy' => 'allow_log', 'sign_in' => 'roster', 'language_choice' => false,
        'shuffle' => true, 'negative_mark' => 0];

    protected $hidden = ['pin_hash'];

    protected $casts = ['starts_at' => 'datetime', 'duration_min' => 'integer', 'shuffle' => 'boolean', 'negative_mark' => 'float',
        'language_choice' => 'boolean', 'languages' => 'array'];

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

    public function isCode(): bool
    {
        return $this->type === 'code';
    }

    /**
     * The languages a student may write this question in: the teacher's list when the exam lets students
     * choose (in Question::LANGUAGES order), else only the question's own language.
     *
     * @return list<string>
     */
    public function languagesFor(Question $question): array
    {
        if ($this->language_choice) {
            return array_values(array_intersect(Question::LANGUAGES, (array) $this->languages));
        }

        return in_array($question->language, Question::LANGUAGES, true) ? [(string) $question->language] : [];
    }

    /** The language a question runs in: the student's choice while it is allowed, else the question's, else the first allowed. */
    public function languageFor(Question $question, ?string $chosen): ?string
    {
        $allowed = $this->languagesFor($question);
        foreach ([$chosen, $question->language] as $language) {
            if ($language !== null && in_array($language, $allowed, true)) {
                return $language;
            }
        }

        return $allowed[0] ?? null;
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Anyone with the PIN signs in with a typed roll number; no roster entry needed. */
    public function isOpenSignIn(): bool
    {
        return $this->sign_in === 'open';
    }

    public function hasStarted(): bool
    {
        return $this->starts_at === null || ! $this->starts_at->isFuture();
    }

    /**
     * When the exam's time is over (start + duration): from then on no new roll may sign in, while a student who
     * started late keeps the full duration of their own attempt. Null while no start time is known.
     */
    public function endsAt(): ?Carbon
    {
        return $this->starts_at?->copy()->addMinutes((int) $this->duration_min);
    }

    public function hasEnded(): bool
    {
        $end = $this->endsAt();

        return $end !== null && ! $end->isFuture();
    }

    /**
     * The open exams the student sign-in page lists, newest first: those whose time is not over, and an ended one
     * while a student is still writing it (a late starter must be able to sign back in). An old exam left open
     * is hidden, so students cannot pick it by mistake.
     *
     * @return EloquentCollection<int, Exam>
     */
    public static function forSignIn(): EloquentCollection
    {
        return static::query()->where('status', 'open')
            ->withExists(['attempts as has_running' => fn ($q) => $q->whereNull('submitted_at')->where('deadline_at', '>', now())])
            ->orderByDesc('starts_at')->orderBy('title')
            ->get(['id', 'title', 'starts_at', 'duration_min', 'sign_in'])
            ->filter(fn (Exam $exam) => ! $exam->hasEnded() || $exam->has_running)
            ->values();
    }

    /** Seconds until students may sign in (0 once started), by the server clock: pages count down from this. */
    public function secondsToStart(): int
    {
        return $this->starts_at === null ? 0 : max(0, (int) ceil(now()->diffInSeconds($this->starts_at, false)));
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
        if ($this->isCode() && $this->language_choice && $this->languagesFor($questions->first()) === []) {
            $problems[] = 'Tick at least one language students may choose.';
        }
        foreach ($questions->values() as $i => $question) {
            $number = $i + 1;
            if ($question->type !== $this->type) {
                $problems[] = "Question $number is not a ".($this->isCode() ? 'code' : 'multiple-choice').' question.';

                continue;
            }
            if ($question->type !== 'mcq') {
                continue;
            }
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
