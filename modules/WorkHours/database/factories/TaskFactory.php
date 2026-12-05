<?php

namespace Modules\WorkHours\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

class TaskFactory extends Factory
{
    protected $model = Task::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => 'Made-up task '.fake()->unique()->word(),
            'status' => 'listed',
            'is_board' => false,
            'added_by' => User::factory(),
            'approved_by' => User::factory(),
            'approved_at' => now(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => 'listed',
            'approved_by' => User::factory(),
            'approved_at' => now(),
        ]);
    }

    public function declined(): static
    {
        return $this->state(fn () => [
            'status' => 'declined',
            'approved_by' => null,
            'approved_at' => null,
            'declined_by' => User::factory(),
            'declined_at' => now(),
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => 'closed',
            'closed_by' => User::factory(),
            'closed_at' => now(),
        ]);
    }

    public function board(): static
    {
        return $this->state(fn () => ['is_board' => true]);
    }
}
