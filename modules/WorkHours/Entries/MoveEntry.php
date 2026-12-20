<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;

/**
 * Moves an hours entry to another task (#417): a fix for hours put on the wrong task. Only the task changes;
 * the worker, who it counts for, the date and the hours stay as they were, so the period's figures are the
 * same. It refuses a billed period, a withdrawn entry, an entry whose task does not count (declined or withdrawn:
 * moving it would change the period's figures), a job-board claim, and any task the Move list would not offer:
 * approved and open, in a project and group that are not withdrawn or completed.
 */
final class MoveEntry
{
    public function __construct(private readonly BilledPeriods $billed) {}

    public function move(Entry $entry, Task $to): Entry
    {
        return DB::transaction(function () use ($entry, $to): Entry {
            $current = Entry::query()->lockForUpdate()->findOrFail($entry->id);

            if ($current->getAttribute('withdrawn_at') !== null) {
                throw $this->refused('This entry was withdrawn.');
            }
            if ($current->task_id === $to->id) {
                throw $this->refused('The entry is already on that task.');
            }
            $from = Task::query()->findOrFail($current->task_id);
            // The period figures drop entries on a task that does not count; a move off it would add them back.
            if (! $from->counts()) {
                throw $this->refused("This entry's task was declined or withdrawn, so its hours do not count. Reinstate the task first.");
            }
            if ($from->is_board) {
                throw $this->refused('This entry is a job-board claim, so it stays on its job.');
            }
            // Approved and open (Task::scopeMoveTarget), the same rule as the Move picker.
            if (! Task::query()->moveTarget()->whereKey($to->id)->exists()) {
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
