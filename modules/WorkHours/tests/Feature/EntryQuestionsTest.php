<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\WorkHours\Mail\EntryQuestioned;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// A possible double is the person's to settle (#452): officers accept a line or ask about it, and never withdraw the
// entry of someone who can answer. Unanswered hours count as recorded.

const EQ_DOUBLES = '/work-hours/periods/2027-01-01/doubles';

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** @return array{0: Contact, 1: Entry, 2: Entry} the person, and two lines on one task and day */
function eqPair(?Contact $person = null, string $date = '2027-01-15'): array
{
    $person ??= Contact::factory()->inGroup('residents')->create(['first_name' => 'Madeup', 'last_name' => 'Twice', 'details_confirmed_at' => now()]);
    $task = Task::factory()->approved()->create(['name' => 'Made-up mulching']);
    GroupsFixture::member($task->project->group, $person, '2020-01-01');
    $line = fn (float $hours) => Entry::factory()->create(['worker_contact_id' => $person->id, 'task_id' => $task->id, 'work_date' => $date, 'hours' => $hours, 'entered_by' => $person->id]);

    return [$person, $line(2), $line(3)];
}

function eqOfficer(string $group = 'admin-team'): Contact
{
    return Contact::factory()->inGroup($group)->create(['first_name' => 'Olive', 'last_name' => 'Officer', 'details_confirmed_at' => now()]);
}

function eqAsk(Contact $officer, Entry $entry, string $question = 'Made-up: did you enter this twice?'): void
{
    test()->actingAs($officer)->post("/work-hours/entries/{$entry->id}/ask", ['question' => $question])
        ->assertSessionHasNoErrors()->assertRedirect(EQ_DOUBLES);
}

it('lets each officer group accept one line and leaves the other waiting', function (string $group) {
    [, $a, $b] = eqPair();
    $officer = eqOfficer($group);

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertOk()->assertSee('Accept all')->assertSee('Ask about it');
    $this->actingAs($officer)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id]])->assertRedirect(EQ_DOUBLES)->assertSessionHas('status', 'The line is accepted.');

    expect($a->fresh()->double_kept_by)->toBe($officer->id)->and($b->fresh()->double_kept_by)->toBeNull();
    $this->get(EQ_DOUBLES)->assertSee('Madeup Twice')->assertSee('Accepted 20 Jan 2027');
})->with(['admin-team', 'finance-team', 'bookkeepers']);

it('offers no Withdraw for someone who can answer, and refuses it behind the page too', function () {
    [, $a] = eqPair();

    foreach (['admin-team', 'finance-team'] as $group) {
        $officer = eqOfficer($group);
        $this->actingAs($officer)->get(EQ_DOUBLES)->assertDontSee("/work-hours/entries/{$a->id}/withdraw", false)->assertDontSee("correct-entry-{$a->id}", false);
        $this->actingAs($officer)->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden();
        $this->actingAs($officer)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2027-01-15', 'hours' => '1', 'reason' => 'Made-up'])->assertForbidden();
    }
    $this->actingAs(Contact::factory()->systemAdmin()->create())->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden();
    expect($a->fresh()->withdrawn_at)->toBeNull();
});

it('asks by email and on My hours, and shows the line in question while its hours still count', function () {
    [$person, $a] = eqPair();
    $officer = eqOfficer();
    eqAsk($officer, $a);

    Mail::assertSent(EntryQuestioned::class, 1);
    Mail::assertSent(EntryQuestioned::class, function (EntryQuestioned $mail) use ($person) {
        $html = $mail->render();

        return $mail->hasTo($person->email) && ! str_contains($html, 'asked_by') && str_contains($html, 'Made-up: did you enter this twice?')
            && str_contains($html, 'Olive Officer') && str_contains($html, 'your hours') && str_contains($html, '2 h on 15 January 2027');
    });

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertSee('In question')->assertSee('Olive Officer asked 20 Jan 2027: Made-up: did you enter this twice?')
        ->assertDontSee("ask-entry-{$a->id}", false);
    // The home page says so too, until it is answered (#484).
    $this->actingAs($person)->get('/')->assertOk()->assertSee('Answer a question about your hours.')->assertSee('href="/work-hours"', false);
    $this->actingAs($officer)->get('/')->assertOk()->assertDontSee('Answer a question');
    $this->actingAs($person)->get('/work-hours')->assertOk()
        ->assertSee('A question about these hours')->assertSee('Olive Officer asks: Made-up: did you enter this twice?')
        ->assertSee("confirm-entry-{$a->id}", false)->assertSee("correct-entry-{$a->id}", false)->assertSee("withdraw-entry-{$a->id}", false)
        ->assertSee('In question')->assertSee('5 of ');
});

