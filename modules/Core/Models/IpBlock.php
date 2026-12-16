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
 * @property string $ip_address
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

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['withdrawal_reason'];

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

    public function auditSummary(string $action): string
    {
        return match ($action) {
            'create' => "Blocked {after.ip_address} until {$this->blocked_until->format('j M Y H:i')} after {$this->failures} failed log-ins.",
            default => "IP block #{$this->getKey()} {$action}.",
        };
    }

    /** A blocked address belongs to no contact: whoever tried the passwords may be anyone. */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
