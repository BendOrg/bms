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
use Modules\Core\Database\Factories\AccessGroupFactory;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * A named set of ticked abilities and the people in it. Ticks and memberships are rows of their own,
 * withdrawn with a reason when they end; a withdrawn group grants nothing.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $description
 */
class AccessGroup extends Model
{
    /** @use HasFactory<AccessGroupFactory> */
    use HasFactory, RecordsAudit {
        RecordsAudit::withdraw as private withdrawRecord;
    }

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['key', 'name', 'description', 'withdrawal_reason'];

    protected $guarded = [];

    /** Set while rename() saves: the name and description are the only things ever changed in place. */
    private bool $renaming = false;

    protected static function newFactory(): AccessGroupFactory
    {
        return AccessGroupFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (self $group) {
            $allowed = $group->renaming
                ? ['name', 'description', 'updated_at']
                : ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (! ($group->withdrawing || $group->renaming) || array_diff(array_keys($group->getDirty()), $allowed) !== []) {
                throw new LogicException('An access group is never edited; withdraw it and make a new one.');
            }
        });
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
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
            $row = new AccessGroupAbility(['access_group_id' => $this->id, 'ability' => $ability, 'granted_by' => $by?->id]);
            $row->save();

            return $row;
        });
        app(Access::class)->forget();

        return $row;
    }

    public function untick(string $ability, Contact $by, string $reason): void
    {
        $row = $this->abilities()->where('ability', $ability)->first()
            ?? throw new DomainException("{$this->name} does not have '{$ability}'.");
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
            $row = new AccessGroupMember(['access_group_id' => $this->id, 'contact_id' => $person->id, 'added_by' => $by?->id]);
            $row->save();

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
}
