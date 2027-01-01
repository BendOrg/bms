<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\PickerSteps;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $this->group = Group::factory()->create(['name' => 'Made-up gardeners']);
});

/** @return array{0: Contact, 1: Contact} */
function jbResident(string $level = 'residents', string $name = 'Made-up Neighbour'): array
{
    $user = Contact::factory()->inGroup($level)->create(['first_name' => Str::beforeLast($name, ' '), 'last_name' => Str::afterLast($name, ' ')]);
    $person = $user;
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);

    return [$user, $person];
}

function jbConvenor(Group $group, string $name = 'Made-up Convenor'): Contact
{
    [$user, $person] = jbResident(name: $name);
    GroupsFixture::convenor($group, $person);

    return $user;
}

function jbPost(Contact $by, Group $group, array $over = []): BoardJob
{
    test()->actingAs($by)->post('/work-hours/board', $over + [
        'where' => 'group:'.$group->id, 'what' => 'Made-up gutter clearing', 'details' => 'The hall gutters',
        'est_hours' => '2', 'needed_by' => '2027-02-15',
    ])->assertSessionHasNoErrors();

    return BoardJob::query()->latest('id')->firstOrFail();
}

function jbTaken(Contact $taker, Group $group): BoardJob
{
    [$poster] = jbResident(name: 'Made-up Poster');
    $job = jbPost($poster, $group);
    test()->actingAs($taker)->post("/work-hours/board/{$job->id}/take")->assertSessionHasNoErrors();

    return $job->refresh();
}

function jbClaimed(Contact $taker, Group $group, string $hours = '3'): BoardJob
{
    $job = jbTaken($taker, $group);
    test()->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => $hours, 'note' => 'All clear'])
        ->assertSessionHasNoErrors();

    return $job->refresh();
}

function jbAudited(BoardJob $job): int
{
    return AuditEntry::query()->where('subject_type', BoardJob::class)->where('subject_id', $job->id)->count();
}

it('lets a neighbour post a job: open on the board under the group\'s General jobs, and nobody is emailed', function () {
    jbConvenor($this->group);
    [$poster] = jbResident(name: 'Made-up Poster');

    $job = jbPost($poster, $this->group);

    $task = $job->task;
    expect($job->state)->toBe(JobState::Open)
        ->and($job->est_hours)->toBe(2.0)
        ->and($job->needed_by->toDateString())->toBe('2027-02-15')
        ->and($job->details)->toBe('The hall gutters')
        ->and($job->posted_by)->toBe($poster->id)
        ->and($task->is_board)->toBeTrue()
        ->and($task->name)->toBe('Made-up gutter clearing')
        ->and($task->project->name)->toBe('General jobs')
        ->and($task->project->group_id)->toBe($this->group->id)
        ->and(jbAudited($job))->toBeGreaterThan(0);

    Mail::assertNothingOutgoing();

    $this->actingAs($poster)->get('/work-hours/board')->assertOk()->assertSee('Made-up gutter clearing')->assertSee('Made-up gardeners');

    // A second job reuses the General jobs project.
    jbPost($poster, $this->group, ['what' => 'Made-up second job']);
    expect(Project::query()->where('group_id', $this->group->id)->where('name', 'General jobs')->count())->toBe(1);
});

it('posts a job under a chosen project', function () {
    $project = Project::factory()->create(['group_id' => $this->group->id, 'name' => 'Made-up orchard']);

    expect(jbPost(jbConvenor($this->group), $this->group, ['where' => 'project:'.$project->id])->task->project_id)->toBe($project->id);
});

it('refuses a completed project, and the auditor', function () {
    [$poster] = jbResident();
    $other = Project::factory()->create(['group_id' => $this->group->id, 'completed_at' => now()]);

    $this->actingAs($poster)->post('/work-hours/board', ['where' => 'project:'.$other->id, 'what' => 'Made-up job'])->assertSessionHasErrors('where');
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())
        ->post('/work-hours/board', ['where' => 'group:'.$this->group->id, 'what' => 'Made-up job'])->assertForbidden();
    expect(BoardJob::query()->count())->toBe(0);
});

