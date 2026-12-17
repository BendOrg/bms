<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Database\Factories\AccessGroupAbilityFactory;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * An ability ticked for a group. granted_by is null when BMS itself did it (seeders, bms:first-login).
 *
 * @property int $id
 * @property int $access_group_id
 * @property string $ability
 * @property int|null $granted_by
 */
class AccessGroupAbility extends Model
{
    /** @use HasFactory<AccessGroupAbilityFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'access_group_abilities';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['ability'];

    private ?Contact $actor = null;

    protected static function newFactory(): AccessGroupAbilityFactory
    {
        return AccessGroupAbilityFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $allowed = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (! $row->withdrawing || array_diff(array_keys($row->getDirty()), $allowed) !== []) {
                throw new LogicException('A ticked ability is never edited; withdraw it instead.');
            }
        });
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<AccessGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AccessGroup::class, 'access_group_id');
    }

    public function auditSummary(string $action): string
    {
        $group = AuditTrail::freeText($this->loadMissing('group')->group?->name ?? "Group #{$this->access_group_id}");
        $label = app(AbilityRegistry::class)->get($this->ability)?->label ?? $this->ability;

        return "{$group} was given '{$label}' by ".($this->granted_by === null ? 'BMS' : "{contact:{$this->granted_by}}").'.';
    }

    /** Withdraws the tick, saying who did it (null: BMS). */
    public function withdrawBy(?Contact $by, string $reason): void
    {
        $this->actor = $by;
        $this->withdraw($reason);
    }

    public function withdrawalSummary(string $reason): string
    {
        $label = app(AbilityRegistry::class)->get($this->ability)?->label ?? $this->ability;

        return AuditTrail::freeText((string) $this->loadMissing('group')->group->name)." lost '{$label}' by ".($this->actor?->auditRef() ?? 'BMS').": {$reason}";
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
