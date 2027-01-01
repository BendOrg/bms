<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Access\WorkHoursAbilities;
use Modules\WorkHours\Entries\CorrectEntry;
use Modules\WorkHours\Entries\EntryQuestions;
use Modules\WorkHours\Entries\EntryRules;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\PeriodCalendar;

/** An officer's question about a possible double, and what the person who did the work does with it (#452). */
class EntryQuestionController extends Controller
{
    public function ask(Request $request, Entry $entry, EntryQuestions $questions, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('keep-doubles');

        $data = $request->validate(
            ['question' => ['required', 'string', 'max:400']],
            ['question.required' => 'Write what you want to ask.', 'question.max' => 'Keep the question to 400 characters.'],
        );
        $questions->ask($this->viewer($request), $entry, $data['question']);

        return $this->toDoubles($entry, $calendar)
            ->with('status', 'The question is sent. The hours count as recorded until there is an answer.');
    }

    public function confirm(Request $request, Entry $entry, EntryQuestions $questions): RedirectResponse
    {
        Gate::authorize('answer-wh-entry', $entry);

        $data = $request->validate(['answer' => ['nullable', 'string', 'max:200']], ['answer.max' => 'Keep the answer to 200 characters.']);
        $questions->confirm($this->viewer($request), $entry, $data['answer'] ?? null);

        return $this->toHours($request, $entry)->with('status', 'Thank you. The entry stays as it is.');
    }

    public function correct(Request $request, Entry $entry, CorrectEntry $correct, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('correct-wh-entry', $entry);
        $answers = Gate::allows('answer-wh-entry', $entry);
        // One's own slip needs no explaining; an officer's question, or somebody else's entry, does (#462).
        $ownSlip = ! $answers && WorkHoursAbilities::ownStillOpen($this->viewer($request), $entry);

        $data = $request->validate(
            EntryRules::rules(false) + ['reason' => [$ownSlip ? 'nullable' : 'required', 'string', 'max:200']],
            EntryRules::messages() + ['reason.required' => 'Say what was wrong.', 'reason.max' => 'Keep the reason to 200 characters.'],
        );
        $correct->correct($this->viewer($request), $entry, $data, $data['reason'] ?? null, $ownSlip);

        if ($ownSlip || $request->input('back') === 'record') {
            return redirect()->route('wh.record')->with('status', 'Your changes are saved. The old entry stays on the list, marked withdrawn.');
        }

        return ($answers ? $this->toHours($request, $entry) : $this->toDoubles($entry, $calendar))
            ->with('status', 'Your changes are saved. The old entry stays on the list, marked withdrawn.');
    }

    private function toDoubles(Entry $entry, PeriodCalendar $calendar): RedirectResponse
    {
        return redirect()->route('wh.periods.doubles', $calendar->containing(CarbonImmutable::parse((string) $entry->work_date))->key());
    }

    private function toHours(Request $request, Entry $entry): RedirectResponse
    {
        $own = $entry->worker_contact_id === $this->viewer($request)->id;

        return redirect()->route('wh.my-hours', $own ? [] : ['person' => $entry->worker_contact_id]);
    }

    private function viewer(Request $request): Contact
    {
        $user = $request->user();
        assert($user instanceof Contact);

        return $user;
    }
}
