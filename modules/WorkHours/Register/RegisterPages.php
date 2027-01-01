<?php

namespace Modules\WorkHours\Register;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Pages\PageSlots;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\GroupWithdrawalChecks;
use Modules\Groups\Models\Group;
use Modules\Register\Api\MoveInChecks;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OwnCurrency;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * What work hours shows on the register's pages (through PageSlots), what it needs before a move-in
 * (MoveInChecks), and what stops a group being withdrawn (Groups' GroupWithdrawalChecks). Each slot's context is what the register's page hands over; see the views in register/.
 */
final class RegisterPages
{
    public static function register(PageSlots $slots, MoveInChecks $checks, GroupWithdrawalChecks $groupChecks, OwnCurrency $currency): void
    {
        // A group is not withdrawn while a project under it is open: its tasks would have no convenor (#326).
        $groupChecks->add(function (Group $group): ?string {
            $open = Project::query()->where('group_id', $group->id)->whereNull('completed_at')->whereNull('withdrawn_at')
                ->orderBy('name')->pluck('name');

            return $open->isEmpty() ? null
                : 'Work hours projects under this group are still open: '.$open->join(', ').'. Complete or withdraw them first.';
        });

        // Moving in is stopped, never defaulted, when the setting behind the role help is missing.
        $checks->add(WorkHoursServiceProvider::KEY, function (CarbonInterface $movedIn): ?string {
            try {
                setting('wh.roles_owing', RoleHelp::dayFor($movedIn));

                return null;
            } catch (MissingPolicySetting $e) {
                return $e->getMessage();
            }
        });

        // The lot page. Context: lot (LotRecord), and household (HouseholdRecord), owner (OwnershipRecord, with today)
        // or occupancy (StayRecord, with past) where they are shown: Register's Api records, never its models (#132).
        $slots->add('register.lot', WorkHoursServiceProvider::KEY, 'workhours::register.lot-vacant-share', function (array $c): ?array {
            $hours = LotHours::for($c['lot']->id, self::viewer());

            return $hours['vacant'] === null ? null : ['vacantShare' => $hours['vacant'], 'hoursPeriod' => $hours['period']];
        });
        $slots->add('register.lot.household', WorkHoursServiceProvider::KEY, 'workhours::register.household-hours', function (array $c): ?array {
            $hours = LotHours::for($c['lot']->id, self::viewer());
            $figures = $hours['households'][$c['household']->id] ?? null;

            return $figures === null ? null : ['hours' => $figures, 'hoursPeriod' => $hours['period']];
        });
        $slots->add('register.lot.owner', WorkHoursServiceProvider::KEY, 'workhours::register.currency-choice', function (array $c) use ($currency): ?array {
            // For whoever sees the register, and for the owner themself (#475); not for a tenant or a co-owner.
            $seesAll = Gate::allows('view-register');
            if (! $seesAll && $c['owner']->contactId !== (int) self::viewer()->id) {
                return null;
            }

            // The owner's choices for the work-hour bill, newest first, and the alternative's name.
            $choices = CurrencyChoice::current()->where('lot_owner_id', $c['owner']->id)
                ->orderByDesc('effective_from')->orderByDesc('id')->get();
            $altName = CurrencyChoice::alternativeName();

            return [
                'choices' => $choices,
                'altCurrencyName' => $altName,
                // The owner who receives the invoices, while the ownership lasts, chooses; the others keep their history.
                'ownChoice' => Gate::denies('edit-register') && $currency->mayChoose(self::viewer(), $c['owner']),
                // The notes are an officer's free text, as the lot notes are (#192).
                'seesNotes' => $seesAll,
                'chooses' => $c['owner']->receivesInvoice && $c['owner']->hasNotEndedBy($c['today']),
                'todayChoice' => $choices->first(fn (CurrencyChoice $choice) => $choice->getAttribute('effective_from')->toDateString() <= $c['today']),
                'labels' => $choices->mapWithKeys(fn (CurrencyChoice $choice) => [$choice->id => CurrencyChoice::label($choice->currency, $altName)])->all(),
                'withdrawWhat' => $choices->mapWithKeys(fn (CurrencyChoice $choice) => [$choice->id => 'the currency choice from '.Format::date($choice->getAttribute('effective_from'))])->all(),
            ];
        });
        // The contact page. Context: contact (Core's Contact). What an organisation pays for work hours, from when (#412, #451).
        $slots->add('register.contact', WorkHoursServiceProvider::KEY, 'workhours::register.org-deal', function (array $c): ?array {
            if (! $c['contact']->isOrganisation() || ! Gate::allows('view-wh-periods')) {
                return null;
            }
            $deals = OrgDeal::query()->current()->where('contact_id', $c['contact']->id)
                ->orderByDesc('from_date')->orderByDesc('id')->get();
            // The row in force today: the latest from_date on or before today (ties: the higher id).
            $today = BendDate::todayString();
            $inForce = $deals->first(fn (OrgDeal $deal) => CarbonImmutable::parse($deal->from_date)->toDateString() <= $today);

            return ['organisation' => $c['contact'], 'deals' => $deals, 'inForce' => $inForce, 'none' => OrgArrangement::MissingHours, 'arrangements' => OrgArrangement::cases(), 'mayManage' => Gate::allows('manage-wh-org-deals')];
        });
        // The (i) help and the "no work hours" note follow the policy setting; without one they are left out.
        $slots->add('register.lot.resident.role', WorkHoursServiceProvider::KEY, 'workhours::register.role-badge', function (array $c): ?array {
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

        // My details: what the role of each home means for work hours. Context: occupancy (StayRecord).
        $slots->add('register.me.home', WorkHoursServiceProvider::KEY, 'workhours::register.home-role-help', function (array $c): array {
            try {
                return ['help' => RoleHelp::for($c['occupancy']->role, BendDate::now())];
            } catch (MissingPolicySetting) {
                return ['help' => null];
            }
        });

        // The move-in forms. Context: role (or roles) and movedIn, the Bend local moving-in day. The help follows
        // the date; the form's own setting message (from MoveInChecks) covers a missing setting.
        $slots->add('register.move-in.role', WorkHoursServiceProvider::KEY, 'workhours::register.role-help', function (array $c): ?array {
            try {
                return ['text' => RoleHelp::for($c['role'], RoleHelp::dayFor($c['movedIn']))];
            } catch (MissingPolicySetting) {
                return null;
            }
        });
        $slots->add('register.owner-move-in.roles', WorkHoursServiceProvider::KEY, 'workhours::register.owner-move-in-roles', function (array $c): ?array {
            try {
                $day = RoleHelp::dayFor($c['movedIn']);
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
}
