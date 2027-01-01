<?php

namespace Modules\Register\Pages;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\PageSlots;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Occupancy\StaysToSettle;
use Modules\Register\RegisterServiceProvider;

/** What the register adds to the home page (#396): the My details tile, and final accounts waiting to be marked done. */
final class HomeLines
{
    public function __construct(private readonly StaysToSettle $stays) {}

    public function register(PageSlots $slots): void
    {
        // Everyone sees it, a leaving user too: they may still open their own details.
        $slots->add('home.actions', RegisterServiceProvider::KEY, 'register::home.my-details', null, 90);

        // A lot's owner: stays to confirm, and stays past their expected end (#452).
        $slots->add('home.you.todo', RegisterServiceProvider::KEY, 'register::home.stays', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $confirm = $this->stays->toConfirmBy($viewer);
            $ended = $this->stays->pastEndFor($viewer);

            return $confirm->isEmpty() && $ended->isEmpty() ? null : ['confirm' => $confirm, 'ended' => $ended];
        });

        $slots->add('home.roles', RegisterServiceProvider::KEY, 'register::home.stays-past-end', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || Gate::forUser($viewer)->denies('edit-register')) {
                return null;
            }
            $count = $this->stays->pastEndForOfficers()->count();

            return $count === 0 ? null : ['count' => $count];
        });

        $slots->add('home.roles', RegisterServiceProvider::KEY, 'register::home.final-accounts', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact || Gate::forUser($viewer)->denies('mark-final-accounts')) {
                return null;
            }
            $count = FinalAccount::current()->whereNull('done_on')->count();

            return $count === 0 ? null : ['count' => $count];
        });
    }
}
