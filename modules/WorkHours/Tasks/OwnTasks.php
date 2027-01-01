<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;

/**
 * The tasks a person has recorded hours on (#472): starred on the task lists, and listed at the top of them. It goes by
 * the hours they worked, not by entries they typed in for others, and a withdrawn entry does not count.
 */
final class OwnTasks
{
    /**
     * Those that still take hours, the one last worked on first. `last_worked` is the day of their latest entry.
     *
     * @return Collection<int, Task>
     */
    public static function open(Contact $person): Collection
    {
        return Task::query()->moveTarget()
            ->whereHas('entries', fn ($entries) => self::workedBy($entries, $person))
            ->withMax(['entries as last_worked' => fn ($entries) => self::workedBy($entries, $person)], 'work_date')
            ->withCasts(['last_worked' => 'date'])
            ->with('project.group.parent')
            ->orderByDesc('last_worked')->orderBy('name')->orderBy('id')
            ->get();
    }

    public static function includes(Contact $person, Task $task): bool
    {
        return self::workedBy(Entry::query()->where('task_id', $task->id), $person)->exists();
    }

    /**
     * @template TBuilder of Builder<*>
     *
     * @param  TBuilder  $entries
     * @return TBuilder
     */
    private static function workedBy(Builder $entries, Contact $person): Builder
    {
        $entries->where('worker_contact_id', $person->id)->whereNull('withdrawn_at');

        return $entries;
    }
}
