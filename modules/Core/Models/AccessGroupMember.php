<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Database\Factories\AccessGroupMemberFactory;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * A person in a group. added_by is null when BMS itself did it (seeders, bms:first-login).
 *
 * @property int $id
 * @property int $access_group_id
 * @property int $contact_id
 * @property int|null $added_by
 */
class AccessGroupMember extends Model
{
    /** @use HasFactory<AccessGroupMemberFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'access_group_members';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    private ?Contact $actor = null;

    protected static function newFactory(): AccessGroupMemberFactory
    {
        return AccessGroupMemberFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $allowed = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            if (! $row->withdrawing || array_diff(array_keys($row->getDirty()), $allowed) !== []) {
                throw new LogicException('A group membership is never edited; withdraw it instead.');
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

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function auditSummary(string $action): string
    {
        $group = AuditTrail::freeText($this->group?->name ?? "Group #{$this->access_group_id}");

        return "{contact:{$this->contact_id}} was added to {$group} by ".($this->added_by === null ? 'BMS' : "{contact:{$this->added_by}}").'.';
    }

    /** Withdraws the membership, saying who did it (null: BMS). */
    public function withdrawBy(?Contact $by, string $reason): void
    {
        $this->actor = $by;
        $this->withdraw($reason);
    }

    public function withdrawalSummary(string $reason): string
    {
        return "{contact:{$this->contact_id}} was removed from ".AuditTrail::freeText((string) $this->loadMissing('group')->group->name).' by '.($this->actor?->auditRef() ?? 'BMS').": {$reason}";
    }
}
