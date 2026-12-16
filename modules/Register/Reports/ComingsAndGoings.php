<?php

namespace Modules\Register\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;

/**
 * Every move-in and move-out recorded in a period, whoever recorded it. It reads the trail: a move-in is
 * the entry that created the stay, a move-out the entry that set its moving-out date. It goes by when a
 * move was recorded, not the date of the move, so one entered late still turns up for the next reader.
 */
class ComingsAndGoings
{
    /** OwnerChange kinds that mark a move as made by an owner or by the resident themselves. */
    private const KINDS = [
        'in' => ['moved_in' => 'owner'],
        'out' => ['moved_out' => 'owner', 'moved_self_out' => 'resident'],
    ];

    /**
     * Recorded from the start of $from to the end of $to, Sydney time.
     *
     * @return list<Movement> newest first
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = AuditEntry::query()
            ->with('personal')
            ->where('module', 'register')
            ->whereBetween('happened_at', [
                $from->timezone(BendDate::TIMEZONE)->startOfDay()->format('Y-m-d H:i:s'),
                $to->timezone(BendDate::TIMEZONE)->endOfDay()->format('Y-m-d H:i:s'),
            ])
            ->where('subject_type', Occupancy::class)
            // Every create, and only the updates that set a moving-out date. The JSON check leaves out both an
            // update without the key (the bills tick passed on) and one that sets it to JSON null.
            ->where(fn (Builder $q) => $q->where('action', 'create')
                ->orWhere(fn (Builder $q) => $q->where('action', 'update')->whereNotNull('after_values->moved_out')))
            ->orderByDesc('happened_at')->orderByDesc('seq')
            ->get();

        $ids = $entries->pluck('subject_id')->unique()->values();
        // Withdrawn stays come too: a move entered and taken back stays on the list, struck through.
        $stays = Occupancy::query()->whereIn('id', $ids)->with(['household.lot', 'contact'])->get()->keyBy('id');
        $changes = OwnerChange::query()->whereIn('occupancy_id', $ids)
            ->whereIn('kind', ['moved_in', 'moved_out', 'moved_self_out'])
            ->get(['occupancy_id', 'owner_contact_id', 'kind']);

        $rows = [];
        foreach ($entries as $entry) {
            $stay = $stays->get($entry->subject_id);
            if ($stay === null) {
                continue;
            }
            $values = $entry->after_values ?? [];
            $directions = $entry->action === 'create'
                ? array_filter(['in' => $values['moved_in'] ?? null, 'out' => $values['moved_out'] ?? null], fn ($v) => $v !== null)
                : ['out' => $values['moved_out']];

            foreach ($directions as $direction => $date) {
                $rows[] = new Movement(
                    CarbonImmutable::parse($entry->happened_at),
                    $stay,
                    $direction,
                    CarbonImmutable::parse($date)->startOfDay(),
                    $entry->user_id === null ? 'BMS' : ($entry->actorShown() ?? 'BMS'),
                    $this->actingAs($entry, $stay, $direction, $changes),
                );
            }
        }

        return $rows;
    }

    /** @param  Collection<int, OwnerChange>  $changes */
    private function actingAs(AuditEntry $entry, Occupancy $stay, string $direction, Collection $changes): string
    {
        if ($entry->user_id === null) {
            return 'system';
        }
        // The change the same person logged for this stay and this kind of move.
        $change = $changes->first(fn (OwnerChange $c) => (int) $c->occupancy_id === $entry->subject_id
            && (int) $c->owner_contact_id === $entry->user_id
            && isset(self::KINDS[$direction][$c->kind]));

        if ($change !== null) {
            return self::KINDS[$direction][$change->kind];
        }

        // A visit or house-sit the resident records and leaves on My details writes no owner change.
        return $entry->user_id === (int) $stay->contact_id ? 'resident' : 'officer';
    }
}
