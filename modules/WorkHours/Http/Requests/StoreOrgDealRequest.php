<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\WorkHours\Obligations\OrgArrangement;

/** An organisation's deal change from its contact page (#412). OrgDeals::add() makes the rules about billed periods. */
class StoreOrgDealRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-wh-org-deals');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'arrangement' => ['required', Rule::enum(OrgArrangement::class)],
            'decision_ref' => ['required', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'contact_id.*' => 'Pick the organisation.',
            'from_date.*' => 'Give the first day the change applies, as year-month-day.',
            'arrangement.*' => 'Say what the organisation pays for work hours from then.',
            'decision_ref.required' => 'Name the decision behind the deal, for example "CC 3 Mar 2027".',
            'decision_ref.max' => 'The decision reference can be at most 80 characters.',
            'notes.max' => 'The note can be at most 500 characters.',
        ];
    }
}
