<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\PickerSteps;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{Entry, Task, Task} an entry of 2027-01-10 on "Prune", the task "Paint" to move it to, both under Gardens */
function meScene(string $date = '2027-01-10'): array
{
    $group = Group::factory()->create(['name' => 'Gardens']);
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Trees']);
    $prune = Task::factory()->create(['name' => 'Prune', 'project_id' => $project->id]);
    $paint = Task::factory()->create(['name' => 'Paint', 'project_id' => $project->id]);
    $person = Contact::factory()->create();
    $entry = Entry::factory()->create(['task_id' => $prune->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'hours' => 3, 'work_date' => $date]);

    return [$entry, $prune, $paint];
}

function meFinance(): Contact
{
    return Contact::factory()->inGroup('finance-team')->create();
}

it('moves an entry to another approved task and keeps everything else', function () {
    Mail::fake();
    [$entry, $prune, $paint] = meScene();
    $before = $entry->only(['worker_contact_id', 'credit_contact_id', 'work_date', 'hours']);
    $count = AuditEntry::query()->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)->count();

    $this->actingAs(meFinance())->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertRedirect('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertSessionHas('status', 'The entry is moved to Gardens › Trees › Paint.');

    $fresh = $entry->fresh();
    expect($fresh->task_id)->toBe($paint->id)
        ->and($fresh->only(['worker_contact_id', 'credit_contact_id', 'work_date', 'hours']))->toEqual($before)
        ->and(AuditEntry::query()->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)->count())->toBe($count + 1);
    $audit = AuditEntry::query()->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)->latest('id')->first();
    expect(json_encode($audit->getAttributes()))->toContain('task_id');
    expect($audit->before_values['task_id'])->toBe($prune->id)->and($audit->after_values['task_id'])->toBe($paint->id);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

it('refuses a billed period', function () {
    [$entry, , $paint] = meScene('2026-12-10');
    $finance = meFinance();
    $this->actingAs($finance)->post('/work-hours/periods/2026-07-01/bill')->assertRedirect();

    $this->actingAs($finance)->from('/back')->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertSessionHasErrors('task_id');
    expect(session('errors')->first('task_id'))->toContain('which was marked billed')
        ->and($entry->fresh()->task_id)->not->toBe($paint->id);
});

it('refuses a withdrawn entry', function () {
    [$entry, $prune, $paint] = meScene();
    $entry->withdraw('Mistake');

    $this->actingAs(meFinance())->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertSessionHasErrors(['task_id' => 'This entry was withdrawn.']);
    expect($entry->fresh()->task_id)->toBe($prune->id);
});

it('refuses the same task', function () {
    [$entry, $prune] = meScene();
    $finance = meFinance();
    $mine = fn () => AuditEntry::query()->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)->count();
    $count = $mine();

    $this->actingAs($finance)->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $prune->id])
        ->assertSessionHasErrors(['task_id' => 'The entry is already on that task.']);
    expect($mine())->toBe($count);
});

it('refuses an unapproved, declined, closed or withdrawn task or one in a completed project', function (string $kind) {
    [$entry, , $paint] = meScene();
    $target = match ($kind) {
        'unapproved' => Task::factory()->state(['approved_by' => null, 'approved_at' => null])->create(['project_id' => $paint->project_id, 'status' => 'listed']),
        'declined' => Task::factory()->declined()->create(['project_id' => $paint->project_id]),
        'closed' => Task::factory()->closed()->create(['project_id' => $paint->project_id]),
        'withdrawn' => Task::factory()->create(['project_id' => $paint->project_id, 'withdrawn_at' => now()]),
        'completed' => Task::factory()->create(['project_id' => Project::factory()->create(['completed_at' => now()])->id]),
        'board' => Task::factory()->create(['project_id' => $paint->project_id, 'is_board' => true]),
        'withdrawn group' => Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => Group::factory()->create(['withdrawn_at' => now()])->id])->id]),
    };

    $this->actingAs(meFinance())->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $target->id])
        ->assertSessionHasErrors(['task_id' => 'Pick an approved task that is still open.']);
    expect($entry->fresh()->task_id)->not->toBe($target->id);
})->with(['unapproved', 'declined', 'closed', 'withdrawn', 'completed', 'board', 'withdrawn group']);

