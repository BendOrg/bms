<?php

namespace Modules\Core\Models;

use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Database\Factories\AccessGroupFactory;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * A named set of ticked abilities and the people in it. Ticks and memberships are rows of their own,
 * withdrawn with a reason when they end; a withdrawn group grants nothing.
 *
 * A read-only group (the auditors') only ever reads (CLAUDE.md rule 8, #158): it cannot be ticked an ability
 * that changes anything, its members sit in no group that holds one, and none of them is a system admin, who
 * passes every ability check (Contact refuses that side). The flag is set when the group is made, or once
 * by markReadOnly() for a group made before the flag, and is never taken off, so the rule does not rest on
 * seed data alone.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $description
 * @property bool $read_only
 */
class AccessGroup extends Model
{
    /** @use HasFactory<AccessGroupFactory> */
    use HasFactory, RecordsAudit {
        RecordsAudit::withdraw as private withdrawRecord;
    }

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['key', 'name', 'description'];

    /** The form's fields. read_only is set on its own, by the starter groups only. */
    protected $fillable = ['key', 'name', 'description'];

    /** Set while rename() saves: the name and description are the only things ever changed in place. */
    private bool $renaming = false;

    /** Set while markReadOnly() saves. */
    private bool $markingReadOnly = false;

    protected static function newFactory(): AccessGroupFactory
    {
        return AccessGroupFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (self $group) {
            $allowed = match (true) {
                $group->renaming => ['name', 'description', 'updated_at'],
                $group->markingReadOnly => ['read_only', 'updated_at'],
                default => ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'],
            };
            if (! ($group->withdrawing || $group->renaming || $group->markingReadOnly) || array_diff(array_keys($group->getDirty()), $allowed) !== []) {
                throw new LogicException('An access group is never edited; withdraw it and make a new one.');
            }
        });
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime', 'read_only' => 'boolean'];
    }

    /** @return HasMany<AccessGroupAbility, $this> */
    public function abilities(): HasMany
    {
        return $this->hasMany(AccessGroupAbility::class)->current();
    }

    /** @return HasMany<AccessGroupMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(AccessGroupMember::class)->current();
    }

    public function tick(string $ability, ?Contact $by): AccessGroupAbility
    {
        $definition = app(AbilityRegistry::class)->get($ability)
            ?? throw new DomainException("'{$ability}' is not an ability BMS knows.");
        if ($definition->objectRule) {
            throw new DomainException("'{$definition->label}' is a rule checked on each record; it cannot be ticked.");
        }

        $row = DB::transaction(function () use ($ability, $definition, $by) {
            // The group's row locked first, so a double submit waits here and then finds the first tick.
            $this->lockRow();
            if ($this->abilities()->where('ability', $ability)->exists()) {
                throw new DomainException("{$this->name} already has '{$definition->label}'.");
            }
            $lacking = array_diff($definition->requires, $this->abilities()->pluck('ability')->all());
            if ($lacking !== []) {
                $names = implode("', '", array_map(fn (string $key) => app(AbilityRegistry::class)->get($key)->label ?? $key, $lacking));
                throw new DomainException("'{$definition->label}' needs '{$names}' too: tick ".(count($lacking) === 1 ? 'it' : 'them')." for {$this->name} first.");
            }
            if ($definition->changes) {
                if ($this->read_only) {
                    throw new DomainException("{$this->name} only reads, so it cannot have '{$definition->label}', which changes things.");
                }
                $reader = $this->members()->whereIn('contact_id', self::readOnlyMemberIds())->with('contact')->first();
                if ($reader !== null) {
                    throw new DomainException("{$reader->contact->name} is in a group that only reads, so {$this->name} cannot have '{$definition->label}', which changes things.");
                }
            }
            $row = new AccessGroupAbility;
            $row->forceFill(['access_group_id' => $this->id, 'ability' => $ability, 'granted_by' => $by?->id])->save();

            return $row;
        });
        app(Access::class)->forget();

        return $row;
    }

    public function untick(string $ability, Contact $by, string $reason): void
    {
        $row = $this->abilities()->where('ability', $ability)->first()
            ?? throw new DomainException("{$this->name} does not have '{$ability}'.");
        // An ability another ticked ability needs stays until that one is unticked (#190).
        $registry = app(AbilityRegistry::class);
        $needing = array_values(array_filter($this->abilities()->pluck('ability')->all(),
            fn (string $key) => in_array($ability, $registry->get($key)->requires ?? [], true)));
        if ($needing !== []) {
            $label = $registry->get($ability)->label ?? $ability;
            $names = implode("', '", array_map(fn (string $key) => $registry->get($key)->label ?? $key, $needing));
            throw new DomainException("{$this->name} also has '{$names}', which needs '{$label}': untick that first.");
        }
        $row->withdrawBy($by, $reason);
        app(Access::class)->forget();
    }

    public function addMember(Contact $person, ?Contact $by): AccessGroupMember
    {
        $row = DB::transaction(function () use ($person, $by) {
            // As in tick(): the lock makes the check and the insert one step.
            $this->lockRow();
            if ($this->members()->where('contact_id', $person->id)->exists()) {
                throw new DomainException("{$person->name} is already in {$this->name}.");
            }
            $this->refuseMixingReadOnly($person);
            $row = new AccessGroupMember;
            $row->forceFill(['access_group_id' => $this->id, 'contact_id' => $person->id, 'added_by' => $by?->id])->save();

            return $row;
        });
        app(Access::class)->forget($person);

        return $row;
    }

    public function removeMember(Contact $person, Contact $by, string $reason): void
    {
        $row = $this->members()->where('contact_id', $person->id)->first()
            ?? throw new DomainException("{$person->name} is not in {$this->name}.");
        $row->withdrawBy($by, $reason);
        app(Access::class)->forget($person);
    }

    /**
     * Who is in a read-only group must be in no group that changes things, and the other way round (#158).
     * Throws when adding $person here would mix the two.
     */
    private function refuseMixingReadOnly(Contact $person): void
    {
        $others = self::query()->whereNull('withdrawn_at')->whereKeyNot($this->id)
            ->whereHas('members', fn ($q) => $q->where('contact_id', $person->id))->get();
        if ($this->read_only && $person->isSystemAdmin()) {
            throw new DomainException("{$person->getAttribute('name')} is a system admin, so they cannot join {$this->name}, which only reads.");
        }
        if ($this->read_only) {
            $changing = $others->first(fn (self $g) => $g->changesThings());
            if ($changing !== null) {
                throw new DomainException("{$person->name} is in {$changing->name}, which changes things, so they cannot join {$this->name}, which only reads.");
            }
        } elseif ($this->changesThings()) {
            $reader = $others->first(fn (self $g) => $g->read_only);
            if ($reader !== null) {
                throw new DomainException("{$person->name} is in {$reader->name}, which only reads, so they cannot join {$this->name}, which changes things.");
            }
        }
    }

    /** The current read-only group the person is in, or null (#158). */
    public static function readOnlyGroupOf(Contact $person): ?self
    {
        return self::query()->whereNull('withdrawn_at')->where('read_only', true)
            ->whereHas('members', fn ($q) => $q->where('contact_id', $person->id))->orderBy('name')->first();
    }

    /**
     * Marks a group made before the flag existed read-only (#158), audited as a change of the group. Refuses,
     * changing nothing, while the group holds an ability that changes things or a member who is a system admin
     * or in a group that changes things: someone decides about those first.
     */
    public function markReadOnly(?Contact $by = null): void
    {
        if ($this->read_only) {
            return;
        }
        DB::transaction(function () {
            $this->lockRow();
            if ($this->changesThings()) {
                throw new DomainException("{$this->name} holds an ability that changes things, so it cannot be made read-only. Untick those first.");
            }
            foreach ($this->members()->with('contact')->get() as $member) {
                $person = $member->contact;
                if ($person->isSystemAdmin()) {
                    throw new DomainException("{$person->getAttribute('name')} in {$this->name} is a system admin, so the group cannot be made read-only.");
                }
                $changing = self::query()->whereNull('withdrawn_at')->whereKeyNot($this->id)
                    ->whereHas('members', fn ($q) => $q->where('contact_id', $person->id))->get()->first(fn (self $g) => $g->changesThings());
                if ($changing !== null) {
                    throw new DomainException("{$person->getAttribute('name')} in {$this->name} is also in {$changing->name}, which changes things, so the group cannot be made read-only.");
                }
            }
            $this->read_only = true;
            $this->markingReadOnly = true;
            try {
                $this->save();
            } finally {
                $this->markingReadOnly = false;
            }
        });
        app(Access::class)->forget();
    }

    /** Whether the group holds a ticked ability that changes something. */
    public function changesThings(): bool
    {
        $registry = app(AbilityRegistry::class);

        return $this->abilities()->pluck('ability')->contains(fn (string $key) => $registry->get($key)?->changes === true);
    }

    /** @return list<int> the contacts in any current read-only group */
    private static function readOnlyMemberIds(): array
    {
        return AccessGroupMember::query()->current()
            ->whereIn('access_group_id', self::query()->whereNull('withdrawn_at')->where('read_only', true)->select('id'))
            ->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Locks the group's row until the surrounding transaction ends. */
    private function lockRow(): void
    {
        self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Gives the group a new name and description (its key never changes). A system admin's decision,
     * audited with the before and after like any other change.
     */
    public function rename(string $name, string $description): void
    {
        if ($this->withdrawn_at !== null) {
            throw new DomainException("{$this->name} is withdrawn.");
        }
        $this->name = $name;
        $this->description = $description;
        $this->renaming = true;
        try {
            $this->save();
        } finally {
            $this->renaming = false;
        }
    }

    public function withdraw(string $reason): void
    {
        $this->withdrawRecord($reason);
        app(Access::class)->forget();
    }

    public function auditSummary(string $action): string
    {
        // A group's name is typed text: its braces must not read as slots.
        $name = AuditTrail::freeText((string) $this->name);
        if ($action !== 'update') {
            return "Access group {$name} was made.";
        }
        $old = (string) $this->getRawOriginal('name');

        return $old === $this->name
            ? "Access group {$name} has a new description."
            : 'Access group '.AuditTrail::freeText($old)." is now called {$name}.";
    }

    public function withdrawalSummary(string $reason): string
    {
        return 'Access group '.AuditTrail::freeText((string) $this->name)." was withdrawn: {$reason}";
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
