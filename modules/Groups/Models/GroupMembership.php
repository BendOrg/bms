<?php

namespace Modules\Groups\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Groups\Database\Factories\GroupMembershipFactory;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Members\MembershipState;

/**
 * A person in a group (#367): requested, or current from its "from" day up to and including its "until" day once
 * it has ended. Ending it is a change of state, saved and audited; one entered by mistake is withdrawn instead and
 * never counted. Members\Memberships adds and ends them.
 *
 * @property int $id
 * @property int $contact_id
 * @property int $group_id
 * @property MembershipState $state
 * @property-read CarbonInterface $from_date
 * @property-write CarbonInterface|string $from_date
 * @property-read CarbonInterface|null $until_date
 * @property-write CarbonInterface|string|null $until_date
 * @property int|null $accepted_by
 * @property CarbonInterface|null $accepted_at
 * @property CarbonInterface|null $withdrawn_at
 */
class GroupMembership extends Model
{
    /** @use HasFactory<GroupMembershipFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'group_memberships';

    protected $attributes = ['state' => 'current'];

    protected string $auditModule = GroupsServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason', 'refusal_note'];

    protected static function newFactory(): GroupMembershipFactory
    {
        return GroupMembershipFactory::new();
    }

    protected function casts(): array
    {
        return [
            'state' => MembershipState::class,
            'from_date' => 'date',
            'until_date' => 'date',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The one definition of a membership that counts on a day: not withdrawn, current (not a request), from that
     * day or before, and with no last day or one on or after it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrentOn(Builder $query, CarbonImmutable $day): void
    {
        $date = $day->toDateString();
        $query->whereNull($this->qualifyColumn('withdrawn_at'))
            ->where($this->qualifyColumn('state'), MembershipState::Current->value)
            ->where($this->qualifyColumn('from_date'), '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('until_date'))->orWhere($this->qualifyColumn('until_date'), '>=', $date));
    }

    /**
     * Memberships not withdrawn and not ended: a request, or current with no last day yet. A person has at most one
     * of these in a group (the open_key index).
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('withdrawn_at'))->whereNull($this->qualifyColumn('until_date'));
    }

    /** Records the last day. The caller has checked the day (Members\Dates) and holds the row's lock. */
    public function endOn(string $until): void
    {
        $this->until_date = $until;
        $this->save();
    }

    /** Takes back a last day given by leaving: the membership runs on as before (#460). The caller holds the row's lock. */
    public function carryOn(): void
    {
        $this->until_date = null;
        $this->save();
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
