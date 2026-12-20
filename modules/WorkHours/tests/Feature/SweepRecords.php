<?php

namespace Modules\WorkHours\tests\Feature;

use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\SweepFixtures;
use Tests\Support\WorkHoursRulesFixture;

/**
 * Work hours' records for the route sweep, with the rules saved. {owner} is the register's lot owner.
 */
final class SweepRecords implements SweepFixtures
{
    public function parameters(Contact $actor, array $earlier): array
    {
        WorkHoursRulesFixture::save();

        $project = Project::factory()->create();
        $task = Task::factory()->create(['project_id' => $project->id, 'approved_by' => null, 'approved_at' => null]);

        return [
            'choice' => CurrencyChoice::factory()->create(['lot_owner_id' => $earlier['owner']])->id,
            'job' => BoardJob::factory()->create(['posted_by' => $actor->id])->id,
            'entry' => Entry::factory()->create(['worker_contact_id' => $actor->id, 'credit_contact_id' => $actor->id, 'entered_by' => $actor->id])->id,
            'exemption' => Exemption::factory()->create()->id,
            'deal' => OrgDeal::factory()->create()->id,
            'sheet' => PaperSheet::factory()->create()->id,
            'project' => $project->id,
            'task' => $task->id,
            'start' => '2026-07-01',
            'bill' => tap((new PeriodBill)->forceFill(['period_start' => '2026-07-01', 'period_end' => '2026-12-31', 'hours' => 0, 'amount' => 0, 'billed_by' => Contact::factory()->create()->id]))->save()->id,
        ];
    }

    public function fields(array $parameters): array
    {
        return [
            'group_id' => Project::query()->findOrFail($parameters['project'])->group_id,
            'work_date' => '2027-01-15',
            'hours' => '2',
        ];
    }
}
