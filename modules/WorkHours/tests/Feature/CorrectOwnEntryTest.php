<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\GroupMembership;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Entries\CorrectEntry;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Tests\Support\GroupsFixture;
use Tests\Support\WorkHoursRulesFixture;

// A person puts their own slip right while its date can still be recorded (#462).

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save(['wh.cutoff_days' => '30']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    $this->task = Task::factory()->create(['name' => 'Made-up weeding']);
    $this->me = GroupsFixture::member($this->task->project->group, null, '2026-12-15');
    Occupancy::factory()->create(['contact_id' => $this->me->id, 'moved_in' => '2020-01-01']);
});

function slipEntry(array $over = []): Entry
{
    $me = test()->me;

    return Entry::factory()->create($over + [
        'task_id' => test()->task->id, 'worker_contact_id' => $me->id, 'credit_contact_id' => $me->id, 'entered_by' => $me->id,
        'work_date' => '2027-01-15', 'hours' => 3, 'note' => 'Made-up note',
    ]);
}

function slipSave(Contact $by, Entry $entry, array $over = [])
{
    return test()->actingAs($by)->post(route('wh.entries.correct', $entry->id, false), $over + [
        'work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up note', 'back' => 'record', 'dialog' => 'correct-entry-'.$entry->id,
    ]);
}

it('corrects an entry from Record time without a reason, and keeps the old one withdrawn', function () {
    $entry = slipEntry();

    $html = $this->actingAs($this->me)->get('/work-hours/record')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="correct-entry-'.$entry->id.'"')
        ->toContain('Edit the entry')->not->toContain('Correct')
        // Withdraw comes last (#385).
        ->and(strpos($html, 'data-dialog-open="correct-entry-'))->toBeLessThan(strpos($html, 'data-dialog-open="withdraw-'));

    slipSave($this->me, $entry)->assertRedirect('/work-hours/record')->assertSessionHasNoErrors();

    $new = Entry::query()->whereNull('withdrawn_at')->sole();
    expect($entry->fresh()->withdrawal_reason)->toBe('Edited')
        ->and($new->hours)->toBe(2.0)->and($new->task_id)->toBe($this->task->id)->and($new->note)->toBe('Made-up note');
});

it('takes any day that can still be recorded, also in another period, and joins the group from it', function () {
    $entry = slipEntry(['work_date' => '2027-01-02']);

    slipSave($this->me, $entry, ['work_date' => '2026-06-20'])->assertSessionHasErrors('work_date');
    slipSave($this->me, $entry, ['work_date' => '2027-01-21'])->assertSessionHasErrors('work_date');
    slipSave($this->me, $entry, ['work_date' => '2026-12-10'])->assertSessionHasNoErrors();

    expect(Entry::query()->whereNull('withdrawn_at')->sole()->work_date->toDateString())->toBe('2026-12-10')
        ->and(GroupMembership::query()->whereNull('withdrawn_at')->where('contact_id', $this->me->id)->sole()->from_date->toDateString())->toBe('2026-12-10');
});

it('refuses a correction that changes nothing or goes over the day', function () {
    $entry = slipEntry();
    slipEntry(['hours' => 10, 'note' => 'Other']);

    slipSave($this->me, $entry, ['hours' => '3'])->assertSessionHasErrors('hours');
    slipSave($this->me, $entry, ['hours' => '7'])->assertSessionHasErrors('hours');
    expect($entry->fresh()->withdrawn_at)->toBeNull();
});

it('offers no correction once the date is closed, on another\'s entry, a paper line, a board claim or a withdrawn entry', function () {
    $paper = slipEntry(['paper_sheet_id' => PaperSheet::factory()->create(['contact_id' => $this->me->id])->id]);
    $claim = slipEntry(['task_id' => Task::factory()->board()->create()->id]);
    $gone = slipEntry();
    $gone->withdraw('Made-up');
    foreach ([$paper, $claim, $gone] as $entry) {
        slipSave($this->me, $entry)->assertForbidden();
    }

    $entry = slipEntry();
    slipSave(GroupsFixture::resident(), $entry)->assertForbidden();
    $this->travelTo(CarbonImmutable::parse('2027-09-20 10:00'));
    slipSave($this->me, $entry)->assertForbidden();
    $this->actingAs($this->me)->get('/work-hours/record')->assertOk()->assertDontSee('data-dialog-open="correct-entry-'.$entry->id.'"', false);
});

it('leaves an entry an officer asked about to the person, not to whoever typed it in', function () {
    $this->me->forceFill(['password' => 'made-up-password'])->save();
    $officer = Contact::factory()->inGroup('finance-team')->create(['details_confirmed_at' => now()]);
    $entry = slipEntry(['entered_by' => $officer->id]);
    $withdraw = fn () => $this->actingAs($officer)->post(route('wh.entries.withdraw', $entry->id, false), ['reason' => 'Made-up']);

    // Their own typing slip, as long as nobody asked.
    $this->actingAs($officer)->get('/work-hours/record')->assertOk()->assertSee('data-dialog-open="correct-entry-'.$entry->id.'"', false);

    $question = EntryQuestion::factory()->create(['entry_id' => $entry->id]);
    slipSave($officer, $entry)->assertForbidden();
    slipSave($officer, $entry, ['reason' => 'Made-up'])->assertForbidden();
    $withdraw()->assertForbidden();
    $this->actingAs($officer)->get('/work-hours/record')->assertOk()->assertDontSee('data-dialog-open="correct-entry-'.$entry->id.'"', false);
    expect($question->fresh()->answered_at)->toBeNull()->and($entry->fresh()->withdrawn_at)->toBeNull();

    // The person answers by correcting it, and says what was wrong.
    slipSave($this->me, $entry)->assertSessionHasErrors('reason');
    slipSave($this->me, $entry, ['reason' => 'Made-up: two hours'])->assertSessionHasNoErrors();
    expect($question->fresh()->answered_by)->toBe($this->me->id)->and($question->fresh()->answer)->toBe('Made-up: two hours');
});

it('refuses a correction without a reason when the question came in meanwhile', function () {
    $entry = slipEntry();
    $question = EntryQuestion::factory()->create(['entry_id' => $entry->id]);

    expect(fn () => app(CorrectEntry::class)->correct($this->me, $entry, ['work_date' => '2027-01-15', 'hours' => '2', 'note' => null], null, true))
        ->toThrow(ValidationException::class, 'An officer has just asked about this entry');
    expect($question->fresh()->answered_at)->toBeNull()->and($entry->fresh()->withdrawn_at)->toBeNull();
});
