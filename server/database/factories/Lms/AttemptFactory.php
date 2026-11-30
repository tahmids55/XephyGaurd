<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Attempt;
use App\Lms\Models\Exam;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Attempt>
 */
class AttemptFactory extends Factory
{
    protected $model = Attempt::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'exam_id' => Exam::factory()->open(),
            'student_id' => function () {
                $number = fake()->unique()->numerify('S######');

                return Student::create(['student_number' => $number, 'name' => fake()->name(), 'login' => strtolower($number)])->id;
            },
            'started_at' => now(),
            'deadline_at' => now()->addHour(),
        ];
    }
}
