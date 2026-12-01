<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\AlertSnapshotRecorder;
use App\Observers\AutoScreenshotRequester;
use App\Support\LabTime;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * @property-read User|null $acknowledger null until the alert is acknowledged (or the user was deleted)
 */
#[ObservedBy([AlertSnapshotRecorder::class, AutoScreenshotRequester::class])]
class Alert extends Model
{
    protected $fillable = ['pc_id', 'lab_session_id', 'event_id', 'rule_id', 'severity', 'category', 'title', 'details',
        'user', 'occurred_at', 'acknowledged_by', 'acknowledged_at', 'comment'];

    protected $casts = ['details' => 'array', 'occurred_at' => 'datetime', 'acknowledged_at' => 'datetime'];

    public const SEVERITY_POINTS = ['info' => 0, 'low' => 5, 'medium' => 15, 'high' => 30, 'critical' => 50];

    /** @return BelongsTo<Pc, $this> */
    public function pc(): BelongsTo
    {
        return $this->belongsTo(Pc::class);
    }

    /** @return BelongsTo<LabSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(LabSession::class, 'lab_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function snapshot(): HasOne
    {
        return $this->hasOne(AlertSnapshot::class);
    }

    /** @return HasMany<AlertReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(AlertReview::class);
    }

    /**
     * Acknowledge once: appends a review row and stamps the alert. Returns false (and writes nothing)
     * when the alert was already acknowledged, also under a concurrent request.
     */
    public function acknowledgeBy(int $userId, ?string $note): bool
    {
        $now = now();
        $won = DB::transaction(function () use ($userId, $note, $now) {
            $n = static::query()->whereKey($this->id)->whereNull('acknowledged_at')
                ->update(['acknowledged_by' => $userId, 'acknowledged_at' => $now, 'comment' => $note ?? $this->comment]);
            if ($n === 1) {
                AlertReview::create(['alert_id' => $this->id, 'user_id' => $userId, 'note' => $note, 'reviewed_at' => $now]);
            }

            return $n === 1;
        });
        if ($won) {
            $this->refresh();
        }

        return $won;
    }

    public function broadcastPayload(): array
    {
        return [
            'id' => $this->id, 'pc_id' => $this->pc_id, 'pc' => $this->pc?->name, 'rule_id' => $this->rule_id,
            'category' => $this->category, 'severity' => $this->severity, 'title' => $this->title, 'user' => $this->user,
            'occurred_at' => LabTime::fmt($this->occurred_at), 'session_id' => $this->lab_session_id,
        ];
    }
}