it('refuses a question that is empty, a second one while the first is open, and one about a settled line', function () {
    [, $a, $b] = eqPair();
    $officer = eqOfficer();
    $ask = fn (Entry $entry, string $question) => $this->actingAs($officer)->post("/work-hours/entries/{$entry->id}/ask", ['question' => $question]);

    $ask($a, ' ')->assertSessionHasErrors(['question' => 'Write what you want to ask.']);
    eqAsk($officer, $a);
    $ask($a, 'Made-up again')->assertSessionHasErrors('question');
    $this->actingAs($officer)->post('/work-hours/doubles/keep', ['entry_ids' => [$b->id]]);
    $ask($b, 'Made-up')->assertSessionHasErrors(['question' => 'This entry was accepted already.']);

    expect(EntryQuestion::query()->count())->toBe(1);
});

it('keeps asking to the officers, and answering to the person', function () {
    [$person, $a] = eqPair();
    $neighbour = Contact::factory()->inGroup('residents')->create();
    $auditor = eqOfficer('auditors');
    foreach ([$person, $neighbour, $auditor] as $viewer) {
        $this->actingAs($viewer)->post("/work-hours/entries/{$a->id}/ask", ['question' => 'Made-up'])->assertForbidden();
    }
    $this->actingAs($auditor)->get(EQ_DOUBLES)->assertOk()->assertDontSee('Ask about it')->assertDontSee('>Accept<', false);

    $officer = eqOfficer();
    eqAsk($officer, $a);
    foreach ([$neighbour, $auditor, $officer] as $viewer) {
        $this->actingAs($viewer)->post("/work-hours/entries/{$a->id}/confirm")->assertForbidden();
        $this->actingAs($viewer)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2027-01-15', 'hours' => '1', 'reason' => 'Made-up'])->assertForbidden();
    }
    expect(EntryQuestion::query()->sole()->answered_at)->toBeNull();
});

it('takes "it\'s right" back to the officers, who can accept the line or ask again', function () {
    [$person, $a, $b] = eqPair();
    $officer = eqOfficer();
    eqAsk($officer, $a);

    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/confirm", ['answer' => 'Made-up: morning and evening'])->assertRedirect('/work-hours');
    $this->actingAs($person)->get('/work-hours')->assertDontSee('A question about these hours')->assertDontSee('In question');
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/confirm")->assertForbidden();

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertSee('Madeup Twice says it is right, 20 Jan 2027: Made-up: morning and evening')->assertSee('Ask again');
    eqAsk($officer, $a, 'Made-up: sure?');
    $this->actingAs($officer)->post('/work-hours/doubles/keep', ['entry_ids' => [$a->id, $b->id]])->assertSessionHas('status', 'The lines are accepted.');
    // Accepting settles the open question with it.
    $this->actingAs($person)->get('/work-hours')->assertDontSee('A question about these hours');
    $this->actingAs($officer)->get(EQ_DOUBLES)->assertDontSee('Madeup Twice');
});

it('corrects an entry by withdrawing it and recording the right one, after the cut-off too', function () {
    [$person, $a, $b] = eqPair();
    $officer = eqOfficer();
    $a->forceFill(['note' => 'Made-up note'])->save();
    eqAsk($officer, $a);
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '7']);
    $this->travelTo(CarbonImmutable::parse('2027-09-20 10:00'));

    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2027-01-14', 'hours' => '1.5', 'note' => 'Made-up note', 'reason' => 'Made-up: it was Thursday'])
        ->assertSessionHasNoErrors()->assertRedirect('/work-hours');

    $new = Entry::query()->latest('id')->first();
    $question = EntryQuestion::query()->sole();
    expect($a->fresh()->withdrawal_reason)->toBe('Edited: Made-up: it was Thursday')
        ->and($a->fresh()->hours)->toBe(2.0)
        ->and($new->id)->toBeGreaterThan($b->id)
        ->and($new->hours)->toBe(1.5)->and($new->work_date->toDateString())->toBe('2027-01-14')
        ->and($new->task_id)->toBe($a->task_id)->and($new->credit_contact_id)->toBe($person->id)->and($new->entered_by)->toBe($person->id)
        ->and($question->replacement_entry_id)->toBe($new->id)->and($question->answered_by)->toBe($person->id);
});

