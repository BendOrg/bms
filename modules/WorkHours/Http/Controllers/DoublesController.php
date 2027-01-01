<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Entries\DoubleCheck;
use Modules\WorkHours\Entries\EntryAnswerers;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Possible doubles before billing: an officer accepts a line or a whole group, or asks the person who did the work
 * about one (EntryQuestionController, #452). Lines nobody answers for count as recorded.
 */
class DoublesController extends Controller
{
    public function index(Request $request, string $start, PeriodCalendar $calendar, DoubleCheck $doubles, PolicySettings $settings): View
    {
        Gate::authorize('view-wh-periods');
        $period = $calendar->fromKey($start);
        $groups = $doubles->waiting($period);
        $entries = collect($groups)->flatMap(fn (array $group) => $group['entries'])->unique('id');

        $answerers = $entries->pluck('worker')->unique('id')->mapWithKeys(fn (Contact $worker): array => [$worker->id => EntryAnswerers::of($worker)]);

        return view('workhours::periods.doubles', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'groups' => $groups,
            'questions' => $this->questions($entries->pluck('id')->all()),
            // Whose entries have someone who can log in to answer, and whom of them the viewer may ask: not themselves (#452).
            'answering' => $answerers->filter(fn ($people): bool => $people->isNotEmpty())->keys()->all(),
            'askable' => $answerers->filter(fn ($people): bool => $people->isNotEmpty() && ! $people->contains('id', $request->user()->id))->keys()->all(),
            'maxHours' => Format::hours(WorkHoursRules::forPeriod($period, $settings)->maxHoursPerDay),
        ]);
    }

    public function keep(Request $request, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('keep-doubles');

        $data = $request->validate(
            ['entry_ids' => ['required', 'array', 'min:1'], 'entry_ids.*' => ['integer']],
            ['entry_ids.required' => 'Pick the lines to accept.'],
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

        return redirect()->route('wh.periods.doubles', $period->key())->with('status', trans_choice('The line is accepted.|The lines are accepted.', $entries->count()));
    }

    /**
     * The latest question about each entry, or the one a corrected entry answered.
     *
     * @param  list<int>  $ids
     * @return array<int, EntryQuestion> by entry id
     */
    private function questions(array $ids): array
    {
        $found = [];
        $questions = EntryQuestion::query()->whereNull('withdrawn_at')
            ->where(fn ($query) => $query->whereIn('entry_id', $ids)->orWhereIn('replacement_entry_id', $ids))
            ->with(['askedBy', 'answeredBy'])->orderBy('id')->get();
        foreach ($questions as $question) {
            $found[$question->replacement_entry_id ?? $question->entry_id] = $question;
        }

        return $found;
    }
}
