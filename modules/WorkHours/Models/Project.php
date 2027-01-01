<?php

namespace Modules\WorkHours\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Database\Factories\ProjectFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * @property CarbonInterface|null $completed_at
 * @property CarbonInterface|null $withdrawn_at
 */
class Project extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_projects';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['name', 'budget_line_ref'];

    protected static function newFactory(): ProjectFactory
    {
        return ProjectFactory::new();
    }

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'completed_by');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * The tasks of the project's jobs on the job board; each has its boardJob.
     *
     * @return HasMany<Task, $this>
     */
    public function boardTasks(): HasMany
    {
        return $this->hasMany(Task::class)->where('is_board', true);
    }

    /** How many open tasks the lists say it has: its tasks and its jobs still to be done (ProjectLists, with jobs). */
    public function openCount(): int
    {
        return $this->tasks->count() + $this->boardTasks->count();
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
