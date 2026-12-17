<?php

use Modules\Core\Models\Contact;
use Modules\Core\Pages\PersonPages;

/* Core links to a person's pages through PersonPages, which the register fills (#131). */

it('goes to the pages the register adds', function () {
    $contact = Contact::factory()->create();

    expect(app(PersonPages::class)->own())->toBe('/me')
        ->and(app(PersonPages::class)->contact($contact->id))->toBe("/contacts/{$contact->id}");
});

it('falls back to the home page and no link while no module draws a person\'s pages', function () {
    $pages = new PersonPages;

    expect($pages->own())->toBe('/')
        ->and($pages->contact(5))->toBeNull();
});

it('refuses a second module that draws the same page', function () {
    $pages = new PersonPages;
    $pages->ownPageIs(fn () => '/a');
    $pages->contactPageIs(fn (int $id) => "/a/{$id}");

    expect(fn () => $pages->ownPageIs(fn () => '/b'))->toThrow(LogicException::class)
        ->and(fn () => $pages->contactPageIs(fn (int $id) => "/b/{$id}"))->toThrow(LogicException::class);
});

it('links back to the own page a module names, not to a route of its own', function () {
    app()->forgetInstance(PersonPages::class);
    app()->singleton(PersonPages::class, function () {
        $pages = new PersonPages;
        $pages->ownPageIs(fn () => '/made-up-own-page');

        return $pages;
    });
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->get('/me/email')->assertOk()->assertSee('href="/made-up-own-page"', false);
});
