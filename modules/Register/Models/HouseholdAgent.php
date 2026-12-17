<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\RegisterServiceProvider;

/**
 * The managing agent of a household's tenancy from a date: an organisation contact (the agency),
 * or none for "no managing agent from this date". A newer record ends the one before it without changing
 * it; a wrong record is withdrawn with a reason, never edited or deleted.
 */
class HouseholdAgent extends Model
{
    use RecordsAudit {
        RecordsAudit::auditSummary as private defaultAuditSummary;
    }

    protected $table = 'household_agents';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the managing agent, kept in slots of theirs and wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected function casts(): array
    {
        return [
            'applies_from' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** No names: the household and the date say enough. */
    public function auditSummary(string $action): string
    {
        if ($action === 'create') {
            return 'Managing agent recorded for household #'.$this->household_id.' from '.$this->applies_from->format('j M Y');
        }

        return $this->defaultAuditSummary($action);
    }

    /** @return BelongsTo<Household, $this> */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'agent_contact_id');
    }

    /** A reason typed about the agency belongs to it, so it is wiped if the agent is ever removed (#166). */
    public function auditPersonOwner(): ?int
    {
        $id = $this->getAttributes()['agent_contact_id'] ?? null;

        return $id === null ? null : (int) $id;
    }
}
