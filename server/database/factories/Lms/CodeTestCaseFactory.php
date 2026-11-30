<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\CodeTestCase;
use App\Lms\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CodeTestCase>
 */
class CodeTestCaseFactory extends Factory
{
    protected $model = CodeTestCase::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'question_id' => Question::factory()->code(),
            'stdin' => '1 2',
            'expected_stdout' => '3',
            'hidden' => true,
            'points' => 1,
        ];
    }
}
