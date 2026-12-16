<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\TaskStatus;

class TaskFactory extends Factory
{
    protected $model = Task::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => 'Made-up task '.fake()->unique()->word(),
            'status' => TaskStatus::Listed,
            'is_board' => false,
            'added_by' => Contact::factory(),
            'approved_by' => Contact::factory(),
            'approved_at' => now(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Listed,
            'approved_by' => Contact::factory(),
            'approved_at' => now(),
        ]);
    }

    public function declined(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Declined,
            'approved_by' => null,
            'approved_at' => null,
            'declined_by' => Contact::factory(),
            'declined_at' => now(),
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Closed,
            'closed_by' => Contact::factory(),
            'closed_at' => now(),
        ]);
    }

    public function board(): static
    {
        return $this->state(fn () => ['is_board' => true]);
    }
}
