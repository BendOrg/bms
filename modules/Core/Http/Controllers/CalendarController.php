<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\View\View;
use Modules\Core\Pages\BendCalendar;

/** The Calendar page: the shared Bend calendar in a frame, for everyone who can log in (a leaving user is refused like on any page not opened to them). */
class CalendarController extends Controller
{
    public function __invoke(): View
    {
        return view('core::calendar', ['url' => BendCalendar::url()]);
    }
}