it('lets only those who may move entries see the button and post', function () {
    [$entry, $prune, $paint] = meScene();
    $page = '/work-hours/periods/2027-01-01/tasks/'.$prune->id;

    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();
    $this->actingAs($bookkeeper)->get($page)->assertOk()->assertDontSee('data-dialog-open="move-entry-'.$entry->id.'"', false);
    $this->actingAs($bookkeeper)->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])->assertForbidden();

    $finance = meFinance();
    $this->actingAs($finance)->get($page)->assertOk()->assertSee('data-dialog-open="move-entry-'.$entry->id.'"', false);
    $this->actingAs($finance)->get('/work-hours/entries/'.$entry->id.'/move')->assertOk();
    $this->actingAs($bookkeeper)->get('/work-hours/entries/'.$entry->id.'/move')->assertForbidden();
    $this->actingAs($finance)->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])->assertRedirect();

    // The Admin team starts with the move too, and with the period pages it needs.
    $admin = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($admin)->get($page)->assertOk();
    $this->actingAs($admin)->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $prune->id])->assertRedirect();
    expect($entry->fresh()->task_id)->toBe($prune->id);
});

it('shows the Move pop-up per current entry, Withdraw-free, none on a withdrawn entry', function () {
    [$entry, $prune, $paint] = meScene();
    Task::factory()->state(['approved_by' => null, 'approved_at' => null])->create(['name' => 'Sweep', 'project_id' => $paint->project_id]);
    $other = Entry::factory()->create(['task_id' => $prune->id, 'work_date' => '2027-01-11', 'hours' => 1]);
    $other->withdraw('Mistake');

    $this->actingAs(meFinance())->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertOk()
        ->assertSee('id="move-entry-'.$entry->id.'"', false)
        ->assertDontSee('id="move-entry-'.$other->id.'"', false)
        ->assertDontSee('Withdraw</button>', false)
        ->assertSee('Move '.$entry->worker->name."'s 3 h on 10 Jan 2027")
        ->assertDontSee('Gardens › Trees › Paint');
});

it('loads the target list on demand, once per entry, without the current task or unapproved ones', function () {
    [$entry, $prune, $paint] = meScene();
    Task::factory()->state(['approved_by' => null, 'approved_at' => null])->create(['name' => 'Sweep', 'project_id' => $paint->project_id]);

    $this->actingAs(meFinance())->get('/work-hours/entries/'.$entry->id.'/move')
        ->assertOk()
        ->assertSee('Gardens › Trees › Paint')
        ->assertDontSee('Gardens › Trees › Prune')
        ->assertDontSee('Gardens › Trees › Sweep')
        ->assertSee('name="task_id"', false)
        // Picked a step at a time: group, team, then "project › task" (#417).
        ->assertSee('data-picker="Group|Team|Task"', false)
        ->assertSee('data-steps="'.e(PickerSteps::of($paint->project->group, 'Trees › Paint')).'"', false);
});

it('refuses to load the target list for a withdrawn entry', function () {
    [$entry] = meScene();
    $entry->withdraw('Mistake');

    $this->actingAs(meFinance())->get('/work-hours/entries/'.$entry->id.'/move')->assertNotFound();
});

it('refuses moving an entry off a task whose hours do not count', function (string $how) {
    [$entry, $prune, $paint] = meScene();
    $how === 'declined' ? $prune->forceFill(['status' => 'declined', 'declined_at' => now()])->save() : $prune->forceFill(['withdrawn_at' => now()])->save();

    $this->actingAs(meFinance())->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertSessionHasErrors(['task_id' => "This entry's task was declined or withdrawn, so its hours do not count. Reinstate the task first."]);
    expect($entry->fresh()->task_id)->toBe($prune->id);

    $html = $this->actingAs(meFinance())->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk()->getContent();
    expect($html)->not->toContain('data-dialog-open="move-entry-');
})->with(['declined', 'withdrawn']);

it('refuses moving a job-board claim', function () {
    [$entry, $prune, $paint] = meScene();
    $prune->forceFill(['is_board' => true])->save();

    $this->actingAs(meFinance())->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertSessionHasErrors(['task_id' => 'This entry is a job-board claim, so it stays on its job.']);
    expect($entry->fresh()->task_id)->toBe($prune->id);
});

it('refuses an entry carried into a billed period though its work date is not in it', function () {
    [$entry, , $paint] = meScene('2027-01-10');
    $entry->forceFill(['count_in_period' => '2026-12-10'])->save();
    $finance = meFinance();
    $this->actingAs($finance)->post('/work-hours/periods/2026-07-01/bill')->assertRedirect();

    $this->actingAs($finance)->from('/back')->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id])
        ->assertSessionHasErrors('task_id');
    expect(session('errors')->first('task_id'))->toContain('which was marked billed');
});

