<?php

namespace Modules\Core\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;

/**
 * Writes entries to the audit trail and computes their fingerprints.
 *
 * row_hash = sha256(prev_hash . "\n" . json_encode([seq, happened_at, user_id,
 * ip, module, action, subject_type, subject_id, summary, before, after])),
 * with before/after keys sorted recursively. The first entry follows 64 zeros.
 */
class AuditTrail
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const DATE_FORMAT = 'Y-m-d H:i:s';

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
        $request = app()->bound('request') ? request() : null;

        $fields = [
            'happened_at' => now()->format(self::DATE_FORMAT),
            'user_id' => Auth::id() === null ? null : (int) Auth::id(),
            'ip' => $request?->ip(),
            'module' => $module,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey() === null ? null : (int) $subject->getKey(),
            'summary' => Str::limit($summary, 255, ''),
            'before_values' => self::normalise($before),
            'after_values' => self::normalise($after),
        ];

        try {
            return self::append($fields);
        } catch (UniqueConstraintViolationException) {
            // Two writers both found an empty trail and both claimed seq 1.
            // The other one has committed by now; try once more.
            return self::append($fields);
        }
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
    ): string {
        $payload = json_encode(
            [$seq, $happenedAt, $userId, $ip, $module, $action, $subjectType, $subjectId, $summary,
                self::sortKeys($before), self::sortKeys($after)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $prevHash."\n".$payload);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function append(array $fields): AuditEntry
    {
        return DB::transaction(function () use ($fields) {
            $last = AuditEntry::query()
                ->orderByDesc('seq')
                ->lockForUpdate()
                ->first(['seq', 'row_hash']);

            $seq = $last === null ? 1 : $last->seq + 1;
            $prevHash = $last === null ? self::GENESIS_HASH : $last->row_hash;

            $entry = new AuditEntry([
                ...$fields,
                'seq' => $seq,
                'prev_hash' => $prevHash,
                'row_hash' => self::fingerprint(
                    $prevHash, $seq, $fields['happened_at'], $fields['user_id'], $fields['ip'],
                    $fields['module'], $fields['action'], $fields['subject_type'], $fields['subject_id'],
                    $fields['summary'], $fields['before_values'], $fields['after_values'],
                ),
            ]);
            $entry->save();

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

        ksort($values, SORT_STRING);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::sortKeys($value);
            }
        }

        return $values;
    }
}
