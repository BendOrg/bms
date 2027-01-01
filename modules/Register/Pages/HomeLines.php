<?php

namespace Modules\Register\Pages;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Checklist;
use Modules\Core\Pages\ChecklistItem;
use Modules\Core\Pages\PageSlots;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Occupancy\StaysToSettle;
use Modules\Register\RegisterServiceProvider;

/** What the register adds to the home page (#396): the My details tile, and final accounts waiting to be marked done. */
final class HomeLines
{
    public function __construct(private readonly StaysToSettle $stays) {}

    public function register(PageSlots $slots, Checklist $checklist): void
    {
        // Who of a lot's several owners pays its bills, for every one of them, until somebody has said so (#475). A lot's
        // only owner is who pays, so there is nothing to ask them.
        $checklist->add(RegisterServiceProvider::KEY, function (Contact $person): array {
            $gate = Gate::forUser($person);
            if ($gate->denies('edit-register') && $gate->denies('manage-own-tenancies')) {
                return [];
            }
            $today = LotOwner::today();
            $lots = Lot::current()->whereIn('id', LotOwner::current()->where('contact_id', $person->id)->owningOn($today)->select('lot_id'))->get()
                ->sortBy('lot_no', SORT_NATURAL);
            $owners = LotOwner::current()->whereIn('lot_id', $lots->pluck('id'))->owningOn($today)->get()->groupBy('lot_id');
            $items = [];
            foreach ($lots as $lot) {
                $payer = $owners[$lot->id]->firstWhere('receives_invoice', true);
                if ($owners[$lot->id]->count() > 1 && $payer !== null) {
                    $items[] = new ChecklistItem("Lot {$lot->lot_no}: say which owner pays the bills",
                        route('register.lots.show', $lot->id, false).'#owner-'.$payer->id, $payer->invoice_chosen_at !== null);
                }
            }

            return $items;
        }, 10);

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
