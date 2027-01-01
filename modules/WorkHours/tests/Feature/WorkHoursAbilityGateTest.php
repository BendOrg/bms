<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\Access;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Groups\Models\Group;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Project;
use Tests\Support\PolicyFixture;

// Core's access rules applied to Work hours' abilities and records (#142: moved from Core's AbilityGateTest and LoginKindTest).

it('lets a system admin in no group pass tickable checks, but not object rules on records that fail them', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    expect(app(Access::class)->abilitiesOf($admin))->toBe([])
        ->and(Gate::forUser($admin)->allows('edit-register'))->toBeTrue();

    $withdrawn = Entry::factory()->create(['entered_by' => $admin->id]);
    $withdrawn->withdraw('Made-up mistake');
    expect(Gate::forUser($admin)->allows('withdraw-entry', $withdrawn->fresh()))->toBeFalse();

    $job = BoardJob::factory()->create(['state' => 'claimed', 'taken_by_contact_id' => $admin->id]);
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

it('refuses an auditor the work-hours pages that change things', function (string $method, string $uri) {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $project = Project::factory()->create();

    $this->actingAs($auditor)->call($method, str_replace('{project}', (string) $project->id, $uri))->assertForbidden();
})->with([
    'own hours' => ['POST', '/work-hours/record'],
    'the job board' => ['POST', '/work-hours/board'],
    'a task' => ['POST', '/work-hours/projects/{project}/tasks'],
]);
