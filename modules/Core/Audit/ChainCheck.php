<?php

namespace Modules\Core\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\RemovalRequest;

/**
 * Walks the audit trail in seq order and confirms every fingerprint, and lists the personal text
 * wiped with no confirmed removal behind it.
 *
 * What an intact chain proves: every entry still holds what was written when its fingerprint was
 * made, none is missing or out of order, the trail ends where the head row says, every personal
 * value still matches its salted digest, and every personal slot still belongs to the person it was
 * written for (#175). A wiped value (no value, no salt) is checked by its digest alone, so wiping
 * does not break the chain; wipesWithoutRemoval() lists the wipes of a person who has no confirmed
 * removal request, which only data removal should cause.
 *
 * What it cannot prove: the fingerprints are computed by BMS from what is in the database, with no
 * secret. Someone who can write to the database can change an entry and then work out every
 * fingerprint again from that entry to the end, and the chain reads intact. The fingerprints show
 * that the trail is consistent with itself, not who wrote it. A fingerprint noted outside BMS (in
 * the minutes, say) and looked up with contains() is what shows that the trail up to that entry is
 * the one seen then.
 */
class ChainCheck
{
    public static function run(?int $fromSeq = null): ChainResult
    {
        // One transaction, so every read sees the same snapshot (REPEATABLE
        // READ) and a writer committing meanwhile cannot look like a break.
        return DB::transaction(fn () => self::walk($fromSeq));
    }

    /**
     * The state of the chain for the audit page (#168): the entries written since the last intact
     * check, on top of that check, or the whole chain when $whole is asked for, when there is no
     * checkpoint, when the checkpoint's entry no longer carries its fingerprint, or while the last
     * check of the whole chain found a break (so a break found by the nightly check, bms:audit-check
     * --record-only, stays on the page until a check of the whole chain finds the chain intact). An
     * intact result moves the checkpoint on. `checked` counts the whole chain either way, and `from`
     * says where the check started, so the result never reads "Chain intact" for entries it did not read.
     *
     * A check of the whole chain also lists the wipes without a removal and notes them with its
     * result, as that list reads every owned slot; the page shows what the last one found.
     */
    public static function current(bool $whole = false): ChainResult
    {
        $whole = $whole || (ChainCheckpoint::whole()['intact'] ?? true) === false;
        $checkpoint = $whole ? null : ChainCheckpoint::get();
        $result = $checkpoint === null ? null : DB::transaction(function () use ($checkpoint): ?ChainResult {
            $seq = $checkpoint['seq'];
            if ($seq > 0 && DB::table('audit_entries')->where('seq', $seq)->value('row_hash') !== $checkpoint['hash']) {
                return null;
            }
            $since = self::walk($seq + 1);

            return new ChainResult($since->intact, $since->brokenAtSeq, $since->reason, $seq + $since->checked, $since->latestHash, $seq + 1);
        });
        $isWhole = $result === null;
        $result ??= self::run();
        ChainCheckpoint::remember($result, $isWhole, $isWhole ? self::wipesLine(self::wipesWithoutRemoval()) : null);

        return $result;
    }

    private static function walk(?int $fromSeq): ChainResult
    {
        $fromSeq = max(1, $fromSeq ?? 1);
        $expectedSeq = $fromSeq;
        $prevHash = AuditTrail::GENESIS_HASH;
        $latestHash = null;
        $lastSeq = 0;
        $checked = 0;

        if ($fromSeq > 1) {
            // Start from the fingerprint of the entry just before the range.
            $prevHash = DB::table('audit_entries')->where('seq', $fromSeq - 1)->value('row_hash');
            if ($prevHash === null) {
                return new ChainResult(false, $fromSeq, 'gap', 0, null);
            }
            $latestHash = $prevHash;
            $lastSeq = $fromSeq - 1;
        }

        $chunks = DB::table('audit_entries')
            ->where('seq', '>=', $fromSeq)
            ->lazyById(500, 'seq')
            ->chunk(500);

        foreach ($chunks as $chunk) {
            $personal = DB::table('audit_personal')
                ->whereIn('audit_entry_id', $chunk->pluck('id')->all())
                ->get(['audit_entry_id', 'slot', 'contact_id', 'value', 'salt', 'digest'])
                ->groupBy('audit_entry_id');

            foreach ($chunk as $row) {
                $seq = (int) $row->seq;
                $texts = $personal->get($row->id, collect())->all();

                $reason = match (true) {
                    $seq !== $expectedSeq => 'gap',
                    $row->prev_hash !== $prevHash => 'prev_hash',
                    ! hash_equals(self::expectedHash($row, $texts) ?? '', (string) $row->row_hash) => 'row_hash',
                    default => null,
                };

                if ($reason !== null) {
                    return new ChainResult(false, $seq, $reason, $checked, $latestHash);
                }

                $prevHash = $latestHash = $row->row_hash;
                $lastSeq = $seq;
                $expectedSeq++;
                $checked++;
            }
        }

        // The head must point at the last entry. If the last entries were
        // removed, the head still names the higher seq.
        $head = DB::table('audit_head')->where('id', 1)->first();
        if ($head === null) {
            return new ChainResult(false, null, 'head', $checked, $latestHash);
        }
        $headSeq = (int) $head->last_seq;
        if ($headSeq !== $lastSeq || $head->last_hash !== ($latestHash ?? AuditTrail::GENESIS_HASH)) {
            return new ChainResult(false, max($headSeq, $lastSeq), 'head', $checked, $latestHash);
        }

        return new ChainResult(true, null, null, $checked, $latestHash);
    }

