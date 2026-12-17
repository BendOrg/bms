<?php

namespace Modules\Core\TwoStep;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Logins\EndSessions;
use Modules\Core\Mail\TwoStepWasReset;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;

/**
 * Resets someone's two-step log-in, from their contact page by another system admin or from the server
 * (bms:reset-two-step). It withdraws the old secret and codes, ends the person's sessions, writes an audit
 * entry and mails the person. At their next log-in they set up two-step log-in again.
 */
class ResetTwoStep
{
    /** $by is null when the reset is done from the server (bms:reset-two-step). */
    public function reset(Contact $person, ?Contact $by, string $reason): void
    {
        if ($by !== null && $by->is($person)) {
            throw new DomainException('Nobody resets their own two-step log-in.');
        }

        DB::transaction(function () use ($person, $by, $reason) {
            Contact::query()->whereKey($person->id)->lockForUpdate()->first();
            $login = TwoStepLogin::currentFor($person);
            if ($login === null) {
                throw new DomainException("{$person->name} has no two-step log-in to reset.");
            }
            $login->withdrawWithCodes($reason);
            // A session opened before the reset must not set up the new two-step (#154): only a fresh log-in may.
            EndSessions::for($person);
            // The typed reason is about the person: it goes in a slot of theirs, never in clear (#165).
            AuditTrail::record('core', 'two_step_reset', $by === null
                ? "{$person->auditRef()}'s two-step log-in was reset from the server (bms:reset-two-step): {reason}."
                : "{$by->auditRef()} reset {$person->auditRef()}'s two-step log-in: {reason}.", $person,
                null, null, AuditTrail::typedSlot($reason, (int) $person->id));
        });

        try {
            Mail::to($person->email)->send(new TwoStepWasReset($person->name, $by?->name ?? 'the server', Format::dateLong(BendDate::now())));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
