<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Support\Facades\Gate;

/** A line entered from a handed-in paper sheet: the sheet's person did the work, so no worker or carry-over is sent. */
class PaperLineRequest extends RecordHoursRequest
{
    protected const FIELDS = ['task_id', 'project_id', 'new_task_name', 'new_task_scope', 'work_date', 'hours', 'note', 'credit_contact_id', 'not_a_double'];

    public function authorize(): bool
    {
        return Gate::allows('manage-paper-sheets');
    }
}
