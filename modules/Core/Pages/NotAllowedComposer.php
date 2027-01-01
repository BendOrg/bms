<?php

namespace Modules\Core\Pages;

use Illuminate\View\View;
use Modules\Core\Access\ViewingAs;

/** What the "You may not open this page" page needs besides its message: the group a system admin views BMS as (#469). It asks the session only. */
class NotAllowedComposer
{
    public function __construct(private readonly ViewingAs $viewing) {}

    public function compose(View $view): void
    {
        $view->with('viewingAs', $this->viewing->chosenName());
    }
}
