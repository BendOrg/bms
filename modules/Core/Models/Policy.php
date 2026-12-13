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
