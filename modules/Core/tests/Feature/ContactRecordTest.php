<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

it('keeps a resident\'s details and log-in on one record', function () {
    $contact = Contact::factory()->inGroup('residents')->create([
        'first_name' => 'Made-up',
        'last_name' => 'Resident',
        'phone' => '0400 000 111',
        'mobile' => '0400 000 222',
        'address' => '1 Made-up Road',
        'details_confirmed_at' => now(),
    ]);

    expect($contact->fresh()->name)->toBe('Made-up Resident');

    $this->actingAs($contact)->get('/me')->assertOk()->assertSee('0400 000 111');
});

it('lets a contact without a log-in exist with no email or password', function () {
    $contact = new Contact;
    $contact->first_name = 'Made-up';
    $contact->last_name = 'Child';
    $contact->login = LoginKind::None;
    $contact->email = null;
    $contact->password = null;
    $contact->save();

    $fresh = $contact->fresh();
    expect($fresh->email)->toBeNull()
        ->and($fresh->password)->toBeNull()
        ->and($fresh->login)->toBe(LoginKind::None);
});

it('has no birth date column', function () {
    expect(Schema::hasColumn('contacts', 'birth_date'))->toBeFalse();
});
