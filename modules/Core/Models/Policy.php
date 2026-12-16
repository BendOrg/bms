<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Concerns\RecordsAudit;

class Policy extends Model
{
    use RecordsAudit;

    public const SETTINGS = 'settings';

    public const DOCUMENT = 'document';

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['key', 'kind', 'title', 'description', 'signed_by', 'module'];

    protected $guarded = [];

    public function versions(): HasMany
    {
        return $this->hasMany(PolicyVersion::class);
    }

    public function auditSummary(string $action): string
    {
        return "Policy {$this->key} (".AuditTrail::freeText((string) $this->title).") {$action}d";
    }
}
