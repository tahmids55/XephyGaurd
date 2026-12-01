<?php

declare(strict_types=1);

namespace App\Lms\Events;

use App\Lms\Models\Attempt;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * An attempt was locked, unlocked, given more time or submitted (LMS P5). Sent to the student's own channel
 * (their exam page reacts at once) and to the exam's staff channel (the live grid refreshes). The payload is
 * Attempt::state(): nothing a student may not see.
 */
class AttemptChanged implements ShouldBroadcastNow
{
    /** @var array<string, mixed> */
    public array $payload;

    public int $attemptId;

    public int $examId;

    public function __construct(Attempt $attempt)
    {
        $this->attemptId = (int) $attempt->id;
        $this->examId = (int) $attempt->exam_id;
        $this->payload = $attempt->state();
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('lms.attempt.'.$this->attemptId), new PrivateChannel('lms.exam.'.$this->examId)];
    }

    public function broadcastAs(): string
    {
        return 'attempt.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->payload;
    }

    /**
     * Pushes the change, never failing the caller: the change is already saved, and pages that miss the push
     * still see it on their next poll (Reverb may be down).
     */
    public static function send(Attempt $attempt): void
    {
        rescue(fn () => broadcast(new self($attempt)));
    }
}
