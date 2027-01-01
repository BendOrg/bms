<?php

namespace Modules\WorkHours\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\PeriodBillLine;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\WorkHoursServiceProvider;
use RuntimeException;

/** What work hours holds about a person: their entries and sheets, jobs they took, and the files that go with them. */
class WorkHoursPersonalData extends BasePersonalData
{
    /** Tables that record who withdrew a row; currency_choices keeps the name it had in the register (#130). */
    private const WITHDRAWABLE = ['wh_projects', 'wh_tasks', 'wh_paper_sheets', 'wh_entries', 'wh_exemptions', 'wh_board_jobs', 'wh_period_bills', 'wh_org_deals', 'currency_choices', 'wh_entry_questions'];

    public function module(): string
    {
        return WorkHoursServiceProvider::KEY;
    }

    public function references(): array
    {
        $kept = [
            ['wh_paper_sheets', 'contact_id'], ['wh_entries', 'worker_contact_id'], ['wh_entries', 'credit_contact_id'],
            ['wh_board_jobs', 'taken_by_contact_id'], ['wh_exemptions', 'contact_id'], ['wh_org_deals', 'contact_id'],
            // Who received a bill when it was made (#191); kept, like the payer's name beside it (#202).
            ['wh_period_bill_lines', 'payer_contact_id'],
        ];
        $actor = [
            ['wh_paper_sheets', 'received_by'], ['wh_paper_sheets', 'checked_by'], ['wh_entries', 'entered_by'],
            ['wh_entries', 'double_confirmed_by'], ['wh_entries', 'double_kept_by'], ['wh_board_jobs', 'posted_by'],
            ['wh_board_jobs', 'checked_by'], ['wh_tasks', 'added_by'], ['wh_tasks', 'approved_by'],
            ['wh_tasks', 'declined_by'], ['wh_tasks', 'closed_by'], ['wh_projects', 'completed_by'], ['wh_period_bills', 'billed_by'], ['wh_org_deals', 'created_by'],
            ['wh_entry_questions', 'asked_by'], ['wh_entry_questions', 'answered_by'],
        ];
        foreach (self::WITHDRAWABLE as $table) {
            $actor[] = [$table, 'withdrawn_by'];
        }

        return [
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::KEPT), $kept),
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::ACTOR), $actor),
        ];
    }

    /**
     * Deletes the scans of their sheets and the photos of jobs they took; the paths are cleared through the
     * models, so each is audited. A file that will not go stops the removal with the path kept, so it can be
     * retried. Returns how many files were removed (a path whose file was already missing is cleared, not counted).
     */
    public function wipeFiles(Contact $c): int
    {
        $removed = 0;

        $sheets = PaperSheet::query()->where('contact_id', $c->id)->whereNotNull('scan_path')->get();
        foreach ($sheets as $sheet) {
            $removed += $this->deleteFile($sheet->scan_path) ? 1 : 0;
            $sheet->scan_path = null;
            $sheet->removedWithPersonalData = true;
            $sheet->save();
        }

        $jobs = BoardJob::query()->where('taken_by_contact_id', $c->id)->whereNotNull('claim_photo_path')->get();
        foreach ($jobs as $job) {
            $removed += $this->deleteFile($job->claim_photo_path) ? 1 : 0;
            $job->claim_photo_path = null;
            $job->removedWithPersonalData = true;
            $job->save();
        }

        return $removed;
    }

    /** Deletes the file; true when it was there and is gone, false when it was already missing. */
    private function deleteFile(string $path): bool
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return false;
        }
        $disk->delete($path);
        if ($disk->exists($path)) {
            throw new RuntimeException("The file {$path} could not be deleted, so nothing was cleared for it. Try again.");
        }

        return true;
    }

    /** A billed period's line was made out to them (#191), whether or not its mark was withdrawn later. */
    public function hadBills(Contact $c): bool
    {
        return PeriodBillLine::query()->where('payer_contact_id', $c->id)->exists();
    }

    /** They belong to a lot or household that a period still running bills. */
    public function billsStillOpen(Contact $c): bool
    {
        $today = BendDate::todayString();

        foreach (WhPeriod::query()->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->get() as $period) {
            if ($this->wasIn($c, $period)) {
                return true;
            }
        }

        return false;
    }

    /** The start of the day after the last period they were in that has ended: when it closed. */
    public function billsClosedAt(Contact $c): ?CarbonImmutable
    {
        $today = BendDate::todayString();

        foreach (WhPeriod::query()->where('ends_on', '<', $today)->orderByDesc('ends_on')->get() as $period) {
            if ($this->wasIn($c, $period)) {
                return CarbonImmutable::parse($period->ends_on->toDateString(), BendDate::TIMEZONE)->addDay()->startOfDay();
            }
        }

        return null;
    }

    /** Whether they lived on or owned a lot during the period. */
    private function wasIn(Contact $c, WhPeriod $period): bool
    {
        $register = app(RegisterReader::class);
        $from = CarbonImmutable::parse($period->starts_on);
        $to = CarbonImmutable::parse($period->ends_on);

        return $register->staysBetween($from, $to, contactId: $c->id) !== []
            || $register->ownershipsBetween($from, $to, contactId: $c->id) !== [];
    }
}
