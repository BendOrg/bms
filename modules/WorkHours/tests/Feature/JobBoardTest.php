<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;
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
use Tests\Support\RecordForm;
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

/** @param array<string, mixed> $over */
function jbRecord(Contact $by, BoardJob $job, array $over = [], array $form = []): TestResponse
{
    return test()->actingAs($by)->post('/work-hours/record', RecordForm::line($over + ['task_id' => 'job:'.$job->task_id, 'work_date' => '2027-01-18', 'hours' => '3', 'note' => 'All clear']) + $form);
}

function jbCompleted(Contact $taker, Group $group, string $hours = '3'): BoardJob
{
    $job = jbTaken($taker, $group);
    jbRecord($taker, $job, ['hours' => $hours], ['job_completed' => '1'])->assertSessionHasNoErrors();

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

it('takes hours on a job on as many days as the person works on it, and keeps it theirs (#476)', function () {
    [$taker, $person] = jbResident(name: 'Made-up Taker');
    $job = jbTaken($taker, $this->group);

    jbRecord($taker, $job, ['work_date' => '2027-01-16', 'hours' => '1'])->assertSessionHasNoErrors()->assertSessionHas('status', 'Recorded 1 hours on 16 January 2027.');
    jbRecord($taker, $job, ['work_date' => '2027-01-18', 'hours' => '0.5'])->assertSessionHasNoErrors();

    expect($job->refresh()->state)->toBe(JobState::Taken)->and($job->finished_on)->toBeNull()
        ->and(Entry::query()->where('worker_contact_id', $person->id)->where('task_id', $job->task_id)->count())->toBe(2)
        // A job is a favour to the group: it makes nobody a member.
        ->and(GroupMembership::query()->where('contact_id', $person->id)->exists())->toBeFalse();
    $this->get('/work-hours/board')->assertOk()->assertSee('1.5 of 2')->assertSee('recorded so far')->assertSee("/work-hours/record?task={$job->task_id}", false);
    $this->get('/work-hours')->assertOk()->assertSee('1.5 of 20');
});

it('completes the job with the last hours: finished on the last day worked, its task closed, off the board (#476)', function () {
    $convenor = jbConvenor($this->group);
    [$taker, $person] = jbResident(name: 'Made-up Taker');
    $job = jbTaken($taker, $this->group);
    jbRecord($taker, $job, ['work_date' => '2027-01-19', 'hours' => '1'])->assertSessionHasNoErrors();

    $form = RecordForm::line(['task_id' => 'job:'.$job->task_id, 'work_date' => '2027-01-15', 'hours' => '1']);
    $form['lines'][] = ['work_date' => '2027-01-17', 'hours' => '0.25'];
    $this->actingAs($taker)->post('/work-hours/record', $form + ['job_completed' => '1'])->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Recorded 1.25 hours in 2 lines. The job "Made-up gutter clearing" is completed.');

    $task = $job->refresh()->task;
    expect($job->state)->toBe(JobState::Done)->and($job->finished_on->toDateString())->toBe('2027-01-19')
        ->and($task->status)->toBe(TaskStatus::Closed)->and((int) $task->closed_by)->toBe($person->id);
    $this->get('/work-hours/board')->assertSee('finished on 19 Jan 2027')->assertSee('Over estimate');
    Mail::assertNothingOutgoing();
    $this->actingAs($convenor)->get('/work-hours/board')->assertOk()->assertDontSee('Made-up gutter clearing');

    // Completed, so it takes no more hours.
    jbRecord($taker, $job)->assertSessionHasErrors(['task_id' => 'This job is completed, so it takes no new hours. Reopen it on the job board first.']);
});

it('saves nothing when one of the last lines is refused, and the job stays open', function () {
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);

    jbRecord($taker, $job, ['hours' => '17'], ['job_completed' => '1'])->assertSessionHasErrors('lines.0.hours');

    expect(Entry::query()->count())->toBe(0)->and($job->refresh()->state)->toBe(JobState::Taken);
    // The form comes back with the job picked and the box ticked.
    $this->followingRedirects()->from('/work-hours/record')->post('/work-hours/record', RecordForm::line(['task_id' => 'job:'.$job->task_id, 'work_date' => '2027-01-18', 'hours' => '17']) + ['job_completed' => '1'])
        ->assertOk()->assertSee('data-picker-value="job:'.$job->task_id.'"', false)->assertSeeInOrder(['name="job_completed"', 'checked'], false);
});

