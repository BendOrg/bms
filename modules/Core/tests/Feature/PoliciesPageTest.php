<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyRegistry;
use Tests\Support\PolicyFixture;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    Storage::fake('local');
    // core.groups_not_leaving names access groups, so they must exist for a draft to pass its checks.
    StarterGroups::ensureAll();
});

function policy_user(string $level): Contact
{
    return Contact::factory()->inGroup($level)->create();
}

function policy_draft_post(array $over = []): array
{
    return array_merge([
        'form' => 'draft',
        'adopted_on' => '2026-12-01',
        'adopted_by' => 'Community Council',
        'in_effect_from' => '2027-01-01',
        'note' => 'Decision 12',
        'values' => ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => 'auditors', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'],
    ], $over);
}

it('lets the Secretary see the index and the Admin entry, and refuses a resident', function () {
    $this->actingAs(policy_user('admin-team'))->get('/policies')->assertOk()
        ->assertSee('BMS Application Policy')->assertSee('href="/policies"', false);
    $this->actingAs(policy_user('admin-team'))->get('/me')->assertSee('href="/policies"', false)->assertDontSee('href="/settings"', false);

    $this->actingAs(policy_user('residents'))->get('/policies')->assertForbidden();
});

it('answers 404 on the old settings page', function () {
    $this->actingAs(policy_user('finance-team'))->get('/settings')->assertNotFound();
});

it('creates a document policy with a key from its title and refuses a duplicate', function () {
    $this->actingAs(policy_user('finance-team'));

    $this->post('/policies', ['title' => 'Pet Policy', 'description' => 'Pets at Bend', 'signed_by' => 'everyone'])
        ->assertRedirect('/policies/doc-pet-policy');

    $policy = Policy::query()->where('key', 'doc-pet-policy')->firstOrFail();
    expect($policy->kind)->toBe(Policy::DOCUMENT)->and($policy->signed_by)->toBe('everyone')->and($policy->module)->toBeNull()
        ->and($policy->versions()->count())->toBe(0);

    $this->post('/policies', ['title' => 'Pet policy', 'description' => '', 'signed_by' => 'nobody'])
        ->assertSessionHasErrors('title');
    expect(Policy::query()->where('kind', Policy::DOCUMENT)->count())->toBe(1);

    $this->get('/policies')->assertSee('Pet Policy');
});

it('does not let someone who cannot draft create a policy', function () {
    $this->actingAs(policy_user('admin-team'))
        ->post('/policies', ['title' => 'Pet Policy', 'description' => '', 'signed_by' => 'nobody'])->assertForbidden();
    expect(Policy::query()->count())->toBe(0);
});

it('offers New policy only to someone who may draft', function () {
    $this->actingAs(policy_user('finance-team'))->get('/policies')->assertSee('New policy');
    $this->actingAs(policy_user('auditors'))->get('/policies')->assertDontSee('New policy');
});

it('lets the author edit the title, description and signing of a document policy', function () {
    $this->actingAs(policy_user('finance-team'));
    $this->post('/policies', ['title' => 'Pet Policy', 'description' => '', 'signed_by' => 'nobody']);

    $this->patch('/policies/doc-pet-policy', ['title' => 'Pets at Bend', 'description' => 'New text', 'signed_by' => 'invoice_recipients'])
        ->assertRedirect('/policies/doc-pet-policy');

    $policy = Policy::query()->where('key', 'doc-pet-policy')->firstOrFail();
    expect($policy->title)->toBe('Pets at Bend')->and($policy->signed_by)->toBe('invoice_recipients');
});