it('takes a job off the open list and shows it under My jobs; giving it back opens it again', function () {
    [$taker, $person] = jbResident(name: 'Made-up Taker');

    $job = jbTaken($taker, $this->group);

    expect($job->state)->toBe(JobState::Taken)->and($job->taken_by_contact_id)->toBe($person->id)->and($job->taken_at)->not->toBeNull();
    $this->actingAs($taker)->get('/work-hours/board')->assertOk()->assertDontSee("/work-hours/board/{$job->id}/take", false);
    $this->actingAs($taker)->get('/work-hours/board')->assertOk()->assertSeeInOrder(['My jobs', 'Made-up gutter clearing', 'Open jobs']);

    [$other] = jbResident();
    $this->actingAs($other)->post("/work-hours/board/{$job->id}/take")->assertSessionHasErrors('job');
    $this->actingAs($other)->post("/work-hours/board/{$job->id}/give-back")->assertForbidden();

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/give-back")->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Open)->and($job->taken_by_contact_id)->toBeNull();
    $this->actingAs($taker)->get('/work-hours/board')->assertSee('Made-up gutter clearing');
});

it('counts a claim in My hours at once: the job is done, nobody checks it or is emailed (#462)', function () {
    $convenor = jbConvenor($this->group);
    [$taker, $person] = jbResident(name: 'Made-up Taker');

    $job = jbClaimed($taker, $this->group, '3');

    $entry = Entry::query()->sole();
    expect($job->state)->toBe(JobState::Done)
        ->and($job->claim_entry_id)->toBe($entry->id)
        ->and($job->claimed_at)->not->toBeNull()
        ->and($entry->task_id)->toBe($job->task_id)
        ->and($entry->worker_contact_id)->toBe($person->id)
        ->and($entry->hours)->toBe(3.0)
        ->and($entry->work_date->toDateString())->toBe('2027-01-18')
        ->and($entry->note)->toBe('All clear');

    $this->actingAs($taker)->get('/work-hours')->assertOk()->assertSee('3 of 20');

    Mail::assertNothingOutgoing();
    $this->actingAs($convenor)->get('/work-hours/board')->assertOk()->assertDontSee('To check')->assertDontSee('Made-up gutter clearing');
});

it('marks a claim over its estimate on the taker\'s jobs', function () {
    [$taker] = jbResident();

    $job = jbClaimed($taker, $this->group, '2.25');

    expect($job->overEstimate())->toBeTrue();
    $this->actingAs($taker)->get('/work-hours/board')->assertSee('Over estimate')->assertSee('(more hours claimed than estimated)');
});

it('does not mark a claim at or under its estimate, or a job with no estimate', function () {
    [$taker] = jbResident();

    $job = jbClaimed($taker, $this->group, '2');

    expect($job->overEstimate())->toBeFalse();
    $this->actingAs($taker)->get('/work-hours/board')->assertDontSee('Over estimate');

    $job->est_hours = null;
    expect($job->overEstimate())->toBeFalse();
});

it('refuses a claim from anyone but the taker, and applies the recording rules', function () {
    [$taker] = jbResident();
    [$other] = jbResident();
    $job = jbTaken($taker, $this->group);

    $this->actingAs($other)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '2'])->assertForbidden();
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '17'])->assertSessionHasErrors('hours');
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-21', 'hours' => '2'])->assertSessionHasErrors('work_date');

    expect(Entry::query()->count())->toBe(0)->and($job->refresh()->state)->toBe(JobState::Taken);
});

it('keeps a claim photo on the private disk for the group\'s members, officers and the claimer only', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", [
        'work_date' => '2027-01-18', 'hours' => '2', 'photo' => UploadedFile::fake()->image('Jane gutters.png', 300, 300),
    ])->assertSessionHasNoErrors();
    $path = $job->refresh()->claim_photo_path;

    expect($path)->not->toBeNull()->and($path)->not->toContain('Jane')->and(Storage::disk('local')->exists($path))->toBeTrue();

    foreach ([$convenor, $taker, Contact::factory()->inGroup('finance-team')->create(), Contact::factory()->inGroup('bookkeepers')->create()] as $viewer) {
        $this->actingAs($viewer)->get('/work-hours/files/board-photo/'.$job->id)->assertOk()->assertHeader('Content-Type', 'image/png');
    }
    [$other] = jbResident();
    $this->actingAs($other)->get('/work-hours/files/board-photo/'.$job->id)->assertForbidden();
    $this->actingAs($other)->get('/work-hours/files/board-photo/999999')->assertForbidden();
});