it('marks a job completed from the board: on the last day with hours, or today when it has none', function () {
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);
    jbRecord($taker, $job, ['work_date' => '2027-01-12'])->assertSessionHasNoErrors();
    $this->post("/work-hours/board/{$job->id}/complete")->assertRedirect('/work-hours/board')->assertSessionHasNoErrors();
    expect($job->refresh()->finished_on->toDateString())->toBe('2027-01-12');

    $none = jbTaken($taker, $this->group);
    [$other] = jbResident();
    $this->actingAs($other)->post("/work-hours/board/{$none->id}/complete")->assertForbidden();
    $this->actingAs($taker)->post("/work-hours/board/{$none->id}/complete")->assertSessionHasNoErrors();
    expect($none->refresh()->finished_on->toDateString())->toBe('2027-01-20');
    $this->post("/work-hours/board/{$none->id}/complete")->assertSessionHasErrors('job');
});

it('keeps the hours when a job is given back midway, and only the next person records on it then', function () {
    [$first, $firstPerson] = jbResident();
    [$next] = jbResident();
    $job = jbTaken($first, $this->group);
    jbRecord($first, $job, ['hours' => '1.5'])->assertSessionHasNoErrors();
    $this->post("/work-hours/board/{$job->id}/give-back")->assertSessionHasNoErrors();

    $this->actingAs($next)->get('/work-hours/board')->assertSee('1.5 done so far');
    jbRecord($first, $job)->assertSessionHasErrors(['task_id' => 'Only the person who took this job records hours on it. Take it on the job board first.']);
    $this->actingAs($next)->post("/work-hours/board/{$job->id}/take")->assertSessionHasNoErrors();
    jbRecord($first, $job)->assertSessionHasErrors('task_id');
    jbRecord($next, $job, ['hours' => '0.5'], ['job_completed' => '1'])->assertSessionHasNoErrors();

    expect($job->refresh()->state)->toBe(JobState::Done)
        ->and(Entry::query()->where('worker_contact_id', $firstPerson->id)->whereNull('withdrawn_at')->sole()->hours)->toBe(1.5);
    $this->get('/work-hours/board')->assertSee('2 of 2');
});

it('reopens a job completed by mistake: for the person who did it and the convenor, with its hours (#476)', function () {
    $convenor = jbConvenor($this->group);
    [$taker, $person] = jbResident();
    [$other] = jbResident();
    $job = jbCompleted($taker, $this->group);
    $url = "/work-hours/board/{$job->id}/reopen";

    $this->actingAs($taker)->get('/work-hours/board')->assertSee('data-dialog-open="reopen-job-'.$job->id.'"', false);
    $this->actingAs($other)->post($url)->assertForbidden();
    $this->actingAs($taker)->post($url)->assertRedirect('/work-hours/board')->assertSessionHas('status', 'The job "Made-up gutter clearing" is open again and yours again. Its hours stay.');
    expect($job->refresh()->state)->toBe(JobState::Taken)->and($job->finished_on)->toBeNull()->and((int) $job->taken_by_contact_id)->toBe($person->id)
        ->and($job->task->status)->toBe(TaskStatus::Listed)->and(Entry::query()->whereNull('withdrawn_at')->count())->toBe(1);
    $this->post($url)->assertSessionHasErrors('job');

    $this->post("/work-hours/board/{$job->id}/complete")->assertSessionHasNoErrors();
    $this->actingAs($convenor)->get('/work-hours/tasks/closed')->assertOk()->assertSee('Made-up gutter clearing')->assertSee('action="'.$url.'"', false);
    $this->post($url, ['back' => 'closed'])->assertRedirect('/work-hours/tasks/closed')->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Taken);

    // Whoever did it has left Bend: the job goes back on the board.
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/complete")->assertSessionHasNoErrors();
    $person->forceFill(['withdrawn_at' => now(), 'withdrawal_reason' => 'Made-up'])->save();
    $this->actingAs($convenor)->post($url)->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Open)->and($job->taken_by_contact_id)->toBeNull();
});

