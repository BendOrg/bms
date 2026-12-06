<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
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

    /**
     * A stay rather than a home (ruling K): a visitor or house-sitter always, and "other" only with an
     * expected end. A stay raises no final account when it ends; a home does.
     */
    public function isStay(): bool
    {
        return in_array($this->role, self::TEMPORARY, true)
            || ($this->role === 'other' && $this->expected_until !== null);
    }

    /**
     * Ends the occupancy on a date (the first day not living there). A home raises a final account for
     * the finance team; a stay does not. Returns whether a final account was raised.
     */
    public function endOn(string $movedOut, string $raisedOn, ?string $notes = null): bool
    {
        return DB::transaction(function () use ($movedOut, $raisedOn, $notes) {
            $this->moved_out = $movedOut;
            $this->save();

            if ($this->isStay()) {
                return false;
            }

            $final = new FinalAccount;
            $final->occupancy_id = $this->id;
            $final->raised_on = $raisedOn;
            $final->notes = $notes;
            $final->save();

            return true;
        });
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
