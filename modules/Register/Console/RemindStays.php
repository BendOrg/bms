<?php

namespace Modules\Register\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Support\BendDate;
use Modules\Register\Mail\StayPastEnd;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\StaysToSettle;

/**
 * Nightly: asks a lot's owners by email, once, whether a stay past its expected end is over (#452). The stay keeps the
 * expected end it was reminded for, so a second run sends nothing, and a stay that is made longer is asked about again.
 * Only ends of the last days are mailed about, so an old record never is. A stay no owner can settle shows to the
 * officers, under Changes by owners and residents.
 */
class RemindStays extends Command
{
    protected $signature = 'register:remind-stays';

    protected $description = 'Ask lot owners whether stays past their expected end are over';

    public function handle(StaysToSettle $stays): int
    {
        $since = BendDate::today()->subDays((int) config('register.stay_reminder_days_back'))->toDateString();
        $ids = $stays->pastEnd()->where('expected_until', '>=', $since)->orderBy('id')->pluck('id');

        $sent = 0;
        foreach ($ids as $id) {
            $stay = DB::transaction(function () use ($id, $stays): ?Occupancy {
                $stay = $stays->pastEnd()->whereKey($id)->lockForUpdate()->first();
                if ($stay === null || $stay->getRawOriginal('end_reminded_for') === $stay->getRawOriginal('expected_until')) {
                    return null;
                }
                if ($stays->ownersFor($stay)->isEmpty()) {
                    return null;
                }
                $stay->end_reminded_for = $stay->expected_until;
                $stay->save();

                return $stay;
            });
            if ($stay === null) {
                continue;
            }
            foreach ($stays->ownersFor($stay) as $owner) {
                Mail::to($owner)->queue(new StayPastEnd($stay));
                $sent++;
            }
        }
        $this->info("{$sent} reminders about stays past their expected end.");

        return self::SUCCESS;
    }
}