it('takes the hours of the person who took the job only, whoever types them in', function () {
    [$taker, $person] = jbResident();
    $officer = jbResident('finance-team')[0];
    $job = jbTaken($taker, $this->group);

    jbRecord($officer, $job)->assertSessionHasErrors('task_id');
    jbRecord($officer, $job, ['worker_contact_id' => $person->id])->assertSessionHasNoErrors();
    expect(Entry::query()->sole()->worker_contact_id)->toBe($person->id);

    $own = jbTaken($officer, $this->group);
    jbRecord($officer, $own, ['worker_contact_id' => $person->id])->assertSessionHasErrors(['lines.0.worker_contact_id' => 'You took this job, so only your own hours go on it.']);
});

it('says nothing about a tick on an ordinary task', function () {
    [$taker] = jbResident();
    $task = Task::factory()->approved()->create(['project_id' => Project::factory()->create(['group_id' => $this->group->id])->id]);

    $this->actingAs($taker)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2027-01-18', 'hours' => '1']) + ['job_completed' => '1'])->assertSessionHasNoErrors();
    expect($task->refresh()->status)->toBe(TaskStatus::Listed);
});

it('marks a job over its estimate, not one at or under it or without one', function () {
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);
    jbRecord($taker, $job, ['hours' => '2'])->assertSessionHasNoErrors();
    $this->get('/work-hours/board')->assertDontSee('Over estimate');

    jbRecord($taker, $job, ['hours' => '0.25', 'work_date' => '2027-01-19'])->assertSessionHasNoErrors();
    $this->get('/work-hours/board')->assertSee('Over estimate');

    $job->refresh()->forceFill(['est_hours' => null])->save();
    $this->get('/work-hours/board')->assertDontSee('Over estimate')->assertSee('2.25');
});

it('keeps a photo of the finished job on the private disk, for the group\'s members, officers and the person who did it only', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);

    jbRecord($taker, $job, form: ['photo' => UploadedFile::fake()->image('a.png', 300, 300)])->assertSessionHasErrors('photo');
    jbRecord($taker, $job, form: ['job_completed' => '1', 'photo' => UploadedFile::fake()->image('Jane gutters.png', 300, 300)])->assertSessionHasNoErrors();
    $path = $job->refresh()->claim_photo_path;

    expect($path)->not->toBeNull()->and($path)->not->toContain('Jane')->and(Storage::disk('local')->exists($path))->toBeTrue();

    foreach ([$convenor, $taker, Contact::factory()->inGroup('finance-team')->create(), Contact::factory()->inGroup('bookkeepers')->create()] as $viewer) {
        $this->actingAs($viewer)->get('/work-hours/files/board-photo/'.$job->id)->assertOk()->assertHeader('Content-Type', 'image/png');
    }
    [$other] = jbResident();
    $this->actingAs($other)->get('/work-hours/files/board-photo/'.$job->id)->assertForbidden();
    $this->actingAs($other)->get('/work-hours/files/board-photo/999999')->assertForbidden();

    // Reopened, it is not finished, so its photo goes.
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/reopen")->assertSessionHasNoErrors();
    expect($job->refresh()->claim_photo_path)->toBeNull()->and(Storage::disk('local')->exists($path))->toBeFalse();
});

