<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Entries\EntryRules;

/**
 * A line of hours from the record form. The rules are EntryRules; who may record for whom,
 * the dates open and the day's maximum are RecordEntry's to check.
 */
class RecordHoursRequest extends FormRequest
{
    /** The fields the form sends on to RecordEntry. */
    protected const FIELDS = ['task_id', 'project_id', 'new_task_name', 'new_task_scope', 'work_date', 'hours', 'note', 'credit_contact_id', 'worker_contact_id', 'not_a_double', 'count_in_period'];

    /** Someone who records neither their own hours nor anyone else's (the auditor) is refused before the form is checked. */
    public function authorize(): bool
    {
        return Gate::any(['record-own-hours', 'record-for-others']);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(EntryRules::clean($this->only(['work_date', 'hours', 'note', 'new_task_name', 'new_task_scope'])));
        // The task steps offer a new task under each project as "new:<project>" (#417): that is "new" on that project.
        $taskId = $this->input('task_id');
        if (is_string($taskId) && preg_match('/^new:(\d+)$/', $taskId, $m) === 1) {
            $this->merge(['task_id' => 'new', 'project_id' => $m[1]]);
        }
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
     * The input for RecordEntry: a picked task, or ("new" picked) a project with the new task's name and scope.
     *
     * @return array<string, mixed>
     */
    public function entryInput(): array
    {
        $input = $this->only(static::FIELDS);
        if (EntryRules::wantsNewTask($input)) {
            unset($input['task_id']);
        } else {
            unset($input['project_id'], $input['new_task_name'], $input['new_task_scope']);
        }

        return $input;
    }
}
