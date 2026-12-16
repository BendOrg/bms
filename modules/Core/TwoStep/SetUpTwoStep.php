<?php

namespace Modules\Core\TwoStep;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Mail\TwoStepSetUp;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;

/** Confirms a new two-step log-in with a first code, and gives the person their recovery codes. */
class SetUpTwoStep
{
    public function __construct(private readonly Authenticator $authenticator, private readonly RecoveryCodes $recoveryCodes) {}

    /**
     * @return list<string>|null the plain recovery codes, or null when the code is wrong
     *
     * @throws DomainException when the contact already has a current two-step log-in
     */
    public function confirm(Contact $contact, string $secret, string $code): ?array
    {
        // Hashed before the transaction, so the audit trail's head lock is not held while bcrypt runs (#170).
        $plain = $this->recoveryCodes->generate();
        $hashes = $this->recoveryCodes->hash($plain);

        $codes = DB::transaction(function () use ($contact, $secret, $code, $plain, $hashes) {
            Contact::query()->whereKey($contact->id)->lockForUpdate()->first();
            if (TwoStepLogin::currentFor($contact) !== null) {
                throw new DomainException('Two-step log-in is already set up.');
            }
            $step = $this->authenticator->acceptedStep($secret, $code, null);
            if ($step === null) {
                return null;
            }
            $login = TwoStepLogin::query()->forceCreate([
                'contact_id' => $contact->id,
                'secret' => $secret,
                'confirmed_at' => now(),
                'last_used_step' => $step,
            ]);
            $this->recoveryCodes->storeHashed($login, $hashes);

            return $plain;
        });

        if ($codes !== null) {
            // The login is saved; a mail that fails must not cost the person their recovery codes.
            try {
                Mail::to($contact->email)->send(new TwoStepSetUp($contact->name, Format::dateLong(BendDate::now())));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $codes;
    }
}
