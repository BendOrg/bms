<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Task;

class BoardJobFactory extends Factory
{
    protected $model = BoardJob::class;

    public function definition(): array
    {
        return [
            'task_id' => Task::factory()->board(),
            'state' => JobState::Open,
            'details' => 'Made-up job details',
            'posted_by' => Contact::factory(),
        ];
    }
}
