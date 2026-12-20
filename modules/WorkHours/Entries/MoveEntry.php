<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;

/**
 * Moves an hours entry to another task (#417): a fix for hours put on the wrong task. Only the task changes;
 * the worker, who it counts for, the date and the hours stay as they were, so the period's figures are the
 * same. It still refuses a billed period, a withdrawn entry, and any task the Record time list would not offer.
 */
final class MoveEntry
{
    public function __construct(private readonly BilledPeriods $billed) {}

    public function move(Entry $entry, Task $to, Contact $by): Entry
    {
        return DB::transaction(function () use ($entry, $to): Entry {
            $current = Entry::query()->lockForUpdate()->findOrFail($entry->id);

            if (Entry::current()->whereKey($current->id)->doesntExist()) {
                throw $this->refused('This entry was withdrawn.');
            }
            if ($current->task_id === $to->id) {
                throw $this->refused('The entry is already on that task.');
            }
            // The same rule as the Record time list: a listed task of a project still going (Task::scopeOpen).
            if (! Task::query()->open()->whereKey($to->id)->exists()) {
                throw $this->refused('Pick an approved task that is still open.');
            }
            $bill = $this->billed->billedForEntry($current);
            if ($bill !== null) {
                $this->billed->refuse($bill, 'task_id', 'Moving this entry');
            }

            $current->task_id = $to->id;
            $current->save();

            return $current;
        }, 3);
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['task_id' => $message]);
    }
}
