<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Tasks\OwnTasks;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

/* The tasks one has recorded hours on: starred, and listed at the top of Task lists (#472). */

const OWNT_STAR = 'You have worked on this: ';

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->team = GroupsFixture::team('Made-up weeders', GroupsFixture::focusGroup('Made-up land'));
    $this->project = Project::factory()->create(['group_id' => $this->team->id, 'name' => 'Ivy']);
    $this->me = GroupsFixture::resident();
});

function owntEntry(Task $task, Contact $worker, string $day = '2027-01-01', array $more = []): Entry
{
    return Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $worker->id, 'work_date' => $day] + $more);
}

it('stars a task one has worked on, here and on the group\'s page, and lists it at the top with its button', function () {
    $mine = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Working bee']);
    Task::factory()->create(['project_id' => $this->project->id, 'name' => 'Mulching']);
    owntEntry($mine, $this->me);

    $html = $this->actingAs($this->me)->get('/work-hours/tasks')->assertOk()
        ->assertSeeInOrder(["Tasks you've worked on", '1 open task', 'Made-up land › Made-up weeders › Ivy', 'Working bee', "record?task={$mine->id}", 'id="group-'], false)->getContent();
    expect(substr_count($html, OWNT_STAR))->toBe(1)->and($html)->toMatch('/'.OWNT_STAR.'<\/span><span[^>]*>Working bee/')
        ->toMatch('/<details[^>]*\sopen[^>]*id="own-tasks"/');

    $page = $this->get("/groups/{$this->team->id}")->assertOk()->getContent();
    expect(substr_count($page, OWNT_STAR))->toBe(1)->and($page)->not->toContain("Tasks you've worked on");
});

it('goes by the hours one worked, not those of others, typed in for others, or withdrawn', function () {
    [$others, $typed, $gone] = Task::factory()->count(3)->create(['project_id' => $this->project->id])->all();
    $other = GroupsFixture::resident();
    owntEntry($others, $other);
    owntEntry($typed, $other, more: ['entered_by' => $this->me->id]);
    owntEntry($gone, $this->me)->withdraw('Made-up slip');

    $this->actingAs($this->me)->get('/work-hours/tasks')->assertOk()->assertDontSee("Tasks you've worked on")->assertDontSee(OWNT_STAR);
});

it('leaves out what takes no more hours, and puts the task last worked on first', function () {
    $old = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'A, long ago']);
    $new = Task::factory()->create(['project_id' => $this->project->id, 'name' => 'B, lately']);
    $closed = Task::factory()->closed()->create(['project_id' => $this->project->id]);
    $done = Task::factory()->create(['project_id' => Project::factory()->create(['group_id' => $this->team->id, 'completed_at' => now()])->id]);
    foreach ([[$old, '2026-08-01'], [$new, '2026-08-02'], [$new, '2026-12-20'], [$closed, '2026-12-21'], [$done, '2026-12-22']] as [$task, $day]) {
        owntEntry($task, $this->me, $day);
    }

    expect(OwnTasks::open($this->me)->map(fn (Task $task) => [$task->id, $task->getAttribute('last_worked')->toDateString()])->all())
        ->toBe([[$new->id, '2026-12-20'], [$old->id, '2026-08-01']]);
});

it('keeps the star on a row that is swapped after closing the task', function () {
    $convenor = GroupsFixture::convenor($this->team);
    $task = Task::factory()->create(['project_id' => $this->project->id]);
    owntEntry($task, $convenor);

    $this->actingAs($convenor)->withHeader('HX-Request', 'true')->post("/work-hours/tasks/{$task->id}/close")->assertOk()->assertSee(OWNT_STAR);
});
