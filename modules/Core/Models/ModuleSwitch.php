<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\AuditsChanges;

/**
 * One switch of a module, on or off, with the reason. Rows are only added: the next switch
 * supersedes the last, and the highest id for a module decides its state (#75).
 */
class ModuleSwitch extends Model
{
    use AuditsChanges;

    protected $table = 'module_switches';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['note'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['module', 'state'];

    /** The module's name for the audit summary; set by the registry when it makes the row. */
    public ?string $moduleName = null;

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Module switches are never edited; switch the module again.');
        });
    }

    public function auditSummary(string $action): string
    {
        // The note is typed text: the summary shows the slot the created hook fills, never the note itself (#166).
        $note = $action === 'create' && (string) $this->note !== '' ? ': {after.note}' : '';

        return AuditTrail::freeText(($this->moduleName ?? $this->module).' switched '.$this->state).$note;
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
