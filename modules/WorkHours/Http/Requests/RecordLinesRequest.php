<?php

namespace Modules\WorkHours\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;
use Modules\WorkHours\Entries\EntryRules;
use Modules\WorkHours\Models\BoardJob;

/** Record time (#466): one task, picked or new, and the lines of hours worked on it. */
class RecordLinesRequest extends FormRequest
{
    /** What each line sends on to RecordLines. */
    private const LINE_FIELDS = ['work_date', 'hours', 'note', 'worker_contact_id', 'credit_contact_id', 'count_in_period', 'not_a_double'];

    /** Someone who records neither their own hours nor anyone else's (the auditor) is refused before the form is checked. */
    public function authorize(): bool
    {
        return Gate::any(['record-own-hours', 'record-for-others']);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(EntryRules::clean($this->only(['new_task_name'])));
        // The task steps offer a new task under each project as "new:<project>" (#417): that is "new" on that project.
        $taskId = $this->input('task_id');
        if (is_string($taskId) && preg_match('/^new:(\d+)$/', $taskId, $m) === 1) {
            $this->merge(['task_id' => 'new', 'project_id' => $m[1]]);
        }
        // A job the person took from the board is offered as "job:<task>" (#476).
        if (is_string($taskId) && preg_match('/^job:(\d+)$/', $taskId, $m) === 1) {
            $this->merge(['task_id' => $m[1]]);
        }
        $lines = $this->input('lines');
        if (is_array($lines)) {
            $this->merge(['lines' => array_map(fn (mixed $line): mixed => is_array($line) ? EntryRules::clean($line) : $line, $lines)]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $rules = EntryRules::rules(EntryRules::wantsNewTask($this->all()));
        $task = Arr::only($rules, ['new_task_name']);
        $line = Arr::except($rules, ['new_task_name']);

        return $task + [
            'job_completed' => ['nullable', 'boolean'],
            'photo' => CompleteBoardJobRequest::PHOTO_RULES,
            'lines' => ['bail', 'required', 'array', 'max:'.config()->integer('workhours.lines_per_save')],
            'lines.*' => ['array'],
        ] + Arr::mapWithKeys($line, fn (array $rule, string $field): array => ["lines.*.{$field}" => $rule]);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $messages = EntryRules::messages();

        return $messages + CompleteBoardJobRequest::PHOTO_MESSAGES
            + Arr::mapWithKeys($messages, fn (string $message, string $key): array => ["lines.*.{$key}" => $message])
            + [
                'lines.max' => 'Record at most '.config()->integer('workhours.lines_per_save').' lines at a time.',
                'lines.*.array' => 'Give at least one line with a date and hours.',
                'lines.*' => 'Give at least one line with a date and hours.',
            ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->hasFile('photo') && ! $this->boolean('job_completed') && $this->job() !== null) {
                $validator->errors()->add('photo', 'The photo is of the finished job. Tick "Job completed" too, or leave the photo out.');
            }
        }];
    }

    /** The picked job when "Job completed" is ticked. On any other task the tick says nothing: the form hides it there. */
    public function completedJob(): ?BoardJob
    {
        return $this->boolean('job_completed') ? $this->job() : null;
    }

    private function job(): ?BoardJob
    {
        $taskId = $this->input('task_id');

        return is_numeric($taskId) ? BoardJob::query()->where('task_id', (int) $taskId)->first() : null;
    }

    /**
     * The task for RecordLines: a picked one, or ("new" picked) a project with the new task's name.
     *
     * @return array<string, mixed>
     */
    public function taskInput(): array
    {
        return $this->only(EntryRules::wantsNewTask($this->all()) ? ['project_id', 'new_task_name'] : ['task_id']);
    }

    /** @return array<int|string, array<string, mixed>> the lines under the numbers the form gave them */
    public function lines(): array
    {
        return array_map(fn (array $line): array => Arr::only($line, self::LINE_FIELDS), $this->array('lines'));
    }
}
