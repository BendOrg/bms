<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

function homeFinalAccount(string $last, ?string $doneOn = null): FinalAccount
{
    $household = Household::factory()->create(['label' => "House of {$last}"]);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => $last]);
    $occupancy = Occupancy::factory()->create([
        'contact_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2020-01-01', 'moved_out' => '2026-10-31',
    ]);
    $account = new FinalAccount;
    $account->occupancy_id = $occupancy->id;
    $account->raised_on = '2026-11-01';
    $account->done_on = $doneOn;
    $account->save();

    return $account;
}

it('shows the My details tile to everyone, a leaving user included', function () {
    foreach ([Contact::factory()->inGroup('residents')->create(), Contact::factory()->leavingUser()->create()] as $person) {
        $this->actingAs($person)->get('/')
            ->assertOk()
            ->assertSeeHtmlInOrder(['href="/me"', 'My details', 'Your contact details']);
    }
});

it('lists final accounts not yet done to a holder of mark-final-accounts', function () {
    homeFinalAccount('Openone');
    homeFinalAccount('Opentwo');
    homeFinalAccount('Doneone', '2026-11-20');

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/')
        ->assertSeeHtmlInOrder(['href="/register/final-accounts"', 'Final accounts to mark done', '>2<']);

    $this->actingAs(Contact::factory()->inGroup('residents')->create())->get('/')
        ->assertDontSee('Final accounts to mark done');
});

it('shows no final accounts line when none are open', function () {
    homeFinalAccount('Doneone', '2026-11-20');

    $this->actingAs(Contact::factory()->inGroup('bookkeepers')->create())->get('/')
        ->assertDontSee('Final accounts to mark done');
});
