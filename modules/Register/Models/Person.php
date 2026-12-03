<?php

namespace Modules\Register\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\RecordsAudit;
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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<GroupMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class)->whereNull('group_memberships.withdrawn_at');
    }
}