it('downloads a version file for the Auditor and refuses a resident', function () {
    $treasurer = policy_user('finance-team');
    $policy = Policy::create(['key' => 'doc-pets', 'kind' => Policy::DOCUMENT, 'title' => 'Pets', 'description' => '', 'signed_by' => 'nobody']);
    app(PolicyDrafts::class)->draft($policy, ['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => '2027-01-01', 'note' => 'D1'], [],
        UploadedFile::fake()->create('pets.pdf', 100, 'application/pdf'), $treasurer);

    $this->actingAs(policy_user('residents'))->get('/policies/doc-pets/versions/1/file')->assertForbidden();
    $this->actingAs(policy_user('auditors'))->get('/policies/doc-pets/versions/1/file')->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('answers 404 for a file that does not exist', function () {
    $policy = Policy::create(['key' => 'doc-pets', 'kind' => Policy::DOCUMENT, 'title' => 'Pets', 'description' => '', 'signed_by' => 'nobody']);
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => ''], '2016-07-01');

    $this->actingAs(policy_user('auditors'))->get('/policies/bms-application/versions/1/file')->assertNotFound();
    $this->get('/policies/doc-pets/versions/9')->assertNotFound();
    $this->get('/policies/nothing')->assertNotFound();
});

it('hides the policy of a module that is switched off, and answers 404 on all its routes', function () {
    $this->actingAs(policy_user('finance-team'));
    PolicyFixture::accept('work-contributions', ['wh.hours_per_period' => '10'], '2016-07-01');

    $this->get('/policies')->assertSee('Work Contributions Policy');
    $this->get('/policies/work-contributions')->assertOk();

    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');

    $this->get('/policies')->assertDontSee('Work Contributions Policy')->assertSee('BMS Application Policy');
    $this->get('/policies/work-contributions')->assertNotFound();
    $this->get('/policies/work-contributions/versions/1')->assertNotFound();
    $this->get('/policies/work-contributions/versions/1/file')->assertNotFound();
    $this->post('/policies/work-contributions/drafts', policy_draft_post())->assertNotFound();
    $this->patch('/policies/work-contributions', ['description' => 'x'])->assertNotFound();
    $this->post('/policies/work-contributions/versions/1/accept')->assertNotFound();
    $this->post('/policies/work-contributions/versions/1/reject', ['reason' => 'x'])->assertNotFound();
    $this->post('/policies/work-contributions/versions/1/withdraw', ['reason' => 'x'])->assertNotFound();
});

it('prefills the new draft form from the version in force', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '7', 'core.groups_not_leaving' => 'auditors,bookkeepers'], '2016-07-01');

    $html = $this->actingAs(policy_user('finance-team'))->get('/policies/bms-application')->assertOk()->getContent();

    expect($html)->toMatch('/name="values\[core\.leaving_user_months\]"[^>]*value="7"/')
        ->and($html)->toMatch('/name="values\[core\.groups_not_leaving\]"[^>]*value="auditors,bookkeepers"/')
        ->and($html)->toContain('New draft');
});

