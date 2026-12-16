<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Contacts\NoCarerLinks;
use Modules\Core\Models\Contact;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('asks whoever keeps carer links, so Core holds none of its own (#131)', function () {
    $carer = Contact::factory()->create();
    $child = Contact::factory()->child($carer)->create();
    expect($carer->isCarerOf($child))->toBeTrue();

    // Without a module that keeps carer links, nobody looks after anybody.
    app()->instance(CarerLinks::class, new NoCarerLinks);

    expect($carer->isCarerOf($child))->toBeFalse()
        ->and($child->carers())->toBeEmpty()
        ->and($carer->caredFor())->toBeEmpty()
        ->and($child->fresh()->mailTo())->toBeEmpty();
});
