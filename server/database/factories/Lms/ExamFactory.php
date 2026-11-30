<?php

declare(strict_types=1);

namespace Database\Factories\Lms;

use App\Lms\Models\Exam;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<Exam>
 */
class ExamFactory extends Factory
{
    protected $model = Exam::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'starts_at' => now()->subMinute(),
            'duration_min' => 60,
            'pin_hash' => Hash::make('123456'),
        ];
    }

    public function open(): static
    {
        return $this->state(['status' => 'open']);
    }

    /** A code playground exam. */
    public function code(): static
    {
        return $this->state(['type' => 'code']);
    }

    public function closed(): static
    {
        return $this->state(['status' => 'closed']);
    }

    public function pin(string $pin): static
    {
        return $this->state(['pin_hash' => Hash::make($pin)]);
    }
}
