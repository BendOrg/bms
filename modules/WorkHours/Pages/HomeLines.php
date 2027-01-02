<?php

namespace Modules\WorkHours\Pages;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Checklist;
use Modules\Core\Pages\ChecklistItem;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\OwnershipRecord;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Entries\EntryQuestions;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Obligations\MyHoursFigures;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\Owed;
use Modules\WorkHours\Obligations\OwnCurrency;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdFigures;
use Modules\WorkHours\WorkHoursServiceProvider;
use UnexpectedValueException;

/**
 * What work hours adds to the home page (#396): its tiles, the viewer's hours left this period, and the
 * paper sheets waiting for whoever enters them. Each line asks the same gates as the page it links to.
 */
final class HomeLines
{
    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly MyHoursFigures $figures,
        private readonly RegisterReader $register,
        private readonly OwnCurrency $currency,
        private readonly EntryQuestions $questions,
    ) {}

    public function register(PageSlots $slots, Checklist $checklist): void
    {
        // How the owner who receives a lot's invoices pays its work hours, until they have chosen (#475).
        $checklist->add(WorkHoursServiceProvider::KEY, function (Contact $person): array {
            $alternative = CurrencyChoice::alternativeName();
            $today = BendDate::today();
            $paying = array_filter($this->register->ownershipsBetween($today, $today, null, $person->id),
                fn (OwnershipRecord $owner): bool => $this->currency->mayChoose($person, $owner));
            if ($alternative === null || $paying === []) {
                return [];
            }
            $chosen = CurrencyChoice::current()->whereIn('lot_owner_id', array_map(fn (OwnershipRecord $owner): int => $owner->id, $paying))->pluck('lot_owner_id')->all();
            $lots = array_column($this->register->lots(), 'lotNo', 'id');

            return array_values(array_map(fn (OwnershipRecord $owner): ChecklistItem => new ChecklistItem(
                "Lot {$lots[$owner->lotId]}: choose dollars or {$alternative} for work hours",
                route('register.lots.show', $owner->lotId, false).'#owner-'.$owner->id,
                in_array($owner->id, $chosen, true),
            ), $paying));
        }, 20);

        // Before the register's My details (90). A leaving user records nothing, as on My hours.
        $slots->add('home.actions', WorkHoursServiceProvider::KEY, 'workhours::home.actions', function (array $context): ?array {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || $viewer->isLeavingUser()) {
                return null;
            }
            $gate = Gate::forUser($viewer);
            $board = $gate->allows('use-board');

            return [
                'record' => $gate->allows('record-own-hours') || $gate->allows('record-for-others'),
                'board' => $board,
                // The open jobs are counted only for someone the job board tile is shown to.
                'jobs' => $board ? $this->figures->jobsNote($viewer, $this->current($viewer)['left'] ?? 0.0) : null,
                'paper' => $gate->allows('manage-paper-sheets'),
            ];
        }, 10);

        // A leaving user still sees their own hours.
        $slots->add('home.you.summary', WorkHoursServiceProvider::KEY, 'workhours::home.hours', function (array $context): ?array {
            $viewer = $context['viewer'];
            $figures = $viewer instanceof Contact ? $this->current($viewer) : null;
            if ($figures === null) {
                return null;
            }

            return [
                'owed' => $figures['owed']->hours,
                'left' => $figures['left'],
                'due' => $figures['period']->end,
                // The households the viewer lives in; those on a lot they only own stay on My hours.
                'households' => array_values(array_filter($figures['households'], fn (HouseholdFigures $household): bool => $household->householdId !== null && $household->people !== null)),
            ];
        });

        // What an officer asked about the hours of the viewer, or of someone they answer for (#484).
        $slots->add('home.you.todo', WorkHoursServiceProvider::KEY, 'workhours::home.questions', function (array $context): ?array {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $asked = collect([$viewer])->concat($viewer->isLeavingUser() ? [] : $viewer->caredFor())
                ->map(fn (Contact $person): array => ['person' => $person, 'own' => $person->id === $viewer->id, 'count' => $this->questions->toAnswer($person, $viewer)->count()])
                ->where('count', '>', 0)->values();

            return $asked->isEmpty() ? null : ['asked' => $asked];
        });

        $slots->add('home.roles', WorkHoursServiceProvider::KEY, 'workhours::home.waiting', function (array $context): ?array {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $sheets = Gate::forUser($viewer)->allows('manage-paper-sheets')
                ? PaperSheet::query()->where('status', 'to_enter')->whereNull('withdrawn_at')->count()
                : 0;

            return $sheets === 0 ? null : ['sheets' => $sheets];
        });
    }

    /**
     * The viewer's own figures for the current period, as My hours works them out, read once a request; null when
     * work hours cannot work them out (no period yet, a setting missing or malformed), as the lot page's hours do.
     *
     * @return ?array{owed: Owed, left: float, households: list<HouseholdFigures>, period: Period}
     */
    private function current(Contact $viewer): ?array
    {
        $key = "workhours.home-figures.{$viewer->id}";
        $request = request();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, $this->read($viewer));
        }

        return $request->attributes->get($key);
    }

    /** @return ?array{owed: Owed, left: float, households: list<HouseholdFigures>, period: Period} */
    private function read(Contact $viewer): ?array
    {
        try {
            // Today as My hours takes it, so the two show the same period.
            $period = $this->calendar->containing(CarbonImmutable::now()->startOfDay());
            $figures = $this->figures->for($viewer, $period);

            return ['owed' => $figures['owed'], 'left' => $figures['left'], 'households' => $figures['households'], 'period' => $period];
        } catch (MissingPolicySetting|NoPeriodBefore|UnexpectedValueException $e) {
            // Left out of the page, but a malformed setting still reaches the log.
            if ($e instanceof UnexpectedValueException) {
                report($e);
            }

            return null;
        }
    }
}
