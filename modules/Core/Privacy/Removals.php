<?php

namespace Modules\Core\Privacy;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\PersonalText;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;

/**
 * Carries out a request to remove a person's data (#76). Anyone may ask for themselves, a carer for the
 * person they look after, an officer for a request made by email or on paper. One officer prepares it and
 * a different one confirms it. On confirmation BMS ends the log-in and wipes what may go at once; the
 * names, email and address wait for the bills to be settled and for the roll keeping period, and
 * finishRest() wipes them. No audit entry of a removal names the person: only "request #12".
 */
class Removals
{
    public const SETTING = 'core.roll_keep_years';

    public function __construct(private readonly PersonalDataRegistry $registry, private readonly PolicySettings $settings) {}

    public function ask(Contact $person, Contact $askedBy, string $how): RemovalRequest
    {
        if (! array_key_exists($how, RemovalRequest::HOW)) {
            throw new \InvalidArgumentException("A removal request is asked on_page, by email or on paper, not '{$how}'.");
        }
        $mayAsk = $askedBy->is($person) || $askedBy->isCarerOf($person) || Gate::forUser($askedBy)->allows('remove-personal-data');
        if (! $mayAsk) {
            throw new AuthorizationException('Only the person, someone who looks after them, or an officer may ask for their data to be removed.');
        }

        return DB::transaction(function () use ($person, $askedBy, $how) {
            // The person's row is the queue: two requests at the same moment cannot both find none open.
            $fresh = Contact::query()->lockForUpdate()->findOrFail($person->id);
            if ($fresh->isRemoved()) {
                throw ValidationException::withMessages(['removal' => 'This person\'s data is already removed.']);
            }
            if (RemovalRequest::query()->where('contact_id', $fresh->id)->whereIn('status', RemovalRequest::OPEN)->exists()) {
                throw ValidationException::withMessages(['removal' => 'There is already an open request to remove this person\'s data.']);
            }

            $request = new RemovalRequest;
            $request->contact_id = $fresh->id;
            $request->asked_at = now();
            $request->asked_how = $how;
            $request->asked_by = $askedBy->id;
            $request->status = RemovalRequest::ASKED;
            $request->save();

            return $request;
        });
    }

