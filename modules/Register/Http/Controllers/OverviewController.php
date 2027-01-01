<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Modules\Core\Support\BendDate;
use Modules\Register\Occupancy\LotOverview;

/**
 * The register's front page: every lot, with an htmx search, for whoever may view the register. Anyone
 * else is sent to their own lot, or to My details when they have none.
 */
class OverviewController extends Controller
{
    public function __construct(private readonly LotOverview $overview) {}

    public function index(Request $request): View|RedirectResponse
    {
        if (! Gate::allows('view-register')) {
            // A neighbour's own lots are on My details (#474).
            Session::reflash();

            return redirect()->route('register.me');
        }

        $on = BendDate::now();
        $search = trim((string) $request->query('q'));

        return view('register::overview', [...$this->overview->page($on, $search), 'search' => $search]);
    }

    /** The htmx search: just the table rows. */
    public function search(Request $request): View
    {
        return view('register::partials.lot-rows', [
            'rows' => $this->overview->rows(BendDate::now(), trim((string) $request->query('q'))),
        ]);
    }
}
