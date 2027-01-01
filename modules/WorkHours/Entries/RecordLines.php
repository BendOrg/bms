<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Entry;

/**
 * Saves several lines of hours on one task in one go (#466), all of them or none. Each line goes through
 * RecordEntry, so a line is checked against the ones above it too: a double, or a day above its maximum.
 */
class RecordLines
{
    /** What RecordEntry refuses about the task, which the lines share; everything else is about one line. */
    private const ABOUT_THE_TASK = ['task_id', 'project_id', 'new_task_name'];

    public function __construct(private readonly RecordEntry $record) {}

    /**
     * @param  array<string, mixed>  $task  task_id, or project_id with new_task_name
     * @param  array<int|string, array<string, mixed>>  $lines  RecordEntry's other input, a line each
     * @return list<Entry>
     *
     * @throws ValidationException with every refused line's problems, under lines.<number>.<field>
     */
    public function handle(Contact $by, array $task, array $lines): array
    {
        return DB::transaction(function () use ($by, $task, $lines) {
            $this->lockWorkers($by, $lines);

            $entries = [];
            $problems = [];
            foreach ($lines as $number => $line) {
                try {
                    $entry = $this->record->handle($by, $task + $line);
                    // A new task is added with its first line; the others go on it.
                    $task = ['task_id' => $entry->task_id];
                    $entries[] = $entry;
                } catch (ValidationException $refused) {
                    foreach ($refused->errors() as $field => $messages) {
                        $problems[in_array($field, self::ABOUT_THE_TASK, true) ? $field : "lines.{$number}.{$field}"] = $messages;
                    }
                }
            }
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            return $entries;
        }, 3);
    }

    /**
     * Every worker's row, in one order and before the first audited save: that save holds the audit trail until
     * the end, and two people saving lines for the same workers must not wait for each other.
     *
     * @param  array<int|string, array<string, mixed>>  $lines
     */
    private function lockWorkers(Contact $by, array $lines): void
    {
        $ids = array_map(fn (array $line): int => is_numeric($line['worker_contact_id'] ?? null) ? (int) $line['worker_contact_id'] : $by->id, $lines);
        Contact::query()->whereKey(array_unique($ids))->orderBy('id')->lockForUpdate()->get(['id']);
    }
}
