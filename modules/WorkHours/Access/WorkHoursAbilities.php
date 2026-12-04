<?php

namespace Modules\WorkHours\Access;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\Entry;

class WorkHoursAbilities
{
    public static function register(): void
    {
        Gate::define('record-for-others', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary));

        // A group's current convenors (the membership role, not the access level), and the Treasurer and Secretary for any group.
        // A withdrawn group has nobody managing it.
        Gate::define('manage-group-tasks', function (User $user, Group $group) {
            if ($group->withdrawn_at !== null) {
                return false;
            }
            if (self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary)) {
                return true;
            }
            if ($user->access_level === AccessLevel::Auditor) {
                return false;
            }

            return self::convenes($user, $group);
        });

        Gate::define('view-wh-periods', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        // Marking possible doubles as looked at and kept; the Auditor reads only.
        Gate::define('keep-doubles', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper));

        Gate::define('view-wh-reports', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('manage-exemptions', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('view-exemptions', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('manage-paper-sheets', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary));

        Gate::define('withdraw-any-entry', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        // The Treasurer and Secretary may withdraw any entry; anyone else only their own online
        // entries (they did the work or entered it) while the work date can still be recorded.
        Gate::define('withdraw-entry', function (User $user, Entry $entry) {
            if ($entry->withdrawn_at !== null) {
                return false;
            }
            if (Gate::forUser($user)->allows('withdraw-any-entry')) {
                return true;
            }
            if ($user->access_level === AccessLevel::Auditor || $entry->paper_sheet_id !== null) {
                return false;
            }
            $person = $user->person;
            $own = (int) $entry->entered_by === $user->id
                || ($person !== null && $person->withdrawn_at === null && (int) $entry->worker_person_id === $person->id);

            return $own && app(RecordingWindow::class)->allows(CarbonImmutable::parse($entry->work_date), CarbonImmutable::now());
        });
    }

    private static function convenes(User $user, Group $group): bool
    {
        $person = $user->person;
        if ($person === null || $person->withdrawn_at !== null) {
            return false;
        }

        return GroupMembership::query()
            ->where('person_id', $person->id)
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at')
            ->exists();
    }

    private static function is(User $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
