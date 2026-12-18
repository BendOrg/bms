<?php

use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

it('writes one audit entry when a contact is created', function () {
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Neighbour']);

    $entry = AuditEntry::where('subject_type', Contact::class)->sole();
    expect($entry->module)->toBe('core')
        ->and($entry->action)->toBe('create')
        ->and($entry->subject_id)->toBe($person->id)
        ->and($person->name)->toBe('Made-up Neighbour');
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
        ->and($child->login)->toBe(LoginKind::None);
});
