<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\LotOwnerFactory;

class LotOwner extends Model
{
    /** @use HasFactory<LotOwnerFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'lot_owners';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): LotOwnerFactory
    {
        return LotOwnerFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (self $owner) {
            if (($owner->person_id === null) === ($owner->organisation_id === null)) {
                throw new InvalidArgumentException('An owner is either a person or an organisation, not both and not neither.');
            }
            if ($owner->owned_to !== null && $owner->owned_to->lt($owner->owned_from)) {
                throw new InvalidArgumentException('Ownership cannot end before it starts.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'owned_from' => 'date',
            'owned_to' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
