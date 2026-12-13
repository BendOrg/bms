<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * An address kept off the log-in and password pages until blocked_until, after too many failed
 * log-ins from it. Lifting a block early withdraws it.
 *
 * @property int $id
 * @property string|null $ip_address
 * @property int $failures
 * @property Carbon $blocked_until
 * @property Carbon|null $withdrawn_at
 * @property string|null $withdrawal_reason
 */
class IpBlock extends Model
{
    use RecordsAudit;

    protected $table = 'ip_blocks';

    protected $guarded = [];

    protected string $auditModule = 'core';

    /** @var list<string> */
    protected array $auditPersonal = ['ip_address'];

    protected function casts(): array
    {
        return [
            'failures' => 'integer',
            'blocked_until' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** Blocks in force now: not lifted and not yet run out. */
    public function scopeInForce(Builder $query): void
    {
        $query->whereNull('withdrawn_at')->where('blocked_until', '>', now());
    }

    /** Set while forgetAddress() saves, naming why. */
    private ?string $forgetting = null;

    /**
     * Removes the address from the block, for a person whose data is removed: the one change a block takes
     * besides being lifted. $why names only the removal request.
     */
    public function forgetAddress(string $why): void
    {
        if ($this->ip_address === null) {
            return;
        }
        $this->forgetting = $why;
        try {
            $this->ip_address = null;
            $this->save();
        } finally {
            $this->forgetting = null;
        }
    }

    public function auditSummary(string $action): string
    {
        if ($this->forgetting !== null) {
            return "IP block #{$this->getKey()}: its address was removed for {$this->forgetting}.";
        }

        return match ($action) {
            'create' => "Blocked {after.ip_address} until {$this->blocked_until->format('j M Y H:i')} after {$this->failures} failed log-ins.",
            default => "IP block #{$this->getKey()} {$action}.",
        };
    }
}
