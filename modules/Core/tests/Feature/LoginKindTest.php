<?php

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Project;

uses(RefreshDatabase::class);

$matrix = [
    'manage-ip-blocks' => ['finance-team', 'admin-team'],
    'switch-modules' => ['finance-team'],
    'view-audit' => ['finance-team', 'bookkeepers', 'auditors'],
    'view-modules' => ['finance-team', 'bookkeepers', 'auditors'],
];
$groups = ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'];

it('has the four kinds of log-in, with labels', function () {
    expect(array_map(fn ($k) => $k->value, LoginKind::cases()))->toBe(['none', 'user', 'system_admin', 'leaving_user'])
        ->and(array_map(fn ($k) => $k->label(), LoginKind::cases()))->toBe(['No log-in', 'User', 'System admin', 'Leaving user']);
});

it('makes a factory contact an active user', function () {
    $user = Contact::factory()->create();

    expect($user->login)->toBe(LoginKind::User)
        ->and($user->hasLogin())->toBeTrue()
        ->and($user->isSystemAdmin())->toBeFalse()
        ->and($user->isLeavingUser())->toBeFalse()
        ->and($user->active)->toBeTrue();
});

it('audits user creation without the password', function () {
    $user = Contact::factory()->inNoGroup()->create();
    $entry = AuditEntry::query()->latest('seq')->first();

    expect($entry->module)->toBe('core')
        ->and(json_encode($entry->after_values))->not->toContain('password')
        ->and(json_encode($entry->after_values))->not->toContain('remember_token');
});

it('never writes a password hash into the audit trail', function () {
    $user = Contact::factory()->create();
    $user->password = 'a-long-enough-pass';
    $user->save();
    $hash = $user->fresh()->password;

    expect($hash)->not->toBe('');
    foreach (AuditEntry::query()->get() as $entry) {
        expect(json_encode($entry->toArray()))->not->toContain($hash);
    }
});

foreach ($matrix as $gate => $allowed) {
    foreach ($groups as $group) {
        $should = in_array($group, $allowed, true);
        it("gate {$gate} ".($should ? 'allows' : 'refuses')." {$group}", function () use ($gate, $group, $should) {
            $user = Contact::factory()->inGroup($group)->create();

            expect(Gate::forUser($user)->allows($gate))->toBe($should);
        });
    }
}

it('refuses every ability to a leaving user and a contact without a log-in', function (string $state) use ($matrix) {
    $user = Contact::factory()->{$state}()->create();

    foreach (array_keys($matrix) as $gate) {
        expect(Gate::forUser($user)->allows($gate))->toBeFalse();
    }
})->with(['leavingUser', 'withoutLogin']);

it('does not make login mass assignable', function () {
    $user = Contact::factory()->create();
    // Strict models (#151) refuse the attempt outright rather than drop it.
    expect(fn () => $user->update(['login' => 'system_admin']))->toThrow(MassAssignmentException::class)
        ->and($user->fresh()->login)->toBe(LoginKind::User);
});

it('refuses an auditor the pages that change things', function (string $method, string $uri) {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $project = Project::factory()->create();

    $this->actingAs($auditor)->call($method, str_replace('{project}', (string) $project->id, $uri))->assertForbidden();
})->with([
    'my details' => ['PATCH', '/me'],
    'the welcome' => ['POST', '/me/confirm'],
    'a stay' => ['POST', '/me/stays'],
    'own hours' => ['POST', '/work-hours/record'],
    'the job board' => ['POST', '/work-hours/board'],
    'a task' => ['POST', '/work-hours/projects/{project}/tasks'],
    'a module switch' => ['POST', '/modules/workhours/switch'],
    'a contact' => ['POST', '/contacts'],
]);