it('shows officers that a line which is still a double was corrected', function () {
    [$person, $a] = eqPair();
    $officer = eqOfficer();
    eqAsk($officer, $a);
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2027-01-15', 'hours' => '1', 'reason' => 'Made-up: less time'])->assertSessionHasNoErrors();

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertSee('Madeup Twice edited it, 20 Jan 2027: Made-up: less time');
});

it('refuses a correction that changes nothing, leaves the period or is ahead, and keeps the entry', function (array $input, string $field) {
    [$person, $a] = eqPair();
    eqAsk(eqOfficer(), $a);

    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/correct", $input + ['work_date' => '2027-01-15', 'hours' => '2', 'reason' => 'Made-up'])
        ->assertSessionHasErrors($field);
    expect($a->fresh()->withdrawn_at)->toBeNull()->and(Entry::query()->count())->toBe(2)->and(EntryQuestion::query()->sole()->answered_at)->toBeNull();
})->with([
    'nothing different' => [[], 'hours'],
    'another period' => [['work_date' => '2026-12-30'], 'work_date'],
    'tomorrow' => [['work_date' => '2027-01-21'], 'work_date'],
    'before they joined the group' => [['work_date' => '2027-01-02', 'hours' => '30'], 'hours'],
    'over the day' => [['hours' => '14'], 'hours'],
    'no reason' => [['hours' => '1', 'reason' => ' '], 'reason'],
]);

it('lets the day go down on a day that stays over the maximum', function () {
    [$person, $a, $b] = eqPair();
    Entry::factory()->create(['worker_contact_id' => $person->id, 'work_date' => '2027-01-15', 'hours' => 16]);
    eqAsk(eqOfficer(), $b);

    $this->actingAs($person)->post("/work-hours/entries/{$b->id}/correct", ['work_date' => '2027-01-15', 'hours' => '1', 'reason' => 'Made-up'])->assertSessionHasNoErrors();
    expect($b->fresh()->withdrawn_at)->not->toBeNull();
});

it('lets the person withdraw an entry they are asked about after the cut-off, and back to My hours', function () {
    [$person, $a] = eqPair();
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '7']);
    $this->travelTo(CarbonImmutable::parse('2027-09-20 10:00'));
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden();

    eqAsk(eqOfficer(), $a);
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/withdraw", ['reason' => 'Made-up: twice', 'back' => '/work-hours'])->assertRedirect('/work-hours');
    expect($a->fresh()->withdrawn_by)->toBe($person->id);
});

it('asks the carer when the person has no log-in', function () {
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Terry', 'last_name' => 'Tenant', 'email' => null]);
    $carer = Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
    CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);
    [, $a] = eqPair($person);
    eqAsk(eqOfficer(), $a);

    Mail::assertSent(EntryQuestioned::class, fn (EntryQuestioned $mail) => $mail->hasTo($carer->email) && str_contains($mail->render(), 'the hours of Terry Tenant'));
    $page = '/work-hours?person='.$person->id;
    $this->actingAs($carer)->get('/')->assertOk()->assertSee('Answer a question about Terry Tenant’s hours.')->assertSee('href="'.$page.'"', false);
    $this->actingAs($carer)->get($page)->assertOk()->assertSee('A question about these hours');
    $this->actingAs($carer)->get('/work-hours')->assertDontSee('A question about these hours');
    $this->actingAs($carer)->post("/work-hours/entries/{$a->id}/confirm")->assertRedirect($page);
    expect(EntryQuestion::query()->sole()->answered_by)->toBe($carer->id);
    $this->actingAs($carer)->get('/')->assertDontSee('Answer a question');
});

