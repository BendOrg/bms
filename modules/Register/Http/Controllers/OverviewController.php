<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Register\Register\LotOverview;
use Modules\Register\Register\WhoLivesWhere;

/**
 * The register's front page: every lot, with an htmx search, for whoever may view the register. Anyone
 * else is sent to their own lot, or to My details when they have none.
 */
class OverviewController extends Controller
{
    public function __construct(private readonly LotOverview $overview, private readonly WhoLivesWhere $where) {}

    public function index(Request $request): View|RedirectResponse
    {
        if (! Gate::allows('view-register')) {
            // A neighbour sees only their own lot, or sets up My details first.
            $own = $this->where->visibleLotIds($request->user());

            if ($own !== []) {
                return redirect()->route('register.lots.show', $own[0]);
            }

            // No house yet: My details.
            return redirect()->route('register.me');
        }

        $on = now()->timezone('Australia/Sydney');
        $search = trim((string) $request->query('q'));

        return view('register::overview', [...$this->overview->page($on, $search), 'search' => $search]);
    }

    /** The htmx search: just the table rows. */
    public function search(Request $request): View
    {
        return view('register::partials.lot-rows', [
            'rows' => $this->overview->rows(now()->timezone('Australia/Sydney'), trim((string) $request->query('q'))),
        ]);
    }
}
