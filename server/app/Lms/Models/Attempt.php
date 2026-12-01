<?php

declare(strict_types=1);

namespace App\Lms\Models;

use App\Models\Pc;
use App\Models\Student;
use Database\Factories\Lms\AttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One student's sitting of one exam (at most one per student and exam). */
class Attempt extends Model
{
    /** @use HasFactory<AttemptFactory> */
    use HasFactory;

    protected $table = 'lms_attempts';

    protected $fillable = ['exam_id', 'student_id', 'pc_id', 'started_at', 'deadline_at', 'submitted_at', 'locked',
        'score', 'graded_at', 'grade_error', 'teacher_score', 'comment'];

    protected $attributes = ['locked' => false];

    protected $casts = ['started_at' => 'datetime', 'deadline_at' => 'datetime', 'submitted_at' => 'datetime',
        'graded_at' => 'datetime', 'locked' => 'boolean', 'score' => 'float', 'teacher_score' => 'float'];

    protected static function newFactory(): AttemptFactory
    {
        return AttemptFactory::new();
    }

    /**
     * Returns the student's attempt, creating it on first entry. Start and deadline come from the server
     * clock; a later entry returns the same row with both unchanged.
     */
    public static function enter(Exam $exam, Student $student, ?int $pcId): self
    {
        $now = now();

        return static::query()->firstOrCreate(
            ['exam_id' => $exam->id, 'student_id' => $student->id],
            ['pc_id' => $pcId, 'started_at' => $now, 'deadline_at' => $now->copy()->addMinutes($exam->duration_min)],
        );
    }

    /** The server clock alone decides: from deadline_at on, nothing more is accepted. */
    public function isOverdue(): bool
    {
        return now()->greaterThanOrEqualTo($this->deadline_at);
    }

    public function acceptsAnswers(): bool
    {
        return $this->submitted_at === null && ! $this->isOverdue();
    }

    /** The score that counts: the teacher's override when there is one, else the automatic one (P6). */
    public function finalScore(): ?float
    {
        return $this->teacher_score ?? $this->score;
    }

    public function remainingSeconds(): int
    {
        return max(0, (int) ceil(now()->diffInSeconds($this->deadline_at, false)));
    }

    /**
     * What the student's page and the teacher's grid need to follow a control change (P5): sent on the
     * attempt's channels and by GET /lms/attempts/{a}/state. No flags or scores: the student sees it too.
     *
     * @return array{attempt_id: int, locked: bool, submitted: bool, remaining_s: int, deadline_at: string}
     */
    public function state(): array
    {
        return [
            'attempt_id' => (int) $this->id,
            'locked' => (bool) $this->locked,
            'submitted' => $this->submitted_at !== null,
            'remaining_s' => $this->remainingSeconds(),
            'deadline_at' => $this->deadline_at->toIso8601String(),
        ];
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Pc, $this> */
    public function pc(): BelongsTo
    {
        return $this->belongsTo(Pc::class);
    }

    /** @return HasMany<Answer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }

    /** @return HasMany<AttemptEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AttemptEvent::class);
    }

    /** @return HasMany<Run, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }
}
