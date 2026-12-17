<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\Removals;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Tests\Support\RemovalFixture;

// Reasons typed about a lot owner's removal (#142: moved from Core's PersonalReasonsTest).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    RemovalFixture::keepYears();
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
