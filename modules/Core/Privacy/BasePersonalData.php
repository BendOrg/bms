<?php

namespace Modules\Core\Privacy;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;

/**
 * The usual start for a module's PersonalData (#149). A module must name itself and every column that
 * points at a contact; the other questions answer "nothing here" until the module overrides them: no
 * blockers, nothing to end, no files, not on the roll, no bills. A module that keeps files of a person,
 * or bills them, overrides wipeFiles() or the bill questions; only the register answers the roll ones.
 * A question added to PersonalData later gets its empty answer here, so no module breaks.
 */
abstract class BasePersonalData implements PersonalData
{
    abstract public function module(): string;

    abstract public function references(): array;

    public function blockers(Contact $c): array
    {
        return [];
    }

    public function endOnRemoval(Contact $c, string $reason): void {}

    public function wipeFiles(Contact $c): int
    {
        return 0;
    }

    public function isOnRoll(Contact $c): bool
    {
        return false;
    }

    public function leftRollOn(Contact $c): ?CarbonImmutable
    {
        return null;
    }

    public function hadBills(Contact $c): bool
    {
        return false;
    }

    public function billsStillOpen(Contact $c): bool
    {
        return false;
    }

    public function billsClosedAt(Contact $c): ?CarbonImmutable
    {
        return null;
    }
}
