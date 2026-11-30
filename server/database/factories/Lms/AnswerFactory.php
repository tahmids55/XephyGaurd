<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Answer;
use App\Lms\Models\Attempt;
use App\Lms\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Answer>
 */
class AnswerFactory extends Factory
{
    protected $model = Answer::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'attempt_id' => Attempt::factory(),
            // a question of the attempt's own exam
            'question_id' => fn (array $a) => Question::factory()
                ->create(['exam_id' => Attempt::query()->findOrFail($a['attempt_id'])->exam_id])->id,
        ];
    }
}