it('shows a settings policy list with the version in force, a waiting version and an open draft', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => ''], '2016-07-01');
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '4', 'core.groups_not_leaving' => ''], '2027-03-01');
    app(PolicyDrafts::class)->draft(app(PolicyRegistry::class)->row('bms-application'),
        ['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => '2027-06-01', 'note' => 'D'],
        ['core.leaving_user_months' => '5', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'], null, policy_user('finance-team'));

    $this->actingAs(policy_user('auditors'))->get('/policies')->assertOk()
        ->assertSee('Version 1')->assertSee('1 Jul 2016')
        ->assertSee('Version 2 takes effect 1 Mar 2027')
        ->assertSee('Draft: version 3');
});

it('lets the Treasurer draft and the Secretary accept, and the page shows Accepted with today\'s date', function () {
    $this->actingAs(policy_user('finance-team'))->post('/policies/bms-application/drafts', policy_draft_post())
        ->assertRedirect('/policies/bms-application/versions/1');

    $version = PolicyVersion::query()->firstOrFail();
    expect($version->status)->toBe(PolicyVersion::DRAFT)->and($version->values())->toBe(['core.groups_not_leaving' => 'auditors', 'core.leaving_grace_days' => '7', 'core.leaving_user_months' => '6', 'core.roll_keep_years' => '', 'register.declared_stays_count' => 'at_once', 'register.stay_max_months' => '6']);

    $this->get('/policies/bms-application/versions/1')->assertOk()->assertDontSee('>Accept<', false)->assertSee('Withdraw draft');

    $this->actingAs(policy_user('admin-team'))->get('/policies/bms-application/versions/1')->assertSee('>Accept<', false)->assertSee('Reject');
    $this->post('/policies/bms-application/versions/1/accept')->assertRedirect('/policies/bms-application/versions/1');

    $this->get('/policies/bms-application/versions/1')->assertSee('Accepted')->assertSee('12 Dec 2026');
    expect($version->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('sends a bad draft back with its errors and keeps what was typed', function () {
    $this->actingAs(policy_user('finance-team'))->from('/policies/bms-application')
        ->post('/policies/bms-application/drafts', policy_draft_post(['in_effect_from' => '1 Jan 2020', 'values' => ['core.leaving_user_months' => 'abc', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '']]))
        ->assertRedirect('/policies/bms-application')->assertSessionHasErrors(['in_effect_from', 'values.core.leaving_user_months']);

    $html = $this->actingAs(policy_user('finance-team'))->followingRedirects()->from('/policies/bms-application')
        ->post('/policies/bms-application/drafts', policy_draft_post(['in_effect_from' => '1 Jan 2020', 'values' => ['core.leaving_user_months' => 'abc', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '']]))
        ->getContent();
    expect($html)->toContain('value="abc"')->and($html)->toContain('data-return-here')
        ->and($html)->toMatch('/<details data-section open[^>]*id="new-draft"/');
});

it('rejects with a reason and shows it; the author cannot reject their own draft', function () {
    $treasurer = policy_user('finance-team');
    $this->actingAs($treasurer)->post('/policies/bms-application/drafts', policy_draft_post());

    $this->post('/policies/bms-application/versions/1/reject', ['reason' => 'Nope'])->assertSessionHasErrors('draft');

    $this->actingAs(policy_user('admin-team'))->from('/policies/bms-application/versions/1')
        ->post('/policies/bms-application/versions/1/reject', ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post('/policies/bms-application/versions/1/reject', ['reason' => 'Wrong months'])->assertRedirect();

    $this->get('/policies/bms-application/versions/1')->assertSee('Rejected')->assertSee('Wrong months');
});

it('lets the author withdraw a draft with a reason', function () {
    $this->actingAs(policy_user('finance-team'))->post('/policies/bms-application/drafts', policy_draft_post());
    $this->post('/policies/bms-application/versions/1/withdraw', ['reason' => 'Changed our mind'])->assertRedirect();

    expect(PolicyVersion::query()->firstOrFail()->status)->toBe(PolicyVersion::WITHDRAWN);
});

it('shows a settings version\'s values with labels, keys and help', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => ''], '2016-07-01');

    $this->actingAs(policy_user('auditors'))->get('/policies/bms-application/versions/1')->assertOk()
        ->assertSee('core.leaving_user_months')->assertSee('Test decision')->assertDontSee('Accept<', false);
});

it('stores a document draft file and lists it', function () {
    $this->actingAs(policy_user('finance-team'));
    $this->post('/policies', ['title' => 'Pet Policy', 'description' => '', 'signed_by' => 'nobody']);

    $this->post('/policies/doc-pet-policy/drafts', array_merge(policy_draft_post(), ['values' => [], 'file' => UploadedFile::fake()->create('p.pdf', 50, 'application/pdf')]))
        ->assertRedirect('/policies/doc-pet-policy/versions/1');

    expect(Storage::disk('local')->files('policies/doc-pet-policy'))->toHaveCount(1);
    $this->get('/policies/doc-pet-policy')->assertSee('/policies/doc-pet-policy/versions/1/file', false);
});

it('lets the Treasurer retitle a settings policy and change who signs it, and keeps it when the row is read again', function () {
    $this->actingAs(policy_user('finance-team'));

    $this->patch('/policies/work-contributions', ['title' => 'Work Hours Policy', 'description' => 'Hours owed', 'signed_by' => 'everyone'])
        ->assertRedirect('/policies/work-contributions');
    $this->patch('/policies/bms-application', ['title' => 'BMS Application Policy', 'description' => '', 'signed_by' => 'invoice_recipients'])
        ->assertRedirect('/policies/bms-application');

    $registry = app(PolicyRegistry::class);
    expect($registry->row('work-contributions')->title)->toBe('Work Hours Policy')
        ->and($registry->row('work-contributions')->signed_by)->toBe('everyone')
        ->and($registry->row('bms-application')->signed_by)->toBe('invoice_recipients');

    $this->patch('/policies/bms-application', ['title' => str_repeat('x', 81), 'description' => '', 'signed_by' => 'bogus'])
        ->assertSessionHasErrors(['title', 'signed_by']);
});

it('pins the gate on every policy route', function (string $level, string $method, string $path, array $data) {
    $treasurer = policy_user('finance-team');
    app(PolicyDrafts::class)->draft(app(PolicyRegistry::class)->row('bms-application'),
        ['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => '2027-01-01', 'note' => 'D'],
        ['core.leaving_user_months' => '5', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once'], null, $treasurer);

    $this->actingAs(policy_user($level))->call($method, $path, $data)->assertForbidden();
})->with([
    'resident index' => ['residents', 'GET', '/policies', []],
    'resident show' => ['residents', 'GET', '/policies/bms-application', []],
    'resident version' => ['residents', 'GET', '/policies/bms-application/versions/1', []],
    'secretary create' => ['admin-team', 'POST', '/policies', ['title' => 'Pets', 'description' => '', 'signed_by' => 'nobody']],
    'secretary edit' => ['admin-team', 'PATCH', '/policies/bms-application', ['title' => 'T', 'description' => '', 'signed_by' => 'nobody']],
    'secretary draft' => ['admin-team', 'POST', '/policies/bms-application/drafts', ['adopted_on' => '2026-12-01']],
    'bookkeeper accept' => ['bookkeepers', 'POST', '/policies/bms-application/versions/1/accept', []],
    'bookkeeper reject' => ['bookkeepers', 'POST', '/policies/bms-application/versions/1/reject', ['reason' => 'No']],
    'resident accept' => ['residents', 'POST', '/policies/bms-application/versions/1/accept', []],
    'resident reject' => ['residents', 'POST', '/policies/bms-application/versions/1/reject', ['reason' => 'No']],
    'resident withdraw' => ['residents', 'POST', '/policies/bms-application/versions/1/withdraw', ['reason' => 'No']],
]);

it('says what a blank value means for each setting, and nothing it does not (#172)', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '', 'core.leaving_grace_days' => '7', 'register.stay_max_months' => '6', 'register.declared_stays_count' => 'at_once']);

    $html = $this->actingAs(policy_user('finance-team'))->get('/policies/bms-application/versions/1')->assertOk()->getContent();

    expect($html)->not->toContain('no limit')
        ->and($html)->toContain('empty (roll data waits)');
});

it('keeps who signs a policy once a version of it is accepted (#177)', function () {
    $this->actingAs(policy_user('finance-team'));
    $this->post('/policies', ['title' => 'Pet Policy', 'description' => '', 'signed_by' => 'nobody']);
    $policy = Policy::query()->where('key', 'doc-pet-policy')->firstOrFail();
    $version = (new PolicyVersion)->forceFill(['policy_id' => $policy->id, 'number' => 1, 'status' => PolicyVersion::ACCEPTED, 'adopted_on' => '2026-12-01',
        'adopted_by' => 'Community Council', 'accepted_on' => '2026-12-01', 'in_effect_from' => '2026-12-01', 'note' => 'Decision 1']);
    $version->save();

    $this->patch('/policies/doc-pet-policy', ['title' => 'Pets at Bend', 'description' => 'New text', 'signed_by' => 'everyone'])
        ->assertSessionHasErrors('signed_by');
    $this->patch('/policies/doc-pet-policy', ['title' => 'Pets at Bend', 'description' => 'New text', 'signed_by' => 'nobody'])
        ->assertSessionHasNoErrors();

    expect($policy->fresh()->signed_by)->toBe('nobody')->and($policy->fresh()->title)->toBe('Pets at Bend');
});

it('lists the policies with the same number of queries however many versions they have (#178)', function () {
    $this->actingAs(policy_user('finance-team'));
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/policies')->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (['a', 'b', 'c'] as $i => $name) {
        Policy::create(['key' => "doc-{$name}", 'kind' => Policy::DOCUMENT, 'title' => "Doc {$name}", 'description' => '', 'signed_by' => 'nobody']);
    }
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
    $count(); // the first request also fills caches
    $few = $count();

    PolicyFixture::accept('work-contributions', ['wh.period_months' => '6']);
    PolicyFixture::accept('work-contributions', ['wh.period_months' => '6'], '2030-01-01');
    PolicyFixture::draft('bms-application', ['core.leaving_user_months' => '7'], '2031-01-01');

    expect($count())->toBe($few);
});

it('keeps the policy forms behind buttons and opens one again when a save is refused', function () {
    $this->actingAs(policy_user('finance-team'));
    $outside = fn (string $html): string => preg_replace('#<dialog.*?</dialog>#s', '', $html);

    $html = $this->get('/policies')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="new-policy"')->and($outside($html))->not->toContain('name="signed_by"');
    $this->followingRedirects()->from('/policies')->post('/policies', ['title' => '', 'dialog' => 'new-policy'])
        ->assertOk()->assertSee('<dialog id="new-policy" data-open-on-load', false);

    $page = '/policies/bms-application';
    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="edit-policy"')->and(Str::between($html, '<dialog id="edit-policy"', '</dialog>'))->toContain('name="title"');
    $this->followingRedirects()->from($page)->patch($page, ['title' => '', 'dialog' => 'edit-policy'])
        ->assertOk()->assertSee('<dialog id="edit-policy" data-open-on-load', false);

    $this->post('/policies/bms-application/drafts', policy_draft_post());
    $page = '/policies/bms-application/versions/1';
    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="withdraw-version"')->and($outside($html))->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post($page.'/withdraw', ['reason' => '', 'dialog' => 'withdraw-version'])
        ->assertOk()->assertSee('<dialog id="withdraw-version" data-open-on-load', false);

    $this->actingAs(policy_user('admin-team'));
    $html = $this->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="reject-version"')->and($outside($html))->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post($page.'/reject', ['reason' => '', 'dialog' => 'reject-version'])
        ->assertOk()->assertSee('<dialog id="reject-version" data-open-on-load', false);
});
