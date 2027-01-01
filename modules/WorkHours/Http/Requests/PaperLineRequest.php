<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Entries\EntryRules;

/** A line entered from a handed-in paper sheet: the sheet's person did the work, so no worker or carry-over is sent. */
class PaperLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-paper-sheets');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(EntryRules::clean($this->only(['work_date', 'hours', 'note', 'new_task_name'])));
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return EntryRules::rules(EntryRules::wantsNewTask($this->all()));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return EntryRules::messages();
    }

    /**
     * The input for RecordEntry: a picked task, or ("new" picked) a project with the new task's name.
     *
     * @return array<string, mixed>
     */
    public function entryInput(): array
    {
        return $this->only([
            ...(EntryRules::wantsNewTask($this->all()) ? ['project_id', 'new_task_name'] : ['task_id']),
            'work_date', 'hours', 'note', 'credit_contact_id', 'not_a_double',
        ]);
    }
}
