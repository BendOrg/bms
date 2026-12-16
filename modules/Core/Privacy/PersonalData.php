<?php

namespace Modules\Core\Privacy;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;

/**
 * What a module holds about a person that matters when their data is removed. Each module declares one,
 * like its abilities. A method that does not apply to the module returns empty, false or null; extend
 * BasePersonalData to get those answers and override only what the module holds (#149).
 */
interface PersonalData
{
    public function module(): string;

    /** Every column of the module's tables that points at a contact. @return list<ContactReference> */
    public function references(): array;

    /** What stops the removal now. @return list<Blocker> */
    public function blockers(Contact $c): array;

    /**
     * Ends, through the models and audited, what must not run on once a removal is confirmed (a carer's
     * rights over the person, for example). $reason names only the request.
     */
    public function endOnRemoval(Contact $c, string $reason): void;

    /** Deletes the person's files (scans, photos), marks the records, and returns how many files went. */
    public function wipeFiles(Contact $c): int;

    /** Whether the person is on the NA Roll now. */
    public function isOnRoll(Contact $c): bool;

    /** The day the person last left the roll, if they ever did. */
    public function leftRollOn(Contact $c): ?CarbonImmutable;

    /** Whether the person ever received bills or invoices. */
    public function hadBills(Contact $c): bool;

    /** Whether bills they received are still being settled. */
    public function billsStillOpen(Contact $c): bool;

    /**
     * When the person's last bill of the module was settled in BMS: a period they were in closed, or a
     * final account was done. A "bills settled" statement made before then no longer counts (#76).
     */
    public function billsClosedAt(Contact $c): ?CarbonImmutable;
}
