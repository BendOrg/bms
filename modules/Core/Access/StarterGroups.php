<?php

namespace Modules\Core\Access;

use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * The seven groups a new BMS starts with: names and descriptions. Their ticks come from the modules, which
 * name the starter groups of their own abilities (AbilityRegistry::starterTicks) through the constants here.
 * Only seed data, seeders, bms:first-login, the starter ticks and test factories know these keys;
 * application code never names a group.
 * Once made, a group belongs to the people who run it: its name, ticks and members may change, but a
 * read-only group (the auditors') never takes an ability that changes things, nor a system admin (#158).
 */
final class StarterGroups
{
    public const FINANCE = 'finance-team';

    public const ADMIN = 'admin-team';

    public const BOOKKEEPERS = 'bookkeepers';

    public const CONVENORS = 'convenors';

    public const RESIDENTS = 'residents';

    public const HOUSE_SITTERS = 'house-sitters';

    public const AUDITORS = 'auditors';

    /** Groups made read-only: they only ever read (CLAUDE.md rule 8). */
    private const READ_ONLY = [self::AUDITORS];

    /** Every group whose members take part in Bend (all but the auditors). */
    public const TAKING_PART = [self::FINANCE, self::ADMIN, self::BOOKKEEPERS, self::CONVENORS, self::RESIDENTS, self::HOUSE_SITTERS];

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

    /** @return list<string> */
    public static function readOnlyKeys(): array
    {
        return self::READ_ONLY;
    }

    /** @return list<array{key: string, name: string, description: string, abilities: list<string>}> */
    public static function all(): array
    {
        // Each module names the starter groups of its own abilities (AbilityRegistry::starterTicks).
        $ticks = array_fill_keys(array_keys(self::GROUPS), []);
        foreach (app(AbilityRegistry::class)->tickable() as $ability) {
            foreach (app(AbilityRegistry::class)->starterGroupsOf($ability->key) as $group) {
                if (! isset($ticks[$group])) {
                    throw new \LogicException("The ability '{$ability->key}' names '{$group}', which is not a starter group.");
                }
                $ticks[$group][] = $ability->key;
            }
        }

        $groups = [];
        foreach (self::GROUPS as $key => [$name, $description]) {
            $groups[] = [
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'abilities' => $ticks[$key],
            ];
        }

        return $groups;
    }

    /**
     * Makes the group and its ticks if it is not there yet; one already there is left as it is, except that a
     * group meant to only read and made before the read-only flag is marked read-only (#158), or the call stops
     * with the reason it cannot be.
     */
    public static function ensure(string $key, ?Contact $by = null): AccessGroup
    {
        $existing = AccessGroup::query()->where('key', $key)->first();
        if ($existing !== null) {
            if (in_array($key, self::READ_ONLY, true) && ! $existing->read_only && $existing->getAttribute('withdrawn_at') === null) {
                $existing->markReadOnly($by);
            }

            return $existing;
        }

        $starter = collect(self::all())->firstWhere('key', $key)
            ?? throw new \InvalidArgumentException("'{$key}' is not a starter group.");

        // One step: a failure part-way leaves no group with only some of its ticks.
        return DB::transaction(function () use ($key, $starter, $by) {
            $group = new AccessGroup(['key' => $key, 'name' => $starter['name'], 'description' => $starter['description']]);
            $group->read_only = in_array($key, self::READ_ONLY, true);
            $group->save();
            foreach (self::prerequisitesFirst($starter['abilities']) as $ability) {
                $group->tick($ability, $by);
            }

            return $group;
        });
    }

    /**
     * The abilities in an order that ticks each one's prerequisites (AbilityDefinition::$requires) before it.
     * One the list cannot satisfy is left to the end, where tick() refuses it with its message.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private static function prerequisitesFirst(array $abilities): array
    {
        $registry = app(AbilityRegistry::class);
        $ordered = [];
        $left = $abilities;
        do {
            $before = count($left);
            foreach ($left as $i => $key) {
                if (array_diff($registry->get($key)->requires ?? [], $ordered) === []) {
                    $ordered[] = $key;
                    unset($left[$i]);
                }
            }
        } while ($left !== [] && count($left) < $before);

        return [...$ordered, ...array_values($left)];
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
