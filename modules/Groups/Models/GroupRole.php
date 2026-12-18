<?php

namespace Modules\Groups\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Groups\Database\Factories\GroupRoleFactory;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Roles\Role;

/**
 * What a person is called in a group (#367), from its "from" day up to and including its "until" day once it
 * has ended. A representative names whom they speak for: one group or one organisation. Ending a role is a
 * change of state, saved and audited; one entered by mistake is withdrawn. Roles\Roles gives and ends them.
 *
 * @property int $id
 * @property int $contact_id
 * @property int $group_id
 * @property Role $role
 * @property int|null $represents_group_id
 * @property int|null $represents_contact_id
 * @property-read CarbonInterface $from_date
 * @property-write CarbonInterface|string $from_date
 * @property-read CarbonInterface|null $until_date
 * @property-write CarbonInterface|string|null $until_date
 * @property int|null $ended_by
 * @property CarbonInterface|null $withdrawn_at
 */
class GroupRole extends Model
{
    /** @use HasFactory<GroupRoleFactory> */
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'group_roles';

    protected string $auditModule = GroupsServiceProvider::KEY;

    /** The role is a code, written into the trail as it is (#166). Typed text belongs to contact_id's person. */
    protected array $auditSafe = ['role'];

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected static function newFactory(): GroupRoleFactory
    {
        return GroupRoleFactory::new();
    }

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'from_date' => 'date',
            'until_date' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The one definition of a role held on a day: not withdrawn, from that day or before, and with no last day
     * or one on or after it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrentOn(Builder $query, CarbonImmutable $day): void
    {
        $date = $day->toDateString();
        $query->whereNull($this->qualifyColumn('withdrawn_at'))
            ->where($this->qualifyColumn('from_date'), '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('until_date'))->orWhere($this->qualifyColumn('until_date'), '>=', $date));
    }

    /**
     * Roles not withdrawn and not ended yet.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('withdrawn_at'))->whereNull($this->qualifyColumn('until_date'));
    }

    /** Records the last day and who ended it (none for the nightly job). The caller has checked the day (Members\Dates). */
    public function endOn(string $until, ?int $endedBy): void
    {
        $this->until_date = $until;
        $this->ended_by = $endedBy;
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

    /** @return BelongsTo<Group, $this> the group a representative speaks for */
    public function representsGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'represents_group_id');
    }

    /** @return BelongsTo<Contact, $this> the organisation a representative speaks for */
    public function representsContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'represents_contact_id');
    }
}
