<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Support\Facades\Validator;

/**
 * The form rules of one line of hours, stated once (#207): the date, the hours, the note and a
 * new task's name and scope. The record form and the paper-sheet form check them up front
 * (RecordHoursRequest), and RecordEntry checks them again for every other caller. What depends
 * on the records (the dates open, the day's maximum, the task, carry-over) stays in RecordEntry.
 */
final class EntryRules
{
    /** The fields these rules cover; text in them is trimmed before it is checked. */
    private const FIELDS = ['work_date', 'hours', 'note', 'new_task_name', 'new_task_scope'];

    /**
     * Whether the input asks for a new task: no task picked (or the form's "new" choice).
     *
     * @param  array<string, mixed>  $input
     */
    public static function wantsNewTask(array $input): bool
    {
        $taskId = $input['task_id'] ?? null;

        return $taskId === null || $taskId === '' || $taskId === 'new';
    }

    /**
     * The input with its text fields trimmed, a number given as a number kept as it is.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function clean(array $input): array
    {
        foreach (self::FIELDS as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = trim($input[$field]);
            }
            if (is_int($input[$field] ?? null) || is_float($input[$field] ?? null)) {
                $input[$field] = (string) $input[$field];
            }
        }

        return $input;
    }

    /** @return array<string, list<string>> */
    public static function rules(bool $newTask): array
    {
        $rules = [
            'work_date' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'hours' => ['bail', 'required', 'numeric', 'gt:0', 'regex:/^(\d+(\.\d{0,2})?|\.\d{1,2})$/'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
        if ($newTask) {
            $rules['new_task_name'] = ['bail', 'required', 'string', 'max:160'];
            $rules['new_task_scope'] = ['nullable', 'string', 'max:400'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'work_date.*' => 'Give the date the work was done.',
            'hours.required' => 'Give the hours as a number, for example 2.5.',
            'hours.numeric' => 'Give the hours as a number, for example 2.5.',
            'hours.gt' => 'The hours must be more than 0.',
            'hours.regex' => 'Give the hours with at most two decimals.',
            'note.*' => 'Keep the note to 255 characters.',
            'new_task_name.*' => 'Give the new task a name of up to 160 characters.',
            'new_task_scope.*' => 'Keep the scope to 400 characters.',
        ];
    }

    /**
     * Checks the input against the rules; throws a ValidationException with every problem found.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the cleaned input
     */
    public static function check(array $input): array
    {
        $input = self::clean($input);
        Validator::make($input, self::rules(self::wantsNewTask($input)), self::messages())->validate();

        return $input;
    }
}
