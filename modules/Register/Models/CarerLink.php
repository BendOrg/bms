<?php

namespace Modules\Register\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Database\Factories\CarerLinkFactory;
use Modules\Register\RegisterServiceProvider;

/**
 * A carer or parent looking after a contact. Dated like a stay: `to` is the first day the link
 * no longer runs, so a link ending today gives no rights today. Only a current link gives a carer
 * any rights; one entered by mistake is withdrawn with a reason.
 */
class CarerLink extends Model
{
    /** @use HasFactory<CarerLinkFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'carer_links';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected static function newFactory(): CarerLinkFactory
    {
        return CarerLinkFactory::new();
    }

    protected static function booted(): void
    {
        static::saving(function (self $link) {
            if ((int) $link->contact_id === (int) $link->carer_contact_id) {
                throw new InvalidArgumentException('A contact cannot be their own carer.');
            }
            if ($link->to !== null && $link->to->lt($link->from)) {
                throw new InvalidArgumentException('A carer link cannot end before it starts.');
            }
            if ($link->isDirty(['contact_id', 'carer_contact_id'])
                && Contact::query()->whereKey([$link->contact_id, $link->carer_contact_id])->whereNotNull('organisation_name')->where('organisation_name', '!=', '')->exists()) {
                throw new InvalidArgumentException('An organisation cannot be a carer or be looked after.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'from' => 'date',
            'to' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * Links that run on the day (today when none is given): not withdrawn, begun, and not yet ended.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query, ?CarbonImmutable $on = null): void
    {
        $day = ($on ?? BendDate::now())->toDateString();

        $query->whereNull($this->qualifyColumn('withdrawn_at'))
            ->where($this->qualifyColumn('from'), '<=', $day)
            ->notEndedBy($day);
    }

    /**
     * Links not ended by the day (to is the first day no longer looked after): running then, or due to
     * begin later. Withdrawn links are left to the caller.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNotEndedBy(Builder $query, string $day): void
    {
        $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('to'))->orWhere($this->qualifyColumn('to'), '>', $day));
    }

    /**
     * Links that give a carer rights on the day: current, and neither the carer nor the person
     * looked after withdrawn. Everything that asks "is this person looked after?" uses this, so it
     * agrees with Contact::carers(), caredFor() and isCarerOf().
     */
    public function scopeInForce(Builder $query, ?CarbonImmutable $on = null): void
    {
        $query->current($on)
            ->whereIn($this->qualifyColumn('carer_contact_id'), Contact::query()->whereNull('withdrawn_at')->select('id'))
            ->whereIn($this->qualifyColumn('contact_id'), Contact::query()->whereNull('withdrawn_at')->select('id'));
    }

    /** Ended by the given day (Y-m-d): the end day is the first day not looked after. */
    public function hasEndedBy(string $day): bool
    {
        $to = $this->getAttribute('to');

        return $to !== null && $to->toDateString() <= $day;
    }

    public function isCurrent(?CarbonImmutable $on = null): bool
    {
        $day = ($on ?? BendDate::now())->toDateString();

        return $this->withdrawn_at === null && $this->from->toDateString() <= $day
            && ($this->to === null || $this->to->toDateString() > $day);
    }

    /** The person looked after. @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function carer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'carer_contact_id');
    }
}
