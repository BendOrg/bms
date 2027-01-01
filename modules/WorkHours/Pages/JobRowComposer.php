<?php

namespace Modules\WorkHours\Pages;

use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\WorkHours\Models\BoardJob;

/** Whether a job in a task list is one the viewer took, so its row offers them "Record hours". */
class JobRowComposer
{
    public function __construct(private readonly Request $request) {}

    public function compose(View $view): void
    {
        /** @var BoardJob $job */
        $job = $view->getData()['task']->boardJob;

        $view->with('mine', $job->isTaken() && (int) $job->taken_by_contact_id === $this->request->user()?->id);
    }
}
