<?php

namespace Modules\Register\Contacts;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnStays;

/**
 * Whether a contact is still connected to Bend: they own a lot, live on a lot, or are a current carer of
 * someone who owns or lives on one. The carer rule is one step deep: a carer of a carer does not count.
 *
 * The register's end dates are exclusive (the first day no longer owned, living there or looked after),
 * so the last connected day of a record is its end date minus one day. Withdrawn records do not count.
 * A stay the person declared themselves and no officer has confirmed counts only while the BMS Application
 * Policy in force on the day says declared stays count at once (register.declared_stays_count, #180).
 */
final class Connection
{
    /**
     * Null while the contact is connected on the day, or was never connected; otherwise the last day of
     * connection, the latest last day of any ownership, stay or carer link that counted.
     *
     * A record that begins after the day also keeps the contact connected: someone moving back in next
     * month has not left.
     */
    public static function endedOn(Contact $contact, CarbonImmutable $today, PolicySettings $settings): ?CarbonImmutable
    {
        $day = $today->toDateString();
        $spans = array_merge(self::ownSpans($contact->id, $day, $settings), self::carerSpans($contact->id, $day, $settings));

        $lastDay = null;
        foreach ($spans as [, $last]) {
            if ($last === null || $last >= $day) {
                return null;
            }
            $lastDay = max($lastDay ?? $last, $last);
        }

        return $lastDay === null ? null : CarbonImmutable::parse($lastDay, $today->getTimezone());
    }

    /** Whether the contact never lived, owned or looked after someone here, at any time, as the policy in force on the day counts stays. */
    public static function never(Contact $contact, CarbonImmutable $today, PolicySettings $settings): bool
    {
        $day = $today->toDateString();

        return self::ownSpans($contact->id, $day, $settings) === [] && self::carerSpans($contact->id, $day, $settings) === [];
    }

    /**
     * The days the contact owned or lived on a lot, as [first day, last day or null when open], dates as
     * Y-m-d. Records that never ran a day (ended on the day they began) are left out. A stay ends at its
     * expected end even when nobody recorded the move-out, so a stay "until 2099" cannot keep a log-in (#180).
     * An unconfirmed declared stay is left out unless the policy in force on $day lets it count at once; the
     * policy is read only when there is such a stay.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private static function ownSpans(int $contactId, string $day, PolicySettings $settings): array
    {
        $spans = [];
        foreach (LotOwner::current()->where('contact_id', $contactId)->get(['owned_from', 'owned_to']) as $owner) {
            $spans[] = self::span($owner->owned_from, $owner->owned_to);
        }
        $stays = Occupancy::current()->where('contact_id', $contactId)->get(['role', 'moved_in', 'moved_out', 'expected_until', 'self_declared']);
        if ($stays->contains('self_declared', true) && ! OwnStays::declaredCountOn($settings, $day)) {
            $stays = $stays->where('self_declared', false);
        }
        foreach ($stays as $stay) {
            $spans[] = self::span($stay->moved_in, $stay->countsUntil());
        }

        return array_values(array_filter($spans));
    }

    /**
     * The days the contact looked after someone while that person owned or lived on a lot: each carer
     * link cut to the person's own spans. Only the person's own ownerships and stays count, not their
     * carer links (one step deep).
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private static function carerSpans(int $carerId, string $day, PolicySettings $settings): array
    {
        // Every link not withdrawn, past and future too (CarerLink::current() would keep only today's), and a
        // removed person still counts: this is history, not a picker.
        $links = CarerLink::query()->whereNull('withdrawn_at')->where('carer_contact_id', $carerId)
            ->whereIn('contact_id', Contact::query()->whereNull('withdrawn_at')->select('id'))
            ->get(['contact_id', 'from', 'to']);

        $spans = [];
        foreach ($links as $link) {
            $linkSpan = self::span($link->from, $link->to);
            if ($linkSpan === null) {
                continue;
            }
            foreach (self::ownSpans((int) $link->contact_id, $day, $settings) as $personSpan) {
                $first = max($linkSpan[0], $personSpan[0]);
                $last = match (true) {
                    $linkSpan[1] === null => $personSpan[1],
                    $personSpan[1] === null => $linkSpan[1],
                    default => min($linkSpan[1], $personSpan[1]),
                };
                if ($last === null || $last >= $first) {
                    $spans[] = [$first, $last];
                }
            }
        }

        return $spans;
    }

    /** @return array{0: string, 1: ?string}|null [first day, last day or null], or null when it never ran a day */
    private static function span(CarbonInterface $from, ?CarbonInterface $to): ?array
    {
        $first = $from->toDateString();
        $last = $to?->toImmutable()->subDay()->toDateString();

        return $last !== null && $last < $first ? null : [$first, $last];
    }
}
