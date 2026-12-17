<?php

namespace Modules\Core\Pages;

use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Models\Contact;

/**
 * For Core's pages about the viewer's own log-in (two-step, log-in email): the link back to their own page,
 * which a module draws (PersonPages), and their name (#220).
 */
class OwnPageComposer
{
    public function __construct(private readonly PersonPages $pages, private readonly Request $request) {}

    public function compose(View $view): void
    {
        $user = $this->request->user();
        $view->with([
            'ownPage' => $this->pages->own(),
            'userName' => $user instanceof Contact ? $user->getAttribute('name') : null,
        ]);
    }
}
