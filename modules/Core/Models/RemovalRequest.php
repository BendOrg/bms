<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * A request to remove a person's data (#76). It names the person only by contact number and holds no
 * personal text, so it never needs wiping; its audit entries say "request #12", never who. One officer
 * prepares it, a different one confirms it; Modules\Core\Privacy\Removals carries it out.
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

    protected string $auditModule = 'core';

    protected $guarded = [];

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
