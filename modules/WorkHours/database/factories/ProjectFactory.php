<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Register\Models\Group;
use Modules\WorkHours\Models\Project;

class ProjectFactory extends Factory
{
    protected $model = Project::class;

    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'name' => 'Made-up project '.fake()->unique()->word(),
        ];
    }
}
