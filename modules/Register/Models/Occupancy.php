<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\OccupancyFactory;

class Occupancy extends Model
{
    /** @use HasFactory<OccupancyFactory> */
    use HasFactory, RecordsAudit;

    /** Role key => label. */
    public const ROLES = [
        'owner' => 'Owner',
        'tenant' => 'Tenant',
        'family' => 'Family or partner',
        'visitor' => 'Visitor',
        'house_sitter' => 'House-sitter',
        'other' => 'Other',
    ];

    /** Roles that are stays with an expected end. */
    public const TEMPORARY = ['visitor', 'house_sitter'];

    protected $table = 'occupancies';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): OccupancyFactory
    {
        return OccupancyFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (self $occupancy) {
            // moved_out is the first day not living there, so it may equal moved_in but not precede it.
            if ($occupancy->moved_out !== null && $occupancy->moved_out->lt($occupancy->moved_in)) {
                throw new InvalidArgumentException('The move-out date cannot be before the move-in date.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'moved_in' => 'date',
            'moved_out' => 'date',
            'expected_until' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