    public function prepare(RemovalRequest $r, Contact $by): void
    {
        $this->authorise($by, 'remove-personal-data');

        DB::transaction(function () use ($r, $by) {
            $fresh = $this->locked($r);
            if ($fresh->status !== RemovalRequest::ASKED) {
                throw ValidationException::withMessages(['removal' => "Request #{$fresh->id} is {$fresh->status}, not waiting to be prepared."]);
            }
            $fresh->status = RemovalRequest::PREPARED;
            $fresh->prepared_by = $by->id;
            $fresh->prepared_at = now();
            $fresh->save();
            $r->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Confirms a prepared request: a different officer from the one who prepared it, once nothing blocks
     * it. BMS then ends the log-in, wipes what may go at once and, for someone who was never on the roll
     * and never received bills, the rest too. A request no longer prepared (someone confirmed it a moment
     * earlier) is left as it is. A file that will not delete undoes the whole confirmation.
     */
    public function confirm(RemovalRequest $r, Contact $by): void
    {
        $this->authorise($by, 'remove-personal-data');

        DB::transaction(function () use ($r, $by) {
            $fresh = $this->locked($r);
            if ((int) $fresh->prepared_by === $by->id) {
                throw new AuthorizationException('The person who prepared a removal cannot also confirm it.');
            }
            if ($fresh->status !== RemovalRequest::PREPARED) {
                $r->setRawAttributes($fresh->getAttributes(), true);

                return;
            }

            // The system admins' rows first, then the person's: the order every guarded path takes.
            $admins = LastSystemAdmin::lockAdmins();
            $person = Contact::query()->lockForUpdate()->findOrFail($fresh->contact_id);
            $blockers = $this->registry->blockers($person);
            if ($blockers !== []) {
                $list = implode('; ', array_map(fn (Blocker $b) => "{$b->message} ({$b->wayThrough})", $blockers));
                throw ValidationException::withMessages(['removal' => "This removal cannot be confirmed yet: {$list}."]);
            }

            $fresh->status = RemovalRequest::WAITING;
            $fresh->confirmed_by = $by->id;
            $fresh->confirmed_at = now();
            $fresh->save();
            AuditTrail::record('core', 'confirm', "A person's data is being removed on request #{$fresh->id}.", $fresh);

            AuditTrail::asSystem(function () use ($fresh, $person, $admins) {
                $this->wipeNow($fresh, $person, $admins);
                $this->registry->endOnRemoval($person, "Removal request #{$fresh->id}");
            });
            $fresh->now_wiped_at = now();

            $everOnRoll = $this->registry->onRoll($person) || $this->registry->leftRollOn($person) !== null;
            if (! $everOnRoll && ! $this->registry->hadBills($person)) {
                $fresh->save();
                $this->finishRest($fresh);
            } else {
                $fresh->roll_until = $this->rollUntil($person)?->toDateString();
                $fresh->save();
            }
            $r->setRawAttributes($fresh->fresh()->getAttributes(), true);
        });

        // The files go once the confirmation has committed, so no disk work holds the audit trail's head
        // (CLAUDE.md rule 14, #322). A file that will not go keeps its path and stops here with a message;
        // core:finish-removals tries again every night.
        $this->wipeFiles($r);
    }

    /**
     * Deletes the files (scans, photos) of a confirmed removal's person, each path cleared through its model
     * and audited. Run it outside any transaction; it may run again, and wipes only what is still there.
     * Returns how many files went.
     */
    public function wipeFiles(RemovalRequest $r): int
    {
        if ($r->confirmed_at === null || ! in_array($r->status, [RemovalRequest::WAITING, RemovalRequest::DONE], true)) {
            return 0;
        }
        $person = Contact::query()->find($r->contact_id);

        return $person === null ? 0 : AuditTrail::asSystem(fn () => $this->registry->wipeFiles($person));
    }

    /** Finance Team's statement that every bill of the person is paid or written off in the accounts. */
    public function billsSettled(RemovalRequest $r, Contact $by, string $note): void
    {
        $this->authorise($by, 'confirm-bills-settled');
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['bills_note' => 'Say where the bills were settled, for example the accounts reference.']);
        }

        DB::transaction(function () use ($r, $by, $note) {
            $fresh = $this->locked($r);
            if ($fresh->status !== RemovalRequest::WAITING) {
                throw ValidationException::withMessages(['removal' => "Request #{$fresh->id} is {$fresh->status}, not waiting for its bills."]);
            }
            $fresh->bills_settled_by = $by->id;
            $fresh->bills_settled_at = now();
            $fresh->bills_note = mb_substr($note, 0, 500);
            $fresh->save();
            AuditTrail::record('core', 'bills_settled', "The bills of the person on removal request #{$fresh->id} are settled.", $fresh);
            $r->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Wipes what was kept: the names (the contact shows as "Removed person 123" from now on), email and
     * address, and every piece of the person's text in the audit trail. The request is then done.
     */
    public function finishRest(RemovalRequest $r): void
    {
        DB::transaction(function () use ($r) {
            $fresh = $this->locked($r);
            if ($fresh->status !== RemovalRequest::WAITING) {
                return;
            }

            AuditTrail::asSystem(function () use ($fresh) {
                $admins = LastSystemAdmin::lockAdmins();
                $person = Contact::query()->lockForUpdate()->findOrFail($fresh->contact_id);
                // Whatever came back while the request waited goes again: the confirm-time wipe repeats,
                // and does nothing when nothing came back.
                $this->wipeNow($fresh, $person, $admins);
                $person->first_name = null;
                $person->last_name = null;
                // An organisation stays one, so past periods still treat it as an organisation.
                $person->organisation_name = $person->isOrganisation() ? 'Removed organisation' : null;
                $person->email = null;
                $person->confirmed_email = null;
                $person->address = null;
                $person->address_for_service = null;
                // A typed reason such as "Deceased" or "Duplicate of ..." goes with the names (#165).
                $person->withdrawal_reason = null;
                $person->removed_at = now();
                $person->removal_request_id = $fresh->id;
                $person->save();

                // The notes and reasons typed on the person's removal requests go too, this one's included.
                $requests = RemovalRequest::query()->where('contact_id', $person->id)->whereKeyNot($fresh->id)
                    ->where(fn ($q) => $q->whereNotNull('bills_note')->orWhereNotNull('withdrawal_reason'))->get();
                foreach ($requests->push($fresh) as $request) {
                    $request->bills_note = null;
                    $request->withdrawal_reason = null;
                }
                $fresh->status = RemovalRequest::DONE;
                $fresh->rest_wiped_at = now();
                foreach ($requests as $request) {
                    $request->save();
                }

                // Last, so the entries just written (holding the old values) are wiped too.
                PersonalText::wipe($person->id);

                AuditTrail::record('core', 'removed', "A person's data was removed on request #{$fresh->id}.", $fresh);
            });
            $r->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** Withdraws a request that is not confirmed yet (the person changed their mind, or asked by mistake). */
    public function withdraw(RemovalRequest $r, Contact $by, string $reason): void
    {
        if (! self::mayWithdraw($r, $by)) {
            throw new AuthorizationException('Only the person, the carer who asked while they still look after them, or an officer may withdraw a removal request.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for withdrawing the request.']);
        }

        DB::transaction(function () use ($r, $reason) {
            $fresh = $this->locked($r);
            if (! in_array($fresh->status, [RemovalRequest::ASKED, RemovalRequest::PREPARED], true)) {
                throw ValidationException::withMessages(['removal' => "Request #{$fresh->id} is {$fresh->status} and can no longer be withdrawn."]);
            }
            $fresh->status = RemovalRequest::WITHDRAWN;
            $fresh->save();
            $fresh->withdraw($reason);
            $r->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Whether someone may withdraw the request: the person, an officer, or a carer who asked for it and
     * still looks after the person. A carer never withdraws what the person asked for themselves.
     */
    public static function mayWithdraw(RemovalRequest $r, Contact $by): bool
    {
        if ((int) $r->contact_id === $by->id || Gate::forUser($by)->allows('remove-personal-data')) {
            return true;
        }

        return (int) $r->asked_by === $by->id && $by->isCarerOf(Contact::query()->findOrFail($r->contact_id));
    }

    /**
     * The day the person's roll data may go: the day they left the roll plus the keeping period. Null
     * while they are still on the roll, when they never were, or while the keeping period is not set.
     */
    public function rollUntil(Contact $person): ?CarbonImmutable
    {
        if ($this->registry->onRoll($person)) {
            return null;
        }
        $left = $this->registry->leftRollOn($person);
        $years = $this->keepYears();

        return $left === null || $years === null ? null : $left->addYearsNoOverflow($years);
    }

    /** The keeping period in force today, or null when it is blank or missing (roll data then waits). */
    public function keepYears(): ?int
    {
        try {
            $value = trim($this->settings->get(self::SETTING, BendDate::today()));
        } catch (MissingPolicySetting) {
            return null;
        }
        if ($value === '') {
            return null;
        }
        if (! ctype_digit($value) || (int) $value < 1 || (int) $value > 100) {
            throw new \UnexpectedValueException("Policy setting '".self::SETTING."' is not a whole number of years: '{$value}'.");
        }

        return (int) $value;
    }

    /**
     * Wipes what goes at once, as BMS and audited against the request: phones and notes,
     * and the log-in (kind None, password and remember token wiped, open sessions and password links
     * gone, every access-group membership withdrawn), and in the audit trail the person's text that is not
     * roll data (phones, notes, IP addresses) and the addresses of entries with no actor that
     * name them. The last system admin still stays: a blocker says so before it gets here, and the guard
     * holds if one slipped past. finishRest() runs it again, which does nothing when nothing came back.
     *
     * @param  Collection<int, int>  $admins  the ids LastSystemAdmin::lockAdmins() returned
     */
    private function wipeNow(RemovalRequest $r, Contact $person, Collection $admins): void
    {
        if ($person->isSystemAdmin()) {
            LastSystemAdmin::guard($person, $admins);
        }
        $old = $person->login;
        $emails = array_values(array_unique(array_filter([$person->email, $person->login_email])));

        $person->login = LoginKind::None;
        $person->password = null;
        $person->remember_token = null;
        $person->phone = null;
        $person->mobile = null;
        $person->notes = null;
        $person->save();
        if ($old !== LoginKind::None) {
            AuditTrail::record('core', 'login_change', "A log-in ({$old->label()}) was ended by BMS for removal request #{$r->id}.", $person,
                ['login' => $old->value], ['login' => LoginKind::None->value]);
        }

        // IP blocks stay as they are, address included: once the sessions go and the trail's slots that tie
        // an address to the person are wiped (below), nothing links a blocked address to them, and a block
        // set off by wrong passwords against their account may still be holding an attacker back.
        DB::table('sessions')->where('user_id', $person->id)->delete();
        if ($emails !== []) {
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        }
        $person->leaveAccessGroups("Removal request #{$r->id}");

        // Last, so the entries just written are covered too: the addresses beside the person's own slots,
        // then the person's text that is not roll data. Their names, emails and address wait for finishRest.
        PersonalText::wipeOwnerlessIpsBeside($person->id);
        PersonalText::wipeNotRoll($person->id);
    }

    private function locked(RemovalRequest $r): RemovalRequest
    {
        return RemovalRequest::query()->lockForUpdate()->findOrFail($r->id);
    }

    private function authorise(Contact $by, string $ability): void
    {
        if (! Gate::forUser($by)->allows($ability)) {
            throw new AuthorizationException('You may not do this.');
        }
    }
}