it('refuses a claim photo that is not an image of up to 5 MB', function (UploadedFile $file) {
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '2', 'photo' => $file])
        ->assertSessionHasErrors('photo');
    expect(Entry::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'too big' => fn () => UploadedFile::fake()->create('job.png', 5121, 'image/png'),
    'svg' => fn () => UploadedFile::fake()->create('job.svg', 10, 'image/svg+xml'),
]);

it('lets the claimer take a claim back: the hours and the photo go, and the job is theirs again (#462)', function () {
    [$taker, $person] = jbResident();
    [$other] = jbResident();
    $job = jbTaken($taker, $this->group);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", [
        'work_date' => '2027-01-18', 'hours' => '2', 'photo' => UploadedFile::fake()->image('gutters.png', 300, 300),
    ])->assertSessionHasNoErrors();
    $path = $job->refresh()->claim_photo_path;
    $entry = Entry::query()->sole();
    $url = '/work-hours/entries/'.$entry->id.'/withdraw';

    $this->actingAs($taker)->get('/work-hours/board')->assertOk()->assertSee('data-dialog-open="take-back-'.$entry->id.'"', false);
    $this->actingAs($other)->post($url, ['reason' => 'Not mine'])->assertForbidden();
    $this->actingAs(jbConvenor($this->group))->post($url, ['reason' => 'Not mine'])->assertForbidden();
    $this->actingAs($taker)->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post($url, ['reason' => 'The back gutter is still full', 'back' => '/work-hours/board'])
        ->assertRedirect('/work-hours/board')->assertSessionHas('status', 'The hours are withdrawn, and the job is back with the person who took it.');

    $job->refresh();
    expect($entry->refresh()->withdrawal_reason)->toBe('The back gutter is still full')
        ->and($job->state)->toBe(JobState::Taken)
        ->and($job->taken_by_contact_id)->toBe($person->id)
        ->and($job->claim_entry_id)->toBeNull()
        ->and($job->claim_photo_path)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
    $this->get('/work-hours')->assertSee('0 of 20');
    $this->get('/work-hours/board')->assertSee('The claim was taken back: The back gutter is still full')->assertSee('data-dialog-open="claim-job-'.$job->id.'"', false);

    // Claimed again with the right hours, or given back.
    $this->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-19', 'hours' => '1'])->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Done);
});

it('lets only an officer take a claim back once its date can no longer be recorded, and nobody once it is billed', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    [$taker] = jbResident();
    $job = jbClaimed($taker, $this->group);
    $entry = Entry::query()->sole();
    $url = '/work-hours/entries/'.$entry->id.'/withdraw';
    $this->travelTo(CarbonImmutable::parse('2027-09-20 10:00'));

    $this->actingAs($taker)->get('/work-hours/board')->assertOk()->assertDontSee('data-dialog-open="take-back-', false);
    $this->post($url, ['reason' => 'Too late'])->assertForbidden();
    $treasurer = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($treasurer)->post($url, ['reason' => 'Made-up correction'])->assertSessionHasNoErrors();
    expect($entry->refresh()->withdrawn_at)->not->toBeNull()->and($job->refresh()->state)->toBe(JobState::Taken);
});

it('treats a job claimed while the group still checked them as done (#462)', function () {
    [$taker] = jbResident();
    $job = jbClaimed($taker, $this->group);
    $job->forceFill(['state' => JobState::Claimed])->save();

    $this->actingAs($taker)->get('/work-hours/board')->assertOk()->assertSee('Done')->assertDontSee('waiting to be checked');
    expect($job->isDone())->toBeTrue();
    $this->post('/work-hours/entries/'.Entry::query()->sole()->id.'/withdraw', ['reason' => 'Wrong day'])->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Taken);
});

it('writes an audit entry for every step', function () {
    [$taker] = jbResident();

    [$poster] = jbResident();
    $job = jbPost($poster, $this->group);
    $counts = [jbAudited($job)];
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/take");
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/give-back");
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/take");
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '2']);
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post('/work-hours/entries/'.$job->refresh()->claim_entry_id.'/withdraw', ['reason' => 'Not yet']);
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-19', 'hours' => '2']);
    $counts[] = jbAudited($job);

    expect($job->refresh()->state)->toBe(JobState::Done);
    for ($i = 1; $i < count($counts); $i++) {
        expect($counts[$i])->toBeGreaterThan($counts[$i - 1]);
    }
});

