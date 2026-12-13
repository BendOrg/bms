<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;

uses(RefreshDatabase::class);

it('writes one audit entry when a contact is created', function () {
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Neighbour']);

    $entry = AuditEntry::where('subject_type', Contact::class)->sole();
    expect($entry->module)->toBe('core')
        ->and($entry->action)->toBe('create')
        ->and($entry->subject_id)->toBe($person->id)
        ->and($person->name)->toBe('Made-up Neighbour');
});

it('audits a birth date change as set, never the date', function () {
    $person = Contact::factory()->create(['birth_date' => null]);
    $this->travel(1)->minutes();
    $person->update(['birth_date' => '1980-04-05']);

    $entry = AuditEntry::where('action', 'update')->sole();
    expect($entry->before_values)->toBe(['birth_date' => null])
        ->and($entry->after_values)->toBe(['birth_date' => 'set']);

    $values = json_encode([$entry->before_values, $entry->after_values]);
    expect($values)->not->toContain('1980')->not->toContain('04-05');
});

it('refuses to delete a person', function () {
    Contact::factory()->create()->delete();
})->throws(LogicException::class);

it('hides a withdrawn person from current', function () {
    $keep = Contact::factory()->create();
    $gone = Contact::factory()->create();

    $gone->withdraw('Typed twice');

    expect(Contact::current()->pluck('id')->all())->toBe([$keep->id]);
});

it('links a contact to a carer', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->child($carer)->create();

    expect($child->carers()->pluck('id')->all())->toBe([$carer->id])
        ->and($carer->caredFor()->pluck('id')->all())->toBe([$child->id])
        ->and($child->birth_date->age)->toBeLessThan(18)
        ->and($child->access_level)->toBe(AccessLevel::None);
});

it('lists only current memberships and labels groups with their parent', function () {
    $parent = Group::factory()->create(['kind' => 'focus_group', 'name' => 'Gardens']);
    $child = Group::factory()->create(['kind' => 'team', 'name' => 'Compost', 'parent_id' => $parent->id]);
    $person = Contact::factory()->create();

    $kept = GroupMembership::create(['contact_id' => $person->id, 'group_id' => $parent->id]);
    $left = GroupMembership::create(['contact_id' => $person->id, 'group_id' => $child->id, 'group_role' => 'convenor']);
    $left->withdraw('Left the group');

    expect($child->label())->toBe('Gardens › Compost')
        ->and($parent->label())->toBe('Gardens')
        ->and($kept->fresh()->group_role)->toBe('member')
        ->and($person->memberships->pluck('id')->all())->toBe([$kept->id]);
});
