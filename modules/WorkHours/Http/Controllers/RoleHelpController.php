<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Occupancy\Moves;
use Modules\WorkHours\Register\RoleHelp;

/** The (i) help beside the role on the register's move-in form, again for the role and date being typed (htmx). */
class RoleHelpController extends Controller
{
    public function __invoke(Request $request): View
    {
        $role = (string) $request->query('role');
        abort_unless(array_key_exists($role, RegisterReader::ROLES), 422, 'Unknown role.');

        // The help follows the move-in date being typed; with no date yet it is today's.
        $movedIn = trim((string) $request->query('moved_in'));
        $moves = app(Moves::class);
        abort_unless($movedIn === '' || $moves->isDate($movedIn), 422, 'Give the moving-in date as year-month-day.');

        if (! app(ModuleRegistry::class)->isOn('workhours')) {
            return view('workhours::register.role-help-empty');
        }

        try {
            $text = RoleHelp::for($role, RoleHelp::dayFor($moves->day($movedIn)));
            $missing = false;
        } catch (MissingPolicySetting $e) {
            $text = $e->getMessage();
            $missing = true;
        }

        return view('workhours::register.role-help', ['text' => $text, 'missing' => $missing]);
    }
}
