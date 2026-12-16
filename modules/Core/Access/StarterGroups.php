<?php

namespace Modules\Core\Access;

use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * The seven groups a new BMS starts with: names, descriptions and ticks. Only seed data, seeders,
 * bms:first-login and test factories know these keys; application code never names a group.
 * Once made, a group belongs to the people who run it: its name, ticks and members may change, but a
 * read-only group (the auditors') never takes an ability that changes things (#158).
 */
final class StarterGroups
{
    private const FINANCE = 'finance-team';

    private const ADMIN = 'admin-team';

    private const BOOKKEEPERS = 'bookkeepers';

    private const CONVENORS = 'convenors';

    private const RESIDENTS = 'residents';

    private const HOUSE_SITTERS = 'house-sitters';

    private const AUDITORS = 'auditors';

    /** Groups made read-only: they only ever read (CLAUDE.md rule 8). */
    private const READ_ONLY = [self::AUDITORS];

    private const TAKING_PART = [self::FINANCE, self::ADMIN, self::BOOKKEEPERS, self::CONVENORS, self::RESIDENTS, self::HOUSE_SITTERS];

    /** @var array<string, array{0: string, 1: string}> key => [name, description] */
    private const GROUPS = [
        self::FINANCE => ['Finance Team', 'Looks after the money and the policies. Used to be the Treasurer.'],
        self::ADMIN => ['Admin Team', 'Looks after the register and the paperwork. Used to be the Secretary.'],
        self::BOOKKEEPERS => ['Bookkeepers', 'Keep the books and check work hours.'],
        self::CONVENORS => ['Convenors', 'Run a working group.'],
        self::RESIDENTS => ['Residents', 'Everyone who lives at Bend and takes part. Used to be the Neighbour.'],
        self::HOUSE_SITTERS => ['House-sitters', 'People looking after a home for a while.'],
        self::AUDITORS => ['Auditors', 'Read everything the books need; change nothing.'],
    ];

    /** @var array<string, list<string>> ability => group keys */
    private const TICKS = [
        'view-audit' => [self::FINANCE, self::BOOKKEEPERS, self::AUDITORS],
        'view-modules' => [self::FINANCE, self::BOOKKEEPERS, self::AUDITORS],
        'switch-modules' => [self::FINANCE],
        'see-policies' => [self::FINANCE, self::BOOKKEEPERS, self::AUDITORS, self::ADMIN],
        'draft-policies' => [self::FINANCE],
        'review-policies' => [self::ADMIN, self::FINANCE],
        'manage-ip-blocks' => [self::FINANCE, self::ADMIN],
        'view-access-groups' => [self::FINANCE, self::ADMIN, self::BOOKKEEPERS, self::AUDITORS],
        'manage-group-members' => [self::FINANCE, self::ADMIN],
        'edit-my-details' => self::TAKING_PART,
        'remove-personal-data' => [self::ADMIN],
        'confirm-bills-settled' => [self::FINANCE],
        'view-removals' => [self::ADMIN, self::FINANCE, self::AUDITORS],
        'view-roll' => [self::ADMIN, self::FINANCE, self::AUDITORS],
        'view-register' => [self::FINANCE, self::BOOKKEEPERS, self::ADMIN, self::CONVENORS, self::AUDITORS],
        'manage-own-tenancies' => [self::RESIDENTS],
        'record-own-move-out' => [self::RESIDENTS],
        'edit-register' => [self::FINANCE, self::ADMIN],
        'manage-groups' => [self::FINANCE, self::ADMIN],
        'record-signatures' => [self::FINANCE, self::ADMIN],
        'view-contacts' => [self::FINANCE, self::BOOKKEEPERS, self::ADMIN, self::AUDITORS],
        'add-contacts' => [self::FINANCE, self::ADMIN],
        'view-final-accounts' => [self::FINANCE, self::BOOKKEEPERS, self::AUDITORS],
        'mark-final-accounts' => [self::FINANCE, self::BOOKKEEPERS],
        'record-for-others' => [self::FINANCE, self::BOOKKEEPERS, self::ADMIN],
        'manage-any-group-tasks' => [self::FINANCE, self::ADMIN],
        'manage-convened-group-tasks' => self::TAKING_PART,
        'view-wh-periods' => [self::FINANCE, self::BOOKKEEPERS, self::AUDITORS],
        'keep-doubles' => [self::FINANCE, self::BOOKKEEPERS],
        'bill-wh-periods' => [self::FINANCE, self::BOOKKEEPERS],
        'view-wh-reports' => [self::FINANCE, self::BOOKKEEPERS, self::ADMIN, self::AUDITORS],
        'manage-exemptions' => [self::FINANCE, self::ADMIN],
        'view-exemptions' => [self::FINANCE, self::ADMIN, self::AUDITORS],
        'manage-paper-sheets' => [self::FINANCE, self::BOOKKEEPERS, self::ADMIN],
        'withdraw-any-entry' => [self::FINANCE, self::ADMIN],
        'record-own-hours' => self::TAKING_PART,
        'add-task' => self::TAKING_PART,
        'use-board' => self::TAKING_PART,
        'check-convenor-board-jobs' => [self::BOOKKEEPERS],
        'view-any-board-photo' => [self::FINANCE, self::BOOKKEEPERS],
        'review-tasks' => [self::FINANCE, self::ADMIN],
        'receive-task-review-emails' => [self::ADMIN],
    ];

    /** @return list<string> */
    public static function readOnlyKeys(): array
    {
        return self::READ_ONLY;
    }

    /** @return list<array{key: string, name: string, description: string, abilities: list<string>}> */
    public static function all(): array
    {
        $groups = [];
        foreach (self::GROUPS as $key => [$name, $description]) {
            $groups[] = [
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'abilities' => array_keys(array_filter(self::TICKS, fn (array $in) => in_array($key, $in, true))),
            ];
        }

        return $groups;
    }

    /** Makes the group and its ticks if it is not there yet; one already there is left as it is. */
    public static function ensure(string $key, ?Contact $by = null): AccessGroup
    {
        $existing = AccessGroup::query()->where('key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        $starter = collect(self::all())->firstWhere('key', $key)
            ?? throw new \InvalidArgumentException("'{$key}' is not a starter group.");

        // One step: a failure part-way leaves no group with only some of its ticks.
        return DB::transaction(function () use ($key, $starter, $by) {
            $group = new AccessGroup(['key' => $key, 'name' => $starter['name'], 'description' => $starter['description'],
                'read_only' => in_array($key, self::READ_ONLY, true)]);
            $group->save();
            foreach ($starter['abilities'] as $ability) {
                $group->tick($ability, $by);
            }

            return $group;
        });
    }

    /** All seven, or none of them, as one batch of audit entries (#170). */
    public static function ensureAll(?Contact $by = null): void
    {
        AuditTrail::batch(function () use ($by) {
            foreach (self::GROUPS as $key => $_) {
                self::ensure($key, $by);
            }
        });
    }
}
