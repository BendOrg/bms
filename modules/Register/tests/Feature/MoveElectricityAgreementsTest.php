<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Register\LotOverview;
use Modules\Register\Register\MoveElectricityAgreements;

uses(RefreshDatabase::class);

function oldAgreementHousehold(string $label, array $rows): Household
{
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => 'M'.$label])->id, 'label' => $label]);
    $payer = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $payer->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    foreach ($rows as [$version, $signedOn]) {
        ElectricityAgreement::factory()->create(['household_id' => $household->id, 'contact_id' => $payer->id, 'version' => $version, 'signed_on' => $signedOn, 'info_pack_given_on' => $signedOn]);
    }

    return $household;
}

function signedStates(): array
{
    return app(LotOverview::class)->rows(CarbonImmutable::parse('2026-12-12'))
        ->flatMap(fn ($row) => $row['households'])
        ->mapWithKeys(fn ($entry) => [$entry['household']->label => $entry['agreement']])->all();
}

it('turns the agreement versions into accepted versions and each row into a signature', function () {
    $a = oldAgreementHousehold('A', [['1.0', '2023-02-01'], ['2.0', '2025-05-01']]);
    $b = oldAgreementHousehold('B', [['2.0', '2025-06-10']]);
    $c = oldAgreementHousehold('C', []);
    $withdrawn = ElectricityAgreement::factory()->create(['household_id' => $c->id, 'version' => '9.9', 'signed_on' => '2024-01-01']);
    $withdrawn->withdraw('Mistake');

    expect(signedStates())->toBe(['A' => false, 'B' => false, 'C' => false]);
    $before = ['A' => true, 'B' => true, 'C' => false];

    (new MoveElectricityAgreements)();

    $policy = Policy::where('key', 'doc-electricity-agreement')->sole();
    $versions = $policy->versions()->orderBy('number')->get();
    expect($versions->pluck('number')->all())->toBe([1, 2])
        ->and($versions->pluck('in_effect_from')->map->toDateString()->all())->toBe(['2023-02-01', '2025-05-01'])
        ->and($versions->pluck('status')->unique()->all())->toBe([PolicyVersion::ACCEPTED])
        ->and($versions->pluck('adopted_by')->unique()->all())->toBe(['Taken over from the old agreements'])
        ->and($versions->pluck('file_path')->filter()->all())->toBe([])
        ->and(PolicySignature::count())->toBe(3);

    $sig = PolicySignature::where('household_id', $b->id)->sole();
    expect($sig->version->number)->toBe(2)->and($sig->signed_on->toDateString())->toBe('2025-06-10')
        ->and($sig->contact_id)->toBe(Occupancy::where('household_id', $b->id)->value('contact_id'));

    // Each household shows the same signed state as before the move.
    expect(signedStates())->toBe($before);
    // The info pack dates stay where they were.
    expect(ElectricityAgreement::current()->whereNotNull('info_pack_given_on')->count())->toBe(3);
});

it('writes nothing when there are no agreements, so a fresh database keeps an empty audit trail', function () {
    (new MoveElectricityAgreements)();

    expect(Policy::count())->toBe(0)->and(PolicyVersion::count())->toBe(0)->and(PolicySignature::count())->toBe(0);
});

it('skips rows with no signer and creates no version that nobody signed', function () {
    $a = oldAgreementHousehold('A', [['1.0', '2023-02-01']]);
    $b = oldAgreementHousehold('B', []);
    ElectricityAgreement::factory()->create(['household_id' => $b->id, 'contact_id' => null, 'version' => '2.0', 'signed_on' => '2025-05-01']);

    (new MoveElectricityAgreements)();

    $policy = Policy::where('key', 'doc-electricity-agreement')->sole();
    expect($policy->versions()->pluck('number')->all())->toBe([1])
        ->and(PolicySignature::count())->toBe(1)
        ->and(signedStates())->toBe(['A' => true, 'B' => false]);
});
