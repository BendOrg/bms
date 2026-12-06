<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Database\Factories\PersonFactory;

class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'people';

    protected $guarded = [];

    protected string $auditModule = 'register';

    /** The audit trail records only that a birth date is set, never the date. */
    protected array $auditMasked = ['birth_date'];

    protected static function newFactory(): PersonFactory
    {
        return PersonFactory::new();
    }

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'details_confirmed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function name(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    /** @return BelongsTo<Person, $this> */
    public function carer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carer_person_id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'user_id');
    }

    /** @return HasMany<GroupMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class)->whereNull('group_memberships.withdrawn_at');
    }

    /**
     * Makes the current memberships match the ticked groups. A new tick adds a member;
     * an untick withdraws the membership with the reason "Left the group". A group the
     * person stays in is left alone, so a convenor role survives.
     *
     * @param  list<int>  $groupIds
     */
    public function syncGroups(array $groupIds): void
    {
        DB::transaction(function () use ($groupIds) {
            $current = GroupMembership::query()->where('person_id', $this->id)->current()->get();

            foreach ($current as $membership) {
                if (! in_array($membership->group_id, $groupIds, true)) {
                    $membership->withdraw('Left the group');
                }
            }

            $held = $current->pluck('group_id')->all();
            foreach (array_diff($groupIds, $held) as $groupId) {
                $membership = new GroupMembership;
                $membership->person_id = $this->id;
                $membership->group_id = $groupId;
                $membership->save();
            }
        });
    }
}
