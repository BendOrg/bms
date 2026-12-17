<?php

namespace Modules\Core\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Core\Support\BendDate;
use Throwable;

/**
 * The nightly check of confirmed removals that still wait. A request waits for two things side by side:
 * the bills (over once Finance Team said they are settled, after the last period the person was in
 * closed and their final account was done, and none is still open; at once for someone who never had
 * bills) and the roll (over once the person is off the NA Roll and core.roll_keep_years, as in force
 * that night, after they left has passed; at once for someone never on it). When both are over, the rest of the
 * person's data is wiped. A blank keeping period leaves roll data alone: the job finishes the others,
 * says so once, and exits 1. A request that fails is reported by number, the others still run, and the
 * job exits 1.
 */
class FinishRemovals extends Command
{
    protected $signature = 'core:finish-removals';

    protected $description = 'Wipe the files of confirmed removals still left, and the rest of the data of removal requests whose waits are over';

    public function handle(Removals $removals, PersonalDataRegistry $registry): int
    {
        $today = BendDate::today();
        $finished = 0;
        $noSetting = 0;
        $failed = 0;

        // The files of every confirmed removal: confirm() wipes them once it commits, and a file that would not
        // go then is tried again here (#322). Only what is still there is touched.
        foreach (RemovalRequest::query()->whereNotNull('confirmed_at')->whereIn('status', [RemovalRequest::WAITING, RemovalRequest::DONE])->orderBy('id')->get() as $request) {
            try {
                $removals->wipeFiles($request);
            } catch (Throwable $e) {
                Log::error('The files of a removal request could not be wiped', ['request' => $request->id, 'class' => $e::class, 'at' => $e->getFile().':'.$e->getLine()]);
                $this->error("The files of removal request #{$request->id} could not be wiped: ".$e::class);
                $failed++;
            }
        }

        foreach (RemovalRequest::query()->where('status', RemovalRequest::WAITING)->orderBy('id')->get() as $request) {
            // One request that fails is reported by number and the others still run.
            try {
                $outcome = $this->check($request, $removals, $registry, $today);
            } catch (Throwable $e) {
                // The message may carry the person's data (a query's values), so neither the log nor the
                // console gets it: only the kind and where it happened.
                Log::error('Removal request could not be finished', ['request' => $request->id, 'class' => $e::class, 'at' => $e->getFile().':'.$e->getLine()]);
                $this->error("Removal request #{$request->id} could not be finished: ".$e::class);
                $failed++;

                continue;
            }
            if ($outcome === 'no-setting') {
                $noSetting++;
            } elseif ($outcome === 'finished') {
                $finished++;
            }
        }

        $this->info("{$finished} removal ".($finished === 1 ? 'request was' : 'requests were').' finished.');
        if ($noSetting > 0) {
            // The scheduler throws the console away, so the log keeps it too (as an error: LOG_LEVEL=error).
            $message = "Policy setting '".Removals::SETTING."' is not set: roll data of {$noSetting} removal requests waits.";
            Log::error($message);
            $this->error($message);
        }

        return $noSetting > 0 || $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Finishes the request if both its waits are over: 'finished', 'waiting', or 'no-setting'. */
    private function check(RemovalRequest $request, Removals $removals, PersonalDataRegistry $registry, CarbonImmutable $today): string
    {
        $person = Contact::query()->findOrFail($request->contact_id);

        // A statement made before a period they were in closed, or before their final account was done,
        // no longer counts: the request waits and Finance Team sees it in its queue again.
        $billsOver = ! $registry->hadBills($person)
            || ($registry->billsStatementStands($person, $request->bills_settled_at) && ! $registry->billsStillOpen($person));

        if ($registry->onRoll($person)) {
            // Still on the roll: the keeping period has not started.
            $rollOver = false;
        } elseif ($registry->leftRollOn($person) === null) {
            $rollOver = true;
        } else {
            // The keeping period in force tonight, not the one at confirmation: a raised setting waits
            // longer, and a lowered one never shortens a wait already shown. The column keeps the later.
            $until = $removals->rollUntil($person);
            if ($until === null) {
                return 'no-setting';
            }
            if ($request->roll_until === null || $until->toDateString() > $request->roll_until->toDateString()) {
                $request->roll_until = $until->toDateString();
                $request->save();
            }
            $rollOver = $request->roll_until->toDateString() < $today->toDateString();
        }

        if (! $billsOver || ! $rollOver) {
            return 'waiting';
        }
        $removals->finishRest($request);

        return 'finished';
    }
}