it('refuses a photo that is not an image of up to 5 MB, and keeps none when the completing is refused', function (UploadedFile $file) {
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);

    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/complete", ['photo' => $file])->assertSessionHasErrors('photo');
    jbRecord($taker, $job, form: ['job_completed' => '1', 'photo' => $file])->assertSessionHasErrors('photo');
    jbRecord($taker, $job, ['hours' => '17'], ['job_completed' => '1', 'photo' => UploadedFile::fake()->image('ok.png')])->assertSessionHasErrors('lines.0.hours');
    expect(Entry::query()->count())->toBe(0)->and($job->refresh()->state)->toBe(JobState::Taken)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'too big' => fn () => UploadedFile::fake()->create('job.png', 5121, 'image/png'),
    'svg' => fn () => UploadedFile::fake()->create('job.svg', 10, 'image/svg+xml'),
]);

it('treats hours on a job like any others: their person edits or withdraws them, and the job stays as it is', function () {
    [$taker] = jbResident();
    $job = jbCompleted($taker, $this->group);
    $entry = Entry::query()->sole();

    $this->actingAs($taker)->get('/work-hours/record')->assertOk()->assertSee('data-dialog-open="correct-entry-'.$entry->id.'"', false);
    $this->post("/work-hours/entries/{$entry->id}/correct", ['work_date' => '2027-01-17', 'hours' => '2', 'back' => 'record'])->assertSessionHasNoErrors();
    $new = Entry::query()->whereNull('withdrawn_at')->sole();
    expect($new->task_id)->toBe($job->task_id)->and(GroupMembership::query()->where('contact_id', $taker->id)->exists())->toBeFalse();

    $this->post("/work-hours/entries/{$new->id}/withdraw", ['reason' => 'Wrong day'])->assertSessionHasNoErrors();
    expect($job->refresh()->state)->toBe(JobState::Done);
    $this->get('/work-hours')->assertSee('0 of 20');
});

it('lets only an officer withdraw hours on a job once their date can no longer be recorded', function () {
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    [$taker] = jbResident();
    jbCompleted($taker, $this->group);
    $entry = Entry::query()->sole();
    $url = '/work-hours/entries/'.$entry->id.'/withdraw';
    $this->travelTo(CarbonImmutable::parse('2027-09-20 10:00'));

    $this->actingAs($taker)->post($url, ['reason' => 'Too late'])->assertForbidden();
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post($url, ['reason' => 'Made-up correction'])->assertSessionHasNoErrors();
    expect($entry->refresh()->withdrawn_at)->not->toBeNull();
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
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/complete");
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/reopen");
    $counts[] = jbAudited($job);
    $this->actingAs($taker)->post("/work-hours/board/{$job->id}/complete");
    $counts[] = jbAudited($job);

    expect($job->refresh()->state)->toBe(JobState::Done);
    for ($i = 1; $i < count($counts); $i++) {
        expect($counts[$i])->toBeGreaterThan($counts[$i - 1]);
    }
});

it('offers a job in the record form to the person who took it only, and the task review refuses it', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbTaken($taker, $this->group);
    Task::factory()->approved()->create(['name' => 'Made-up ordinary task', 'project_id' => $job->task->project_id]);

    $this->actingAs($convenor)->get('/work-hours/record')->assertOk()->assertSee('Made-up ordinary task')->assertDontSee('Made-up gutter clearing')->assertDontSee('Job completed')
        // The task is picked a step at a time, a new one under its project (#417).
        ->assertSee('data-picker="Group|Team|Project|Task"', false);
    $this->actingAs($taker)->get('/work-hours/record?task='.$job->task_id)->assertOk()->assertSee('Made-up gutter clearing (your job)')
        ->assertSee('data-picker-value="job:'.$job->task_id.'"', false)->assertSee('data-reveal-prefix="job:"', false)->assertSee('Job completed');

    foreach (['decline' => ['note' => 'No'], 'close' => []] as $step => $body) {
        $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->post("/work-hours/tasks/{$job->task_id}/{$step}", $body)->assertSessionHasErrors('task');
    }
    expect($job->task->refresh()->status)->toBe(TaskStatus::Listed);
});

