<?php

namespace Modules\Core\Audit;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\AuditPersonal;
use Modules\Core\Models\Contact;

/**
 * Writes entries to the audit trail and computes their fingerprints.
 *
 * row_hash = sha256(prev_hash . "\n" . json_encode([seq, happened_at, user_id,
 * null, module, action, subject_type, subject_id, summary, before, after
 * (, personal_digest)])), with before/after keys sorted recursively. The fourth
 * place is always null (it once held the IP, which is now a personal slot), and
 * personal_digest is there only when the entry has personal text. The first entry
 * follows 64 zeros.
 *
 * Personal text (the actor's name, email and IP, people named in the summary,
 * personal before/after values) is kept in audit_personal, one row per slot, and
 * the entry holds {slot} where the text was. personal_digest = sha256(json_encode
 * of [slot, contact_id, digest] triples sorted by slot), digest = sha256(salt .
 * value), so a wiped value leaves every fingerprint as it was, while moving a
 * slot to another person (or giving it an owner, or taking one away) breaks it.
 * The owner came into the digest on 17 Dec 2026, before go-live, with no older
 * form kept (#175): a live trail must never change it without a versioned formula.
 *
 * Writers queue on the single audit_head row (locked by primary key), which
 * holds the last seq and fingerprint. The unique key on seq is a safety net.
 * The lock is held until the outermost transaction commits, so a long
 * transaction that writes audited rows holds up every other audited write:
 * keep them short and cut batches into chunks (CLAUDE.md rule 14, #170).
 * Code that writes many entries in one go can run inside batch(): it reads and
 * writes the head once for the lot instead of once per entry.
 */
