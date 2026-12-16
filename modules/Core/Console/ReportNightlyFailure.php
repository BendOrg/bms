<?php

namespace Modules\Core\Console;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Mail\NightlyJobFailed;
use Throwable;

/** The onFailure hook of every nightly job: mails the operations address (bms.ops_email), or logs when there is none. */
class ReportNightlyFailure
{
    public static function for(string $job): Closure
    {
        return fn () => self::report($job);
    }

    public static function report(string $job): void
    {
        $to = (array) config('bms.ops_email');
        if ($to === []) {
            Log::error("Nightly job {$job} failed, and no operations address is set (BMS_OPS_EMAIL), so nobody was mailed.");

            return;
        }

        try {
            Mail::to($to)->send(new NightlyJobFailed($job, (string) config('app.env'), now()->format('Y-m-d H:i')));
        } catch (Throwable $e) {
            Log::error("Nightly job {$job} failed, and the mail to the operations address could not be sent.", ['error' => $e::class]);
        }
    }
}
