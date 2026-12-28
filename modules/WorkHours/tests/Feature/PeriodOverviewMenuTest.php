<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** A badge of a kind (warn or muted) holding the text. */
function pomBadge(string $html, string $kind, string $text): bool
{
    $class = $kind === 'warn' ? 'bg-bend-butter' : 'bg-surface-muted';

    return preg_match('~<span class="[^"]*'.$class.'[^"]*">\s*'.preg_quote($text, '~').'\s*</span>~', $html) === 1;
}

/** The button (a link inside an inline-flex, bg-secondary-fill element) for an address. */
function pomButton(string $html, string $href): bool
{
    return preg_match('~<a href="'.preg_quote($href, '~').'"[^>]*class="[^"]*inline-flex[^"]*bg-secondary-fill[^"]*"~', $html) === 1
        || preg_match('~<a href="'.preg_quote($href, '~').'"[^>]*class="[^"]*bg-secondary-fill[^"]*inline-flex[^"]*"~', $html) === 1;
}

it('shows the period\'s pages as buttons with their counts', function () {
    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/work-hours/periods/2027-01-01')->assertOk()->getContent();

    foreach (['shortfall', 'tasks', 'unapproved', 'doubles', 'summary'] as $page) {
        expect(pomButton($html, '/work-hours/periods/2027-01-01/'.$page))->toBeTrue($page);
    }
    expect(pomBadge($html, 'muted', '0'))->toBeTrue()->and(pomBadge($html, 'warn', '0'))->toBeFalse();
});

it('shows the possible doubles badge as a warning when one waits', function () {
    $worker = Contact::factory()->create();
    $task = Task::factory()->create();
    foreach ([1, 2] as $i) {
        Entry::factory()->create(['task_id' => $task->id, 'worker_contact_id' => $worker->id, 'credit_contact_id' => $worker->id, 'hours' => 3, 'work_date' => '2027-01-10']);
    }

    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/work-hours/periods/2027-01-01')->assertOk()->getContent();

    expect(pomBadge($html, 'warn', '1'))->toBeTrue();
});

it('hides the report buttons from those without view-wh-reports', function () {
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();
    $this->actingAs(Contact::factory()->systemAdmin()->create())
        ->post('/access-groups/bookkeepers/untick', ['ability' => 'view-wh-reports', 'reason' => 'Made-up: test'])->assertSessionHasNoErrors();
    $html = $this->actingAs($bookkeeper)->get('/work-hours/periods/2027-01-01')->assertOk()->getContent();

    expect(pomButton($html, '/work-hours/periods/2027-01-01/tasks'))->toBeTrue()
        ->and(pomButton($html, '/work-hours/periods/2027-01-01/doubles'))->toBeTrue()
        ->and(pomButton($html, '/work-hours/periods/2027-01-01/summary'))->toBeFalse()
        ->and(pomButton($html, '/work-hours/periods/2027-01-01/unapproved'))->toBeFalse();
});

it('chooses the period with the picker and has no previous or next links', function () {
    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/work-hours/periods/2027-01-01')->assertOk()
        ->assertSee('action="/work-hours/periods/go"', false)
        ->assertSee('name="to" value="overview"', false)
        ->getContent();

    expect($html)->not->toContain('<a href="/work-hours/periods/2026-07-01"')
        ->and($html)->not->toContain('href="/work-hours/periods/2027-07-01"');
});

it('shows the unapproved tasks badge in hours', function () {
    $task = Task::factory()->state(['approved_by' => null, 'approved_at' => null])->create();
    Entry::factory()->create(['task_id' => $task->id, 'hours' => 5, 'work_date' => '2027-01-10']);

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/work-hours/periods/2027-01-01')
        ->assertOk()
        ->assertSeeInOrder(['Unapproved tasks', '5 h']);
});

it('marks the current period as selected in the picker on the overview and the tasks page', function () {
    $finance = Contact::factory()->inGroup('finance-team')->create();

    foreach (['/work-hours/periods/2027-01-01', '/work-hours/periods/2027-01-01/tasks'] as $page) {
        $html = $this->actingAs($finance)->get($page)->assertOk()->getContent();
        expect(preg_match('~<option value="2027-01-01"\s+selected~', $html))->toBe(1, $page);
    }
});