it('never offers board tasks in the record form, and the task review refuses them', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbClaimed($taker, $this->group);
    Task::factory()->approved()->create(['name' => 'Made-up ordinary task', 'project_id' => $job->task->project_id]);

    // The claim shows in the taker's own entries, so look at the form as someone else.
    $this->actingAs($convenor)->get('/work-hours/record')->assertOk()->assertSee('Made-up ordinary task')->assertDontSee('Made-up gutter clearing')
        // The task is picked a step at a time, a new one under its project (#417).
        ->assertSee('data-picker="Group|Team|Project|Task"', false);

    foreach (['decline' => ['note' => 'No'], 'close' => []] as $step => $body) {
        $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post("/work-hours/tasks/{$job->task_id}/{$step}", $body)->assertSessionHasErrors('task');
    }
    expect($job->task->refresh()->status)->toBe(TaskStatus::Listed);
});

it('links to the job board from My hours', function () {
    [$user] = jbResident();

    $this->actingAs($user)->get('/work-hours')->assertOk()->assertSee('href="/work-hours/board"', false);
});

it('clears the note on a claim taken back when the job is given back and taken again', function () {
    [$taker] = jbResident();
    [$next] = jbResident();
    $job = jbClaimed($taker, $this->group);
    $this->actingAs($taker)->post('/work-hours/entries/'.$job->claim_entry_id.'/withdraw', ['reason' => 'Made-up note for the first taker'])->assertSessionHasNoErrors();

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/give-back")->assertSessionHasNoErrors();
    $this->actingAs($next)->post("/work-hours/board/{$job->id}/take")->assertSessionHasNoErrors();

    expect($job->refresh()->check_note)->toBeNull()->and($job->checked_by)->toBeNull();
    $this->actingAs($next)->get('/work-hours/board')->assertDontSee('Made-up note for the first taker');
});

it('refuses new jobs under a withdrawn group', function () {
    $this->group->withdraw('Made-up: group wound up');

    [$poster] = jbResident('finance-team', 'Made-up Treasurer');
    $this->actingAs($poster)->post('/work-hours/board', ['where' => 'group:'.$this->group->id, 'what' => 'Made-up new job'])->assertSessionHasErrors('where');
    expect(BoardJob::query()->count())->toBe(0);
});

it('lets the poster withdraw an open job with a reason: the job and its task are withdrawn and leave the board', function () {
    [$poster] = jbResident(name: 'Made-up Poster');
    [$neighbour] = jbResident();
    $job = jbPost($poster, $this->group);

    $this->actingAs($poster)->get('/work-hours/board')->assertSee('action="/work-hours/board/'.$job->id.'/withdraw"', false);
    $this->actingAs($neighbour)->get('/work-hours/board')->assertDontSee('action="/work-hours/board/'.$job->id.'/withdraw"', false);
    $this->actingAs($neighbour)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden()
        ->assertSee('Only the person who posted the job and those who manage the group&#039;s tasks can withdraw it.', false);
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden();
    $this->actingAs($poster)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => ' '])->assertSessionHasErrors('reason');
    $this->actingAs($poster)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => str_repeat('a', 256)])->assertSessionHasErrors('reason');
    expect($job->refresh()->withdrawn_at)->toBeNull();

    $this->actingAs($poster)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up: done by a working bee'])
        ->assertRedirect('/work-hours/board')->assertSessionHasNoErrors();

    $job->refresh();
    expect($job->state)->toBe(JobState::Withdrawn)
        ->and($job->withdrawn_at)->not->toBeNull()
        ->and($job->withdrawal_reason)->toBe('Made-up: done by a working bee')
        ->and($job->task->withdrawn_at)->not->toBeNull()
        ->and($job->task->withdrawal_reason)->toBe('Made-up: done by a working bee')
        ->and(AuditEntry::query()->where('subject_type', BoardJob::class)->where('subject_id', $job->id)->where('action', 'withdraw')->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', Task::class)->where('subject_id', $job->task_id)->where('action', 'withdraw')->exists())->toBeTrue();
    $this->actingAs($neighbour)->get('/work-hours/board')->assertDontSee('Made-up gutter clearing');
    $this->actingAs($neighbour)->post("/work-hours/board/{$job->id}/take")->assertSessionHasErrors('job');
    $this->actingAs($poster)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Again'])->assertSessionHasErrors('job');
});

