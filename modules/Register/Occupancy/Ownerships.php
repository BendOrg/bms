<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Register\Api\Events\OwnershipChanged;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;

/**
 * The rules for recording a lot's new owner, beside Moves (#189): a new owner replaces the current owners,
 * whose ownership ends on the new start date as a move-out does, or is added as a co-owner. Callers check who
 * may act and validate the request; the work after that is here.
 */
class Ownerships
{
    public function __construct(private readonly Agencies $agencies) {}

    /**
     * Records the new owner. $data holds mode (replace or add), owner_kind (existing, with contact_id, or
     * new_organisation, with organisation_name, first_name, last_name and email), owned_from, and the agency
     * fields Agencies::rules() checks.
     *
     * @param  array<string, mixed>  $data
     */
    public function record(Lot $lot, array $data): LotOwner
    {
        return DB::transaction(function () use ($data, $lot) {
            // The lot is locked first: for its first owner the set read below is empty and locks nothing,
            // so without it a double click would add the same owner twice (#193).
            Lot::query()->lockForUpdate()->findOrFail($lot->id);
            $open = LotOwner::current()->where('lot_id', $lot->id)
                ->notEndedBy($data['owned_from'])
                ->lockForUpdate()->get();

            // Already an owner on that day: not added twice.
            $already = $data['owner_kind'] === 'existing'
                ? $open->first(fn (LotOwner $o) => (int) $o->contact_id === (int) $data['contact_id'])
                : null;
            if ($already !== null) {
                throw ValidationException::withMessages(['owner_kind' => 'They are already an owner of this lot.']);
            }

            if ($data['mode'] === 'replace') {
                $latestStart = $open->max(fn (LotOwner $o) => self::ymd($o->owned_from));
                if ($latestStart !== null && $data['owned_from'] < $latestStart) {
                    throw ValidationException::withMessages(['owned_from' => 'The new owner cannot start before the current ownership began ('.date('j M Y', strtotime($latestStart)).').']);
                }
                // Whoever owns now stops owning on the new start date.
                foreach ($open as $owner) {
                    $owner->owned_to = $data['owned_from'];
                    $owner->save();
                    OwnershipChanged::dispatch(RegisterReader::ownershipOf($owner));
                }
            }

            $new = new LotOwner;
            $new->lot_id = $lot->id;
            $new->owned_from = $data['owned_from'];
            $new->agent_contact_id = $this->agencies->resolve($data)?->id;
            $new->contact_id = $data['owner_kind'] === 'existing' ? $data['contact_id'] : $this->newOrganisation($data)->id;
            $new->save();
            OwnershipChanged::dispatch(RegisterReader::ownershipOf($new));

            return $new;
        }, 3);
    }

    /**
     * A new organisation contact for an owner, with the person we write to. It never has a log-in.
     *
     * @param  array<string, mixed>  $data
     */
    private function newOrganisation(array $data): Contact
    {
        $organisation = new Contact;
        $organisation->organisation_name = trim($data['organisation_name']);
        $organisation->first_name = trim($data['first_name']);
        $organisation->last_name = trim($data['last_name']);
        $organisation->email = ($data['email'] ?? null) ? Str::lower(trim($data['email'])) : null;
        $organisation->forceFill(['login' => LoginKind::None]);
        $organisation->save();

        return $organisation;
    }

    /** A cast date column as Y-m-d. */
    private static function ymd(mixed $date): string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : (string) $date;
    }
}
