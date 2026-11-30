<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Attempt;
use App\Lms\Models\AttemptEvent;
use App\Lms\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttemptEvent>
 */
class AttemptEventFactory extends Factory
{
    protected $model = AttemptEvent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'attempt_id' => Attempt::factory(),
            // a question of the attempt's own exam
            'question_id' => fn (array $a) => Question::factory()->code()
                ->create(['exam_id' => Attempt::query()->findOrFail($a['attempt_id'])->exam_id])->id,
            'seq_from' => 1,
            'seq_to' => 5,
            'batch' => ['ticks' => [], 'pastes' => [], 'runs' => []],
            'received_at' => now(),
        ];
    }
}
