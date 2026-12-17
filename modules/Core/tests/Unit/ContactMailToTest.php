<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('mails the contact itself when it has an email, and not its carers', function () {
    $carer = Contact::factory()->inGroup('residents')->create();
    $teen = Contact::factory()->caredForBy($carer)->create(['email' => 'made-up-teen@example.test']);

    expect($teen->mailTo()->pluck('id')->all())->toBe([$teen->id]);
});

it('mails a contact without a log-in that has an email', function () {
    $contact = Contact::factory()->withoutLogin()->create();

    expect($contact->mailTo()->pluck('id')->all())->toBe([$contact->id]);
});

it('mails nobody for a withdrawn contact, nor a withdrawn carer', function () {
    $carer = Contact::factory()->inGroup('residents')->create();
    $child = Contact::factory()->child($carer)->create();
    $adult = Contact::factory()->withoutLogin()->create();

    $adult->withdraw('Made-up duplicate');
    $carer->withdraw('Made-up duplicate');

    expect($adult->fresh()->mailTo())->toBeEmpty()
        ->and($child->fresh()->mailTo())->toBeEmpty();
});
