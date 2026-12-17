<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Policies\PolicyDefinition;

/**
 * A policy of the organisation, such as the BMS Application Policy. A settings policy (SETTINGS) holds the
 * rule values BMS reads, declared by modules in the PolicyRegistry; a document policy (DOCUMENT) holds an
 * adopted PDF that people sign, such as the Electricity Agreement. What a policy says lives in its versions.
 */
class Policy extends Model
{
    use AuditsChanges;

    public const SETTINGS = 'settings';

    public const DOCUMENT = 'document';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['key', 'kind', 'title', 'description', 'signed_by', 'module'];

    /** What PolicyRegistry and the Electricity Agreement create a policy with. */
    protected $fillable = ['key', 'kind', 'title', 'description', 'signed_by', 'module'];

    public function versions(): HasMany
    {
        return $this->hasMany(PolicyVersion::class);
    }

    /** Who signs it, in words for "Signed by ...", or null when nobody does. */
    public function signedByPhrase(): ?string
    {
        return PolicyDefinition::SIGNED_BY_PHRASES[$this->signed_by] ?? null;
    }

    public function auditSummary(string $action): string
    {
        return "Policy {$this->key} (".AuditTrail::freeText((string) $this->title).") {$action}d";
    }
}
