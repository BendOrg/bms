<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Group;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Throwable;

/**
 * Paper sheets for residents who do not use the web: print a sheet, log the sheet when it
 * is handed in, enter its lines and check them against the total written on it.
 */
class PaperSheetController extends Controller
{
    public function index()
    {
        Gate::authorize('manage-paper-sheets');

        $sheets = PaperSheet::query()
            ->with('contact')
            ->withSum(['entries as entered_hours' => fn ($query) => $query->whereNull('withdrawn_at')], 'hours')
            ->orderByDesc('received_date')
            ->orderByDesc('id')
            ->paginate(50);

        return view('workhours::paper.index', [
            'sheets' => $sheets,
            'people' => $this->people(),
            'today' => CarbonImmutable::now()->startOfDay(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('manage-paper-sheets');

        $data = $request->validate([
            'contact_id' => ['required', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds()), function (string $attribute, mixed $value, Closure $fail) {
                if (Contact::query()->find((int) $value)?->isOrganisation()) {
                    $fail('A paper sheet belongs to a person, not an organisation.');
                }
            }],
            'received_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'hours_on_sheet' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999.99'],
            'scan' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:5120'],
        ], [
            'contact_id.required' => 'Pick the person whose sheet it is.',
            'contact_id.exists' => 'Pick the person whose sheet it is.',
            'received_date.required' => 'Give the day the sheet was handed in.',
            'received_date.date_format' => 'Give the day the sheet was handed in.',
            'received_date.before_or_equal' => 'The day it was handed in cannot be in the future.',
            'hours_on_sheet.*' => 'Give the total hours written on the sheet, for example 7.5.',
            'scan.mimes' => 'The scan must be a photo or image: JPEG, PNG, WebP or HEIC.',
            'scan.max' => 'The scan must be 5 MB or smaller.',
            'scan.file' => 'The scan did not upload; try again.',
        ]);

        // A random name on the private disk; the uploaded file's own name is never kept.
        $scan = $request->file('scan');
        $path = $scan !== null ? $scan->store('workhours/paper-sheets', 'local') : null;

        // The year's sheets are locked and the next number taken; two saves at once can still meet on
        // the gap lock (a deadlock, retried) or the unique ref (tried once more, with the next number) (#210).
        $log = fn () => DB::transaction(function () use ($request, $data, $path) {
            $year = substr($data['received_date'], 0, 4);
            $prefix = 'P-'.$year.'-';
            // Locks the year's sheets (and the gap after them) so two saves cannot take the same number.
            $last = PaperSheet::query()->where('ref', 'like', $prefix.'%')->lockForUpdate()->pluck('ref')
                ->map(fn (string $ref) => (int) substr($ref, strlen($prefix)))
                ->max() ?? 0;

            $sheet = new PaperSheet;
            $sheet->ref = $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
            $sheet->contact_id = (int) $data['contact_id'];
            $sheet->received_date = $data['received_date'];
            $sheet->received_by = $request->user()->id;
            $sheet->hours_on_sheet = (float) $data['hours_on_sheet'];
            $sheet->status = 'to_enter';
            $sheet->scan_path = $path;
            $sheet->save();

            return $sheet;
        }, 2);

        try {
            try {
                $sheet = $log();
            } catch (UniqueConstraintViolationException) {
                $sheet = $log();
            }
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return redirect('/work-hours/paper/'.$sheet->id)->with('status', 'Sheet '.$sheet->ref.' is logged. Write the number on the paper sheet, then enter its lines.');
    }

    public function show(PaperSheet $sheet, RecordingWindow $window, PolicySettings $settings)
    {
        Gate::authorize('manage-paper-sheets');

        $received = CarbonImmutable::parse($sheet->received_date->toDateString());
        $rules = WorkHoursRules::forPeriod((new PeriodCalendar($settings))->containing($received), $settings);

        $groups = Group::query()->whereNull('withdrawn_at')->with('parent')->get()
            ->sortBy(fn (Group $group) => $group->label(), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
        $projects = Project::query()
            ->whereNull('completed_at')
            ->whereNull('withdrawn_at')
            ->whereIn('group_id', $groups->pluck('id'))
            ->with(['tasks' => fn ($query) => $query->open()->orderBy('name')])
            ->orderBy('name')
            ->get()
            ->groupBy('group_id');

        $entries = Entry::query()
            ->where('paper_sheet_id', $sheet->id)
            ->with(['task.project.group.parent', 'creditTo'])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get();

        return view('workhours::paper.show', [
            'sheet' => $sheet->load('contact'),
            'entries' => $entries,
            'mayWithdraw' => $sheet->withdrawn_at === null && $entries->every(fn (Entry $entry) => $entry->withdrawn_at !== null),
            'enteredTotal' => self::enteredTotal($sheet),
            'earliest' => $window->earliest($received),
            'received' => $received,
            'maxHours' => RecordEntry::number($rules->maxHoursPerDay),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            'people' => $this->people(),
            'names' => Contact::query()->whereIn('id', array_filter([$sheet->received_by, $sheet->checked_by]))->get()->mapWithKeys(fn (Contact $c) => [$c->id => $c->name]),
        ]);
    }

    public function storeLine(Request $request, PaperSheet $sheet, RecordEntry $record)
    {
        Gate::authorize('manage-paper-sheets');

        $input = $request->only(['task_id', 'project_id', 'new_task_name', 'new_task_scope', 'work_date', 'hours', 'note', 'credit_contact_id', 'not_a_double']);
        if (($input['task_id'] ?? null) === 'new') {
            unset($input['task_id']);
        } else {
            unset($input['project_id'], $input['new_task_name'], $input['new_task_scope']);
        }
        $input['paper_sheet_id'] = $sheet->id;

        $entry = $record->handle($request->user(), $input);

        return redirect('/work-hours/paper/'.$sheet->id)->with('status', 'Entered '.RecordEntry::number($entry->hours).' hours on '.$entry->work_date->format('j F Y').'.');
    }

    /** Marks the sheet entered. A total that differs from the one written on the sheet needs a reason. */
    public function check(Request $request, PaperSheet $sheet)
    {
        Gate::authorize('manage-paper-sheets');

        // The sheet row is locked, as RecordEntry locks it to add a line, so no line can slip in
        // between reading the entered total and marking the sheet entered (#210).
        DB::transaction(function () use ($request, $sheet) {
            $locked = PaperSheet::query()->lockForUpdate()->findOrFail($sheet->id);
            if ($locked->withdrawn_at !== null || $locked->status !== 'to_enter') {
                throw ValidationException::withMessages(['difference_reason' => 'This sheet is already checked.']);
            }

            $entered = self::enteredTotal($locked);
            $differs = round($entered, 2) !== round((float) $locked->hours_on_sheet, 2);
            $data = $request->validate(
                ['difference_reason' => [$differs ? 'required' : 'nullable', 'string', 'max:255']],
                [
                    'difference_reason.required' => 'The lines add up to '.RecordEntry::number($entered).' hours, not the '.RecordEntry::number((float) $locked->hours_on_sheet).' written on the sheet. Say why.',
                    'difference_reason.max' => 'Keep the reason to 255 characters.',
                ],
            );
            $reason = trim((string) ($data['difference_reason'] ?? ''));

            $locked->status = 'entered';
            $locked->checked_by = $request->user()->id;
            $locked->checked_at = now();
            $locked->difference_reason = $differs && $reason !== '' ? $reason : null;
            $locked->save();
        });

        return redirect('/work-hours/paper/'.$sheet->id)->with('status', 'Sheet '.$sheet->ref.' is checked and entered.');
    }

    /**
     * Withdraws a wrongly logged sheet with a reason. A sheet with lines that count is refused:
     * its lines are withdrawn first. The sheet row is locked, so no line can be entered meanwhile.
     */
    public function withdraw(Request $request, PaperSheet $sheet)
    {
        Gate::authorize('manage-paper-sheets');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the sheet is withdrawn.', 'reason.max' => 'Keep the reason to 255 characters.'],
        );

        DB::transaction(function () use ($sheet, $data) {
            $locked = PaperSheet::query()->lockForUpdate()->findOrFail($sheet->id);
            if ($locked->withdrawn_at !== null) {
                throw ValidationException::withMessages(['sheet' => 'This sheet is already withdrawn.']);
            }
            if (Entry::query()->where('paper_sheet_id', $locked->id)->whereNull('withdrawn_at')->exists()) {
                throw ValidationException::withMessages(['sheet' => 'This sheet has lines that count. Withdraw its lines first (only someone who may withdraw any entry can), then the sheet.']);
            }

            $locked->withdraw(trim($data['reason']));
        });

        return redirect('/work-hours/paper/'.$sheet->id)->with('status', 'Sheet '.$sheet->ref.' is withdrawn. It stays listed, marked withdrawn.');
    }

    /** A sheet to print: blank, your own, that of someone you look after, or (for those who manage sheets) anyone's. */
    public function print(Request $request, PeriodCalendar $calendar)
    {
        $user = $request->user();
        $person = null;
        $requested = $request->query('person');
        if (is_string($requested) && $requested !== '') {
            $person = is_numeric($requested) ? Contact::current()->people()->find((int) $requested) : null;
            abort_if($person === null, 404);
            $own = $user->id === $person->id;
            // A current carer prints the sheet of the person they look after; a leaving user only their own.
            $carer = ! $user->isLeavingUser() && $user->isCarerOf($person);
            abort_unless($own || $carer || Gate::forUser($user)->allows('manage-paper-sheets'), 403);
        }

        $tasks = Task::query()->open()
            ->whereHas('project.group', fn ($group) => $group->whereNull('withdrawn_at'))
            ->with('project.group.parent')
            ->get()
            ->sortBy(fn (Task $task) => [$task->project->group->label(), $task->project->name, $task->name])
            ->values();

        return view('workhours::paper.print', [
            'person' => $person,
            'period' => $calendar->containing(CarbonImmutable::now()->startOfDay()),
            'tasks' => $tasks,
            'people' => Gate::forUser($user)->allows('manage-paper-sheets') ? $this->people() : collect(),
            'mine' => $user,
        ]);
    }

    private static function enteredTotal(PaperSheet $sheet): float
    {
        return round((float) Entry::query()->where('paper_sheet_id', $sheet->id)->whereNull('withdrawn_at')->sum('hours'), 2);
    }

    /** @return Collection<int, Contact> */
    private function people(): Collection
    {
        return Contact::offerable()->people()->orderBy('first_name')->orderBy('last_name')->get();
    }
}
