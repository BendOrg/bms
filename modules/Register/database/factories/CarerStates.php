<?php

namespace Modules\Register\Database\Factories;

use Modules\Core\Database\Factories\ContactFactory;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

/**
 * The contact factory's carer states. Register keeps the carer links, so it adds them to Core's factory
 * (from its service provider) rather than Core reaching into Register.
 */
final class CarerStates
{
    public static function register(): void
    {
        /** A child looked after by the given carer (a carer link from 2018-01-01), with no log-in. */
        ContactFactory::macro('child', function (Contact $carer): ContactFactory {
            /** @var ContactFactory $this */
            return $this->withoutLogin()->state(fn (array $attributes) => [
                'email' => null,
                'email_verified_at' => null,
            ])->caredForBy($carer, '2018-01-01');
        });

        /** Looked after by the given carer: a current carer link from the given date, 2000-01-01 by default. */
        ContactFactory::macro('caredForBy', function (Contact $carer, string $from = '2000-01-01'): ContactFactory {
            /** @var ContactFactory $this */
            return $this->afterCreating(function (Contact $contact) use ($carer, $from) {
                CarerLink::factory()->create([
                    'contact_id' => $contact->id,
                    'carer_contact_id' => $carer->id,
                    'from' => $from,
                ]);
            });
        });
    }
}
