<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\Group;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Mail\TaskAdded;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

it('lets a resident record their own hours but not edit the register', function () {
    $resident = Contact::factory()->inGroup('residents')->create();

    expect(Gate::forUser($resident)->allows('record-own-hours'))->toBeTrue()
        ->and(Gate::forUser($resident)->allows('edit-register'))->toBeFalse();
});

it('lets a user in no group sign in and read My details, but not save them', function () {
    $user = Contact::factory()->inNoGroup()->create(['password' => 'a-made-up-password-1']);

    $this->post('/login', ['email' => $user->email, 'password' => 'a-made-up-password-1'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);

    $this->get('/me')->assertOk()->assertSee($user->first_name);
    $this->patch('/me', ['first_name' => 'Changed'])->assertForbidden();
    expect($user->fresh()->first_name)->not->toBe('Changed');
});

it('refuses an auditor every ability that changes something', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $changes = collect(app(AbilityRegistry::class)->tickable())->filter(fn ($a) => $a->changes);
    expect($changes)->not->toBeEmpty();
    foreach ($changes as $ability) {
        expect(Gate::forUser($auditor)->allows($ability->key))->toBeFalse("The auditor may {$ability->key}");
    }
});

it('lets a system admin in no group pass tickable checks, but not object rules on records that fail them', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    expect(app(Access::class)->abilitiesOf($admin))->toBe([])
        ->and(Gate::forUser($admin)->allows('edit-register'))->toBeTrue();

    $withdrawn = Entry::factory()->create(['entered_by' => $admin->id]);
    $withdrawn->withdraw('Made-up mistake');
    expect(Gate::forUser($admin)->allows('withdraw-entry', $withdrawn->fresh()))->toBeFalse();

    $job = BoardJob::factory()->create(['state' => 'claimed', 'taken_by_contact_id' => $admin->id]);
    expect(Gate::forUser($admin)->allows('check-board-job', $job))->toBeFalse();
});

it('refuses even a system admin the abilities of a switched-off module', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $group = Group::factory()->create();
    expect(Gate::forUser($admin)->allows('record-own-hours'))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('manage-group-tasks', $group))->toBeTrue();

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');

    expect(Gate::forUser($admin)->allows('record-own-hours'))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('manage-group-tasks', $group))->toBeFalse();
});

it('takes every ability away from a withdrawn contact, at once', function () {
    $person = Contact::factory()->inGroup('finance-team', 'bookkeepers')->create();
    expect(app(Access::class)->abilitiesOf($person))->not->toBeEmpty();

    $person->withdraw('Made-up duplicate');

    expect(app(Access::class)->abilitiesOf($person))->toBe([])
        ->and(Gate::forUser($person)->allows('view-audit'))->toBeFalse()
        ->and($person->fresh()->hasLogin())->toBeFalse()
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0)
        ->and(AccessGroupMember::query()->where('contact_id', $person->id)->count())->toBe(2);
});

it('takes every ability away from someone the leavers job makes a leaving user', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.leaving_grace_days' => '7'], '2026-01-01');
    $person = Contact::factory()->inGroup('residents', 'convenors')->create();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2027-02-15']);
    expect(app(Access::class)->abilitiesOf($person))->toContain('record-own-hours');

    $this->artisan('register:leavers')->assertExitCode(0);

    expect($person->fresh()->isLeavingUser())->toBeTrue()
        ->and(app(Access::class)->abilitiesOf($person))->toBe([])
        ->and(Gate::forUser($person->fresh())->allows('record-own-hours'))->toBeFalse()
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0);
});

it('emails task reviews to holders of receive-task-review-emails only', function () {
    Mail::fake();
    $admin = Contact::factory()->inGroup('admin-team')->create();
    $finance = Contact::factory()->inGroup('finance-team')->create();
    $systemAdmin = Contact::factory()->systemAdmin()->create();
    $adder = Contact::factory()->inGroup('residents')->create();
    $project = Project::factory()->create();

    expect(app(Access::class)->holders('receive-task-review-emails')->pluck('id')->all())->toBe([$admin->id]);

    $this->actingAs($adder)->post("/work-hours/projects/{$project->id}/tasks", ['name' => 'Made-up orphan task']);

    expect(Task::query()->where('name', 'Made-up orphan task')->exists())->toBeTrue();
    Mail::assertSent(TaskAdded::class, 1);
    Mail::assertSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($admin->email));
    Mail::assertNotSent(TaskAdded::class, fn (TaskAdded $m) => $m->hasTo($finance->email) || $m->hasTo($systemAdmin->email));
});
