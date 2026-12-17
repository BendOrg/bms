<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Api\GroupWithdrawalChecks;
use Modules\Register\Database\Factories\GroupFactory;
use Modules\Register\RegisterServiceProvider;

class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, RecordsAudit;

    /** Kind key => label. */
    public const KINDS = [
        'focus_group' => 'Focus group',
        'team' => 'Team',
        'committee' => 'Committee',
    ];

    protected $table = 'groups';

    protected string $auditModule = RegisterServiceProvider::KEY;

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

    public function label(): string
    {
        return $this->parent_id === null ? $this->name : $this->parent->name.' › '.$this->name;
    }

    /** @return HasMany<Group, $this> the groups within this one, not withdrawn */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->whereNull('groups.withdrawn_at');
    }

    /** @return HasMany<GroupMembership, $this> current memberships, convenors among them */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class)->whereNull('group_memberships.withdrawn_at');
    }

    /**
     * Makes the person a convenor of this group. A membership is never edited: a plain membership is
     * withdrawn and a convenor's one takes its place, each audited. Someone who is not a member joins as
     * convenor. Does nothing for someone who already convenes it.
     */
    public function makeConvenor(Contact $person): void
    {
        DB::transaction(function () use ($person) {
            // The group is locked first: the person's memberships may be none, and a lock on none would
            // let two requests both add a convenor's membership (#193).
            self::current()->lockForUpdate()->findOrFail($this->id);
            $held = GroupMembership::current()->where('group_id', $this->id)->where('contact_id', $person->id)->lockForUpdate()->get();
            if ($held->contains(fn (GroupMembership $m) => $m->group_role === 'convenor')) {
                return;
            }
            foreach ($held as $membership) {
                $membership->withdraw('Became a convenor of the group');
            }
            $this->join($person, 'convenor');
        });
    }

    /** The person stays in the group as a plain member: the convenor's membership is withdrawn and a member's one added. */
    public function standDownConvenor(Contact $person): void
    {
        DB::transaction(function () use ($person) {
            self::current()->lockForUpdate()->findOrFail($this->id);
            $held = GroupMembership::current()->where('group_id', $this->id)->where('contact_id', $person->id)
                ->where('group_role', 'convenor')->lockForUpdate()->get();
            if ($held->isEmpty()) {
                return;
            }
            foreach ($held as $membership) {
                $membership->withdraw('No longer a convenor of the group');
            }
            $this->join($person, 'member');
        });
    }

    /**
     * Withdraws the group with a reason, and its memberships with it. Refused while a group within it is
     * still current, or while another module still has something open under it (GroupWithdrawalChecks, #326).
     */
    public function withdrawWithMembers(string $reason): void
    {
        DB::transaction(function () use ($reason) {
            $fresh = self::current()->lockForUpdate()->findOrFail($this->id);
            if ($fresh->children()->exists()) {
                throw ValidationException::withMessages(['reason' => 'Groups within this one are still current. Withdraw them first.']);
            }
            if (($problem = app(GroupWithdrawalChecks::class)->problemWith($fresh)) !== null) {
                throw ValidationException::withMessages(['reason' => $problem]);
            }
            foreach (GroupMembership::current()->where('group_id', $this->id)->lockForUpdate()->get() as $membership) {
                $membership->withdraw('The group was withdrawn');
            }
            $fresh->withdraw($reason);
            $this->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    private function join(Contact $person, string $role): void
    {
        $membership = new GroupMembership;
        $membership->contact_id = $person->id;
        $membership->group_id = $this->id;
        $membership->group_role = $role;
        $membership->save();
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
