<?php

namespace Modules\WorkHours\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;

/**
 * @extends Factory<EntryQuestion>
 */
class EntryQuestionFactory extends Factory
{
    protected $model = EntryQuestion::class;

    public function definition(): array
    {
        return [
            'entry_id' => Entry::factory(),
            'question' => 'Made-up: is this line a double?',
            'asked_by' => Contact::factory(),
        ];
    }
}
