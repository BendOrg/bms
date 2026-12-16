<?php

use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;

it('names a contact being created in the entry that records the creation', function () {
    $c = Contact::factory()->withoutLogin()->create(['first_name' => 'Zebedee', 'last_name' => 'Quux']);

    $entry = AuditTrail::record('core', 'test', "{$c->auditRef()} was welcomed", $c);

    expect($entry->text())->toBe('Zebedee Quux was welcomed');

    // Inside its own created event a contact has no original values yet, only its attributes.
    $new = new Contact(['first_name' => 'Newly', 'last_name' => 'Made']);
    $new->id = $c->id + 1000;
    $entry = AuditTrail::record('core', 'test', "{$new->auditRef()} was created", $new);

    expect($entry->text())->toBe('Newly Made was created');
});

it('does not read a contact token with more than nineteen digits', function () {
    $entry = AuditTrail::record('core', 'test', 'Odd {contact:99999999999999999999} token');

    expect($entry->summary)->toBe('Odd (contact:99999999999999999999) token');
});

it('gives an email typed at log-in to the contact whose log-in it is, even when their email differs', function () {
    $c = Contact::factory()->create(['email' => 'plain@example.test']);
    DB::table('contacts')->where('id', $c->id)->update(['email' => 'other@example.test']);

    expect(AuditTrail::emailSlot('other@example.test')['email']['contact'])->toBe($c->id)
        ->and(AuditTrail::emailSlot('whoever@example.test')['email']['contact'])->toBeNull()
        ->and(AuditTrail::emailSlot('x@example.test', $c->id)['email']['contact'])->toBe($c->id);
});
