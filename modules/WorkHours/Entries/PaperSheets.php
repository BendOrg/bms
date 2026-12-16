<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\PaperSheet;
use Throwable;

/** Logs a handed-in paper sheet under the year's next number, P-<year>-<nnn> (#207). */
class PaperSheets
{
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
}