    /**
     * Every personal slot that holds no value (wiped, or blanked by hand) and belongs to a person who has
     * no confirmed removal request (one that is waiting for its bills or done). Only a confirmed removal
     * wipes text, so each of these was wiped some other way. Slots that belong to nobody (the address of
     * a failed log-in, an email typed that matches no one) are left out: a removal wipes those beside the
     * person's own and nothing ties them to the person afterwards (#175).
     *
     * @return list<array{seq: int, slot: string, contact_id: int}>
     */
    public static function wipesWithoutRemoval(): array
    {
        return DB::table('audit_personal')
            ->join('audit_entries', 'audit_entries.id', '=', 'audit_personal.audit_entry_id')
            ->whereNotNull('audit_personal.contact_id')
            ->where(fn ($q) => $q->whereNull('audit_personal.value')->orWhereNull('audit_personal.salt')->orWhereNotNull('audit_personal.wiped_at'))
            ->whereNotExists(fn ($q) => $q->from('removal_requests')
                ->whereColumn('removal_requests.contact_id', 'audit_personal.contact_id')
                ->whereNotNull('removal_requests.confirmed_at')
                ->whereIn('removal_requests.status', [RemovalRequest::WAITING, RemovalRequest::DONE]))
            ->orderBy('audit_entries.seq')
            ->orderBy('audit_personal.slot')
            ->get(['audit_entries.seq', 'audit_personal.slot', 'audit_personal.contact_id'])
            ->map(fn ($row) => ['seq' => (int) $row->seq, 'slot' => (string) $row->slot, 'contact_id' => (int) $row->contact_id])
            ->all();
    }

    /**
     * One line for the page and the console about wipesWithoutRemoval(), null when there are none. It
     * names the entries (up to ten) and the contact numbers, never the text.
     *
     * @param  list<array{seq: int, slot: string, contact_id: int}>  $wipes
     */
    public static function wipesLine(array $wipes): ?string
    {
        if ($wipes === []) {
            return null;
        }
        $count = count($wipes);
        $shown = array_map(fn (array $w) => "entry {$w['seq']} ({$w['slot']}, contact {$w['contact_id']})", array_slice($wipes, 0, 10));
        $more = $count > 10 ? ' and '.($count - 10).' more' : '';

        return ($count === 1 ? '1 personal value was' : "{$count} personal values were")
            .' wiped without a confirmed removal of the person they belong to: '.implode(', ', $shown).$more;
    }

    /**
     * The anchor check: is this fingerprint (for example one noted in the
     * minutes) still in the trail?
     */
    public static function contains(string $fingerprint): bool
    {
        return DB::table('audit_entries')
            ->where('row_hash', strtolower(trim($fingerprint)))
            ->exists();
    }

    /**
     * Null when a stored value cannot be what record() wrote: a value that no longer matches its
     * digest, or a personal digest the entry's rows do not add up to. A wiped row (no value, no
     * salt) is checked by its digest alone.
     *
     * @param  list<object>  $texts  the entry's audit_personal rows
     */
    private static function expectedHash(object $row, array $texts): ?string
    {
        $before = self::decode($row->before_values);
        $after = self::decode($row->after_values);
        if ($before === false || $after === false) {
            return null;
        }

        $rows = [];
        foreach ($texts as $text) {
            if ($text->value !== null && ($text->salt === null || ! hash_equals((string) $text->digest, hash('sha256', $text->salt.$text->value)))) {
                return null;
            }
            $rows[] = ['slot' => (string) $text->slot, 'contact_id' => $text->contact_id, 'digest' => (string) $text->digest];
        }
        $personalDigest = AuditTrail::personalDigest($rows);
        if ($personalDigest !== $row->personal_digest) {
            return null;
        }

        return AuditTrail::fingerprint(
            (string) $row->prev_hash,
            (int) $row->seq,
            Carbon::parse((string) $row->happened_at)->format(AuditTrail::DATE_FORMAT),
            $row->user_id === null ? null : (int) $row->user_id,
            (string) $row->module,
            (string) $row->action,
            $row->subject_type,
            $row->subject_id === null ? null : (int) $row->subject_id,
            (string) $row->summary,
            $before,
            $after,
            $personalDigest,
        );
    }

    /**
     * SQL NULL is null; anything that is not a JSON array or object is false.
     *
     * @return array<array-key, mixed>|false|null
     */
    private static function decode(?string $json): array|false|null
    {
        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : false;
    }
}
