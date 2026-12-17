<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\HouseholdHours;
use Modules\WorkHours\Reports\PeriodEntries;

class MyHoursController extends Controller
{
    public function __invoke(Request $request, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, HouseholdHours $householdHours, BilledPeriods $billed): View
    {
        $viewer = $request->user();
        $person = $this->whose($request, $viewer);

        $today = CarbonImmutable::now()->startOfDay();
        $current = $calendar->containing($today);
        $requested = $request->query('period');
        $period = is_string($requested) ? $calendar->fromKey($requested) : $current;

        $rules = WorkHoursRules::forPeriod($period, $settings);
        $facts = $reader->read($period, $calendar);
        $calculator = new ObligationCalculator($rules);
        $owed = $calculator->myHours($facts, $person->id);

        $done = (float) ($facts->hoursDone[$person->id] ?? 0.0);
        $left = Hours::fromFloat($owed->hours)->minus(Hours::fromFloat($done))->atLeastZero()->toFloat();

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

        $jobs = null;
        // A leaving user cannot take a job, so is not pointed at the board.
        if ($left > 0 && ! $viewer->isLeavingUser()) {
            $open = BoardJob::query()->live()->where('state', JobState::Open)->get();
            if ($open->isNotEmpty()) {
                $hours = Hours::sum($open->map(fn (BoardJob $job): Hours => Hours::fromFloat((float) $job->est_hours)))->toFloat();
                $jobs = ['count' => $open->count(), 'hours' => $hours, 'about' => $hours > 0 ? ', about '.Format::count($hours, 'hour') : ''];
            }
        }

        $next = $calendar->next($period);

        $own = $person->id === $viewer->id;

        return view('workhours::my-hours', [
            'person' => $person,
            'viewer' => $viewer,
            'own' => $own,
            // Looking at someone one cares for keeps them in the period links.
            'whose' => $own ? '' : 'person='.$person->id.'&',
            'heading' => $own ? 'My hours' : $person->name.'’s hours',
            // A leaving user sees only their own hours, so they get no switch.
            'caredFor' => $viewer->isLeavingUser() ? collect() : $viewer->caredFor(),
            'period' => $period,
            'previous' => $calendar->previous($period),
            'next' => $next->start <= $today ? $next : null,
            'owed' => $owed,
            'done' => $done,
            'left' => $left,
            'percent' => $owed->hours > 0 ? min(100, (int) round($done / $owed->hours * 100)) : 100,
            'entries' => $entries,
            'enteredBy' => $enteredBy,
            'jobs' => $jobs,
            // A billed period whose figures on the person's lots have changed since (#202).
            'billed' => $billed->figures($period, fn (): array => $calculator->shortfall($calculator->overview($facts))),
            'billedLots' => $this->lotsOf($facts, $person->id),
            // The viewer's own households only; not shown when looking at someone one cares for.
            'households' => $own ? $householdHours->fromFacts($rules, $facts, $viewer, ownOnly: true) : [],
        ]);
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