it('lets a convenor withdraw a taken job, which leaves My jobs and takes no claim', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident(name: 'Made-up Taker');
    $job = jbTaken($taker, $this->group);

    $this->actingAs($convenor)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up: no longer needed'])->assertSessionHasNoErrors();

    expect($job->refresh()->state)->toBe(JobState::Withdrawn)->and($job->task->withdrawn_at)->not->toBeNull();
    $this->actingAs($taker)->get('/work-hours/board')->assertDontSee('Made-up gutter clearing');
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '2'])->assertSessionHasErrors('job');
    expect(Entry::query()->count())->toBe(0);
});

it('refuses to withdraw a done job', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbClaimed($taker, $this->group);

    $this->actingAs($convenor)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up'])->assertSessionHasErrors('job');

    expect($job->refresh()->withdrawn_at)->toBeNull()->and($job->state)->toBe(JobState::Done);
});

it('leaves a job under a completed project off the board and the nudge, and refuses to let anyone take it', function () {
    [$poster] = jbResident(name: 'Made-up Poster');
    [$neighbour] = jbResident();
    $project = Project::factory()->create(['group_id' => $this->group->id, 'name' => 'Made-up orchard']);
    $live = jbPost($poster, $this->group, ['what' => 'Made-up live job', 'est_hours' => '2']);
    $dead = jbPost($poster, $this->group, ['where' => 'project:'.$project->id, 'what' => 'Made-up dead job', 'est_hours' => '5']);
    $project->completed_at = now();
    $project->save();
    $this->get('/work-hours/board'); // uses up the posting's flash message

    $this->actingAs($neighbour)->get('/work-hours/board')->assertSee('Made-up live job')->assertDontSee('Made-up dead job');
    $this->actingAs($neighbour)->get('/work-hours')->assertSee('1 job open, about 2 hours');
    $this->actingAs($neighbour)->post("/work-hours/board/{$dead->id}/take")
        ->assertSessionHasErrors(['job' => 'This job is withdrawn or no longer listed.']);

    expect($dead->refresh()->state)->toBe(JobState::Open)->and($live->refresh()->state)->toBe(JobState::Open);
});

it('shows on the claim form how many hours are left for today', function () {
    [$taker, $person] = jbResident();
    $job = jbTaken($taker, $this->group);
    Entry::factory()->create(['worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'work_date' => '2027-01-20', 'hours' => 5]);

    $this->actingAs($taker)->get('/work-hours/board')
        ->assertSee('value="2027-01-20"', false)
        ->assertSee('At most 16 hours can be claimed for one day, and 11 are left for 20 January 2027. For a longer job, ask the group to split it into smaller jobs.');
});

it('refuses a claim over the day\'s maximum, saying how many hours are left that day', function () {
    [$taker, $person] = jbResident();
    $job = jbTaken($taker, $this->group);

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '20'])
        ->assertSessionHasErrors(['hours' => 'At most 16 hours can be claimed for one day, and 16 are left for 18 January 2027. For a longer job, ask the group to split it into smaller jobs.']);

    Entry::factory()->create(['worker_contact_id' => $person->id, 'credit_contact_id' => $person->id, 'work_date' => '2027-01-18', 'hours' => 5]);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/claim", ['work_date' => '2027-01-18', 'hours' => '12'])
        ->assertSessionHasErrors(['hours' => 'At most 16 hours can be claimed for one day, and 11 are left for 18 January 2027. For a longer job, ask the group to split it into smaller jobs.']);

    expect($job->refresh()->state)->toBe(JobState::Taken)->and(Entry::query()->count())->toBe(1);
});

