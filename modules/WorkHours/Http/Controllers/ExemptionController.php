<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Obligations\BilledPeriods;

class ExemptionController extends Controller
{
    public function index(BilledPeriods $billed, RegisterReader $register): View
    {
        Gate::authorize('view-exemptions');

        // Whoever lives here or owns a lot, and those who left since the last billed period (ever, when none is billed): their hours can still change.
        $since = $billed->openFrom() ?? CarbonImmutable::parse('1900-01-01');

        return view('workhours::exemptions.index', [
            'exemptions' => Exemption::query()->with('contact')->orderByRaw('withdrawn_at is not null')->orderByDesc('from_date')->orderByDesc('id')->paginate(50),
            'people' => Contact::offerable()->people()->whereKey($register->livingOrOwningIds($since, $this->always()))->orderBy('first_name')->orderBy('last_name')->get(),
        ]);
    }

    public function store(Request $request, BilledPeriods $billed, RegisterReader $register): RedirectResponse
    {
        Gate::authorize('manage-exemptions');

        $data = $request->validate([
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds()), function (string $attribute, mixed $value, Closure $fail) {
                if (Contact::query()->find((int) $value)?->isOrganisation()) {
                    $fail('An organisation owes no hours, so it cannot be exempt. Pick a person.');
                }
            }],
            'from' => ['required', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            // The column keeps two decimals, so a share below 0.01 would be stored as 0.
            'share' => ['required', 'numeric', 'decimal:0,2', 'gte:0.01', 'lte:1'],
            'decision_ref' => ['required', 'string', 'max:80'],
        ], [
            'contact_id.required' => 'Pick the person.',
            'contact_id.exists' => 'Pick a person from the list.',
            'from.required' => 'Give the first exempt day.',
            'to.after_or_equal' => 'The last exempt day cannot be before the first.',
            'share.*' => 'The share must be between 0.01 and 1, with at most two decimals.',
            'decision_ref.required' => 'Give the decision, for example "CC 3 Mar 2027".',
            'decision_ref.max' => 'The decision reference can be at most 80 characters.',
        ]);

        $from = CarbonImmutable::parse($data['from']);
        $to = ($data['to'] ?? null) ? CarbonImmutable::parse($data['to']) : null;
        // Somebody who had left by then owes nothing to be exempt from (#452).
        if (! in_array((int) $data['contact_id'], $register->livingOrOwningIds($from, $to ?? $this->always()), true)) {
            throw ValidationException::withMessages(['contact_id' => 'This person did not live here or own a lot on any of these days, so they owe no hours to be exempt from.']);
        }

        $bill = $billed->billedWithin($from, $to);
        if ($bill !== null) {
            $billed->refuse($bill, 'from', 'An exemption on these days');
        }

        $exemption = new Exemption;
        $exemption->contact_id = $data['contact_id'];
        $exemption->from_date = $data['from'];
        $exemption->to_date = ($data['to'] ?? null) ?: null;
        $exemption->share = $data['share'];
        $exemption->decision_ref = trim($data['decision_ref']);
        $exemption->save();

        return redirect()->route('wh.exemptions.index')->with('status', 'The exemption is recorded.');
    }

    public function withdraw(Request $request, Exemption $exemption, BilledPeriods $billed): RedirectResponse
    {
        Gate::authorize('manage-exemptions');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the exemption is withdrawn.'],
        );

        if ($exemption->withdrawn_at === null) {
            $bill = $billed->billedWithin(CarbonImmutable::parse($exemption->from_date->toDateString()), $exemption->to_date === null ? null : CarbonImmutable::parse($exemption->to_date->toDateString()));
            if ($bill !== null) {
                $billed->refuse($bill, 'exemption', 'Withdrawing this exemption');
            }
            $exemption->withdraw(trim($data['reason']));
        }

        return redirect()->route('wh.exemptions.index')->with('status', 'The exemption is withdrawn. It stays on the list, struck through.');
    }

    /** The end of an open-ended exemption, and of looking ahead for someone who is still to move in. */
    private function always(): CarbonImmutable
    {
        return CarbonImmutable::parse('9999-12-31');
    }
}
