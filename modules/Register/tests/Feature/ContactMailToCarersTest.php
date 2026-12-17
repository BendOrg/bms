<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

// Core's Contact::mailTo() reaches the carers Register links (#142: moved from Core's ContactMailToTest).

it('mails the carers of a contact with no email', function () {
    $mum = Contact::factory()->inGroup('residents')->create(['first_name' => 'Ann']);
    $dad = Contact::factory()->withoutLogin()->create(['first_name' => 'Bob']);
    $child = Contact::factory()->child($mum)->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $dad->id, 'from' => '2020-01-01']);

    expect($child->mailTo()->pluck('id')->all())->toBe([$mum->id, $dad->id]);
});

it('leaves out carers without an email, and carers whose link ended or was withdrawn', function () {
    $noEmail = Contact::factory()->withoutLogin()->create(['email' => null]);
    $ended = Contact::factory()->inGroup('residents')->create();
    $withdrawnLink = Contact::factory()->inGroup('residents')->create();
    $child = Contact::factory()->child($noEmail)->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $ended->id, 'from' => '2020-01-01', 'to' => now()->subDay()->toDateString()]);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $withdrawnLink->id, 'from' => '2020-01-01'])->withdraw('Made-up mistake');

    expect($child->mailTo())->toBeEmpty();
});
