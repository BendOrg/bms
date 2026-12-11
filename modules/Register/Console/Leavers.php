<?php

namespace Modules\Register\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Contacts\Connection;
use UnexpectedValueException;

/**
 * The nightly check for people who have left Bend. A log-in whose contact is no longer connected becomes
 * Former resident and leaves every group; core.former_resident_months after the last connected day the
 * log-in is switched off. Levels in core.levels_not_leaving are never touched. Running it twice in a day
 * changes nothing the second time.
 */
class Leavers extends Command
{
    protected $signature = 'register:leavers';

    protected $description = 'Make log-ins of people who left Bend former residents, and switch them off after the set months';

    public function handle(PolicySettings $settings): int
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        // Both settings are read before anything changes, so a missing one stops the whole run.
        $months = self::months($settings->get('core.former_resident_months', $today));
        $exempt = self::levels($settings->get('core.levels_not_leaving', $today));

        $left = 0;
        $skip = array_merge([AccessLevel::None->value, AccessLevel::FormerResident->value], $exempt);
        // A log-in set to Former resident by hand has no day it left yet: it is checked too, so it gets one
        // and is switched off on the normal schedule.
        $contacts = Contact::current()
            ->where(fn ($q) => $q->whereNotIn('access_level', $skip)
                ->orWhere(fn ($q) => $q->where('access_level', AccessLevel::FormerResident->value)->whereNull('left_on')))
            ->orderBy('id')->get();
        foreach ($contacts as $contact) {
            if ($contact->isOrganisation()) {
                continue;
            }
            $endedOn = Connection::endedOn($contact, $today);
            if ($endedOn !== null) {
                $this->makeFormerResident($contact, $endedOn);
                $left++;
            } elseif ($contact->isFormerResident() && Connection::never($contact)) {
                // Set by hand for someone never connected: there is no last day, so the clock starts today.
                $this->makeFormerResident($contact, $today, never: true);
                $left++;
            }
        }

        $off = 0;
        $former = Contact::current()->where('access_level', AccessLevel::FormerResident->value)
            ->where('active', true)->whereNotNull('left_on')->orderBy('id')->get();
        foreach ($former as $contact) {
            if ($contact->left_on->toImmutable()->addMonthsNoOverflow($months)->toDateString() <= $today->toDateString()) {
                $this->switchOff($contact, $months);
                $off++;
            }
        }

        $this->info("{$left} left Bend and became former residents; {$off} former residents were switched off.");

        return self::SUCCESS;
    }

    private function makeFormerResident(Contact $contact, CarbonImmutable $endedOn, bool $never = false): void
    {
        DB::transaction(function () use ($contact, $endedOn, $never) {
            $old = $contact->access_level;
            $day = $endedOn->toDateString();
            $contact->access_level = AccessLevel::FormerResident;
            $contact->left_on = $day;
            $contact->save();
            if ($old === AccessLevel::FormerResident) {
                AuditTrail::record('core', 'left_bend', $never
                    ? "{$contact->name}, a Former resident never connected to Bend, counts as leaving on {$day}."
                    : "{$contact->name}, already a Former resident, left Bend on {$day}.", $contact,
                    ['left_on' => null], ['left_on' => $day]);
            } else {
                AuditTrail::record('core', 'level_change',
                    "{$contact->name} left Bend on {$day}: {$old->label()} became Former resident.", $contact,
                    ['access_level' => $old->value], ['access_level' => AccessLevel::FormerResident->value, 'left_on' => $day]);
            }

            foreach ($contact->memberships()->get() as $membership) {
                $membership->withdraw('left Bend');
            }
        });
        $this->line("{$contact->name} (#{$contact->id}) left Bend on {$endedOn->toDateString()} and is now a former resident.");
    }

    private function switchOff(Contact $contact, int $months): void
    {
        DB::transaction(function () use ($contact, $months) {
            $contact->active = false;
            $contact->save();
            AuditTrail::record('core', 'switch_off',
                "{$contact->name}'s log-in was switched off {$months} months after leaving Bend on {$contact->left_on->toDateString()}.", $contact,
                ['active' => true], ['active' => false]);
        });
        $this->line("{$contact->name} (#{$contact->id}) is switched off.");
    }

    public static function months(string $value): int
    {
        $value = trim($value);
        if (! ctype_digit($value) || (int) $value < 1) {
            throw new UnexpectedValueException("Policy setting 'core.former_resident_months' is not a whole number of months: '{$value}'.");
        }

        return (int) $value;
    }

    /** @return list<string> the level values, checked */
    public static function levels(string $value): array
    {
        $levels = array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $part) => $part !== ''));
        $known = array_map(fn (AccessLevel $level) => $level->value, AccessLevel::invitable());
        foreach ($levels as $level) {
            if (! in_array($level, $known, true)) {
                throw new UnexpectedValueException("Policy setting 'core.levels_not_leaving' names an unknown level: '{$level}'.");
            }
        }

        return $levels;
    }
}
