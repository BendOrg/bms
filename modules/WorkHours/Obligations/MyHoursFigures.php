<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Reports\HouseholdFigures;
use Modules\WorkHours\Reports\HouseholdHours;

/**
 * A person's own hours in a period as My hours shows them: owed, done and left, and the households of their own
 * (HouseholdHours, own only). The home page's hours block reads the same figures (#396), so the two never disagree.
 * The rules and facts read on the way come back too, for My hours' other parts.
 */
final class MyHoursFigures
{
    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly PeriodFactsReader $reader,
        private readonly PolicySettings $settings,
        private readonly HouseholdHours $householdHours,
    ) {}

    /**
     * @return array{owed: Owed, done: float, left: float, households: list<HouseholdFigures>, rules: WorkHoursRules, facts: PeriodFacts}
     *
     * @throws NoPeriodBefore|MissingPolicySetting|\UnexpectedValueException as WorkHoursRules and the facts do
     */
    public function for(Contact $person, Period $period): array
    {
        $rules = WorkHoursRules::forPeriod($period, $this->settings);
        $facts = $this->reader->read($period, $this->calendar);
        $owed = (new ObligationCalculator($rules))->myHours($facts, $person->id);

        $done = (float) ($facts->hoursDone[$person->id] ?? 0.0);
        $left = Hours::fromFloat($owed->hours)->minus(Hours::fromFloat($done))->atLeastZero()->toFloat();

        return [
            'owed' => $owed,
            'done' => $done,
            'left' => $left,
            'households' => $this->householdHours->fromFacts($rules, $facts, $person, ownOnly: true),
            'rules' => $rules,
            'facts' => $facts,
        ];
    }

    /** The Job board tile's line: the open jobs while the person has hours left; a leaving user gets no tiles at all. */
    public function jobsNote(Contact $viewer, float $left): string
    {
        if ($left > 0 && ! $viewer->isLeavingUser()) {
            $open = BoardJob::query()->live()->where('state', JobState::Open)->get();
            if ($open->isNotEmpty()) {
                $hours = Hours::sum($open->map(fn (BoardJob $job): Hours => Hours::fromFloat((float) $job->est_hours)))->toFloat();

                return Format::count($open->count(), 'job').' open'.($hours > 0 ? ', about '.Format::count($hours, 'hour') : '');
            }
        }

        return 'Jobs anyone can take';
    }
}
