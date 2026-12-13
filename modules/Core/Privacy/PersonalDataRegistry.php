<?php

namespace Modules\Core\Privacy;

use Carbon\CarbonImmutable;
use LogicException;
use Modules\Core\Models\Contact;

/** The modules' declarations of their personal data. Modules add theirs in their service providers. */
class PersonalDataRegistry
{
    /** @var array<string, PersonalData> */
    private array $declarations = [];

    public function add(PersonalData $d): void
    {
        if (isset($this->declarations[$d->module()])) {
            throw new LogicException("The module '{$d->module()}' has already declared its personal data.");
        }
        $this->declarations[$d->module()] = $d;
    }

    /** @return list<PersonalData> */
    public function all(): array
    {
        return array_values($this->declarations);
    }

    /** @return list<Blocker> */
    public function blockers(Contact $c): array
    {
        return array_merge(...array_map(fn (PersonalData $d) => $d->blockers($c), $this->all()));
    }

    /** @return list<ContactReference> */
    public function references(): array
    {
        return array_merge(...array_map(fn (PersonalData $d) => $d->references(), $this->all()));
    }

    public function onRoll(Contact $c): bool
    {
        return $this->any(fn (PersonalData $d) => $d->isOnRoll($c));
    }

    /** The latest of the modules' dates. */
    public function leftRollOn(Contact $c): ?CarbonImmutable
    {
        $latest = null;
        foreach ($this->all() as $d) {
            $day = $d->leftRollOn($c);
            if ($day !== null && ($latest === null || $day->gt($latest))) {
                $latest = $day;
            }
        }

        return $latest;
    }

    public function hadBills(Contact $c): bool
    {
        return $this->any(fn (PersonalData $d) => $d->hadBills($c));
    }

    public function billsStillOpen(Contact $c): bool
    {
        return $this->any(fn (PersonalData $d) => $d->billsStillOpen($c));
    }

    /** Lets every module end what must not run on once the removal is confirmed. */
    public function endOnRemoval(Contact $c, string $reason): void
    {
        foreach ($this->all() as $d) {
            $d->endOnRemoval($c, $reason);
        }
    }

    /** Deletes every module's files of the person; returns how many. */
    public function wipeFiles(Contact $c): int
    {
        return array_sum(array_map(fn (PersonalData $d) => $d->wipeFiles($c), $this->all()));
    }

    private function any(\Closure $test): bool
    {
        foreach ($this->all() as $d) {
            if ($test($d)) {
                return true;
            }
        }

        return false;
    }
}