class AuditTrail
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const DATE_FORMAT = 'Y-m-d H:i:s';

    /** The slots every new entry may hold for whoever acted; a writer cannot name its own. */
    public const ACTOR_SLOTS = ['actor_name', 'actor_email', 'ip'];

    /** Above zero while BMS itself acts, so entries show no person even during someone's request. */
    private static int $system = 0;

    /** @var array{seq: int, hash: string}|null the head as it stands inside batch(), null outside one */
    private static ?array $batch = null;

    /**
     * Runs $work in one transaction that holds the head of the trail from the start, and writes every
     * entry $work makes against that head: the head is read once at the start and written once at the
     * end, instead of once each per entry (#170). The entries and their fingerprints are exactly what
     * single writes would make. A batch inside a batch is part of it.
     *
     * The head stays locked until the outermost transaction commits, so every other audited write on
     * the site waits for the whole batch: keep a batch to a few hundred entries (CLAUDE.md rule 14).
     * $attempts is passed to DB::transaction(), so a batch that does nothing outside the database may
     * retry a deadlock.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function batch(callable $work, int $attempts = 1): mixed
    {
        if (self::$batch !== null) {
            return DB::transaction(fn () => $work());
        }

        return DB::transaction(function () use ($work) {
            $head = self::lockHead();
            $start = (int) $head->last_seq;
            self::$batch = ['seq' => $start, 'hash' => (string) $head->last_hash];
            try {
                $result = $work();
                if (self::$batch['seq'] !== $start) {
                    DB::table('audit_head')->where('id', 1)->update(['last_seq' => self::$batch['seq'], 'last_hash' => self::$batch['hash']]);
                }

                return $result;
            } finally {
                self::$batch = null;
            }
        }, $attempts);
    }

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
     * Writes one entry. $personal holds the personal text the entry names, keyed by slot, with
     * the contact it belongs to: the summary and the before/after values show it as {slot}. A
     * {contact:ID} token in the summary becomes a slot holding that contact's name at the time.
     *
     * Every other brace in the summary is text (#173): a {slot} the caller did not give in $personal
     * (the actor's own slots among them) and a {contact:ID} of no contact become (slot) and
     * (contact:ID), so text that reached the summary without freeText() can neither show someone's
     * address nor stop the write. Typed text still goes through freeText(): a {contact:ID} of a real
     * contact cannot be told from one the code wrote.
     *
     * @param  array<array-key, mixed>|null  $before
     * @param  array<array-key, mixed>|null  $after
     * @param  array<string, array{contact: ?int, value: string}>  $personal
     */
    public static function record(
        string $module,
        string $action,
        string $summary,
        ?Model $subject = null,
        ?array $before = null,
        ?array $after = null,
        array $personal = [],
    ): AuditEntry {
        $system = self::$system > 0;
        $request = ! $system && app()->bound('request') ? request() : null;
        $actor = $system ? null : Auth::user();
        $userId = $actor === null ? null : (int) $actor->getAuthIdentifier();

        foreach (array_keys($personal) as $slot) {
            if (in_array($slot, self::ACTOR_SLOTS, true) || str_starts_with($slot, 'contact:') || strlen($slot) > 40 || $slot === '') {
                throw new InvalidArgumentException("The audit slot '{$slot}' is kept for BMS or too long.");
            }
        }

        $summary = Str::limit($summary, 255, '');
        $given = $personal;
        $summary = preg_replace_callback('/\{([^{}]*)\}/', function (array $m) use (&$personal, $given, $subject, $actor): string {
            if (preg_match('/^contact:(\d{1,19})$/', $m[1], $id) === 1) {
                $name = self::contactName((int) $id[1], $subject, $actor);
                if ($name !== null) {
                    $personal[$m[1]] = ['contact' => (int) $id[1], 'value' => $name];

                    return $m[0];
                }
            } elseif (array_key_exists($m[1], $given)) {
                return $m[0];
            }

            return '('.$m[1].')';
        }, $summary);

        // The name and email the person acted under, so a later rename does not rewrite who
        // acted. getOriginal, because when someone renames themselves the logged-in contact is
        // the model being saved, and it already holds the new name while its entry is written.
        $actorSlots = [
            'actor_name' => $actor === null ? null : trim($actor->getOriginal('first_name').' '.$actor->getOriginal('last_name')),
            'actor_email' => $actor?->getOriginal('email'),
            'ip' => $request?->ip(),
        ];
        foreach ($actorSlots as $slot => $value) {
            if ($value !== null) {
                $personal[$slot] = ['contact' => $userId, 'value' => (string) $value];
            }
        }

        $fields = [
            'happened_at' => now()->format(self::DATE_FORMAT),
            'user_id' => $userId,
            'module' => $module,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey() === null ? null : (int) $subject->getKey(),
            'summary' => $summary,
            'before_values' => self::normalise($before),
            'after_values' => self::normalise($after),
        ];

        return self::append($fields, self::personalRows($personal));
    }

    /**
     * Text someone typed (a reason, a name), made safe to put in a summary: its braces become round
     * brackets, so "{contact:12}" or "{ip}" typed by an officer is never filled in from a slot (#76).
     */
    public static function freeText(string $text): string
    {
        return strtr($text, ['{' => '(', '}' => ')']);
    }

    /**
     * The slot for a reason or note someone typed about a record or a person, belonging to $contactId, or to
     * nobody when no person owns the record (#165). Typed text never goes into the hashed entry in clear,
     * where it could never be taken out again: in a slot only its salted digest is hashed, so it can be
     * wiped (with its owner on a removal) and the chain still checks. Its braces become round brackets
     * (freeText()), so it reads the same wherever it is shown.
     *
     * @return array<string, array{contact: ?int, value: string}>
     */
    public static function typedSlot(string $text, ?int $contactId, string $slot = 'reason'): array
    {
        return [$slot => ['contact' => $contactId, 'value' => self::freeText($text)]];
    }

    /**
     * The slot for an email typed by someone (a log-in form, a password request), belonging to
     * $contactId, else the contact whose log-in or email it is, so it is wiped with them.
     *
     * @return array<string, array{contact: ?int, value: string}>
     */
    public static function emailSlot(string $email, ?int $contactId = null): array
    {
        // Log-ins are found by login_email, so that owner comes first, then any contact with the email.
        $contactId ??= DB::table('contacts')->where('login_email', $email)->orderBy('id')->value('id')
            ?? DB::table('contacts')->where('email', $email)->orderBy('id')->value('id');

        return ['email' => ['contact' => $contactId === null ? null : (int) $contactId, 'value' => $email]];
    }

    /**
     * A slot holding a contact's own email (or $value, such as their earlier one).
     *
     * @return array<string, array{contact: ?int, value: string}>
     */
    public static function contactEmailSlot(Contact $contact, string $slot = 'email', ?string $value = null): array
    {
        return [$slot => ['contact' => (int) $contact->id, 'value' => $value ?? (string) $contact->email]];
    }

    /**
     * The salted digest of each slot.
     *
     * @param  array<string, array{contact: ?int, value: string}>  $personal
     * @return list<array{slot: string, contact_id: ?int, value: string, salt: string, digest: string}>
     */
    private static function personalRows(array $personal): array
    {
        $rows = [];
        foreach ($personal as $slot => $text) {
            $salt = bin2hex(random_bytes(16));
            $value = (string) $text['value'];
            $rows[] = [
                'slot' => (string) $slot,
                'contact_id' => $text['contact'] ?? null,
                'value' => $value,
                'salt' => $salt,
                'digest' => hash('sha256', $salt.$value),
            ];
        }

        return $rows;
    }

    /**
     * The digest an entry's fingerprint covers for its personal text, null when it has none: the
     * sha256 of the JSON list of [slot, contact_id, digest], sorted by slot. The owner is a JSON
     * number or null, so a slot with no owner never reads like one owned by somebody (#175).
     *
     * @param  iterable<array{slot: string, contact_id: int|string|null, digest: string}>  $rows
     */
    public static function personalDigest(iterable $rows): ?string
    {
        $triples = [];
        foreach ($rows as $row) {
            $triples[(string) $row['slot']] = [
                (string) $row['slot'],
                $row['contact_id'] === null ? null : (int) $row['contact_id'],
                (string) $row['digest'],
            ];
        }
        if ($triples === []) {
            return null;
        }
        ksort($triples, SORT_STRING);

        return hash('sha256', json_encode(array_values($triples), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * A contact's name as it is now, before any unsaved change: the organisation's name for an
     * organisation, otherwise first and last name. The subject or actor being saved is asked for
     * its original, as the database may already hold the new name.
     */
    private static function contactName(int $id, ?Model $subject, mixed $actor): ?string
    {
        $model = match (true) {
            $subject instanceof Contact && (int) $subject->getKey() === $id => $subject,
            $actor instanceof Contact && (int) $actor->getKey() === $id => $actor,
            default => null,
        };
        $names = $model === null
            ? DB::table('contacts')->where('id', $id)->first(['first_name', 'last_name', 'organisation_name'])
            : (object) ['first_name' => $model->getOriginal('first_name'), 'last_name' => $model->getOriginal('last_name'), 'organisation_name' => $model->getOriginal('organisation_name')];
        // A contact being created has no original yet (its created event is where the entry is written).
        if ($model !== null && trim($names->first_name.$names->last_name.$names->organisation_name) === '') {
            $names = (object) ['first_name' => $model->getAttribute('first_name'), 'last_name' => $model->getAttribute('last_name'), 'organisation_name' => $model->getAttribute('organisation_name')];
        }
        if ($names === null) {
            return null;
        }
        $organisation = trim((string) $names->organisation_name);
        $name = $organisation !== '' ? $organisation : trim($names->first_name.' '.$names->last_name);

        // A removed person has no names left.
        return $name === '' ? "Removed person {$id}" : $name;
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
        string $module,
        string $action,
        ?string $subjectType,
        ?int $subjectId,
        string $summary,
        ?array $before,
        ?array $after,
        ?string $personalDigest,
    ): string {
        // The null stands where the IP once was, so every fingerprint keeps its shape.
        $parts = [$seq, $happenedAt, $userId, null, $module, $action, $subjectType, $subjectId, $summary,
            self::sortKeys($before), self::sortKeys($after)];
        // An entry without personal text (BMS acting, with nobody named) has no digest to cover.
        if ($personalDigest !== null) {
            $parts[] = $personalDigest;
        }
        $payload = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $prevHash."\n".$payload);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<array{slot: string, contact_id: ?int, value: string, salt: string, digest: string}>  $personal
     */
    private static function append(array $fields, array $personal): AuditEntry
    {
        $fields['personal_digest'] = self::personalDigest($personal);

        return DB::transaction(function () use ($fields, $personal) {
            // Inside batch() the head is already locked and kept in memory.
            $head = self::$batch ?? (array) self::lockHead();
            $seq = (int) ($head['seq'] ?? $head['last_seq']) + 1;
            $prevHash = (string) ($head['hash'] ?? $head['last_hash']);

            $entry = (new AuditEntry)->forceFill([
                ...$fields,
                'seq' => $seq,
                'prev_hash' => $prevHash,
                'row_hash' => self::fingerprint(
                    $prevHash, $seq, $fields['happened_at'], $fields['user_id'],
                    $fields['module'], $fields['action'], $fields['subject_type'], $fields['subject_id'],
                    $fields['summary'], $fields['before_values'], $fields['after_values'],
                    $fields['personal_digest'],
                ),
            ]);
            $entry->save();
            $rows = new Collection;
            foreach ($personal as $row) {
                $text = (new AuditPersonal)->forceFill([...$row, 'audit_entry_id' => $entry->id]);
                $text->save();
                $rows->push($text);
            }
            $entry->setRelation('personal', $rows);

            if (self::$batch !== null) {
                self::$batch = ['seq' => $seq, 'hash' => $entry->row_hash];
                // A rolled-back savepoint inside the batch takes this entry with it: the next entry
                // must then follow the one before it, as the head row would after a rollback.
                DB::afterRollBack(function () use ($seq, $prevHash): void {
                    if (self::$batch !== null && self::$batch['seq'] >= $seq) {
                        self::$batch = ['seq' => $seq - 1, 'hash' => $prevHash];
                    }
                });
            } else {
                DB::table('audit_head')->where('id', 1)->update(['last_seq' => $seq, 'last_hash' => $entry->row_hash]);
            }

            return $entry;
        });
    }

    /** The head row, locked until the outermost transaction ends. */
    private static function lockHead(): object
    {
        $head = DB::table('audit_head')->where('id', 1)->lockForUpdate()->first();
        if ($head === null) {
            throw new LogicException('The audit trail has no head row (audit_head id 1). Run the migrations.');
        }

        return $head;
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
