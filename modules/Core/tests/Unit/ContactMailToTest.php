<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('mails the carers of a contact with no email', function () {
    $mum = Contact::factory()->level(AccessLevel::Neighbour)->create(['first_name' => 'Ann']);
    $dad = Contact::factory()->withoutLogin()->create(['first_name' => 'Bob']);
    $child = Contact::factory()->child($mum)->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $dad->id, 'from' => '2020-01-01']);

    expect($child->mailTo()->pluck('id')->all())->toBe([$mum->id, $dad->id]);
});

it('mails the contact itself when it has an email, and not its carers', function () {
    $carer = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $teen = Contact::factory()->caredForBy($carer)->create(['email' => 'made-up-teen@example.test']);

    expect($teen->mailTo()->pluck('id')->all())->toBe([$teen->id]);
});

it('mails a contact without a log-in that has an email', function () {
    $contact = Contact::factory()->withoutLogin()->create();

    expect($contact->mailTo()->pluck('id')->all())->toBe([$contact->id]);
});

it('leaves out carers without an email, and carers whose link ended or was withdrawn', function () {
    $noEmail = Contact::factory()->withoutLogin()->create(['email' => null]);
    $ended = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $withdrawnLink = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $child = Contact::factory()->child($noEmail)->create();
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $ended->id, 'from' => '2020-01-01', 'to' => now()->subDay()->toDateString()]);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $withdrawnLink->id, 'from' => '2020-01-01'])->withdraw('Made-up mistake');

    expect($child->mailTo())->toBeEmpty();
});

it('mails nobody for a withdrawn contact, nor a withdrawn carer', function () {
    $carer = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $child = Contact::factory()->child($carer)->create();
    $adult = Contact::factory()->withoutLogin()->create();

    $adult->withdraw('Made-up duplicate');
    $carer->withdraw('Made-up duplicate');

    expect($adult->fresh()->mailTo())->toBeEmpty()
        ->and($child->fresh()->mailTo())->toBeEmpty();
});
