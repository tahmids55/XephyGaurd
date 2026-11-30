<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Exam;
use App\Lms\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    protected $model = Question::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'exam_id' => Exam::factory(),
            'type' => 'mcq',
            'body' => fake()->sentence().'?',
            'points' => 1,
            'position' => 0,
        ];
    }

    public function code(string $language = 'python'): static
    {
        return $this->state(['type' => 'code', 'language' => $language, 'starter_code' => '']);
    }
}