it('leaves the lines of someone who cannot log in to an officer, who corrects or withdraws with a reason', function () {
    [, $a, $b] = eqPair(Contact::factory()->withoutLogin()->create(['first_name' => 'Madeup', 'last_name' => 'Offline']));
    $officer = eqOfficer();

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertDontSee('Ask about it')->assertSee("correct-entry-{$a->id}", false)->assertSee("withdraw-entry-{$a->id}", false);
    $this->actingAs($officer)->post("/work-hours/entries/{$a->id}/ask", ['question' => 'Made-up'])->assertSessionHasErrors('question');
    $this->actingAs($officer)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2027-01-15', 'hours' => '1', 'reason' => 'Made-up: they said one'])->assertRedirect(EQ_DOUBLES);
    $this->actingAs($officer)->post("/work-hours/entries/{$b->id}/withdraw", ['reason' => 'Made-up', 'back' => EQ_DOUBLES])->assertRedirect(EQ_DOUBLES);

    expect(Entry::query()->whereNull('withdrawn_at')->sole()->hours)->toBe(1.0);
    $this->actingAs(eqOfficer('bookkeepers'))->post('/work-hours/entries/'.Entry::query()->latest('id')->value('id').'/correct', ['work_date' => '2027-01-15', 'hours' => '2', 'reason' => 'Made-up'])->assertForbidden();
});

it('bills an unanswered entry as recorded, and then takes no more questions or answers that change it', function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    [$person, $a] = eqPair(date: '2026-12-10');
    $officer = eqOfficer('finance-team');
    $this->actingAs($officer)->post("/work-hours/entries/{$a->id}/ask", ['question' => 'Made-up'])->assertSessionHasNoErrors();
    $this->actingAs($officer)->post('/work-hours/periods/2026-07-01/bill')->assertSessionHasNoErrors();

    expect($a->fresh()->withdrawn_at)->toBeNull();
    $this->actingAs($person)->get('/work-hours')->assertDontSee('A question about these hours');
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/correct", ['work_date' => '2026-12-10', 'hours' => '1', 'reason' => 'Made-up'])->assertSessionHasErrors('reason');
    $this->actingAs($officer)->post('/work-hours/entries/'.Entry::query()->where('id', '!=', $a->id)->value('id').'/ask', ['question' => 'Made-up'])->assertSessionHasErrors('question');
});

it('keeps the typed question and answer out of the audit trail in clear', function () {
    [$person, $a] = eqPair();
    eqAsk(eqOfficer(), $a, 'Made-up secret question');
    $this->actingAs($person)->post("/work-hours/entries/{$a->id}/confirm", ['answer' => 'Made-up secret answer']);

    $rows = AuditEntry::query()->where('subject_type', (new EntryQuestion)->getMorphClass())->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->map(fn (AuditEntry $row) => json_encode($row->getAttributes()))->implode(' '))->not->toContain('Made-up secret');
});

it('lets no officer ask themselves, for their own hours or those of someone they look after', function () {
    $officer = eqOfficer();
    [, $own] = eqPair($officer);
    $child = Contact::factory()->withoutLogin()->create(['first_name' => 'Terry', 'last_name' => 'Tenant']);
    CarerLink::factory()->create(['contact_id' => $child->id, 'carer_contact_id' => $officer->id, 'from' => '2020-01-01']);
    [, $looked] = eqPair($child);

    $this->actingAs($officer)->get(EQ_DOUBLES)->assertOk()->assertDontSee('Ask about it');
    foreach ([$own, $looked] as $entry) {
        $this->actingAs($officer)->post("/work-hours/entries/{$entry->id}/ask", ['question' => 'Made-up'])
            ->assertSessionHasErrors(['question' => 'You would be asking yourself. Another officer asks about this entry.']);
    }
    expect(EntryQuestion::query()->count())->toBe(0);

    eqAsk(eqOfficer('finance-team'), $own);
    expect(EntryQuestion::query()->sole()->entry_id)->toBe($own->id);
});

it('asks only about a possible double', function () {
    $person = Contact::factory()->inGroup('residents')->create();
    $entry = Entry::factory()->create(['worker_contact_id' => $person->id, 'work_date' => '2027-01-15', 'hours' => 2]);

    $this->actingAs(eqOfficer())->post("/work-hours/entries/{$entry->id}/ask", ['question' => 'Made-up'])
        ->assertSessionHasErrors(['question' => 'This entry is not a possible double any more.']);
    expect(EntryQuestion::query()->count())->toBe(0);
});
