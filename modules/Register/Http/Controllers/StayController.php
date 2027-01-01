<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\Events\PersonMovedIn;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Mail\StayRecorded;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\OwnStays;
use Modules\Register\Occupancy\StaysToSettle;
use UnexpectedValueException;

/**
 * A resident's stay at another house. Living in their own home (owner, tenant, family) is not here:
 * that affects who owes work hours, so the Secretary changes it.
 *
 * Nobody at the household vouches for a stay recorded here, so it is marked self-declared and opens no
 * lot page; it goes on the register keepers' list of changes by owners and residents; and its expected end may
 * be at most register.stay_max_months ahead (#180). What it counts for before an officer confirms it is
 * register.declared_stays_count: at once, or only once confirmed, and then a second declaration waits for
 * the first to be confirmed or ended.
 */
class StayController extends Controller
{
    public function __construct(private readonly PolicySettings $settings) {}

    public function store(Request $request, StaysToSettle $stays): RedirectResponse
    {
        $person = $this->own($request);
        $today = $this->today();

        $data = $request->validate([
            'household_id' => ['required', 'integer', Rule::exists('households', 'id')->whereNull('withdrawn_at')],
            'role' => ['required', Rule::in(OwnStays::ROLES)],
            'expected_until' => ['required', 'date_format:Y-m-d', "after_or_equal:{$today}"],
        ], [
            'household_id.required' => 'Choose the house you are staying at.',
            'role.required' => 'Say how you are staying: visitor, house-sitter or other.',
            'role.in' => 'A stay is as a visitor, house-sitter or other. Changing how you live in your own home goes to whoever keeps the register.',
            'expected_until.required' => 'Say roughly when you expect to leave.',
            'expected_until.date_format' => 'Give the date as year-month-day.',
            'expected_until.after_or_equal' => 'The date you expect to leave cannot be before today.',
        ]);

        // The cap is policy, read for today; with none set, or a blank, no stay is recorded and the page says why.
        try {
            $months = OwnStays::maxMonths($this->settings->get(OwnStays::SETTING, $today));
        } catch (MissingPolicySetting|UnexpectedValueException) {
            throw ValidationException::withMessages(['expected_until' => 'Recording your own stay is not set up yet: the BMS Application Policy does not say how far ahead a stay may run. Ask whoever keeps the register to record it.']);
        }
        $latest = CarbonImmutable::parse($today)->addMonthsNoOverflow($months)->toDateString();
        if ($data['expected_until'] > $latest) {
            throw ValidationException::withMessages(['expected_until' => "A stay you record yourself can run at most {$months} months ahead, to {$latest}. For a longer stay, ask whoever keeps the register."]);
        }

        [$stay, $waits] = DB::transaction(function () use ($person, $data, $today) {
            // The person is locked first, so two declarations at different houses cannot both pass the check
            // below; then the household, as a move-in locks it (Moves), so a double click cannot record the
            // stay twice (#193).
            Contact::query()->lockForUpdate()->findOrFail($person->id);
            // An unconfirmed declaration of theirs that has not ended: while the policy says declared stays
            // count only once confirmed, it waits for an officer before they may declare another (#180).
            $unconfirmed = Occupancy::current()->where('contact_id', $person->id)->where('self_declared', true)
                ->notEndedBy($today)->exists();
            $atOnce = $this->declaredStaysCountAtOnce($today, ask: $unconfirmed);
            if ($unconfirmed && ! $atOnce) {
                throw ValidationException::withMessages(['household_id' => 'You have a stay of your own that is not yet confirmed. Whoever keeps the register confirms it first; or end it on My details if it is over, and then record the new one.']);
            }
            $household = Household::current()->lockForUpdate()->findOrFail($data['household_id']);
            $already = Occupancy::current()->where('contact_id', $person->id)->where('household_id', $household->id)
                ->notEndedBy($today)
                ->lockForUpdate()->exists();
            if ($already) {
                throw ValidationException::withMessages(['household_id' => 'You already live or stay at that house.']);
            }

            $stay = new Occupancy;
            $stay->contact_id = $person->id;
            $stay->household_id = $household->id;
            $stay->role = $data['role'];
            $stay->moved_in = $today;
            $stay->expected_until = $data['expected_until'];
            $stay->self_declared = true;
            $stay->save();

            OwnerChange::record($household->lot, $person, 'declared_stay', $stay, $person, $household);
            PersonMovedIn::dispatch(RegisterReader::stayOf($stay));

            return [$stay, $atOnce === false];
        }, 3);

        // The lot's owner confirms it (#452); an officer does where no owner can log in.
        $owners = $stays->ownersFor($stay);
        foreach ($owners as $owner) {
            Mail::to($owner)->queue(new StayRecorded($stay));
        }

        return redirect()->route('register.me')->with('status', match (true) {
            $waits && $owners->isNotEmpty() => 'Your stay is recorded. It counts once the lot\'s owner or whoever keeps the register confirms it. The owner has been asked.',
            $waits => 'Your stay is recorded. It counts once whoever keeps the register confirms it.',
            $owners->isNotEmpty() => 'Your stay is recorded. The lot\'s owner has been asked to confirm it.',
            default => 'Your stay is recorded.',
        });
    }

    /**
     * Whether a declared stay counts at once, as the policy says today. It decides something only when the
     * person already has an unconfirmed declaration ($ask): then a missing or bad value stops the declaration
     * with a message. Otherwise it only picks the status message, and a missing or bad value gives null.
     */
    private function declaredStaysCountAtOnce(string $today, bool $ask): ?bool
    {
        try {
            return OwnStays::declaredCountOn($this->settings, $today);
        } catch (MissingPolicySetting|UnexpectedValueException) {
            if (! $ask) {
                return null;
            }
            throw ValidationException::withMessages(['household_id' => 'Recording another stay of your own is not set up yet: the BMS Application Policy does not say what a stay you record yourself counts for. Ask whoever keeps the register to record it.']);
        }
    }

    public function leave(Request $request, int $occupancy): RedirectResponse
    {
        $person = $this->own($request);
        $today = $this->today();

        DB::transaction(function () use ($person, $occupancy, $today) {
            $stay = Occupancy::current()->lockForUpdate()->findOrFail($occupancy);
            abort_unless($stay->contact_id === $person->id && in_array($stay->role, OwnStays::ROLES, true) && $stay->expected_until !== null, 403);
            abort_if($stay->moved_out !== null && $stay->moved_out->toDateString() <= $today, 404);

            // A stay raises no final account; the rule (ruling K) is the occupancy's own.
            $stay->endOn(max($today, $stay->moved_in->toDateString()), $today);
        }, 3);

        return redirect()->route('register.me')->with('status', 'Thank you. Your stay has ended.');
    }

    private function own(Request $request)
    {
        return $request->user();
    }

    private function today(): string
    {
        return BendDate::todayString();
    }
}
