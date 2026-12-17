<?php

namespace Modules\WorkHours\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\WorkHours\Entries\PaperSheets;

/** A paper sheet handed in: whose it is, the day, the total written on it and an optional scan. */
class LogPaperSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-paper-sheets');
    }

    /** @return array<string, mixed> */
    public function rules(PolicySettings $settings): array
    {
        return [
            'contact_id' => ['required', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds()), function (string $attribute, mixed $value, Closure $fail) {
                if (Contact::query()->find((int) $value)?->isOrganisation()) {
                    $fail('A paper sheet belongs to a person, not an organisation.');
                }
            }],
            'received_date' => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:today', function (string $attribute, mixed $value, Closure $fail) use ($settings) {
                // The limit in force on the day of logging; a missing one stops the page with its name (#202).
                $today = BendDate::todayString();
                $logDays = PaperSheets::logDaysOn($settings, $today);
                $daysAgo = (int) BendDate::startOf((string) $value)->diffInDays(BendDate::startOf($today));
                if ($daysAgo > $logDays) {
                    $fail("A sheet must be logged within {$logDays} days of the day it was handed in, as the Work Contributions Policy sets. This one was handed in {$daysAgo} days ago.");
                }
            }],
            'hours_on_sheet' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999.99'],
            'scan' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:5120'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'contact_id.required' => 'Pick the person whose sheet it is.',
            'contact_id.exists' => 'Pick the person whose sheet it is.',
            'received_date.required' => 'Give the day the sheet was handed in.',
            'received_date.date_format' => 'Give the day the sheet was handed in.',
            'received_date.before_or_equal' => 'The day it was handed in cannot be in the future.',
            'hours_on_sheet.*' => 'Give the total hours written on the sheet, for example 7.5.',
            'scan.mimes' => 'The scan must be a photo or image: JPEG, PNG, WebP or HEIC.',
            'scan.max' => 'The scan must be 5 MB or smaller.',
            'scan.file' => 'The scan did not upload; try again.',
        ];
    }
}
