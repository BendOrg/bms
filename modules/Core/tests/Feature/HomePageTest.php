<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyRegistry;
use Tests\Support\RemovalFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', 'Australia/Sydney'));
});

it('greets the viewer by first name and leaves the to-do card out when nothing fills it', function () {
    // No module adds a summary (work hours has no rules here, so no hours) and nothing is to do: the card is
    // not shown. tests/Feature/HomePageTest.php has the card with work hours' summary in it.
    $resident = Contact::factory()->create(['first_name' => 'Zebedee', 'last_name' => 'Quux']);

    $this->actingAs($resident)->get('/')
        ->assertOk()
        ->assertSee('Good morning, Zebedee')
        ->assertSee('Wednesday 20 January')
        ->assertDontSeeHtml('>To do</h2>')
        ->assertDontSee('Nothing to do right now.')
        ->assertDontSee('For your groups and roles');
});

it('greets by the time of day in Bend', function () {
    $resident = Contact::factory()->create(['first_name' => 'Zebedee']);

    $this->travelTo(CarbonImmutable::parse('2027-01-20 15:00', 'Australia/Sydney'));
    $this->actingAs($resident)->get('/')->assertSee('Good afternoon, Zebedee');

    $this->travelTo(CarbonImmutable::parse('2027-01-20 20:00', 'Australia/Sydney'));
    $this->actingAs($resident)->get('/')->assertSee('Good evening, Zebedee');
});

it('lists policy drafts to review, not one\'s own', function () {
    $author = Contact::factory()->inGroup('finance-team')->create();
    $reviewer = Contact::factory()->inGroup('admin-team')->create();
    app(PolicyDrafts::class)->draft(
        app(PolicyRegistry::class)->row('bms-application'),
        ['adopted_on' => '2027-01-10', 'adopted_by' => 'CC', 'in_effect_from' => '2027-02-01', 'note' => 'Decision 1'],
        ['core.groups_not_leaving' => '', 'core.leaving_grace_days' => '7', 'core.leaving_user_months' => '6', 'core.roll_keep_years' => '', 'register.declared_stays_count' => 'at_once', 'register.stay_max_months' => '6'],
        null,
        $author,
    );

    $this->actingAs($reviewer)->get('/')
        ->assertSee('For your groups and roles')
        ->assertSee('Policy drafts to review')
        ->assertSeeHtml('href="/policies"');
    $this->actingAs($author)->get('/')->assertDontSee('Policy drafts to review');
});

it('lists removal requests asked, and prepared by someone else', function () {
    $b = RemovalFixture::officer();
    $c = RemovalFixture::officer();
    RemovalFixture::request(RemovalFixture::person('a@example.test'), RemovalRequest::ASKED);
    RemovalFixture::request(RemovalFixture::person('b@example.test'), RemovalRequest::PREPARED, $b);

    $this->actingAs($c)->get('/')->assertSee('Removal requests to prepare or confirm')
        ->assertSeeHtmlInOrder(['href="/removals"', 'Removal requests to prepare or confirm', '>2<']);
    $this->actingAs($b)->get('/')->assertSeeHtmlInOrder(['href="/removals"', 'Removal requests to prepare or confirm', '>1<']);
});

it('shows no roles card to a resident without abilities', function () {
    RemovalFixture::request(RemovalFixture::person(), RemovalRequest::ASKED);

    $this->actingAs(Contact::factory()->create())->get('/')
        ->assertDontSee('For your groups and roles')
        ->assertDontSee('Removal requests to prepare or confirm');
});
