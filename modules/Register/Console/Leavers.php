<?php

namespace Modules\Register\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Console\NightlyWaiting;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Register\Contacts\Connection;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnStays;
use UnexpectedValueException;

/**
 * The nightly check for people who have left Bend. A log-in whose contact has not been connected for more
 * than core.leaving_grace_days days becomes a leaving user: its memberships and roles in Bend's groups end on
 * its last connected day (#367), and it leaves every access group. The grace days cover a move within Bend
 * entered as a move-out and a later move-in, and a move-out recorded by mistake (#181).
 * core.leaving_user_months after the last connected day the log-in is switched off. System admins, and members of the access groups named in
 * core.groups_not_leaving, are never touched. Running it twice in a day changes nothing the second time.
 */
class Leavers extends Command
{
    protected $signature = 'register:leavers';

    protected $description = 'Make log-ins of people who left Bend leaving users, and switch them off after the set months';

    public function handle(PolicySettings $settings, Groups $groups): int
    {
        $today = BendDate::today();
        // Before the first BMS Application version is in effect: wait, not fail (#337).
        $waiting = NightlyWaiting::forFirstPolicy('core.leaving_user_months', $today);
        if ($waiting !== null) {
            NightlyWaiting::record('register:leavers', $waiting);
            $this->warn($waiting);

            return self::SUCCESS;
        }
        // The settings are read before anything changes, so a missing or bad one stops the whole run.
        $months = self::months($settings->get('core.leaving_user_months', $today));
        $exemptGroups = self::groups($settings->get('core.groups_not_leaving', $today));
        $graceDays = self::graceDays($settings->get(self::GRACE, $today));
        // What a declared stay counts for matters only while one awaits an officer; read it now, so a missing
        // or blank value stops the run before anything changes (#180).
        if (Occupancy::current()->where('self_declared', true)->exists()) {
            OwnStays::countsAtOnce($settings->get(OwnStays::COUNTS_SETTING, $today));
        }

        $exempt = AccessGroupMember::query()->current()
            ->whereIn('access_group_id', AccessGroup::query()->current()->whereIn('key', $exemptGroups)->select('id'))
            ->select('contact_id');

        $left = 0;
        // A log-in made a leaving user by hand has no day it left yet: it is checked too, so it gets one
        // and is switched off on the normal schedule.
        $contacts = Contact::current()
            ->where(fn ($q) => $q->where('login', LoginKind::User->value)
                ->orWhere(fn ($q) => $q->where('login', LoginKind::LeavingUser->value)->whereNull('left_on')))
            ->whereNotIn('id', $exempt)
            ->orderBy('id')->get();
        foreach ($contacts as $contact) {
            if ($contact->isOrganisation()) {
                continue;
            }
            $endedOn = Connection::endedOn($contact, $today, $settings);
            if ($endedOn !== null && $endedOn->addDays($graceDays)->toDateString() < $today->toDateString()) {
                $this->makeLeavingUser($groups, $contact, $endedOn, $graceDays);
                $left++;
            } elseif ($endedOn === null && $contact->isLeavingUser() && Connection::never($contact, $today, $settings)) {
                // Set by hand for someone never connected: there is no last day, so the clock starts today.
                $this->makeLeavingUser($groups, $contact, $today, $graceDays, never: true);
                $left++;
            }
        }

        $off = 0;
        $leaving = Contact::current()->where('login', LoginKind::LeavingUser->value)
            ->where('active', true)->whereNotNull('left_on')->orderBy('id')->get();
        foreach ($leaving as $contact) {
            if ($contact->left_on->toImmutable()->addMonthsNoOverflow($months)->toDateString() <= $today->toDateString()) {
                $this->switchOff($contact, $months);
                $off++;
            }
        }

        NightlyWaiting::clear('register:leavers');
        $this->info("{$left} left Bend and became leaving users; {$off} leaving users were switched off.");

        return self::SUCCESS;
    }

