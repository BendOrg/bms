<?php

namespace Modules\WorkHours\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Privacy\PersonalData;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\WhPeriod;
use RuntimeException;

/** What work hours holds about a person: their entries and sheets, jobs they took, and the files that go with them. */
class WorkHoursPersonalData implements PersonalData
{
    /** Tables that record who withdrew a row. */
    private const WITHDRAWABLE = ['wh_projects', 'wh_tasks', 'wh_paper_sheets', 'wh_entries', 'wh_exemptions', 'wh_board_jobs', 'wh_period_bills'];

    public function module(): string
    {
        return 'workhours';
    }

    public function references(): array
    {
        $kept = [
            ['wh_paper_sheets', 'contact_id'], ['wh_entries', 'worker_contact_id'], ['wh_entries', 'credit_contact_id'],
            ['wh_board_jobs', 'taken_by_contact_id'], ['wh_exemptions', 'contact_id'],
        ];
        $actor = [
            ['wh_paper_sheets', 'received_by'], ['wh_paper_sheets', 'checked_by'], ['wh_entries', 'entered_by'],
            ['wh_entries', 'double_confirmed_by'], ['wh_entries', 'double_kept_by'], ['wh_board_jobs', 'posted_by'],
            ['wh_board_jobs', 'checked_by'], ['wh_tasks', 'added_by'], ['wh_tasks', 'approved_by'],
            ['wh_tasks', 'declined_by'], ['wh_tasks', 'closed_by'], ['wh_projects', 'completed_by'], ['wh_period_bills', 'billed_by'],
        ];
        foreach (self::WITHDRAWABLE as $table) {
            $actor[] = [$table, 'withdrawn_by'];
        }

        return [
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::KEPT), $kept),
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::ACTOR), $actor),
        ];
    }

    public function blockers(Contact $c): array
    {
        return [];
    }

    public function endOnRemoval(Contact $c, string $reason): void {}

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

    public function isOnRoll(Contact $c): bool
    {
        return false;
    }

    public function leftRollOn(Contact $c): ?CarbonImmutable
    {
        return null;
    }

    public function hadBills(Contact $c): bool
    {
        return false;
    }

    /** They belong to a lot or household that a period still running bills. */
    public function billsStillOpen(Contact $c): bool
    {
        $today = CarbonImmutable::today()->toDateString();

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
        $today = CarbonImmutable::today()->toDateString();

        foreach (WhPeriod::query()->where('ends_on', '<', $today)->orderByDesc('ends_on')->get() as $period) {
            if ($this->wasIn($c, $period)) {
                return CarbonImmutable::parse($period->ends_on->toDateString(), config('app.timezone'))->addDay()->startOfDay();
            }
        }

        return null;
    }

    /** Whether they lived on or owned a lot during the period. */
    private function wasIn(Contact $c, WhPeriod $period): bool
    {
        $from = $period->starts_on->toDateString();
        $to = $period->ends_on->toDateString();

        return Occupancy::current()->where('contact_id', $c->id)->where('moved_in', '<=', $to)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $from))->exists()
            || LotOwner::current()->where('contact_id', $c->id)->where('owned_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $from))->exists();
    }
}
