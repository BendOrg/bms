<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Exemption;

class ExemptionController extends Controller
{
    public function index()
    {
        Gate::authorize('view-exemptions');

        return view('workhours::exemptions.index', [
            'exemptions' => Exemption::query()->with('contact')->orderByRaw('withdrawn_at is not null')->orderByDesc('from_date')->orderByDesc('id')->get(),
            'people' => Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get(),
        ]);
    }

    public function store(Request $request)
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

        (new Exemption([
            'contact_id' => $data['contact_id'],
            'from_date' => $data['from'],
            'to_date' => $data['to'] ?: null,
            'share' => $data['share'],
            'decision_ref' => trim($data['decision_ref']),
        ]))->save();

        return redirect('/work-hours/exemptions')->with('status', 'The exemption is recorded.');
    }

    public function withdraw(Request $request, Exemption $exemption)
    {
        Gate::authorize('manage-exemptions');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the exemption is withdrawn.'],
        );

        if ($exemption->withdrawn_at === null) {
            $exemption->withdraw(trim($data['reason']));
        }

        return redirect('/work-hours/exemptions')->with('status', 'The exemption is withdrawn. It stays on the list, struck through.');
    }
}
