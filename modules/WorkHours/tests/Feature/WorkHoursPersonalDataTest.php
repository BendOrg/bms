<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\PeriodBillLine;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Storage::fake('local');
    WorkHoursRulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

it('deletes their scans and photos, clears the paths and marks the entries', function () {
    $person = Contact::factory()->withoutLogin()->create();
    $other = Contact::factory()->withoutLogin()->create();
    Storage::disk('local')->put('paper/a.pdf', 'x');
    Storage::disk('local')->put('board/b.jpg', 'x');
    Storage::disk('local')->put('paper/c.pdf', 'x');
    $sheet = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/a.pdf']);
    $job = BoardJob::factory()->create(['taken_by_contact_id' => $person->id, 'claim_photo_path' => 'board/b.jpg']);
    $theirs = PaperSheet::factory()->create(['contact_id' => $other->id, 'scan_path' => 'paper/c.pdf']);

    expect(app(PersonalDataRegistry::class)->wipeFiles($person))->toBe(2)
        ->and($sheet->fresh()->scan_path)->toBeNull()
        ->and($job->fresh()->claim_photo_path)->toBeNull()
        ->and($theirs->fresh()->scan_path)->toBe('paper/c.pdf')
        ->and(Storage::disk('local')->allFiles())->toBe(['paper/c.pdf'])
        ->and(AuditEntry::query()->where('subject_type', $sheet->getMorphClass())->where('subject_id', $sheet->id)->latest('id')->first()->summary)
        ->toContain('removed with personal data');
});

it('has bills still open while they belong to a household in a running period', function () {
    $person = Contact::factory()->withoutLogin()->create();
    $roll = app(PersonalDataRegistry::class);
    app(PeriodCalendar::class)->fromKey('2027-01-01');

    expect($roll->billsStillOpen($person))->toBeFalse();

    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-30']);
    expect($roll->billsStillOpen($person))->toBeFalse();

    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2026-07-01']);
    expect($roll->billsStillOpen($person))->toBeTrue();
});

it('stops and keeps the path when a file will not delete, and clears a path whose file is already gone', function () {
    $person = Contact::factory()->withoutLogin()->create();
    $gone = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/missing.pdf']);

    expect(app(PersonalDataRegistry::class)->wipeFiles($person))->toBe(0)
        ->and($gone->fresh()->scan_path)->toBeNull();

    Storage::disk('local')->put('paper/stuck.pdf', 'x');
    $stuck = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/stuck.pdf']);
    Storage::shouldReceive('disk')->with('local')->andReturn(new class
    {
        public function exists(string $p): bool
        {
            return true;
        }

        public function delete(string $p): bool
        {
            return false;
        }
    });

    expect(fn () => app(PersonalDataRegistry::class)->wipeFiles($person))->toThrow(RuntimeException::class)
        ->and($stuck->fresh()->scan_path)->toBe('paper/stuck.pdf');
});

it('keeps a work-hours note in a slot of the person who worked, and its withdrawal reason too', function () {
    $entry = Entry::factory()->create(['note' => 'Helped Zebedee Quorn after his fall']);
    $entry->withdraw('Zebedee asked us to take it off');

    $entries = AuditEntry::query()->where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)->get();
    $raw = $entries->map(fn ($e) => $e->getRawOriginal('summary').$e->getRawOriginal('after_values'))->implode("\n");
    $owners = DB::table('audit_personal')->whereIn('audit_entry_id', $entries->pluck('id'))->whereIn('slot', ['after.note', 'reason'])->pluck('contact_id', 'slot')->all();

    expect($raw)->not->toContain('Zebedee')
        ->and($owners)->toBe(['after.note' => $entry->worker_contact_id, 'reason' => $entry->worker_contact_id]);
});

it('keeps the recipient stamped on a billed line, and knows that person had bills (#191)', function () {
    $kept = collect(app(PersonalDataRegistry::class)->references())
        ->first(fn ($r) => $r->key() === 'wh_period_bill_lines.payer_contact_id');
    expect($kept?->kind)->toBe(ContactReference::KEPT);

    $payer = Contact::factory()->withoutLogin()->create();
    $bill = new PeriodBill;
    $bill->period_start = '2026-07-01';
    $bill->period_end = '2026-12-31';
    $bill->hours = 4;
    $bill->amount = 100;
    $bill->billed_by = Contact::factory()->create()->id;
    $bill->save();
    expect(app(PersonalDataRegistry::class)->hadBills($payer))->toBeFalse();

    $line = new PeriodBillLine;
    $line->period_bill_id = $bill->id;
    $line->line_no = 1;
    $line->payer = $payer->name;
    $line->payer_contact_id = $payer->id;
    $line->lot_no = '3';
    $line->hours = 4;
    $line->amount = 100;
    $line->description = 'Made-up';
    $line->currency = '';
    $line->save();

    expect(app(PersonalDataRegistry::class)->hadBills($payer))->toBeTrue();
});
