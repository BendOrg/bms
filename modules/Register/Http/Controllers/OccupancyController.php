<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Moves;
use Modules\Register\Register\RoleHelp;

class OccupancyController extends Controller
{
    public function __construct(private readonly Moves $moves) {}

    public function moveInForm(Request $request, int $household)
    {
        Gate::authorize('edit-register');
        $household = Household::current()->with('lot')->findOrFail($household);
        $today = $this->today();

        // After a refused save the form comes back with what was sent: show the help for that role and date.
        $on = RoleHelp::dayFor($this->day(old('moved_in')));
        $role = array_key_exists((string) old('role'), Occupancy::ROLES) ? old('role') : 'tenant';
        $workHoursOn = app(ModuleRegistry::class)->isOn('workhours');
        $settingError = $workHoursOn ? $this->moves->settingErrorFor($on->toDateString()) : null;

        return view('register::occupancies.move-in', [
            'household' => $household,
            'people' => Contact::offerable()->people()->orderBy('last_name')->orderBy('first_name')->get(),
            'roles' => Occupancy::ROLES,
            'hasAgreement' => $household->agreementInForce() !== null,
            'settingError' => $settingError,
            'roleHelp' => $workHoursOn && $settingError === null ? RoleHelp::for($role, $on) : null,
            'selectedRole' => $role,
            'today' => $today,
            'latest' => $this->latestMoveIn(),
        ]);
    }

    public function moveIn(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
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
            'role' => ['required', Rule::in(array_keys(Occupancy::ROLES))],
            'moved_in' => ['required', 'date_format:Y-m-d', "before_or_equal:{$latest}"],
            'expected_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:moved_in'],
            'managing_agent' => ['nullable', 'string', 'max:500', 'prohibited_unless:role,tenant'],
        ], [
            'first_name.required_without' => 'Choose someone from the list, or type a first name.',
            'last_name.required_without' => 'Choose someone from the list, or type a last name.',
            'managing_agent.prohibited_unless' => 'Only a tenant has a managing agent.',
            'role.required' => 'Choose how they live here.',
            'role.in' => 'Choose how they live here.',
            'moved_in.required' => 'Give the moving-in date as year-month-day.',
            'moved_in.date_format' => 'Give the moving-in date as year-month-day.',
            'moved_in.before_or_equal' => 'The moving-in date can be at most a year from today ('.$latest.').',
            'expected_until.date_format' => 'Give the date as year-month-day.',
            'expected_until.after_or_equal' => 'The expected end cannot be before the moving-in date.',
        ]);

        [$occupancy, $leftFrom, $raised] = $this->moves->moveIn($household, $data, $request->boolean('move_out_elsewhere'));

        $status = "{$occupancy->contact->name} now lives in {$household->label}";
        if ($leftFrom->isNotEmpty()) {
            $status .= ', and has moved out of '.$leftFrom->implode(' and ');
        }
        $status .= '.'.($raised ? " A final account is now on the finance team's list." : '');

        return redirect("/register/lots/{$household->lot_id}")->with('status', $status);
    }

    public function moveOutForm(int $occupancy)
    {
        Gate::authorize('edit-register');
        $occupancy = $this->openOccupancy($occupancy);

        return view('register::occupancies.move-out', [
            'occupancy' => $occupancy,
            'today' => $this->today(),
            'needsFinalAccount' => $this->needsFinalAccount($occupancy),
        ]);
    }

    public function moveOut(Request $request, int $occupancy): RedirectResponse
    {
        Gate::authorize('edit-register');
        $occupancy = $this->openOccupancy($occupancy);
        $today = $this->today();
        $movedIn = $occupancy->moved_in->toDateString();

        $data = $request->validate([
            'moved_out' => ['required', 'date_format:Y-m-d', "after_or_equal:{$movedIn}", "before_or_equal:{$today}"],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'moved_out.required' => 'Give the moving-out date as year-month-day.',
            'moved_out.date_format' => 'Give the moving-out date as year-month-day.',
            'moved_out.after_or_equal' => 'The moving-out date is before the day they moved in ('.$movedIn.').',
            'moved_out.before_or_equal' => 'The moving-out date cannot be after today ('.$today.').',
        ]);

        [, $raised] = $this->moves->moveOut($occupancy->id, $data['moved_out'], $data['notes'] ?? null);

        $name = $occupancy->contact->name;

        return redirect("/register/lots/{$occupancy->household->lot_id}")->with('status', $raised
            ? "{$name} has moved out. A final account is now on the finance team's list."
            : "{$name} has moved out.");
    }

    /** The household's bills go to this resident. The tick only moves to someone living there as their home. */
    public function receivesBills(int $occupancy): RedirectResponse
    {
        Gate::authorize('edit-register');

        $chosen = DB::transaction(function () use ($occupancy) {
            $chosen = Occupancy::current()->with(['contact', 'household'])->whereNull('moved_out')->lockForUpdate()->findOrFail($occupancy);
            abort_if($chosen->isStay(), 404);
            Occupancy::moveBillsTickTo($chosen);

            return $chosen;
        }, 3);

        return redirect("/register/lots/{$chosen->household->lot_id}")
            ->with('status', "Bills for household {$chosen->household->label} now go to {$chosen->contact->name}.");
    }

    /** The managing agent of a tenant's stay: changed later by whoever edits the register, audited. */
    public function managingAgent(Request $request, int $occupancy): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $request->validate(['managing_agent' => ['nullable', 'string', 'max:500']]);

        $occupancy = $this->moves->setManagingAgent($occupancy, $data['managing_agent'] ?? null);

        return redirect("/register/lots/{$occupancy->household->lot_id}")
            ->with('status', $occupancy->managing_agent === null ? 'The managing agent is cleared.' : 'The managing agent is saved.');
    }

    public function roleHelp(Request $request)
    {
        $role = (string) $request->query('role');
        abort_unless(array_key_exists($role, Occupancy::ROLES), 422, 'Unknown role.');

        // The help follows the move-in date being typed; with no date yet it is today's.
        $movedIn = trim((string) $request->query('moved_in'));
        abort_unless($movedIn === '' || $this->isDate($movedIn), 422, 'Give the moving-in date as year-month-day.');

        // The managing agent field comes along, out of band, for the tenant role only.
        $agentField = view('register::partials.managing-agent', ['show' => $role === 'tenant', 'oob' => true, 'value' => (string) $request->query('managing_agent')])->render();

        if (! app(ModuleRegistry::class)->isOn('workhours')) {
            return view('register::partials.role-help-empty').$agentField;
        }

        try {
            $text = RoleHelp::for($role, RoleHelp::dayFor($this->day($movedIn)));
            $missing = false;
        } catch (MissingPolicySetting $e) {
            $text = $e->getMessage();
            $missing = true;
        }

        return view('register::partials.role-help', ['text' => $text, 'missing' => $missing]).$agentField;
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

    private function isDate(string $value): bool
    {
        return $this->moves->isDate($value);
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
