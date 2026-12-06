<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

it('writes one register audit entry when a person is created', function () {
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Neighbour']);

    $entry = AuditEntry::sole();
    expect($entry->module)->toBe('register')
        ->and($entry->action)->toBe('create')
        ->and($entry->subject_id)->toBe($person->id)
        ->and($person->name())->toBe('Made-up Neighbour');
});

it('audits a birth date change as set, never the date', function () {
    $person = Person::factory()->create(['birth_date' => null]);
    $this->travel(1)->minutes();
    $person->update(['birth_date' => '1980-04-05']);

    $entry = AuditEntry::where('action', 'update')->sole();
    expect($entry->before_values)->toBe(['birth_date' => null])
        ->and($entry->after_values)->toBe(['birth_date' => 'set']);

    $values = json_encode([$entry->before_values, $entry->after_values]);
    expect($values)->not->toContain('1980')->not->toContain('04-05');
});

it('refuses to delete a person', function () {
    Person::factory()->create()->delete();
})->throws(LogicException::class);

it('hides a withdrawn person from current', function () {
    $keep = Person::factory()->create();
    $gone = Person::factory()->create();

    $gone->withdraw('Typed twice');

    expect(Person::current()->pluck('id')->all())->toBe([$keep->id]);
});

it('links a person to a log-in and a carer', function () {
    $user = Contact::factory()->create();
    $carer = Person::factory()->create();
    $child = Person::factory()->create(['carer_person_id' => $carer->id]);
    $person = Person::factory()->create(['user_id' => $user->id, 'details_confirmed_at' => now()]);

    expect($user->person->is($person))->toBeTrue()
        ->and($person->user->is($user))->toBeTrue()
        ->and($child->carer->is($carer))->toBeTrue();
});

it('lists only current memberships and labels groups with their parent', function () {
    $parent = Group::factory()->create(['kind' => 'focus_group', 'name' => 'Gardens']);
    $child = Group::factory()->create(['kind' => 'team', 'name' => 'Compost', 'parent_id' => $parent->id]);
    $person = Person::factory()->create();

    $kept = GroupMembership::create(['person_id' => $person->id, 'group_id' => $parent->id]);
    $left = GroupMembership::create(['person_id' => $person->id, 'group_id' => $child->id, 'group_role' => 'convenor']);
    $left->withdraw('Left the group');

    expect($child->label())->toBe('Gardens › Compost')
        ->and($parent->label())->toBe('Gardens')
        ->and($kept->fresh()->group_role)->toBe('member')
        ->and($person->memberships->pluck('id')->all())->toBe([$kept->id]);
});
