<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Concerns\RecordsAudit;

/**
 * The value of one setting in one policy version, kept as text and read through PolicySettings. Written
 * once with its version and never changed: a new value means a new version.
 */
class PolicyVersionSetting extends Model
{
    use RecordsAudit;

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['setting_key', 'value'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('The settings of a policy version are written once and never changed.');
        });
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }

    public function auditSummary(string $action): string
    {
        return Str::limit("Policy version #{$this->policy_version_id} setting {$this->setting_key} = '".AuditTrail::freeText((string) $this->value)."' ({$action}).", 255, '');
    }
}
