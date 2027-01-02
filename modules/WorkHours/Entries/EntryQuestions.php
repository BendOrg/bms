<?php

namespace Modules\WorkHours\Entries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Mail\EntryQuestioned;
use Modules\WorkHours\Mail\SendWorkHoursMail;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\PeriodCalendar;

/**
 * Asks the person who did the work about a possible double, and takes their answer (#452). An officer does not
 * withdraw the entry of someone who can answer for it. The hours count as recorded all the while, and are billed so
 * when no answer comes.
 */
final class EntryQuestions
{
    public function __construct(
        private readonly BilledPeriods $billed,
        private readonly DoubleCheck $doubles,
        private readonly PeriodCalendar $calendar,
    ) {}

    public function ask(Contact $by, Entry $entry, string $question): EntryQuestion
    {
        return DB::transaction(function () use ($by, $entry, $question): EntryQuestion {
            $current = Entry::query()->with('worker')->lockForUpdate()->findOrFail($entry->id);
            if ($current->getAttribute('withdrawn_at') !== null) {
                throw self::refused('This entry was withdrawn.');
            }
            if ($current->getAttribute('double_kept_by') !== null) {
                throw self::refused('This entry was accepted already.');
            }
            if (EntryQuestion::query()->open()->where('entry_id', $current->id)->exists()) {
                throw self::refused('Someone asked about this entry already, and the answer has not come yet.');
            }
            $answerers = EntryAnswerers::of($current->worker);
            if ($answerers->isEmpty()) {
                throw self::refused('This person has no log-in to answer with. Talk to them, then edit or withdraw the entry for them.');
            }
            // A question opens the entry to its person past the cut-off, so nobody asks themselves, and only a possible
            // double is asked about.
            if ($answerers->contains(fn (Contact $person): bool => $person->id === $by->id)) {
                throw self::refused('You would be asking yourself. Another officer asks about this entry.');
            }
            $bill = $this->billed->billedForEntry($current);
            if ($bill !== null) {
                $this->billed->refuse($bill, 'question', 'Asking about this entry');
            }
            if (! $this->isPossibleDouble($current)) {
                throw self::refused('This entry is not a possible double any more.');
            }

            $asked = new EntryQuestion;
            $asked->forceFill(['entry_id' => $current->id, 'question' => $question, 'asked_by' => $by->id])->save();

            foreach ($answerers as $to) {
                SendWorkHoursMail::dispatch($to, new EntryQuestioned($asked, $to), $asked, 'entry_question_mail_failed',
                    'Mail to {email} about question #'.$asked->id.' on an hours entry failed');
            }

            return $asked;
        });
    }

    /** "It's right": the entry stays as it is and goes back to the officers, who can accept it. */
    public function confirm(Contact $by, Entry $entry, ?string $answer): void
    {
        DB::transaction(function () use ($by, $entry, $answer): void {
            Entry::query()->lockForUpdate()->findOrFail($entry->id);
            $question = EntryQuestion::query()->open()->where('entry_id', $entry->id)->first();
            if ($question === null) {
                throw ValidationException::withMessages(['answer' => 'This question is settled already.']);
            }

            $question->forceFill(['answer' => $answer, 'answered_by' => $by->id, 'answered_at' => now()])->save();
        });
    }

    /**
     * The open questions about a person's entries that the viewer can answer, in any period but a billed one, whose
     * figures no longer change (#452).
     *
     * @return Collection<int, EntryQuestion>
     */
    public function toAnswer(Contact $person, Contact $viewer): Collection
    {
        $questions = EntryQuestion::query()->open()
            ->whereHas('entry', fn ($entry) => $entry->where('worker_contact_id', $person->id))
            ->with(['entry.worker', 'entry.task.project.group.parent', 'askedBy'])
            ->orderBy('id')->get();
        if ($questions->isEmpty() || ! EntryAnswerers::includes($person, $viewer)) {
            return new Collection;
        }

        return $questions->filter(fn (EntryQuestion $question): bool => $this->billed->billedForEntry($question->entry) === null)->values()->toBase();
    }

    private function isPossibleDouble(Entry $entry): bool
    {
        $period = $this->calendar->containing(CarbonImmutable::parse($entry->getAttribute('work_date')));

        return collect($this->doubles->waiting($period))
            ->contains(fn (array $group): bool => $group['entries']->contains('id', $entry->id));
    }

    private static function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['question' => $message]);
    }
}
