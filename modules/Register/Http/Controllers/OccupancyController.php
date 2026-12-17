<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Requests\MoveInRules;
use Modules\Register\Http\Requests\MoveOutRules;
use Modules\Register\Http\Requests\StayEndRules;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\Moves;

/** Moving a resident into a household and out again, and which resident receives its bills (edit-register). */
class OccupancyController extends Controller
{
    public function __construct(private readonly Moves $moves, private readonly Agencies $agencies) {}

    public function moveInForm(Request $request, int $household): View
    {
        $household = Household::current()->with('lot')->findOrFail($household);
        $today = $this->today();

        // After a refused save the form comes back with what was sent: show the help for that role and date.
        $role = array_key_exists((string) old('role'), Occupancy::ROLES) ? old('role') : 'tenant';
        $movedIn = $this->day(old('moved_in'));
        $settingError = $this->moves->settingErrorFor($movedIn->toDateString());

        return view('register::occupancies.move-in', [
            'household' => $household,
            'people' => Contact::offerable()->people()->orderBy('last_name')->orderBy('first_name')->get(),
            'roles' => Occupancy::ROLES,
            'hasAgreement' => $household->agreementInForce() !== null,
            'settingError' => $settingError,
            'selectedRole' => $role,
            'movedInDay' => $movedIn,
            'agencies' => $this->agencies->list(),
            'today' => $today,
            'latest' => $this->latestMoveIn(),
        ]);
    }

    /**
     * The help beside the role on the move-in form, again for the role and date being typed (htmx, #130): what
     * the modules add to the page slot register.move-in.role, or why a move-in on that day cannot go ahead.
     * Anyone logged in may ask; it tells nothing about a person.
     */
    public function roleHelp(Request $request): View
    {
        $role = (string) $request->query('role');
        abort_unless(array_key_exists($role, Occupancy::ROLES), 422, 'Unknown role.');
        // The help follows the move-in date being typed; with no date yet it is today's.
        $movedIn = trim((string) $request->query('moved_in'));
        abort_unless($movedIn === '' || $this->moves->isDate($movedIn), 422, 'Give the moving-in date as year-month-day.');
        $day = $this->day($movedIn);

        return view('register::occupancies._role-help', [
            'role' => $role,
            'movedInDay' => $day,
            'problem' => $this->moves->settingErrorFor($day->toDateString()),
        ]);
    }

    public function moveIn(Request $request, int $household): RedirectResponse
    {
        $household = Household::current()->findOrFail($household);
        $latest = $this->latestMoveIn();

        $data = $request->validate([
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds()), function (string $attribute, mixed $value, Closure $fail) {
                if (Contact::query()->find((int) $value)?->isOrganisation()) {
                    $fail('An organisation cannot live on a lot. Choose a person, such as the one we write to for it.');
                }
            }],
            'first_name' => ['nullable', 'required_without:contact_id', 'string', 'max:100'],
            'last_name' => ['nullable', 'required_without:contact_id', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            ...MoveInRules::rules(array_keys(Occupancy::ROLES), $latest),
            // A listed agency's id; Moves checks it is on the list.
            'household_agency' => ['nullable', 'string', 'max:20'],
        ], [
            'first_name.required_without' => 'Choose someone from the list, or type a first name.',
            'last_name.required_without' => 'Choose someone from the list, or type a last name.',
            'household_agency.max' => 'Choose an agency from the list.',
            ...MoveInRules::messages($latest),
        ]);

        [$occupancy, $leftFrom, $raised] = $this->moves->moveIn($household, $data, $request->boolean('move_out_elsewhere'));

        $status = "{$occupancy->contact->name} now lives in {$household->label}";
        if ($leftFrom->isNotEmpty()) {
            $status .= ', and has moved out of '.$leftFrom->implode(' and ');
        }
        $status .= '.'.($raised ? ' A final account is now on the list of final accounts to do.' : '');

        return redirect()->route('register.lots.show', $household->lot_id)->with('status', $status);
    }

    public function moveOutForm(int $occupancy): View
    {
        $occupancy = $this->openOccupancy($occupancy);

        return view('register::occupancies.move-out', [
            'occupancy' => $occupancy,
            'today' => $this->today(),
            'needsFinalAccount' => $this->needsFinalAccount($occupancy),
        ]);
    }

    public function moveOut(Request $request, int $occupancy): RedirectResponse
    {
        $occupancy = $this->openOccupancy($occupancy);

        $data = MoveOutRules::validate($request, $occupancy, $this->today());

        [, $raised] = $this->moves->moveOut($occupancy->id, $data['moved_out'], $data['notes'] ?? null);

        $name = $occupancy->contact->name;

        return redirect()->route('register.lots.show', $occupancy->household->lot_id)->with('status', $raised
            ? "{$name} has moved out. A final account is now on the list of final accounts to do."
            : "{$name} has moved out.");
    }

    /** A stay's expected end moves, for a stay that runs longer or shorter than planned (#325). */
    public function expectedUntil(Request $request, int $occupancy): RedirectResponse
    {
        $stay = $this->openOccupancy($occupancy);
        abort_unless($stay->isStay(), 404);
        $data = StayEndRules::validate($request, $stay);

        $this->moves->changeExpectedEnd($stay->id, $data['expected_until']);

        return redirect()->route('register.lots.show', $stay->household->lot_id)
            ->with('status', 'The stay is now expected to end on '.date('j M Y', strtotime($data['expected_until'])).'.');
    }

    /** The household's bills go to this resident. The tick only moves to someone living there as their home. */
    public function receivesBills(int $occupancy): RedirectResponse
    {
        $chosen = DB::transaction(function () use ($occupancy) {
            $chosen = Occupancy::current()->with(['contact', 'household'])->whereNull('moved_out')->lockForUpdate()->findOrFail($occupancy);
            abort_if($chosen->isStay(), 404);
            Occupancy::moveBillsTickTo($chosen);

            return $chosen;
        }, 3);

        return redirect()->route('register.lots.show', $chosen->household->lot_id)
            ->with('status', "Bills for household {$chosen->household->label} now go to {$chosen->contact->name}.");
    }

    private function openOccupancy(int $id): Occupancy
    {
        return Occupancy::current()->with(['contact', 'household.lot'])->whereNull('moved_out')->findOrFail($id);
    }

    private function needsFinalAccount(Occupancy $occupancy): bool
    {
        return ! $occupancy->isStay();
    }

    /** The Bend local date as a moment, today when none is given. */
    private function day(?string $date): CarbonInterface
    {
        return $this->moves->day($date);
    }

    private function latestMoveIn(): string
    {
        return $this->moves->latestMoveIn();
    }

    private function today(): string
    {
        return $this->moves->today();
    }
}
