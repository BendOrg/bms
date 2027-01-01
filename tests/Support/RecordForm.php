<?php

namespace Tests\Support;

use Illuminate\Support\Arr;

/** What the Record time form sends (#466): the task on its own, then its lines. */
final class RecordForm
{
    private const TASK = ['task_id', 'project_id', 'new_task_name'];

    /**
     * One line, given flat.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function line(array $input): array
    {
        return Arr::only($input, self::TASK) + ['lines' => [Arr::except($input, self::TASK)]];
    }

    /**
     * Several lines on one task.
     *
     * @param  array<string, mixed>  $task
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public static function lines(array $task, array $lines): array
    {
        return Arr::only($task, self::TASK) + ['lines' => $lines];
    }
}