    /**
     * The entry for the change also records why and what follows, for the leavers report (#325): the last
     * connected day (none for someone never connected), the grace days applied, and the memberships the
     * person leaves, by id, which the report turns into group names. Their memberships and roles in Bend's
     * groups end on that last day, through the Groups API (#367).
     */
    private function makeLeavingUser(Groups $groups, Contact $contact, CarbonImmutable $endedOn, int $graceDays, bool $never = false): void
    {
        DB::transaction(function () use ($groups, $contact, $endedOn, $graceDays, $never) {
            $old = $contact->login;
            $day = $endedOn->toDateString();
            // Every business row is locked before the first audited save (rule 14); endAllFor saves.
            $accessMemberships = AccessGroupMember::query()->current()->where('contact_id', $contact->id)->lockForUpdate()->get();
            $groupMembershipsLeft = $groups->endAllFor($contact, $endedOn);
            $why = [
                'last_connected' => $never ? null : $day,
                'grace_days' => $graceDays,
                'group_memberships_left' => $groupMembershipsLeft,
                'access_memberships_left' => $accessMemberships->modelKeys(),
            ];
            $contact->login = LoginKind::LeavingUser;
            $contact->left_on = $day;
            $contact->save();
            if ($old === LoginKind::LeavingUser) {
                AuditTrail::record('core', 'left_bend', $never
                    ? "{$contact->auditRef()}, a leaving user never connected to Bend, counts as leaving on {$day}."
                    : "{$contact->auditRef()}, already a leaving user, left Bend on {$day}.", $contact,
                    ['left_on' => null], ['left_on' => $day] + $why);
            } else {
                AuditTrail::record('core', 'login_change',
                    "{$contact->auditRef()} left Bend on {$day}: {$old->label()} became Leaving user.", $contact,
                    ['login' => $old->value], ['login' => LoginKind::LeavingUser->value, 'left_on' => $day] + $why);
            }

            $contact->leaveAccessGroups('left Bend');
        });
        $this->line("{$contact->name} (#{$contact->id}) left Bend on {$endedOn->toDateString()} and is now a leaving user.");
    }

    private function switchOff(Contact $contact, int $months): void
    {
        DB::transaction(function () use ($contact, $months) {
            $leftOn = $contact->left_on->toDateString();
            $contact->active = false;
            $contact->save();
            AuditTrail::record('core', 'switch_off',
                "{$contact->auditRef()}'s log-in was switched off {$months} months after leaving Bend on {$leftOn}.", $contact,
                // Months and the day left on, for the leavers report (#325).
                ['active' => true], ['active' => false, 'months' => $months, 'left_on' => $leftOn]);
        });
        $this->line("{$contact->name} (#{$contact->id}) is switched off.");
    }

    public const GRACE = 'core.leaving_grace_days';

    /** The policy value as whole days, 0 to 90; anything else, a blank included, throws. */
    public static function graceDays(string $value): int
    {
        $value = trim($value);
        if (! ctype_digit($value) || (int) $value > 90) {
            throw new UnexpectedValueException("Policy setting '".self::GRACE."' is not a whole number of days from 0 to 90: '{$value}'.");
        }

        return (int) $value;
    }

    public static function months(string $value): int
    {
        $value = trim($value);
        if (! ctype_digit($value) || (int) $value < 1) {
            throw new UnexpectedValueException("Policy setting 'core.leaving_user_months' is not a whole number of months: '{$value}'.");
        }

        return (int) $value;
    }

    /** @return list<string> the access-group keys, each checked to name a current (not withdrawn) group */
    public static function groups(string $value): array
    {
        $keys = array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $part) => $part !== ''));
        $known = $keys === [] ? [] : AccessGroup::current()->whereIn('key', $keys)->pluck('key')->all();
        foreach ($keys as $key) {
            if (! in_array($key, $known, true)) {
                throw new UnexpectedValueException("Policy setting 'core.groups_not_leaving' names no current access group: '{$key}'.");
            }
        }

        return $keys;
    }
}