it('links to the job board from My hours', function () {
    [$user] = jbResident();

    $this->actingAs($user)->get('/work-hours')->assertOk()->assertSee('href="/work-hours/board"', false);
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

it('lets a convenor withdraw a taken job, which leaves My jobs and takes no hours', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident(name: 'Made-up Taker');
    $job = jbTaken($taker, $this->group);

    $this->actingAs($convenor)->post("/work-hours/board/{$job->id}/withdraw", ['reason' => 'Made-up: no longer needed'])->assertSessionHasNoErrors();

    expect($job->refresh()->state)->toBe(JobState::Withdrawn)->and($job->task->withdrawn_at)->not->toBeNull();
    $this->actingAs($taker)->get('/work-hours/board')->assertDontSee('Made-up gutter clearing');
    jbRecord($taker, $job)->assertSessionHasErrors('task_id');
    $this->post("/work-hours/board/{$job->id}/complete")->assertSessionHasErrors('job');
    expect(Entry::query()->count())->toBe(0);
});

it('refuses to withdraw a done job', function () {
    $convenor = jbConvenor($this->group);
    [$taker] = jbResident();
    $job = jbCompleted($taker, $this->group);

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

it('asks the board\'s reasons and the completing in pop-ups behind buttons, and reopens one that was refused', function () {
    [$taker] = jbResident(name: 'Made-up Taker');
    [$poster] = jbResident(name: 'Made-up Poster');
    $open = jbPost($poster, $this->group);
    $taken = jbTaken($taker, $this->group);

    $html = $this->actingAs($poster)->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"withdraw-job-{$open->id}\"")
        ->and(Str::before($html, "<dialog id=\"withdraw-job-{$open->id}\""))->not->toContain('name="reason"')
        ->and(Str::between($html, "<dialog id=\"withdraw-job-{$open->id}\"", '</dialog>'))->toContain('name="reason"');
    $this->followingRedirects()->from('/work-hours/board')->post("/work-hours/board/{$open->id}/withdraw", ['reason' => ' ', 'dialog' => "withdraw-job-{$open->id}"])
        ->assertOk()->assertSee("<dialog id=\"withdraw-job-{$open->id}\" data-open-on-load", false);

    $html = $this->actingAs($taker)->get('/work-hours/board')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"complete-job-{$taken->id}\"")
        ->and(Str::between($html, "<dialog id=\"complete-job-{$taken->id}\"", '</dialog>'))->toContain('name="photo"');
    $this->followingRedirects()->from('/work-hours/board')->post("/work-hours/board/{$taken->id}/complete", ['photo' => UploadedFile::fake()->create('a.svg', 10, 'image/svg+xml'), 'dialog' => "complete-job-{$taken->id}"])
        ->assertOk()->assertSee("<dialog id=\"complete-job-{$taken->id}\" data-open-on-load", false);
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

it('shows a job\'s photo as a thumbnail that opens in a pop-up, and a file no browser draws as a button (#452)', function () {
    [$taker] = jbResident();
    $job = jbCompleted($taker, $this->group);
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
        ->assertSeeInOrder(['My jobs', 'Made-up fence repair', "complete-job-{$taken->id}", 'Give it back', "Jobs you've done", '1 job', 'Made-up gate painting', 'Open jobs', 'Post a job', 'Made-up open job'])
        ->assertDontSee('Made-up job of another');
    $this->get('/work-hours/board/mine')->assertRedirect('/work-hours/board');

    // Someone without a job is told where to find one; who cannot take any sees no such section.
    $this->actingAs(GroupsFixture::resident())->get('/work-hours/board')->assertSee('Take one from the open jobs below')->assertDontSee("Jobs you've done");
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/work-hours/board')->assertOk()->assertDontSee('My jobs');
});
