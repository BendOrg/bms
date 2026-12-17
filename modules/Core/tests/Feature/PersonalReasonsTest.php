<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Privacy\Removals;
use Modules\Core\TwoStep\ResetTwoStep;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Tests\Support\PolicyFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

function lastWithdrawEntry(): AuditEntry
{
    return AuditEntry::query()->where('action', 'withdraw')->latest('id')->firstOrFail();
}

it('keeps the reason a person\'s record was withdrawn in a slot of theirs, not in clear', function () {
    $person = Contact::factory()->create();
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $person->withdraw('Duplicate of Zebedee Quorn');

    $entry = lastWithdrawEntry();
    $raw = $entry->getRawOriginal('summary').json_encode($entry->after_values);
    expect($raw)->not->toContain('Zebedee')
        ->and($entry->after_values['withdrawal_reason'])->toBe('{reason}')
        ->and($entry->text())->toContain('Duplicate of Zebedee Quorn')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('contact_id'))->toBe($person->id);
});

// A record that belongs to nobody still keeps the typed reason out of the hashed entry: the slot has no owner,
// so no removal wipes it, but it can be wiped later without breaking the chain (#165).
it('keeps the reason of a record that belongs to nobody in a slot with no owner, not in clear', function () {
    $group = AccessGroup::query()->create(['key' => 'tea-roster', 'name' => 'Tea roster', 'description' => 'Who makes the tea']);

    $group->withdraw('Merged {ip} into the kitchen group');

    $entry = lastWithdrawEntry();
    $slot = DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->first();
    expect($entry->getRawOriginal('summary').json_encode($entry->after_values))->not->toContain('kitchen')
        ->and($entry->after_values['withdrawal_reason'])->toBe('{reason}')
        ->and($slot)->not->toBeNull()
        ->and($slot->contact_id)->toBeNull()
        ->and($entry->text())->toContain('Merged (ip) into the kitchen group')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('keeps the reason for switching off a log-in in a slot of the person, not in clear', function () {
    $person = Contact::factory()->create();
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->patch("/contacts/{$person->id}/switch-off", ['reason' => 'Zebedee Quorn moved to Perth'])->assertSessionHasNoErrors();

    $entry = AuditEntry::query()->where('action', 'switch_off')->latest('id')->firstOrFail();
    expect($entry->getRawOriginal('summary').json_encode($entry->after_values))->not->toContain('Zebedee')
        ->and($entry->after_values['reason'])->toBe('{reason}')
        ->and($entry->text())->toContain('Zebedee Quorn moved to Perth')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('contact_id'))->toBe($person->id);
});

it('keeps the reason for a two-step reset in a slot of the person, not in clear', function () {
    $person = Contact::factory()->inGroup('auditors')->create();
    TwoStepLogin::forceCreate(['contact_id' => $person->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()]);
    $admin = Contact::factory()->systemAdmin()->create();
    $this->actingAs($admin);

    app(ResetTwoStep::class)->reset($person, $admin, 'Zebedee {ip} lost his phone');

    $entry = AuditEntry::query()->where('action', 'two_step_reset')->latest('id')->firstOrFail();
    expect($entry->getRawOriginal('summary'))->not->toContain('Zebedee')
        ->and($entry->text())->toContain('Zebedee (ip) lost his phone')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'reason')->value('contact_id'))->toBe($person->id);
});

it('wipes a withdrawn person\'s reason, and the notes and reasons typed on their removal requests, once the rest goes', function () {
    $person = Contact::factory()->create(['first_name' => 'Wilhelmina', 'last_name' => 'Quuxton']);
    $lot = Lot::factory()->create();
    LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2015-01-01', 'receives_invoice' => true]);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2015-01-01', 'receives_invoice' => false]);
    $removals = app(Removals::class);
    $officer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($officer);

    $first = $removals->ask($person, $person, 'on_page');
    $removals->withdraw($first, $person, 'Wilhelmina changed her mind after Hortensia talked to her');
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, $officer);
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($confirmer);
    $removals->confirm($request, $confirmer);
    $finance = Contact::factory()->systemAdmin()->create();
    $removals->billsSettled($request->fresh(), $finance, 'Final bill of Wilhelmina Quuxton paid in cash');
    $person->fresh()->withdraw('Deceased, Hortensia told us');

    $removals->finishRest($request->fresh());

    expect($person->fresh()->withdrawal_reason)->toBeNull()
        ->and($request->fresh()->status)->toBe(RemovalRequest::DONE)
        ->and($request->fresh()->bills_note)->toBeNull()
        ->and($first->fresh()->withdrawal_reason)->toBeNull()
        ->and($first->fresh()->status)->toBe(RemovalRequest::WITHDRAWN);

    $trail = AuditEntry::query()->get()->map(fn (AuditEntry $e) => $e->text().json_encode($e->before_values).json_encode($e->after_values))->implode("\n");
    $slots = DB::table('audit_personal')->whereNotNull('value')->pluck('value')->implode("\n");
    foreach (['Hortensia', 'Deceased', 'paid in cash'] as $typed) {
        expect($trail)->not->toContain($typed)->and($slots)->not->toContain($typed);
    }
    expect(ChainCheck::run()->intact)->toBeTrue();
});
