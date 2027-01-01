<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Entries\PaperSheets;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Http\Requests\LogPaperSheetRequest;
use Modules\WorkHours\Http\Requests\PaperLineRequest;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Tasks\ProjectLists;

/**
 * Paper sheets for residents who do not use the web: print a sheet, log the sheet when it
 * is handed in, enter its lines and check them against the total written on it.
 */
class PaperSheetController extends Controller
{
    public function index(RecordingWindow $window, RegisterReader $register): View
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
            'people' => PaperSheets::people($window, $register, BendDate::dayOr(old('received_date'), BendDate::today())),
            'chosen' => old('dialog') === 'log-sheet' ? (string) old('contact_id', '') : '',
            'returned' => old('dialog') === 'log-sheet',
            'today' => CarbonImmutable::now()->startOfDay(),
        ]);
    }

    /** Whose sheet, for the day it was handed in that the form now shows (#417). */
    public function people(Request $request, RecordingWindow $window, RegisterReader $register): View
    {
        Gate::authorize('manage-paper-sheets');

        return view('workhours::paper._whose', [
            'people' => PaperSheets::people($window, $register, BendDate::dayOr($request->query('received_date'), BendDate::today())),
            'chosen' => (string) $request->query('contact_id', ''),
            'returned' => false,
        ]);
    }

    /** Whom a line's hours may count for, for the line's date the form now shows (#417). */
    public function countsFor(Request $request, PaperSheet $sheet, RegisterReader $register): View
    {
        Gate::authorize('manage-paper-sheets');
        $on = BendDate::dayOr($request->query('work_date'), self::receivedOf($sheet));

        return view('workhours::paper._counts-for', [
            'sheet' => $sheet->load('contact'),
            'countsFor' => self::lineCountsFor($register, $request->user(), $sheet, $on),
            'chosen' => (string) $request->query('credit_contact_id', ''),
            'returned' => false,
        ]);
    }

    /** @return Collection<int, Contact> */
    private static function lineCountsFor(RegisterReader $register, Contact $user, PaperSheet $sheet, CarbonImmutable $on): Collection
    {
        return $sheet->contact instanceof Contact ? RecordEntry::creditChoices($register, $on) : collect();
    }

    /** The day the sheet was handed in. */
    private static function receivedOf(PaperSheet $sheet): CarbonImmutable
    {
        return CarbonImmutable::parse($sheet->received_date->toDateString());
    }

    public function store(LogPaperSheetRequest $request, PaperSheets $sheets): RedirectResponse
    {
        $data = $request->validated();
        $sheet = $sheets->log($request->user(), (int) $data['contact_id'], $data['received_date'], (float) $data['hours_on_sheet'], $request->file('scan'));

        return redirect()->route('wh.paper.show', $sheet->id)->with('status', 'Sheet '.$sheet->ref.' is logged. Write the number on the paper sheet, then enter its lines.');
    }

    public function show(Request $request, PaperSheet $sheet, RecordingWindow $window, PolicySettings $settings, PeriodCalendar $calendar, RegisterReader $register): View
    {
        Gate::authorize('manage-paper-sheets');

        $received = self::receivedOf($sheet);
        $rules = WorkHoursRules::forPeriod($calendar->containing($received), $settings);

        // Every group's tasks: a line on one makes the sheet's person a member of its group (#460).
        $groups = app(Groups::class)->currentInTreeOrder();
        $projects = ProjectLists::open($groups);

        $entries = Entry::query()
            ->where('paper_sheet_id', $sheet->id)
            ->with(['task.project.group.parent', 'creditTo', 'worker'])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get();

        $entered = self::enteredTotal($sheet);

        return view('workhours::paper.show', [
            'sheet' => $sheet->load('contact'),
            'entries' => $entries,
            'mayWithdraw' => $sheet->withdrawn_at === null && $entries->every(fn (Entry $entry) => $entry->withdrawn_at !== null),
            'enteredTotal' => $entered->toFloat(),
            // As markEntered() asks it: a total that differs from the sheet's needs a reason.
            'totalsDiffer' => ! $entered->equals(Hours::fromFloat((float) $sheet->hours_on_sheet)),
            'earliest' => $window->earliest($received),
            'received' => $received,
            'maxHours' => Format::hours($rules->maxHoursPerDay),
            'groups' => $groups->filter(fn (Group $group) => $projects->has($group->id))->values(),
            'projects' => $projects,
            // After a refused line, the list follows the date it gave; otherwise the day the sheet was handed in (#417).
            'countsFor' => self::lineCountsFor($register, $request->user(), $sheet, old('dialog') === 'enter-line' ? BendDate::dayOr(old('work_date'), $received) : $received),
            'chosen' => old('dialog') === 'enter-line' ? (string) old('credit_contact_id', '') : '',
            'returned' => old('dialog') === 'enter-line',
            'names' => Contact::query()->whereIn('id', array_filter([$sheet->received_by, $sheet->checked_by]))->get()->mapWithKeys(fn (Contact $c) => [$c->id => $c->name]),
        ]);
    }

    public function storeLine(PaperLineRequest $request, PaperSheet $sheet, RecordEntry $record): RedirectResponse
    {
        $input = $request->entryInput();
        $input['paper_sheet_id'] = $sheet->id;

        $entry = $record->handle($request->user(), $input);

        return redirect()->route('wh.paper.show', $sheet->id)->with('status', 'Entered '.Format::hours($entry->hours).' hours on '.$entry->work_date->format('j F Y').'.');
    }

    /** Marks the sheet entered. A total that differs from the one written on the sheet needs a reason. */
    public function check(Request $request, PaperSheet $sheet): RedirectResponse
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
            $differs = ! $entered->equals(Hours::fromFloat((float) $locked->hours_on_sheet));
            $data = $request->validate(
                ['difference_reason' => [$differs ? 'required' : 'nullable', 'string', 'max:255']],
                [
                    'difference_reason.required' => 'The lines add up to '.Format::hours($entered).' hours, not the '.Format::hours((float) $locked->hours_on_sheet).' written on the sheet. Say why.',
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

        return redirect()->route('wh.paper.show', $sheet->id)->with('status', 'Sheet '.$sheet->ref.' is checked and entered.');
    }

    /**
     * Withdraws a wrongly logged sheet with a reason. A sheet with lines that count is refused:
     * its lines are withdrawn first. The sheet row is locked, so no line can be entered meanwhile.
     */
    public function withdraw(Request $request, PaperSheet $sheet): RedirectResponse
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

        return redirect()->route('wh.paper.show', $sheet->id)->with('status', 'Sheet '.$sheet->ref.' is withdrawn. It stays listed, marked withdrawn.');
    }

    /** A sheet to print: blank, your own, that of someone you look after, or (for those who manage sheets) anyone's. */
    public function print(Request $request, PeriodCalendar $calendar, RecordingWindow $window, RegisterReader $register): View
    {
        $user = $request->user();
        $managesSheets = Gate::forUser($user)->allows('manage-paper-sheets');
        $mine = false;
        $person = null;
        $requested = $request->query('person');
        if (is_string($requested) && $requested !== '') {
            $person = is_numeric($requested) ? Contact::current()->people()->find((int) $requested) : null;
            abort_if($person === null, 404);
            // A current carer prints the sheet of the person they look after; a leaving user only their own.
            $mine = $user->id === $person->id || (! $user->isLeavingUser() && $user->isCarerOf($person));
            abort_unless($mine || $managesSheets, 403);
        }

        // A sheet is worth printing for a period that still takes hours, and ahead for the one that comes next (#452).
        $today = CarbonImmutable::now()->startOfDay();
        $current = $calendar->containing($today);
        $periods = collect([$calendar->next($current), $current, $calendar->containing($window->earliest($today))])
            ->unique(fn (Period $choice): string => $choice->key())->values();
        $chosen = $request->query('period');
        $period = is_string($chosen) && $chosen !== ''
            ? $periods->first(fn (Period $choice): bool => $choice->key() === $chosen)
            : $current;
        abort_if($period === null, 404);

        // Without the right to enter sheets: your own, and the one of whoever you look after when you came from there.
        // With it: everyone who can do hours in the period (#478). Someone who cannot gets no sheet with their name on it.
        $people = collect([$user, $person])->filter()->unique('id')->values();
        $notInPeriod = null;
        if ($managesSheets) {
            $people = RecordEntry::owingOn($register, $period->start, $period->end)->orderBy('first_name')->orderBy('last_name')->get();
            if ($person !== null && ! $people->contains($person)) {
                if ($mine) {
                    $people->prepend($person);
                } else {
                    [$notInPeriod, $person] = [$person, null];
                }
            }
        }

        $tasks = Task::query()->open()
            ->whereHas('project.group', Groups::onlyCurrent(...))
            ->with('project.group.parent')
            ->get();
        $groupOf = $tasks->mapWithKeys(fn (Task $task) => [$task->id => $task->project->group]);
        $position = Groups::inTreeOrder($groupOf->unique('id'))->pluck('id')->flip();
        $tasks = $tasks
            ->sortBy(fn (Task $task) => [$position[$groupOf[$task->id]->id], $task->project->name, $task->name])
            ->values();

        return view('workhours::paper.print', [
            'person' => $person,
            'period' => $period,
            'periods' => $periods,
            'tasks' => $tasks,
            'people' => $people,
            'notInPeriod' => $notInPeriod,
        ]);
    }

    private static function enteredTotal(PaperSheet $sheet): Hours
    {
        return Hours::fromFloat((float) Entry::query()->where('paper_sheet_id', $sheet->id)->whereNull('withdrawn_at')->sum('hours'));
    }
}
