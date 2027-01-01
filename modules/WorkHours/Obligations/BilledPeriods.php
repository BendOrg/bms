<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\PeriodBillLine;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Reports\PeriodEntries;

/**
 * Periods marked billed (#202). Once the invoices for a period are entered, its shortfall lines
 * and totals are stored, and nothing in work hours may change the period's figures until the
 * mark is withdrawn with a reason.
 */
class BilledPeriods
{
    public function __construct(
        private readonly PeriodCalendar $calendar,
        private readonly PeriodFactsReader $reader,
        private readonly PolicySettings $settings,
    ) {}

    /** The current billing mark of the period, if any. */
    public function current(Period $period): ?PeriodBill
    {
        return PeriodBill::query()->current()->where('period_start', $period->key())->latest('id')->first();
    }

    /**
     * The period's current billing mark beside its live figures, or null when it is not billed (#202).
     * The lines are worked out only for a billed period.
     *
     * @param  callable(): list<ShortfallLine>  $lines
     */
    public function figures(Period $period, callable $lines): ?BilledFigures
    {
        $bill = $this->current($period);

        return $bill === null ? null : BilledFigures::compare($bill->load('lines', 'billedBy'), $lines());
    }

    /**
     * Marks an ended period billed, storing its shortfall lines as they are now. The lines are worked
     * out inside the transaction, once the period is locked and found unbilled, so what is stored is
     * what the figures were when the mark was made (#202).
     *
     * @param  callable(): list<ShortfallLine>  $lines
     */
    public function mark(Contact $by, Period $period, callable $lines, bool $billingOn): PeriodBill
    {
        if (! $billingOn) {
            throw ValidationException::withMessages(['bill' => 'Billing is switched off for this period, so there is nothing to mark billed.']);
        }
        if (CarbonImmutable::now()->startOfDay() <= $period->end) {
            throw ValidationException::withMessages(['bill' => 'This period has not ended yet, so it cannot be marked billed.']);
        }

        try {
            return DB::transaction(fn (): PeriodBill => $this->store($by, $period, $lines), 3);
        } catch (UniqueConstraintViolationException) {
            // Another click marked it between the check and the insert; the key on the current mark
            // (current_period_start) stopped the second (#330).
            throw $this->alreadyBilled();
        }
    }

    /**
     * Marks an ended period billed with its shortfall lines as the engine works them out now, under the rules
     * of the version the period runs under: what the "Mark billed" button does, and the old BMS import (#405).
     */
    public function markWithLiveFigures(Contact $by, Period $period): PeriodBill
    {
        $rules = WorkHoursRules::forPeriod($period, $this->settings);
        $calculator = new ObligationCalculator($rules);
        $lines = fn (): array => $calculator->shortfall($calculator->overview($this->reader->read($period, $this->calendar)));

        return $this->mark($by, $period, $lines, $rules->billingOn);
    }

    /** @param  callable(): list<ShortfallLine>  $workOut */
    private function store(Contact $by, Period $period, callable $workOut): PeriodBill
    {
        // Lock the minted period's row, so two clicks wait for each other here; the unique key on
        // the current mark catches what this cannot (a period with no row) (#330).
        WhPeriod::query()->where('starts_on', $period->key())->lockForUpdate()->first();
        if (PeriodBill::query()->current()->where('period_start', $period->key())->lockForUpdate()->exists()) {
            throw $this->alreadyBilled();
        }
        // Read only, and before the first audited save, so the trail's head row is not held meanwhile.
        $lines = $workOut();

        $bill = new PeriodBill;
        $bill->period_start = $period->start->toDateString();
        $bill->period_end = $period->end->toDateString();
        $bill->hours = Hours::sum(array_map(fn (ShortfallLine $l): Hours => Hours::fromFloat($l->hours), $lines))->toFloat();
        $bill->amount = Money::sum(array_map(fn (ShortfallLine $l): Money => Money::fromFloat($l->amount), $lines))->toFloat();
        $bill->billed_by = $by->id;
        $bill->save();

        foreach (array_values($lines) as $i => $line) {
            $row = new PeriodBillLine;
            $row->period_bill_id = $bill->id;
            $row->line_no = $i + 1;
            $row->payer = $line->payer;
            // Who receives the bill now, kept with it: the ticks move on later (#191).
            $row->payer_contact_id = $line->payerContactId;
            $row->lot_no = $line->lotNo;
            $row->hours = $line->hours;
            $row->amount = $line->amount;
            $row->description = $line->description;
            $row->currency = $line->currency;
            $row->save();
        }

        return $bill;
    }

    private function alreadyBilled(): ValidationException
    {
        return ValidationException::withMessages(['bill' => 'This period is already marked billed.']);
    }

    /** The billed period that $date falls in, or null. */
    public function billedOn(CarbonImmutable $date): ?PeriodBill
    {
        return PeriodBill::query()->current()
            ->where('period_start', '<=', $date->toDateString())
            ->where('period_end', '>=', $date->toDateString())
            ->first();
    }

    /** The day after the last billed period, or null when none is billed: from there on the hours owed can still change. */
    public function openFrom(): ?CarbonImmutable
    {
        $last = PeriodBill::query()->current()->max('period_end');

        return $last === null ? null : CarbonImmutable::parse($last)->startOfDay()->addDay();
    }

    /** The first billed period that overlaps the days from $from to $to (open-ended when null), or null. */
    public function billedWithin(CarbonImmutable $from, ?CarbonImmutable $to): ?PeriodBill
    {
        return PeriodBill::query()->current()
            ->where('period_end', '>=', $from->toDateString())
            ->when($to !== null, fn ($q) => $q->where('period_start', '<=', $to->toDateString()))
            ->orderBy('period_start')
            ->first();
    }

    /** The billed period an entry counts in, or null. */
    public function billedForEntry(Entry $entry): ?PeriodBill
    {
        $date = CarbonImmutable::parse(($entry->count_in_period ?? $entry->work_date)->toDateString());

        return $this->billedOn($date);
    }

    /** The first billed period that a current entry on the task counts in, or null. */
    public function billedForTask(Task $task): ?PeriodBill
    {
        foreach (PeriodBill::query()->current()->orderBy('period_start')->get() as $bill) {
            $period = new Period(CarbonImmutable::parse($bill->period_start->toDateString()), CarbonImmutable::parse($bill->period_end->toDateString()));
            if (PeriodEntries::countsIn(Entry::current()->where('task_id', $task->id), $period)->exists()) {
                return $bill;
            }
        }

        return null;
    }

    /** Refuses, under $field, a change to the figures of the billed period $bill. */
    public function refuse(PeriodBill $bill, string $field, string $what): never
    {
        throw ValidationException::withMessages([$field => $what.' would change the period '
            .$bill->period_start->format('j F Y').' to '.$bill->period_end->format('j F Y')
            .', which was marked billed on '.$bill->created_at->format('j F Y')
            .'. Its figures cannot change unless the billing mark is withdrawn first.']);
    }

    /** Refuses when an entry counting on $date would fall in a billed period. */
    public function refuseOn(CarbonImmutable $date, string $field, string $what): void
    {
        $bill = $this->billedOn($date);
        if ($bill !== null) {
            $this->refuse($bill, $field, $what);
        }
    }
}
