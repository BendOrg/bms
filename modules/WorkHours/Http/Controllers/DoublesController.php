<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Possible doubles before billing: the Treasurer or Bookkeeper withdraws the wrong line,
 * or keeps all lines of a group once they have looked at it.
 */
class DoublesController extends Controller
{
    public function index(string $start, PeriodCalendar $calendar, DoubleCheck $doubles, PolicySettings $settings): View
    {
        Gate::authorize('view-wh-periods');
        $period = $calendar->fromKey($start);

        return view('workhours::periods.doubles', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'groups' => $doubles->waiting($period),
            'maxHours' => Format::hours(WorkHoursRules::forPeriod($period, $settings)->maxHoursPerDay),
        ]);
    }

    public function keep(Request $request, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('keep-doubles');

        $data = $request->validate(
            ['entry_ids' => ['required', 'array', 'min:1'], 'entry_ids.*' => ['integer']],
            ['entry_ids.required' => 'Pick the lines to keep.'],
        );

        $entries = Entry::query()->whereIn('id', $data['entry_ids'])->whereNull('withdrawn_at')->orderBy('id')->get();
        abort_if($entries->isEmpty(), 404);

        DB::transaction(function () use ($entries, $request) {
            foreach ($entries as $entry) {
                if ($entry->double_kept_by === null) {
                    $entry->double_kept_by = $request->user()->id;
                    $entry->double_kept_at = now();
                    $entry->save();
                }
            }
        });

        $period = $calendar->containing(CarbonImmutable::parse($entries->first()->work_date));

        return redirect()->route('wh.periods.doubles', $period->key())->with('status', 'Kept. These lines are off the list of possible doubles.');
    }
}
