<?php

namespace Modules\WorkHours\Register;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\GroupWithdrawalChecks;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\Group;
use Modules\Register\Occupancy\MoveInChecks;
use Modules\Register\Occupancy\Moves;
use Modules\WorkHours\Http\Controllers\CurrencyChoiceController;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Project;

/**
 * What work hours shows on the register's pages (through PageSlots), what it needs before a move-in
 * (MoveInChecks), and what stops a group being withdrawn (GroupWithdrawalChecks). Each slot's context is what the register's page hands over; see the views in register/.
 */
final class RegisterPages
{
    public static function register(PageSlots $slots, MoveInChecks $checks, GroupWithdrawalChecks $groupChecks): void
    {
        // A group is not withdrawn while a project under it is open: its tasks would have no convenor (#326).
        $groupChecks->add(function (Group $group): ?string {
            $open = Project::query()->where('group_id', $group->id)->whereNull('completed_at')->whereNull('withdrawn_at')
                ->orderBy('name')->pluck('name');

            return $open->isEmpty() ? null
                : 'Work hours projects under this group are still open: '.$open->join(', ').'. Complete or withdraw them first.';
        });

        // Moving in is stopped, never defaulted, when the setting behind the role help is missing.
        $checks->add('workhours', function (CarbonInterface $movedIn): ?string {
            try {
                setting('wh.roles_owing', RoleHelp::dayFor($movedIn));

                return null;
            } catch (MissingPolicySetting $e) {
                return $e->getMessage();
            }
        });

        // The lot page. Context: lot, and household or owner or occupancy (with past) where they are shown.
        $slots->add('register.lot', 'workhours', 'workhours::register.lot-vacant-share', function (array $c): ?array {
            $hours = LotHours::for($c['lot']->id, self::viewer());

            return $hours['vacant'] === null ? null : ['vacantShare' => $hours['vacant'], 'hoursPeriod' => $hours['period']];
        });
        $slots->add('register.lot.household', 'workhours', 'workhours::register.household-hours', function (array $c): ?array {
            $hours = LotHours::for($c['lot']->id, self::viewer());
            $figures = $hours['households'][$c['household']->id] ?? null;

            return $figures === null ? null : ['hours' => $figures, 'hoursPeriod' => $hours['period']];
        });
        $slots->add('register.lot.owner', 'workhours', 'workhours::register.currency-choice', function (array $c): ?array {
            if (! Gate::allows('view-register')) {
                return null;
            }

            return [
                // The owner's choices for the work-hour bill, newest first, and the alternative's name.
                'choices' => CurrencyChoice::current()->where('lot_owner_id', $c['owner']->id)
                    ->orderByDesc('effective_from')->orderByDesc('id')->get(),
                'altCurrencyName' => CurrencyChoiceController::alternativeName(),
            ];
        });
        // The (i) help and the "no work hours" note follow the policy setting; without one they are left out.
        $slots->add('register.lot.resident.role', 'workhours', 'workhours::register.role-badge', function (array $c): ?array {
            if ($c['past']) {
                return null;
            }
            $on = BendDate::now();
            try {
                return ['help' => RoleHelp::for($c['occupancy']->role, $on), 'owes' => in_array($c['occupancy']->role, RoleHelp::owing($on), true)];
            } catch (MissingPolicySetting) {
                return null;
            }
        });

        // My details: what the role of each home means for work hours. Context: occupancy.
        $slots->add('register.me.home', 'workhours', 'workhours::register.home-role-help', function (array $c): array {
            try {
                return ['help' => RoleHelp::for($c['occupancy']->role, BendDate::now())];
            } catch (MissingPolicySetting) {
                return ['help' => null];
            }
        });

        // The move-in forms. Context: role (or roles) and movedIn as typed. The help follows the date; the
        // form's own setting message covers a missing setting.
        $slots->add('register.move-in.role', 'workhours', 'workhours::register.role-help', function (array $c): ?array {
            try {
                return ['text' => RoleHelp::for($c['role'], self::moveInDay($c['movedIn'])), 'missing' => false];
            } catch (MissingPolicySetting) {
                return null;
            }
        });
        $slots->add('register.owner-move-in.roles', 'workhours', 'workhours::register.owner-move-in-roles', function (array $c): ?array {
            try {
                $day = self::moveInDay($c['movedIn']);
                $help = [];
                foreach ($c['roles'] as $role) {
                    $help[$role] = RoleHelp::for($role, $day);
                }

                return ['roleHelp' => $help, 'roleNames' => RegisterReader::ROLES];
            } catch (MissingPolicySetting) {
                return null;
            }
        });
    }

    private static function viewer(): Contact
    {
        $user = Auth::user();
        assert($user instanceof Contact);

        return $user;
    }

    private static function moveInDay(?string $movedIn): CarbonInterface
    {
        return RoleHelp::dayFor(app(Moves::class)->day($movedIn));
    }
}
