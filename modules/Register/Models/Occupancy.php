<?php

namespace Modules\Register\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\Events\PersonMovedOut;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Database\Factories\OccupancyFactory;
use Modules\Register\RegisterServiceProvider;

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

    /** Roles that are always stays. "other" is a stay too when it has an expected end; see isStay(). */
    public const TEMPORARY = ['visitor', 'house_sitter'];

    /** Roles that are a stay when they have an expected end: every TEMPORARY role and "other". */
    private const STAY_WITH_END = ['visitor', 'house_sitter', 'other'];

    /**
     * The roles' labels, for a choice of the given roles, in their order (#220).
     *
     * @param  list<string>  $roles
     * @return array<string, string> role key => label
     */
    public static function roleChoices(array $roles): array
    {
        return array_combine($roles, array_map(fn (string $role) => array_key_exists($role, self::ROLES) ? self::ROLES[$role] : $role, $roles));
    }

    /** The role in words, such as "House-sitter"; an unknown key as it is. */
    public function roleLabel(): string
    {
        $role = (string) $this->role;

        return array_key_exists($role, self::ROLES) ? self::ROLES[$role] : $role;
    }

    protected $table = 'occupancies';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** What a move takes from the form. Who receives the bills and the dates are set on their own. */
    protected $fillable = ['role', 'expected_until'];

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

            // The first resident to make their home in a household receives its bills (#72).
            if (! $occupancy->exists && ! $occupancy->receives_bills && $occupancy->isCurrentHome()
                && ! self::currentHomesIn($occupancy->household_id)->where('receives_bills', true)->exists()) {
                $occupancy->receives_bills = true;
            }
        });

        // When the ticked resident moves out or is withdrawn and others still live there, the tick passes on.
        // The tick is always cleared, so a later resident is never ticked alongside someone who left.
        // Only a home that has just ended passes it on: withdrawing an old, ended entry moves nothing.
        static::saved(function (self $occupancy) {
            $wasCurrentHome = $occupancy->getOriginal('moved_out') === null && $occupancy->getOriginal('withdrawn_at') === null;
            if (! $occupancy->receives_bills || $occupancy->isCurrentHome()
                || ! ($occupancy->wasChanged('moved_out') || $occupancy->wasChanged('withdrawn_at'))) {
                return;
            }

            DB::transaction(function () use ($occupancy, $wasCurrentHome) {
                // A separate instance, so the move-out's or withdrawal's own save does not hide this change from the trail.
                $previous = self::findOrFail($occupancy->id);
                $previous->receives_bills = false;
                $previous->save();

                $next = $wasCurrentHome
                    ? self::currentHomesIn($occupancy->household_id)->where('id', '!=', $occupancy->id)
                        ->orderBy('moved_in')->orderBy('id')->get()->first(fn (self $o) => ! $o->isStay())
                    : null;
                $alreadyTicked = self::currentHomesIn($occupancy->household_id)->where('receives_bills', true)->exists();
                if ($next !== null && ! $alreadyTicked) {
                    self::moveBillsTickTo($next);
                }
            });
            $occupancy->setAttribute('receives_bills', false);
            $occupancy->syncOriginalAttribute('receives_bills');
        });
    }

    /**
     * Occupancies of the household that have not ended and are not withdrawn. Stays are among them;
     * isCurrentHome() tells a home from a stay.
     *
     * @return Builder<self>
     */
    public static function currentHomesIn(int $householdId)
    {
        return self::current()->where('household_id', $householdId)->whereNull('moved_out');
    }

    /**
     * Where at Bend each of these people lives today, as "Lot 1, House 1" (homes only, not visits or
     * house-sits; two homes are joined by "and"), keyed by contact id. People with no home are left out.
     *
     * @param  iterable<int>  $contactIds
     * @return Collection<int, string>
     */
    public static function bendHomesOf(iterable $contactIds): Collection
    {
        $today = BendDate::todayString();

        return self::current()
            ->whereIn('contact_id', collect($contactIds)->all())
            ->homes()
            ->livingOn($today)
            ->whereHas('household', fn ($q) => $q->current())
            ->with('household.lot')->orderBy('moved_in')->orderBy('id')->get()
            ->groupBy('contact_id')
            ->map(fn ($stays) => $stays->map(fn (self $o) => 'Lot '.$o->household->lot->lot_no.', '.$o->household->label)->unique()->join(' and '));
    }

    /** Living here as a home now: not withdrawn, not moved out, and not a visit or house-sit. */
    public function isCurrentHome(): bool
    {
        return $this->withdrawn_at === null && $this->moved_out === null && ! $this->isStay();
    }

    /** Moved out by the given day (Y-m-d): the move-out day is the first day not lived here. */
    public function hasMovedOutBy(string $day): bool
    {
        $out = $this->getAttribute('moved_out');

        return $out !== null && $out->toDateString() <= $day;
    }

    /** Moves in after the given day (Y-m-d): entered ahead of the move. */
    public function movesInAfter(string $day): bool
    {
        return $this->getAttribute('moved_in')->toDateString() > $day;
    }

    /** Lives here on the given day (Y-m-d), as livingOn() asks the database. */
    public function isLivingOn(string $day): bool
    {
        return ! $this->movesInAfter($day) && ! $this->hasMovedOutBy($day);
    }

    /** The household's bills go to this resident: the tick is cleared on the others, each change audited. */
    public static function moveBillsTickTo(self $occupancy): void
    {
        DB::transaction(function () use ($occupancy) {
            $others = self::currentHomesIn($occupancy->household_id)->where('id', '!=', $occupancy->id)
                ->where('receives_bills', true)->lockForUpdate()->get();
            foreach ($others as $other) {
                $other->receives_bills = false;
                $other->save();
            }
            if (! $occupancy->receives_bills) {
                $occupancy->receives_bills = true;
                $occupancy->save();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'moved_in' => 'date',
            'moved_out' => 'date',
            'expected_until' => 'date',
            'end_reminded_for' => 'date',
            'receives_bills' => 'boolean',
            'self_declared' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * A stay rather than a home (ruling K): a visitor or house-sitter always, and "other" only with an
     * expected end. A stay raises no final account when it ends; a home does. The scopes stays() and
     * homes() are the same rule as a query; keep the three together.
     */
    public function isStay(): bool
    {
        return in_array($this->role, self::TEMPORARY, true)
            || ($this->role === 'other' && $this->expected_until !== null);
    }

    /**
     * Only stays, as isStay() decides.
     *
     * @param  Builder<self>  $query
     */
    public function scopeStays(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('role', self::TEMPORARY)
            ->orWhere(fn (Builder $q) => $q->where('role', 'other')->whereNotNull('expected_until')));
    }

    /**
     * Only homes: everything isStay() does not call a stay.
     *
     * @param  Builder<self>  $query
     */
    public function scopeHomes(Builder $query): void
    {
        $query->whereNotIn('role', self::TEMPORARY)
            ->where(fn (Builder $q) => $q->where('role', '!=', 'other')->orWhereNull('expected_until'));
    }

    /**
     * Occupancies that run on some day from $from to $to (both inclusive): moved in by $to, and not moved out
     * by $from (moved_out is the first day no longer there). The expected end of a stay plays no part.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLivingBetween(Builder $query, string $from, string $to): void
    {
        $query->where('moved_in', '<=', $to)->notEndedBy($from);
    }

    /**
     * Occupancies that run on the day: moved in by then and not yet moved out. The expected end of a stay
     * plays no part; countingOn() is the rule for what a stay grants.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLivingOn(Builder $query, string $day): void
    {
        $query->livingBetween($day, $day);
    }

    /**
     * Occupancies not moved out by the day (moved_out is the first day no longer there): running then,
     * or due to begin later.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNotEndedBy(Builder $query, string $day): void
    {
        $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('moved_out'))->orWhere($this->qualifyColumn('moved_out'), '>', $day));
    }

    /**
     * Occupancies that count on the day: moved in by then, not yet moved out, and, for a stay, not past
     * its expected end. A stay nobody ended still shows on the lot page, so it can be ended there, but it
     * stops granting anything the day after its expected end (#180).
     *
     * @param  Builder<self>  $query
     */
    public function scopeCountingOn(Builder $query, string $day): void
    {
        $query->livingOn($day)
            ->where(fn (Builder $q) => $q->whereNull('expected_until')->orWhere('expected_until', '>=', $day)
                ->orWhereNotIn('role', self::STAY_WITH_END));
    }

    /**
     * The first day the occupancy no longer counts, or null while it runs on: the move-out, or for a stay
     * the day after its expected end, whichever comes first. expected_until is the last day of the stay.
     */
    public function countsUntil(): ?CarbonImmutable
    {
        $out = $this->moved_out?->toImmutable();
        if (! $this->isStay() || $this->expected_until === null) {
            return $out;
        }
        $afterExpected = $this->expected_until->toImmutable()->addDay();

        return $out === null ? $afterExpected : min($out, $afterExpected);
    }

    /**
     * Ends the occupancy on a date (the first day not living there). A home raises a final account for
     * the finance team, stamped with who receives the household's bills then (#191); a stay does not.
     * Returns whether a final account was raised.
     */
    public function endOn(string $movedOut, string $raisedOn, ?string $notes = null): bool
    {
        return DB::transaction(function () use ($movedOut, $raisedOn, $notes) {
            // Who receives the household's bills up to the move-out, read before the move passes the tick on (#191).
            $recipient = $this->isStay() ? null
                : self::currentHomesIn($this->household_id)->where('receives_bills', true)->orderBy('id')->lockForUpdate()->value('contact_id');
            $this->moved_out = $movedOut;
            $this->save();
            PersonMovedOut::dispatch(RegisterReader::stayOf($this));

            if ($this->isStay()) {
                return false;
            }

            $final = new FinalAccount;
            $final->occupancy_id = $this->id;
            $final->recipient_contact_id = $recipient === null ? null : (int) $recipient;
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
