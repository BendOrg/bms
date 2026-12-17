<?php

use Modules\Core\Access\Access;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Tests\Support\AbilityFixture;

beforeEach(function () {
    AbilityFixture::register();
    StarterGroups::ensureAll();
    $this->admin = Contact::factory()->inNoGroup()->create();
});

function accessGroup(string $key): AccessGroup
{
    return AccessGroup::query()->where('key', $key)->sole();
}

it('holds exactly the starter groups with their ticks', function () {
    expect(collect(StarterGroups::all())->pluck('key')->all())->toBe(
        ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'],
    );
    $expected = collect(StarterGroups::all())->firstWhere('key', 'auditors')['abilities'];
    expect(accessGroup('auditors')->abilities()->pluck('ability')->sort()->values()->all())->toBe(collect($expected)->sort()->values()->all())
        ->and($expected)->toContain('view-audit', 'view-modules', 'view-access-groups');
});

it('gives the auditors group no ability that changes things', function () {
    $changing = ['switch-modules', 'draft-policies', 'review-policies', 'manage-ip-blocks', 'manage-group-members', 'edit-my-details', 'edit-register', 'record-own-hours', 'use-board'];
    expect(array_intersect($changing, accessGroup('auditors')->abilities()->pluck('ability')->all()))->toBe([]);
});

it('does not remake a group that is there', function () {
    accessGroup('auditors')->untick('view-audit', $this->admin, 'Test');
    StarterGroups::ensureAll();
    expect(accessGroup('auditors')->abilities()->where('ability', 'view-audit')->exists())->toBeFalse();
});

it('gives a person in two groups the union and drops one on removal', function () {
    $p = Contact::factory()->inNoGroup()->create();
    accessGroup('auditors')->addMember($p, $this->admin);
    accessGroup('finance-team')->addMember($p, $this->admin);

    $abilities = app(Access::class)->abilitiesOf($p);
    expect($abilities)->toContain('draft-policies', 'view-audit', 'view-register');

    accessGroup('finance-team')->removeMember($p, $this->admin, 'Stepped down');
    $abilities = app(Access::class)->abilitiesOf($p);
    expect($abilities)->not->toContain('draft-policies')->toContain('view-audit');
});

it('gives nothing from a withdrawn group', function () {
    $p = Contact::factory()->inNoGroup()->create();
    accessGroup('finance-team')->addMember($p, $this->admin);
    expect(app(Access::class)->abilitiesOf($p))->toContain('draft-policies');

    accessGroup('finance-team')->withdraw('Wound up');
    expect(app(Access::class)->abilitiesOf($p))->toBe([])
        ->and(accessGroup('finance-team')->members()->count())->toBe(1);
});

it('lists the holders of an ability from current groups only', function () {
    $f = Contact::factory()->inNoGroup()->create();
    $a = Contact::factory()->inNoGroup()->create();
    $other = Contact::factory()->inNoGroup()->create();
    $loner = Contact::factory()->inNoGroup()->create();
    accessGroup('finance-team')->addMember($f, $this->admin);
    accessGroup('admin-team')->addMember($a, $this->admin);
    accessGroup('auditors')->addMember($other, $this->admin);

    $ids = app(Access::class)->holders('review-tasks')->pluck('id')->all();
    expect($ids)->toContain($f->id, $a->id)->not->toContain($other->id, $loner->id);

    accessGroup('admin-team')->withdraw('Gone');
    expect(app(Access::class)->holders('review-tasks')->pluck('id')->all())->not->toContain($a->id);
});
