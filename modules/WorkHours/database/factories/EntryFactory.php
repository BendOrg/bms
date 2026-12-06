<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;

class EntryFactory extends Factory
{
    protected $model = Entry::class;

    public function definition(): array
    {
        return [
            'worker_contact_id' => Contact::factory(),
            'credit_contact_id' => fn (array $attributes) => $attributes['worker_contact_id'],
            'task_id' => Task::factory(),
            'work_date' => '2027-01-10',
            'hours' => 2,
            'entered_by' => Contact::factory(),
        ];
    }
}
