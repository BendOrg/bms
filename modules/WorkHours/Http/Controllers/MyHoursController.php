<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Entries\EntryAnswerers;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\MyHoursFigures;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Reports\PeriodEntries;

class MyHoursController extends Controller
{
    public function __invoke(Request $request, PeriodCalendar $calendar, MyHoursFigures $figures, BilledPeriods $billed): View
    {
        $viewer = $request->user();
        $person = $this->whose($request, $viewer);

        $today = CarbonImmutable::now()->startOfDay();
        $current = $calendar->containing($today);
        $requested = $request->query('period');
        $period = is_string($requested) ? $calendar->fromKey($requested) : $current;

        // The same figures as the home page's hours block (#396).
        ['owed' => $owed, 'done' => $done, 'left' => $left, 'households' => $households, 'rules' => $rules, 'facts' => $facts] = $figures->for($person, $period);
        $calculator = new ObligationCalculator($rules);

        // Withdrawn entries stay in the list, struck through.
        $entries = PeriodEntries::countsIn(Entry::query(), $period)
            ->where(fn ($query) => $query->where('credit_contact_id', $person->id)->orWhere('worker_contact_id', $person->id))
            ->with(['task.project.group.parent', 'worker', 'creditTo', 'paperSheet'])
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->get();

        $enteredBy = Contact::query()
            ->whereIn('id', $entries->pluck('entered_by')->unique()->all())
            ->get()->mapWithKeys(fn (Contact $c) => [$c->id => $c->name]);

        $own = $person->id === $viewer->id;

        return view('workhours::my-hours', [
            'person' => $person,
            'viewer' => $viewer,
            'own' => $own,
            'heading' => $own ? 'My hours' : $person->name.'’s hours',
            // A leaving user sees only their own hours, so they get no switch.
            'caredFor' => $viewer->isLeavingUser() ? collect() : $viewer->caredFor(),
            'period' => $period,
            'periods' => $calendar->choices($current, $period),
            'owed' => $owed,
            'done' => $done,
            'left' => $left,
            'percent' => $owed->hours > 0 ? min(100, (int) round($done / $owed->hours * 100)) : 100,
            'entries' => $entries,
            'enteredBy' => $enteredBy,
            'questions' => $this->questions($person, $viewer, $billed),
            'inQuestion' => EntryQuestion::query()->open()->whereIn('entry_id', $entries->modelKeys())->pluck('entry_id')->all(),
            'thisPage' => route('wh.my-hours', $own ? [] : ['person' => $person->id], false),
            // The Job board tile counts the open jobs while hours are left, as on the home page.
            'jobs' => $figures->jobsNote($viewer, $left),
            // A billed period whose figures on the person's lots have changed since (#202).
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($calculator->overview($facts))),
            'billedLots' => $this->lotsOf($facts, $person->id),
            // The viewer's own households only; not shown when looking at someone one cares for.
            'households' => $own ? $households : [],
            'sharesHours' => $rules->householdOffset,
        ]);
    }

    /**
     * The officers' questions about the person's entries that the viewer can answer, in any period but a billed one,
     * whose figures no longer change (#452).
     *
     * @return Collection<int, EntryQuestion>
     */
    private function questions(Contact $person, Contact $viewer, BilledPeriods $billed): Collection
    {
        $questions = EntryQuestion::query()->open()
            ->whereHas('entry', fn ($entry) => $entry->where('worker_contact_id', $person->id))
            ->with(['entry.worker', 'entry.task.project.group.parent', 'askedBy'])
            ->orderBy('id')->get();
        if ($questions->isEmpty() || ! EntryAnswerers::includes($person, $viewer)) {
            return new Collection;
        }

        return $questions->filter(fn (EntryQuestion $question): bool => $billed->billedForEntry($question->entry) === null)->values();
    }

    /**
     * The numbers of the lots a person lived on or owned in the period.
     *
     * @return list<string>
     */
    private function lotsOf(PeriodFacts $facts, int $personId): array
    {
        $lotIds = [];
        foreach ($facts->stays as $stay) {
            if ($stay->personId === $personId) {
                $lotIds[] = $stay->lotId;
            }
        }
        foreach ($facts->ownerships as $ownership) {
            if ($ownership->contactId === $personId) {
                $lotIds[] = $ownership->lotId;
            }
        }
        $lotNos = [];
        foreach ($lotIds as $lotId) {
            if (isset($facts->lots[$lotId])) {
                $lotNos[] = $facts->lots[$lotId]->lotNo;
            }
        }

        return array_values(array_unique($lotNos));
    }

    /**
     * Whose hours: one's own, or (with ?person=) those of someone one currently looks after. Anyone else,
     * a link that has ended or was withdrawn, or a leaving user asking for someone else, is refused.
     */
    private function whose(Request $request, Contact $viewer): Contact
    {
        $asked = $request->query('person');
        if ($asked === null || $asked === '' || (string) $viewer->id === $asked) {
            return $viewer;
        }

        abort_if($viewer->isLeavingUser() || ! is_string($asked) || ! ctype_digit($asked), 403);
        $person = Contact::current()->find((int) $asked);
        abort_unless($person !== null && $viewer->isCarerOf($person), 403);

        return $person;
    }
}
