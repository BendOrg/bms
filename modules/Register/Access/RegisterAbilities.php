<?php

namespace Modules\Register\Access;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnerTenancies;
use Modules\Register\Occupancy\WhoLivesWhere;

class RegisterAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('view-register', 'register', 'See the register', 'See every lot, household and who lives where.', false),
            new AbilityDefinition('edit-register', 'register', 'Change the register', 'Add and change lots, households, owners, moves in and out, carers and contacts.', true,
                // Its forms show what the register and the contact list show (#190).
                requires: ['view-register', 'view-contacts']),
            // Until residents sign for themselves (#73), whoever edits the register records paper signatures.
            new AbilityDefinition('record-signatures', 'register', 'Record signatures', 'Record that a household signed an agreement on paper, or withdraw that record.', true,
                // On the household's part of the lot page (#285).
                requires: ['view-register']),
            new AbilityDefinition('view-contacts', 'register', 'See the contacts', 'See the list of contacts, their contact details and their log-ins.', false),
            new AbilityDefinition('add-contacts', 'register', 'Add many contacts', 'Add many contacts at once from a list (giving them log-ins also needs a system admin).', true, requires: ['view-contacts']),
            new AbilityDefinition('view-final-accounts', 'register', 'See final accounts', 'See the final accounts owed by people who moved out.', false),
            new AbilityDefinition('mark-final-accounts', 'register', 'Mark final accounts done', 'Mark a final account as done, with a note.', true, requires: ['view-final-accounts']),
            new AbilityDefinition('manage-groups', 'register', 'Manage community groups', 'Add, rename and withdraw focus groups, teams and committees, and name or stand down their convenors.', true,
                // Its pages list everyone who can be named convenor, by name (#327).
                requires: ['view-contacts']),
            new AbilityDefinition('view-roll', 'register', 'See the NA Roll', 'See the NA Roll: every owner and tenant with their address for service and agent.', false),
            new AbilityDefinition('manage-own-tenancies', 'register', 'Move people in and out of a lot you own', 'Move people in and out of a lot you own, change their managing agent and withdraw a stay on it, except another owner\'s. Every change is logged for whoever keeps the register.', true, selfService: true),
            new AbilityDefinition('record-own-move-out', 'register', 'Record that you moved out', 'Record the day you moved out of your home at Bend. Every one is logged for whoever keeps the register.', true, selfService: true),
            new AbilityDefinition('see-person', 'register', 'See a person', 'Whoever sees the register, the person themselves, or someone who looks after them.', false, objectRule: true),
            new AbilityDefinition('see-lot', 'register', 'See a lot', 'Whoever sees the register, or someone who lives on, sits for or owns the lot.', false, objectRule: true),
        );

        // Whoever may view the register (view-register), the person themselves, or the person they look after.
        Gate::define('see-person', function (Contact $user, Contact $person) {
            if (Gate::forUser($user)->allows('view-register')) {
                return true;
            }
            if ($person->id === $user->id) {
                return true;
            }

            // Only a current link grants anything; a withdrawn contact, on either side, grants nothing.
            return $user->isCarerOf($person);
        });

        // An owner of the lot today with the ability; a system admin passes the ability part only.
        Gate::define('manage-tenancies-on', fn (Contact $user, Lot $lot) => app(OwnerTenancies::class)->mayManage($user, $lot));

        // The person's own open home stay, not a visit, for someone who may record their own move-out.
        Gate::define('move-out-self', fn (Contact $user, Occupancy $stay) => Gate::forUser($user)->allows('record-own-move-out')
            && ! $user->isLeavingUser()
            && $stay->contact_id === $user->id
            && $stay->withdrawn_at === null
            && ! $stay->isStay());

        // Whoever may view the register (view-register), or a lot the user lives on, sits for or owns.
        Gate::define('see-lot', fn (Contact $user, Lot $lot) => Gate::forUser($user)->allows('view-register')
            || in_array($lot->id, (new WhoLivesWhere)->visibleLotIds($user), true));
    }
}