it('shows no Move buttons on a billed period\'s task page, but says why', function () {
    [$entry, $prune] = meScene('2026-12-10');
    $finance = meFinance();
    $this->actingAs($finance)->post('/work-hours/periods/2026-07-01/bill')->assertRedirect();

    $this->actingAs($finance)->get('/work-hours/periods/2026-07-01/tasks/'.$prune->id)
        ->assertOk()
        ->assertSee('This period is billed. Withdraw its billing mark to move entries.')
        ->assertDontSee('data-dialog-open="move-entry-', false);
});

it('opens the pop-up again on a refusal', function () {
    [$entry, $prune] = meScene();

    $this->actingAs(meFinance())->from('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $prune->id, 'dialog' => 'move-entry-'.$entry->id])
        ->assertRedirect('/work-hours/periods/2027-01-01/tasks/'.$prune->id)
        ->assertSessionHasErrors('task_id')
        ->assertSessionHasInput('dialog', 'move-entry-'.$entry->id);
});

it('shows each entry\'s note on the page and in its Move pop-up, so the right task can be picked', function () {
    $group = Group::factory()->create(['name' => 'Gardens']);
    $project = Project::factory()->create(['group_id' => $group->id, 'name' => 'Trees']);
    $prune = Task::factory()->create(['name' => 'Prune', 'project_id' => $project->id]);
    $person = Contact::factory()->create();
    $entry = Entry::factory()->create(['task_id' => $prune->id, 'worker_contact_id' => $person->id, 'credit_contact_id' => $person->id,
        'hours' => 2, 'work_date' => '2027-01-10', 'note' => 'Made-up: weeded the veggie beds']);
    Entry::factory()->create(['task_id' => $prune->id, 'hours' => 1, 'work_date' => '2027-01-11', 'note' => null]);

    $html = $this->actingAs(meFinance())->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk()
        ->assertSeeInOrder(['<th', 'Note', '</th>'], false)
        ->getContent();
    preg_match('#<dialog[^>]*id="move-entry-'.$entry->id.'".*?</dialog>#s', $html, $dialog);
    expect(substr_count($html, 'Made-up: weeded the veggie beds'))->toBe(2)
        ->and($dialog[0] ?? '')->toContain('Made-up: weeded the veggie beds');
});

it('shows no Move button on a job-board task, whose claims stay on their job', function () {
    [$entry, $prune] = meScene();
    $prune->forceFill(['is_board' => true])->save();

    $this->actingAs(meFinance())->get('/work-hours/periods/2027-01-01/tasks/'.$prune->id)->assertOk()
        ->assertDontSee('move-entry-'.$entry->id, false);
});

it('comes back with the task that was picked after a refused move', function () {
    [$entry, $prune, $paint] = meScene();
    $page = '/work-hours/periods/2027-01-01/tasks/'.$prune->id;
    $this->actingAs(meFinance());
    $entry->forceFill(['task_id' => $prune->id])->save();
    $paint->project->forceFill(['completed_at' => '2027-01-15'])->save();

    // Refused; the page that comes back asks for the list with that choice in it.
    $this->from($page)->post('/work-hours/entries/'.$entry->id.'/move', ['task_id' => $paint->id, 'dialog' => 'move-entry-'.$entry->id])->assertRedirect($page);
    $this->get($page)->assertSee('hx-get="/work-hours/entries/'.$entry->id.'/move?task_id='.$paint->id.'"', false);

    // Open again by then, it is the one selected.
    $paint->project->forceFill(['completed_at' => null])->save();
    expect($this->get('/work-hours/entries/'.$entry->id.'/move?task_id='.$paint->id)->assertOk()->getContent())
        ->toMatch('/<option value="'.$paint->id.'"[^>]* selected/');
});

it('tells projects and tasks of the same name apart in the picker, numbered by age', function () {
    [$entry, , $paint] = meScene();
    $second = Task::factory()->create(['name' => 'Paint', 'project_id' => $paint->project_id]);
    $twin = Project::factory()->create(['group_id' => $paint->project->group_id, 'name' => 'Trees']);
    $other = Task::factory()->create(['name' => 'Paint', 'project_id' => $twin->id]);

    $html = $this->actingAs(meFinance())->get('/work-hours/entries/'.$entry->id.'/move')->assertOk()->getContent();
    $group = $paint->project->group;
    foreach ([[$paint, 'Trees › Paint'], [$second, 'Trees › Paint (2)'], [$other, 'Trees (2) › Paint']] as [$task, $step]) {
        expect($html)->toContain('<option value="'.$task->id.'" data-steps="'.e(PickerSteps::of($group, $step)).'"');
    }
});
