<?php

namespace Modules\Core\Pages;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;

/**
 * The home page's facts (#396): the greeting, the day's date in Bend, and the four slots the modules add to,
 * each drawn here so the view can tell an empty one (null) from one with something to show. The slots take the
 * viewer as their context. A leaving user sees only their own hours and details elsewhere, so the home page draws
 * them no to-dos and no roles card: a log-in set to Leaving user by hand may still hold its groups and roles.
 */
class HomeComposer
{
    public function __construct(private readonly PageSlots $slots, private readonly Checklist $checklist, private readonly Request $request) {}

    public function compose(View $view): void
    {
        $viewer = $this->request->user();
        $today = BendDate::now();
        $context = ['viewer' => $viewer];
        $leaving = $viewer instanceof Contact && $viewer->isLeavingUser();

        $view->with([
            'greeting' => $this->greeting($today, $viewer instanceof Contact ? $viewer : null),
            'today' => $today,
            'checklist' => $viewer instanceof Contact && ! $leaving ? $this->checklist->for($viewer) : [],
            'actions' => $this->slots->renderIfAny('home.actions', $context),
            'summary' => $this->slots->renderIfAny('home.you.summary', $context),
            'todo' => $leaving ? null : $this->slots->renderIfAny('home.you.todo', $context),
            'roles' => $leaving ? null : $this->slots->renderIfAny('home.roles', $context),
        ]);
    }

    private function greeting(CarbonImmutable $now, ?Contact $viewer): string
    {
        $part = $now->hour < 12 ? 'Good morning' : ($now->hour < 18 ? 'Good afternoon' : 'Good evening');
        $first = trim((string) $viewer?->getAttribute('first_name'));

        return $first === '' ? $part : "{$part}, {$first}";
    }
}
