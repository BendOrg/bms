<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * A request to remove a person's data (#76). It names the person only by contact number; its audit entries
 * say "request #12", never who. Its two typed texts, the note on the settled bills and the reason it was
 * withdrawn, may say something about the person: the trail keeps them in the person's slots, and
 * Removals::finishRest() empties them on every request of the person (#165). One officer prepares it, a
 * different one confirms it; Modules\Core\Privacy\Removals carries it out.
 *
 * @property int $id
 * @property int $contact_id
 * @property string $status
 */
class RemovalRequest extends Model
{
    use RecordsAudit;

    public const ASKED = 'asked';

    public const PREPARED = 'prepared';

    public const WAITING = 'waiting';

    public const DONE = 'done';

    public const WITHDRAWN = 'withdrawn';

    /** The states a request is still open in: a person has at most one such request. */
    public const OPEN = [self::ASKED, self::PREPARED, self::WAITING];

    public const HOW = ['on_page' => 'On My details', 'email' => 'By email', 'paper' => 'On paper'];

    protected $table = 'removal_requests';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text that may be about the person: kept in their slots, so it is wiped with them. */
    protected array $auditPersonal = ['bills_note', 'withdrawal_reason'];

    /** The state and the way of asking: words from the constants above, never typed text. */
    protected array $auditSafe = ['asked_how', 'status'];

    /** Every state a request may be in. The columns are strings (#176), so the model keeps them to these. */
    public const STATUSES = [self::ASKED, self::PREPARED, self::WAITING, self::DONE, self::WITHDRAWN];

    protected static function booted(): void
    {
        static::saving(function (RemovalRequest $request) {
            if (! in_array($request->status ?? self::ASKED, self::STATUSES, true)) {
                throw new LogicException("A removal request cannot be {$request->status}.");
            }
            if (! array_key_exists((string) $request->getAttribute('asked_how'), self::HOW)) {
                throw new LogicException('A removal request is asked on My details, by email or on paper.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'asked_at' => 'datetime',
            'prepared_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'bills_settled_at' => 'datetime',
            'now_wiped_at' => 'datetime',
            'rest_wiped_at' => 'datetime',
            'roll_until' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** Where an open request stands, in words. */
    public function statusLabel(): string
    {
        return [
            self::ASKED => 'Asked, waiting to be prepared',
            self::PREPARED => 'Prepared, waiting for a different officer to confirm',
            self::WAITING => 'Confirmed, waiting for the bills or the roll keeping period',
        ][$this->status] ?? $this->status;
    }

    /** How the request was made, in words. */
    public function howLabel(): string
    {
        $how = (string) $this->getAttribute('asked_how');

        return self::HOW[$how] ?? $how;
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function auditSummary(string $action): string
    {
        return match ($action) {
            'create' => "Removal request #{$this->getKey()} was made",
            default => "Removal request #{$this->getKey()} is {$this->status}",
        };
    }

    public function withdrawalSummary(string $reason): string
    {
        return "Removal request #{$this->getKey()} was withdrawn: {$reason}";
    }
}
