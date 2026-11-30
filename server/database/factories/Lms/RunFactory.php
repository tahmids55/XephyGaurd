<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Attempt;
use App\Lms\Models\Question;
use App\Lms\Models\Run;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Run>
 */
class RunFactory extends Factory
{
    protected $model = Run::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'attempt_id' => Attempt::factory(),
            // a question of the attempt's own exam
            'question_id' => fn (array $a) => Question::factory()->code()
                ->create(['exam_id' => Attempt::query()->findOrFail($a['attempt_id'])->exam_id])->id,
            'language' => 'python',
            'code_hash' => hash('sha256', 'print(3)'),
            'stdout' => '3',
            'exit_code' => 0,
            'time_ms' => 20,
        ];
    }
}
