<?php

namespace Modules\Register\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\GroupMembership;

/**
 * What the nightly leavers job (register:leavers) did in a period, read from the trail (#325): who became a
 * leaving user, which groups they left and why, and whose log-in it switched off. Officers are not warned
 * before the job acts; this is where they read afterwards what it did. Only the job's own entries count
 * (no user), so a change a system admin made by hand stays out.
 */
class LeaversReport
{
    /**
     * Done from the start of $from to the end of $to, Sydney time.
     *
     * @return list<LeaverEvent> newest first
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = AuditEntry::query()
            ->where('module', 'core')
            ->whereNull('user_id')
            ->where('subject_type', (new Contact)->getMorphClass())
            ->whereBetween('happened_at', [
                $from->timezone(BendDate::TIMEZONE)->startOfDay()->format('Y-m-d H:i:s'),
                $to->timezone(BendDate::TIMEZONE)->endOfDay()->format('Y-m-d H:i:s'),
            ])
            // A log-in ended by a data removal is a login_change by BMS too, but to no log-in: left out.
            ->where(fn (Builder $q) => $q->whereIn('action', ['left_bend', 'switch_off'])
                ->orWhere(fn (Builder $q) => $q->where('action', 'login_change')
                    ->where('after_values->login', LoginKind::LeavingUser->value)))
            ->orderByDesc('happened_at')->orderByDesc('seq')
            ->get();

        // Withdrawn and removed contacts too: a removed one shows as "Removed person N" (#76).
        $contacts = Contact::query()->whereIn('id', $entries->pluck('subject_id')->unique()->values())->get()->keyBy('id');
        $groups = GroupMembership::query()->with('group')
            ->whereIn('id', $this->ids($entries, 'group_memberships_left'))->get()->keyBy('id');
        $accessGroups = AccessGroupMember::query()->with('group')
            ->whereIn('id', $this->ids($entries, 'access_memberships_left'))->get()->keyBy('id');

        $rows = [];
        foreach ($entries as $entry) {
            $contact = $contacts->get($entry->subject_id);
            if ($contact === null) {
                continue;
            }
            $values = $entry->after_values ?? [];
            $leftOn = isset($values['left_on']) ? CarbonImmutable::parse($values['left_on'])->startOfDay() : null;
            $happenedAt = CarbonImmutable::parse($entry->happened_at);

            if ($entry->action === 'switch_off') {
                $rows[] = new LeaverEvent($happenedAt, 'switched_off', $contact, $leftOn, false, null,
                    isset($values['months']) ? (int) $values['months'] : null, [], []);

                continue;
            }

            $rows[] = new LeaverEvent($happenedAt, 'leaving', $contact, $leftOn,
                array_key_exists('last_connected', $values) && $values['last_connected'] === null,
                isset($values['grace_days']) ? (int) $values['grace_days'] : null,
                null,
                $this->names($values['group_memberships_left'] ?? null, $groups),
                $this->names($values['access_memberships_left'] ?? null, $accessGroups),
            );
        }

        return $rows;
    }

    /**
     * @param  Collection<int, AuditEntry>  $entries
     * @return list<int>
     */
    private function ids(Collection $entries, string $key): array
    {
        return $entries->flatMap(fn (AuditEntry $e) => (array) (($e->after_values ?? [])[$key] ?? []))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  Collection<int, GroupMembership>|Collection<int, AccessGroupMember>  $memberships
     * @return ?list<string> the groups' names in name order; null when the entry did not record them
     */
    private function names(mixed $ids, Collection $memberships): ?array
    {
        if (! is_array($ids)) {
            return null;
        }
        $names = [];
        foreach ($ids as $id) {
            $name = $memberships->get((int) $id)?->group?->name;
            if (is_string($name)) {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }
}
