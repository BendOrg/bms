<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Signatures\PolicySignatures;

/** What the overview page shows: a row per lot as it stands on a day, the search over those rows, and the tiles. */
class LotOverview
{
    public function __construct(private readonly WhoLivesWhere $where) {}

    /**
     * The whole overview page: its rows and its tiles, which share one read of who lives where.
     *
     * @return array{rows: Collection<int, array{lot: Lot, owners: Collection<array-key, mixed>, households: Collection<int, array{household: Household, residents: Collection<array-key, mixed>, agreement: bool}>, agreements_signed: int}>, tiles: array{lots: int, households: int, residents: int, empty_households: int, final_accounts: int, unconfirmed: int}}
     */
    public function page(CarbonInterface $on, string $search = ''): array
    {
        $residents = $this->where->residentsByHousehold($on);

        return ['rows' => $this->rows($on, $search, $residents), 'tiles' => $this->tiles($on, $residents)];
    }

    /**
     * Lots by lot number, in natural order (2 before 10), each with its owners, households and residents on the day.
     * The search is applied before the agreements are worked out, and the agreements of every household left are
     * read at once, so the number of queries does not grow with the lots (#187).
     *
     * @param  Collection<int, Collection<int, Occupancy>>|null  $residents  residents by household on the day, when already read
     * @return Collection<int, array{lot: Lot, owners: Collection<array-key, mixed>, households: Collection<int, array{household: Household, residents: Collection<array-key, mixed>, agreement: bool}>, agreements_signed: int}>
     */
    public function rows(CarbonInterface $on, string $search = '', ?Collection $residents = null): Collection
    {
        $lots = Lot::current()
            ->with('households')
            ->get()
            ->sort(fn (Lot $a, Lot $b): int => strnatcmp($a->lot_no, $b->lot_no) ?: $a->id <=> $b->id)
            ->values();

        $owners = $this->where->ownersByLot($on);
        $residents ??= $this->where->residentsByHousehold($on);

        $rows = $lots->map(fn (Lot $lot) => [
            'lot' => $lot,
            'owners' => $owners->get($lot->id, collect()),
            'households' => $lot->households->sortBy('label', SORT_NATURAL)->values()->map(fn (Household $household) => [
                'household' => $household,
                'residents' => $residents->get($household->id, collect()),
            ]),
        ]);

        $needle = mb_strtolower(trim($search));
        if ($needle !== '') {
            $rows = $rows->filter(fn (array $row) => $this->matches($row, $needle));
        }

        $signed = $this->signedAll($rows->flatMap(fn (array $row) => $row['households']->pluck('household')), $on->toDateString());

        return $rows->map(function (array $row) use ($signed) {
            $households = $row['households']->map(fn (array $entry) => $entry + ['agreement' => $signed[$entry['household']->id] ?? false]);

            return [
                ...$row,
                'households' => $households,
                'agreements_signed' => $households->where('agreement', true)->count(),
            ];
        })->values();
    }

    /**
     * @param  Collection<int, Collection<int, Occupancy>>|null  $residents  residents by household on the day, when already read
     * @return array{lots: int, households: int, residents: int, empty_households: int, final_accounts: int, unconfirmed: int}
     */
    public function tiles(CarbonInterface $on, ?Collection $residents = null): array
    {
        $households = Household::current()->whereHas('lot', fn ($q) => $q->current())->pluck('id');
        $residents ??= $this->where->residentsByHousehold($on);

        $now = $residents->flatten()->filter(fn ($o) => $households->contains($o->household_id))->pluck('contact')->unique('id');
        $lookedAfter = CarerLink::query()->inForce(CarbonImmutable::parse($on->toDateString()))->pluck('contact_id')->all();

        return [
            'lots' => Lot::current()->count(),
            'households' => $households->count(),
            'residents' => $now->count(),
            'empty_households' => $households->filter(fn ($id) => $residents->get($id, collect())->isEmpty())->count(),
            'final_accounts' => FinalAccount::current()->whereNull('done_on')->count(),
            // People looked after by someone are not asked to confirm their own details.
            'unconfirmed' => $now->filter(fn ($p) => $p->withdrawn_at === null && $p->details_confirmed_at === null && ! in_array($p->id, $lookedAfter, true))->count(),
        ];
    }

    /**
     * The same rule as the lot page: whoever receives the household's bills has signed the version in force of
     * every policy signed by invoice recipients. With no such policy there is nothing signed.
     *
     * @param  Collection<int, Household>  $households
     * @return array<int, bool> by household id
     */
    private function signedAll(Collection $households, string $ymd): array
    {
        return array_map(
            fn (array $status) => $status !== [] && collect($status)->every(fn (array $entry) => $entry['signature'] !== null),
            PolicySignatures::statusForMany($households, $ymd),
        );
    }

    private function matches(array $row, string $needle): bool
    {
        $texts = [$row['lot']->lot_no];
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
