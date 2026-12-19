<?php

namespace Modules\Register\Pages;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\PageSlots;
use Modules\Register\Models\FinalAccount;
use Modules\Register\RegisterServiceProvider;

/** What the register adds to the home page (#396): the My details tile, and final accounts waiting to be marked done. */
final class HomeLines
{
    public static function register(PageSlots $slots): void
    {
        // Everyone sees it, a leaving user too: they may still open their own details.
        $slots->add('home.actions', RegisterServiceProvider::KEY, 'register::home.my-details', null, 90);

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