it('asks the board\'s reasons and the claim in pop-ups behind buttons, and reopens one that was refused', function () {
    [$taker] = jbResident(name: 'Made-up Taker');
    [$poster] = jbResident(name: 'Made-up Poster');
    $open = jbPost($poster, $this->group);
    $claimed = jbClaimed($taker, $this->group);
    $taken = jbTaken($taker, $this->group);

    $html = $this->actingAs($poster)->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"withdraw-job-{$open->id}\"")
        ->and(Str::before($html, "<dialog id=\"withdraw-job-{$open->id}\""))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"withdraw-job-{$open->id}\"", '</dialog>'))->toContain('name="reason"');
    $html = $this->actingAs($taker)->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"claim-job-{$taken->id}\"")
        ->and(Str::before($html, "<dialog id=\"claim-job-{$taken->id}\""))->not->toContain('name="work_date"')
        ->and(Str::between($html, "<dialog id=\"claim-job-{$taken->id}\"", '</dialog>'))->toContain('name="work_date"');

    $this->followingRedirects()->from('/work-hours/board')->actingAs($poster)->post("/work-hours/board/{$open->id}/withdraw", ['reason' => ' ', 'dialog' => "withdraw-job-{$open->id}"])
        ->assertOk()->assertSee("<dialog id=\"withdraw-job-{$open->id}\" data-open-on-load", false);
    $claim = $claimed->claim_entry_id;
    $this->followingRedirects()->from('/work-hours/board')->actingAs($taker)->post("/work-hours/entries/{$claim}/withdraw", ['reason' => '', 'dialog' => "take-back-{$claim}"])
        ->assertOk()->assertSee("<dialog id=\"take-back-{$claim}\" data-open-on-load", false);
    $this->followingRedirects()->from('/work-hours/board')->actingAs($taker)->post("/work-hours/board/{$taken->id}/claim", ['work_date' => '2027-01-18', 'hours' => '', 'dialog' => "claim-job-{$taken->id}"])
        ->assertOk()->assertSee("<dialog id=\"claim-job-{$taken->id}\" data-open-on-load", false);
});

it('keeps the post a job form behind a button and opens it again when a save is refused', function () {
    $this->actingAs(jbConvenor($this->group));

    $html = $this->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="post-job"')
        ->and(Str::before($html, '<dialog id="post-job"'))->not->toContain('name="what"')
        // Where to post is picked a step at a time: group, team, project (#417).
        ->and($html)->toContain('data-picker="Group|Team|Project"')
        ->and($html)->toContain('data-steps="'.e(PickerSteps::of($this->group, 'General jobs')).'"');
    $this->followingRedirects()->from('/work-hours/board')->post('/work-hours/board', ['where' => 'group:'.$this->group->id, 'what' => '', 'dialog' => 'post-job'])
        ->assertOk()->assertSee('<dialog id="post-job" data-open-on-load', false);
});

it('shows a claim photo as a thumbnail that opens in a pop-up, and a file no browser draws as a button (#452)', function () {
    [$taker] = jbResident();
    $job = jbClaimed($taker, $this->group);
    $job->forceFill(['claim_photo_path' => 'board/made-up.jpg'])->save();
    $src = '/work-hours/files/board-photo/'.$job->id;

    $html = $this->actingAs($taker)->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="job-photo-'.$job->id.'"')
        ->and(substr_count($html, '<img src="'.$src.'"'))->toBe(2);

    $job->forceFill(['claim_photo_path' => 'board/made-up.HEIC'])->save();
    $this->actingAs($taker)->get('/work-hours/board')->assertDontSee('<img src="'.$src.'"', false)->assertSee('Open the photo');
});

it('lists the jobs one took at the top of the board, the done ones in a fold, above the open ones (#473)', function () {
    $me = GroupsFixture::resident();
    $make = function (string $name, array $more = []): BoardJob {
        return BoardJob::factory()->create($more + ['task_id' => Task::factory()->create(['is_board' => true, 'name' => $name])->id]);
    };
    $taken = $make('Made-up fence repair', ['state' => JobState::Taken, 'taken_by_contact_id' => $me->id]);
    $make('Made-up gate painting', ['state' => JobState::Done, 'taken_by_contact_id' => $me->id]);
    $make('Made-up job of another', ['state' => JobState::Taken, 'taken_by_contact_id' => GroupsFixture::resident()->id]);
    $make('Made-up open job');

    $this->actingAs($me)->get('/work-hours/board')->assertOk()
        ->assertSeeInOrder(['My jobs', 'Made-up fence repair', "claim-job-{$taken->id}", 'Give it back', "Jobs you've done", '1 job', 'Made-up gate painting', 'Open jobs', 'Post a job', 'Made-up open job'])
        ->assertDontSee('Made-up job of another');
    $this->get('/work-hours/board/mine')->assertRedirect('/work-hours/board');

    // Someone without a job is told where to find one; who cannot take any sees no such section.
    $this->actingAs(GroupsFixture::resident())->get('/work-hours/board')->assertSee('Take one from the open jobs below')->assertDontSee("Jobs you've done");
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/work-hours/board')->assertOk()->assertDontSee('My jobs');
});
