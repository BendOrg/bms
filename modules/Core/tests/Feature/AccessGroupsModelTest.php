<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Tests\Support\AbilityFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    AbilityFixture::register();
    $this->admin = Contact::factory()->inNoGroup()->create();
    $this->group = AccessGroup::factory()->create(['name' => 'Finance Team']);
});

it('ticks an ability and writes one audit entry naming group and ability', function () {
    $this->group->tick('view-audit', $this->admin);

    expect($this->group->abilities()->pluck('ability')->all())->toBe(['view-audit']);
    $entry = AuditEntry::query()->where('subject_type', AccessGroupAbility::class)->sole();
    expect($entry->text())->toBe("Finance Team was given 'View audit' by {$this->admin->name}.");
});

it('says by BMS when BMS itself ticks', function () {
    $this->group->tick('view-audit', null);
    expect(AuditEntry::query()->where('subject_type', AccessGroupAbility::class)->sole()->summary)->toEndWith('by BMS.');
});

it('refuses a duplicate current tick', function () {
    $this->group->tick('view-audit', $this->admin);
    $this->group->tick('view-audit', $this->admin);
})->throws(DomainException::class);

it('withdraws a tick and keeps the row and the reason', function () {
    $this->group->tick('view-audit', $this->admin);
    $this->group->untick('view-audit', $this->admin, 'No longer needed');

    expect($this->group->abilities()->count())->toBe(0);
    $row = AccessGroupAbility::query()->sole();
    expect($row->withdrawn_at)->not->toBeNull()->and($row->withdrawal_reason)->toBe('No longer needed');
    // and it may be ticked again
    $this->group->tick('view-audit', $this->admin);
    expect($this->group->abilities()->count())->toBe(1);
});

it('refuses a duplicate current member and takes a person back after removal', function () {
    $person = Contact::factory()->inNoGroup()->create();
    $this->group->addMember($person, $this->admin);
    expect(fn () => $this->group->addMember($person, $this->admin))->toThrow(DomainException::class);

    $this->group->removeMember($person, $this->admin, 'Left the team');
    expect($this->group->members()->count())->toBe(0);
    $this->group->addMember($person, $this->admin);
    expect($this->group->members()->count())->toBe(1);
});

it('never edits or deletes a group', function () {
    expect(fn () => $this->group->update(['name' => 'Other']))->toThrow(LogicException::class)
        ->and(fn () => $this->group->delete())->toThrow(LogicException::class);
});

it('refuses an object rule and an unknown ability', function () {
    expect(fn () => $this->group->tick('see-person', $this->admin))->toThrow(DomainException::class)
        ->and(fn () => $this->group->tick('no-such-thing', $this->admin))->toThrow(DomainException::class);
});

it('names group, ability and person when something is withdrawn', function () {
    $person = Contact::factory()->inNoGroup()->create();
    $this->group->tick('view-audit', $this->admin);
    $this->group->addMember($person, $this->admin);

    $this->group->untick('view-audit', $this->admin, 'No longer needed');
    $this->group->removeMember($person, $this->admin, 'Left the team');
    $this->group->withdraw('Wound up');

    $summaries = AuditEntry::query()->where('action', 'withdraw')->orderBy('id')->get()->map->text()->all();
    expect($summaries)->toBe([
        "Finance Team lost 'View audit' by {$this->admin->name}: No longer needed",
        "{$person->name} was removed from Finance Team by {$this->admin->name}: Left the team",
        'Access group Finance Team was withdrawn: Wound up',
    ]);
});

it('locks the group before it checks for a duplicate, so a double submit makes one row', function () {
    $person = Contact::factory()->inNoGroup()->create();
    // Two copies of the group, as two requests would load it.
    $first = AccessGroup::query()->findOrFail($this->group->id);
    $second = AccessGroup::query()->findOrFail($this->group->id);

    DB::enableQueryLog();
    $first->tick('view-audit', $this->admin);
    $first->addMember($person, $this->admin);
    $locks = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql) => str_contains($sql, 'from `access_groups`') && str_contains($sql, 'for update'));
    expect($locks)->toHaveCount(2);

    expect(fn () => $second->tick('view-audit', $this->admin))->toThrow(DomainException::class)
        ->and(fn () => $second->addMember($person, $this->admin))->toThrow(DomainException::class);
    expect(AccessGroupAbility::query()->where('ability', 'view-audit')->count())->toBe(1)
        ->and($this->group->members()->count())->toBe(1);
});
