<?php

namespace Modules\Register\Register;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\ChangeRequest;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;

/** What the overview page shows: a row per lot as it stands on a day, the search over those rows, and the tiles. */
class LotOverview
{
    public function __construct(private readonly WhoLivesWhere $where) {}

    /**
     * Lots by house number (numerically), each with its owners, households and residents on the day.
     *
     * @return Collection<int, array{lot: Lot, owners: Collection, households: Collection<int, array{household: Household, residents: Collection, agreement: bool}>, agreements_signed: int}>
     */
    public function rows(CarbonInterface $on, string $search = ''): Collection
    {
        $lots = Lot::current()
            ->with('households')
            ->orderByRaw('CAST(street_no AS UNSIGNED), street_no, lot_no')
            ->get();

        $owners = $this->where->ownersByLot($on);
        $residents = $this->where->residentsByHousehold($on);
        $agreed = ElectricityAgreement::current()->pluck('household_id')->flip();

        $rows = $lots->map(function (Lot $lot) use ($owners, $residents, $agreed) {
            $households = $lot->households->sortBy('label', SORT_NATURAL)->values()->map(fn (Household $household) => [
                'household' => $household,
                'residents' => $residents->get($household->id, collect()),
                'agreement' => $agreed->has($household->id),
            ]);

            return [
                'lot' => $lot,
                'owners' => $owners->get($lot->id, collect()),
                'households' => $households,
                'agreements_signed' => $households->where('agreement', true)->count(),
            ];
        });

        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return $rows->values();
        }

        return $rows->filter(fn (array $row) => $this->matches($row, $needle))->values();
    }

    /**
     * @return array{lots: int, households: int, residents: int, empty_households: int, final_accounts: int, corrections: int, unconfirmed: int}
     */
    public function tiles(CarbonInterface $on): array
    {
        $households = Household::current()->whereHas('lot', fn ($q) => $q->current())->pluck('id');
        $residents = $this->where->residentsByHousehold($on);

        $now = $residents->flatten()->filter(fn ($o) => $households->contains($o->household_id))->pluck('contact')->unique('id');
        $lookedAfter = CarerLink::query()->current(CarbonImmutable::parse($on->toDateString()))->pluck('contact_id')->all();

        return [
            'lots' => Lot::current()->count(),
            'households' => $households->count(),
            'residents' => $now->count(),
            'empty_households' => $households->filter(fn ($id) => $residents->get($id, collect())->isEmpty())->count(),
            'final_accounts' => FinalAccount::current()->whereNull('done_on')->count(),
            'corrections' => ChangeRequest::current()->whereNull('done_on')->count(),
            // People looked after by someone are not asked to confirm their own details.
            'unconfirmed' => $now->filter(fn ($p) => $p->withdrawn_at === null && $p->details_confirmed_at === null && ! in_array($p->id, $lookedAfter, true))->count(),
        ];
    }

    private function matches(array $row, string $needle): bool
    {
        $texts = [$row['lot']->lot_no, $row['lot']->street_no];
        foreach ($row['owners'] as $owner) {
            $texts[] = $owner->contact?->name;
        }
        foreach ($row['households'] as $entry) {
            $texts[] = $entry['household']->label;
            foreach ($entry['residents'] as $occupancy) {
                $texts[] = $occupancy->contact->name;
            }
        }

        foreach ($texts as $text) {
            if ($text !== null && mb_stripos($text, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
