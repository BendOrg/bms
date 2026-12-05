<?php

namespace Modules\WorkHours\Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Task;

class BoardJobFactory extends Factory
{
    protected $model = BoardJob::class;

    public function definition(): array
    {
        return [
            'task_id' => Task::factory()->board(),
            'state' => 'open',
            'details' => 'Made-up job details',
            'posted_by' => User::factory(),
        ];
    }
}
