<?php

namespace Modules\Core\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Models\AuditEntry;

/**
 * Writes entries to the audit trail and computes their fingerprints.
 *
 * row_hash = sha256(prev_hash . "\n" . json_encode([seq, happened_at, user_id,
 * ip, module, action, subject_type, subject_id, summary, before, after])),
 * with before/after keys sorted recursively. The first entry follows 64 zeros.
 *
 * Writers queue on the single audit_head row (locked by primary key), which
 * holds the last seq and fingerprint. The unique key on seq is a safety net.
 */
class AuditTrail
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const DATE_FORMAT = 'Y-m-d H:i:s';

    /** Above zero while BMS itself acts, so entries show no person even during someone's request. */
    private static int $system = 0;

    /**
     * Runs $work with BMS as the actor of every entry it writes, as for the nightly jobs, even
     * when someone's request caused it. The person stays logged in.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function asSystem(callable $work): mixed
    {
        self::$system++;
        try {
            return $work();
        } finally {
            self::$system--;
        }
    }

    /**
     * @param  array<array-key, mixed>|null  $before
     * @param  array<array-key, mixed>|null  $after
     */
    public static function record(
        string $module,
        string $action,
        string $summary,
        ?Model $subject = null,
        ?array $before = null,
        ?array $after = null,
    ): AuditEntry {
        $system = self::$system > 0;
        $request = ! $system && app()->bound('request') ? request() : null;
        $actor = $system ? null : Auth::user();

        $fields = [
            'happened_at' => now()->format(self::DATE_FORMAT),
            'user_id' => $actor === null ? null : (int) $actor->getAuthIdentifier(),
            // The name and email the person acted under, so a later rename does not rewrite who
            // acted. getOriginal, because when someone renames themselves the logged-in contact is
            // the model being saved, and it already holds the new name while its entry is written.
            'actor_name' => $actor === null ? null
                : Str::limit(trim($actor->getOriginal('first_name').' '.$actor->getOriginal('last_name')), 201, ''),
            'actor_email' => $actor?->getOriginal('email'),
            'ip' => $request?->ip(),
            'module' => $module,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey() === null ? null : (int) $subject->getKey(),
            'summary' => Str::limit($summary, 255, ''),
            'before_values' => self::normalise($before),
            'after_values' => self::normalise($after),
        ];

        return self::append($fields);
    }

    /**
     * The fingerprint of one entry.
     *
     * @param  array<array-key, mixed>|null  $before
     * @param  array<array-key, mixed>|null  $after
     */
    public static function fingerprint(
        string $prevHash,
        int $seq,
        string $happenedAt,
        ?int $userId,
        ?string $ip,
        string $module,
        string $action,
        ?string $subjectType,
        ?int $subjectId,
        string $summary,
        ?array $before,
        ?array $after,
        ?string $actorName = null,
        ?string $actorEmail = null,
    ): string {
        $parts = [$seq, $happenedAt, $userId, $ip, $module, $action, $subjectType, $subjectId, $summary,
            self::sortKeys($before), self::sortKeys($after)];
        // Entries written before names were kept have neither, and keep their original fingerprint.
        if ($actorName !== null || $actorEmail !== null) {
            $parts[] = $actorName;
            $parts[] = $actorEmail;
        }
        $payload = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $prevHash."\n".$payload);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function append(array $fields): AuditEntry
    {
        return DB::transaction(function () use ($fields) {
            $head = DB::table('audit_head')->where('id', 1)->lockForUpdate()->first();
            if ($head === null) {
                throw new LogicException('The audit trail has no head row (audit_head id 1). Run the migrations.');
            }

            $seq = (int) $head->last_seq + 1;
            $prevHash = (string) $head->last_hash;

            $entry = new AuditEntry([
                ...$fields,
                'seq' => $seq,
                'prev_hash' => $prevHash,
                'row_hash' => self::fingerprint(
                    $prevHash, $seq, $fields['happened_at'], $fields['user_id'], $fields['ip'],
                    $fields['module'], $fields['action'], $fields['subject_type'], $fields['subject_id'],
                    $fields['summary'], $fields['before_values'], $fields['after_values'],
                    $fields['actor_name'], $fields['actor_email'],
                ),
            ]);
            $entry->save();

            DB::table('audit_head')->where('id', 1)->update(['last_seq' => $seq, 'last_hash' => $entry->row_hash]);

            return $entry;
        });
    }

    /**
     * Round-trips values through JSON, so the hash written now is the hash
     * computed later from what the database gives back (dates become strings,
     * objects become arrays).
     *
     * @param  array<array-key, mixed>|null  $values
     * @return array<array-key, mixed>|null
     */
    private static function normalise(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        return self::sortKeys(json_decode(json_encode($values, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>|null  $values
     * @return array<array-key, mixed>|null
     */
    private static function sortKeys(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        // Objects get their keys sorted; lists keep their order.
        if (! array_is_list($values)) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::sortKeys($value);
            }
        }

        return $values;
    }
}
