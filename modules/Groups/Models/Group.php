<?php

namespace Modules\Groups\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Support\BendDate;
use Modules\Groups\Database\Factories\GroupFactory;
use Modules\Groups\GroupsServiceProvider;

/**
 * @property int $id
 * @property string $name
 * @property string $kind
 * @property int|null $parent_id
 * @property CarbonInterface|null $withdrawn_at
 */
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, RecordsAudit;

    /** Kind key => label. */
    public const KINDS = [
        'focus_group' => 'Focus group',
        'team' => 'Team',
        'committee' => 'Coordination Committee',
    ];

    protected $table = 'groups';

    protected string $auditModule = GroupsServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['name', 'current_name_key'];

    protected static function newFactory(): GroupFactory
    {
        return GroupFactory::new();
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<Group, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** The kind of group, in words. */
    public function kindLabel(): string
    {
        $kind = (string) $this->getAttribute('kind');

        return self::KINDS[$kind] ?? $kind;
    }

    public function isCommittee(): bool
    {
        return $this->kind === 'committee';
    }

    /**
     * The path without the committee: "Built Environment › Greywater", "Land". The committee itself and its
     * own teams start with its name: "Coordination Committee › Finance Team".
     */
    public function label(): string
    {
        if ($this->parent_id === null) {
            return $this->name;
        }
        $parent = $this->parent;
        if ($parent === null) {
            return $this->name;
        }
        if ($parent->isCommittee() && $this->kind !== 'team') {
            return $this->name;
        }

        return $parent->name.' › '.$this->name;
    }

    /** @return HasMany<Group, $this> the groups within this one, not withdrawn */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->whereNull('groups.withdrawn_at');
    }

    /** @return HasMany<GroupMembership, $this> the memberships current today */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class)->currentOn(BendDate::today());
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
