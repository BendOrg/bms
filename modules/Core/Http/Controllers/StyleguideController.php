<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The style guide (#145): every shared Blade component in each of its variants, on one page, so a module's
 * developer sees what there is before writing markup of their own. Development and test sites only: the route
 * is not registered in production, and this answers 404 there too. Only a system admin sees it, as it is a page
 * for the people who build BMS, not for residents.
 */
class StyleguideController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_if(app()->isProduction(), 404);
        abort_unless($request->user()?->actsAsSystemAdmin(), 403, 'Only a system admin sees the style guide.');

        return view('core::styleguide');
    }
}
