<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Register\Register\LotOverview;
use Modules\Register\Register\WhoLivesWhere;

class OverviewController extends Controller
{
    public function __construct(private readonly LotOverview $overview, private readonly WhoLivesWhere $where) {}

    public function index(Request $request)
    {
        if (! Gate::allows('view-register')) {
            // A neighbour sees only their own lot, or sets up My details first.
            $own = $this->where->visibleLotIds($request->user());

            if ($own !== []) {
                return redirect("/register/lots/{$own[0]}");
            }

            // No house yet: My details if there is a person, otherwise the home page (there is no My details to show).
            return redirect($request->user()->person === null ? '/' : '/me');
        }

        $on = now()->timezone('Australia/Sydney');
        $search = trim((string) $request->query('q'));

        return view('register::overview', [
            'rows' => $this->overview->rows($on, $search),
            'tiles' => $this->overview->tiles($on),
            'search' => $search,
        ]);
    }

    /** The htmx search: just the table rows. */
    public function search(Request $request)
    {
        Gate::authorize('view-register');

        return view('register::partials.lot-rows', [
            'rows' => $this->overview->rows(now()->timezone('Australia/Sydney'), trim((string) $request->query('q'))),
        ]);
    }
}
