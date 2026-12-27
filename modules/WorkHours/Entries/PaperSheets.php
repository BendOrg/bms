<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\PaperSheet;
use Throwable;
use UnexpectedValueException;

/** Logs a handed-in paper sheet under the year's next number, P-<year>-<nnn> (#207). */
class PaperSheets
{
    /** The policy setting: the most days between a sheet's hand-in date and the day it is logged (#202). */
    public const LOG_DAYS_SETTING = 'wh.paper_sheet_log_days';

    /**
     * The most days a sheet handed in before the day may be logged, from the version in force on the day.
     * A missing or blank setting stops with MissingPolicySetting; anything but a whole number of days, with
     * UnexpectedValueException.
     */
    public static function logDaysOn(PolicySettings $settings, string $day): int
    {
        $value = trim($settings->get(self::LOG_DAYS_SETTING, $day));
        if ($value === '') {
            throw MissingPolicySetting::for(self::LOG_DAYS_SETTING, $day);
        }
        if (! ctype_digit($value)) {
            throw new UnexpectedValueException("Policy setting '".self::LOG_DAYS_SETTING."' is not a whole number of days: '{$value}'.");
        }

        return (int) $value;
    }

    /** @param  string  $receivedDate  the day it was handed in, as Y-m-d (checked by LogPaperSheetRequest) */
    public function log(Contact $by, int $contactId, string $receivedDate, float $hoursOnSheet, ?UploadedFile $scan): PaperSheet
    {
        // A random name on the private disk; the uploaded file's own name is never kept. Stored before
        // the transaction, so no file work holds the audit trail's lock (rule 14).
        $path = $scan !== null ? $scan->store('workhours/paper-sheets', 'local') : null;
        $path = $path === false ? null : $path;

        // The year's sheets are locked and the next number taken; two saves at once can still meet on
        // the gap lock (a deadlock, retried) or the unique ref (tried once more, with the next number) (#210).
        $log = fn () => DB::transaction(function () use ($by, $contactId, $receivedDate, $hoursOnSheet, $path) {
            $prefix = 'P-'.substr($receivedDate, 0, 4).'-';
            // Locks the year's sheets (and the gap after them) so two saves cannot take the same number.
            $last = PaperSheet::query()->where('ref', 'like', $prefix.'%')->lockForUpdate()->pluck('ref')
                ->map(fn (string $ref) => (int) substr($ref, strlen($prefix)))
                ->max() ?? 0;

            $sheet = new PaperSheet;
            $sheet->ref = $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
            $sheet->contact_id = $contactId;
            $sheet->received_date = $receivedDate;
            $sheet->received_by = $by->id;
            $sheet->hours_on_sheet = $hoursOnSheet;
            $sheet->status = 'to_enter';
            $sheet->scan_path = $path;
            $sheet->save();

            return $sheet;
        }, 2);

        try {
            try {
                return $log();
            } catch (UniqueConstraintViolationException) {
                return $log();
            }
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /**
     * The people a sheet handed in on the day can belong to: everyone who lived at Bend or owned a lot there on
     * some day its lines may carry, the dates open on the day it was handed in (#417).
     *
     * @return Collection<int, Contact>
     */
    public static function people(RecordingWindow $window, RegisterReader $register, CarbonImmutable $received): Collection
    {
        return RecordEntry::owingOn($register, $window->earliest($received), $received)->orderBy('first_name')->orderBy('last_name')->get();
    }
}
