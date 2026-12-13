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

/** What work hours holds about a person: their entries and sheets, jobs they took, and the files that go with them. */
class WorkHoursPersonalData implements PersonalData
{
    /** Tables that record who withdrew a row. */
    private const WITHDRAWABLE = ['wh_projects', 'wh_tasks', 'wh_paper_sheets', 'wh_entries', 'wh_exemptions', 'wh_board_jobs'];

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
            ['wh_tasks', 'declined_by'], ['wh_tasks', 'closed_by'], ['wh_projects', 'completed_by'],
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

    /** Deletes the scans of their sheets and the photos of jobs they took; the paths are cleared through the models, so each is audited. */
    public function wipeFiles(Contact $c): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;

        foreach (PaperSheet::query()->where('contact_id', $c->id)->whereNotNull('scan_path')->get() as $sheet) {
            $disk->delete($sheet->scan_path);
            $sheet->scan_path = null;
            $sheet->removedWithPersonalData = true;
            $sheet->save();
            $deleted++;
        }
        foreach (BoardJob::query()->where('taken_by_contact_id', $c->id)->whereNotNull('claim_photo_path')->get() as $job) {
            $disk->delete($job->claim_photo_path);
            $job->claim_photo_path = null;
            $job->removedWithPersonalData = true;
            $job->save();
            $deleted++;
        }

        return $deleted;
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
            $from = $period->starts_on->toDateString();
            $to = $period->ends_on->toDateString();

            $lives = Occupancy::current()->where('contact_id', $c->id)->where('moved_in', '<=', $to)
                ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $from))->exists();
            $owns = LotOwner::current()->where('contact_id', $c->id)->where('owned_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $from))->exists();
            if ($lives || $owns) {
                return true;
            }
        }

        return false;
    }
}
