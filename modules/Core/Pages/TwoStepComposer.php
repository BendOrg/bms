<?php

namespace Modules\Core\Pages;

use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\TwoStepRule;

/**
 * The two-step partials' facts, read here rather than in the views (#220): core::two-step._status shows a
 * contact's two-step log-in to an officer, core::two-step._my-details the person's own.
 */
class TwoStepComposer
{
    public function __construct(private readonly TwoStepRule $rule, private readonly Request $request) {}

    /** For core::two-step._status, which needs $contact. */
    public function status(View $view): void
    {
        $contact = $view->getData()['contact'];
        $viewer = $this->request->user();
        $twoStep = TwoStepLogin::currentFor($contact);

        $view->with([
            'twoStep' => $twoStep,
            'reasons' => $this->rule->reasons($contact),
            'required' => $this->rule->needs($contact),
            // Only a system admin resets another person's two-step log-in.
            'mayReset' => $twoStep !== null && $viewer instanceof Contact && $viewer->isSystemAdmin() && ! $contact->is($viewer),
        ]);
    }

    /** For core::two-step._my-details: the logged-in person's own. */
    public function mine(View $view): void
    {
        $user = $this->request->user();
        $view->with('twoStep', $user instanceof Contact ? TwoStepLogin::currentFor($user) : null);
    }
}
