<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Database\Factories\TaskFactory;
use Modules\WorkHours\Tasks\TaskStatus;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * @property TaskStatus $status
 */
class Task extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_tasks';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['name', 'note', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['scope'];

    protected static function newFactory(): TaskFactory
    {
        return TaskFactory::new();
    }

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'is_board' => 'boolean',
            'approved_at' => 'datetime',
            'declined_at' => 'datetime',
            'closed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'added_by');
    }

    /** @return BelongsTo<Contact, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'closed_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function boardJob(): HasOne
    {
        return $this->hasOne(BoardJob::class);
    }

    /**
     * Tasks a resident can log hours against: listed, not withdrawn, not on
     * the board, and in a project that is neither completed nor withdrawn.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', TaskStatus::Listed)
            ->whereNull('withdrawn_at')
            ->where('is_board', false)
            ->whereHas('project', fn (Builder $project) => $project
                ->whereNull('completed_at')
                ->whereNull('withdrawn_at'));
    }

    /**
     * Board tasks whose job is still to be done: open or taken, as the job board has them. Only the person who took one
     * records hours on it, so scopeOpen() leaves them out and pages that show a group's work ask for them (#445).
     *
     * @param  Builder<static>  $query
     */
    public function scopeJobToDo(Builder $query): void
    {
        $query->where('is_board', true)
            ->whereHas('boardJob', function (Builder $job): void {
                /** @var Builder<BoardJob> $job */
                $job->live()->whereIn('state', [JobState::Open, JobState::Taken]);
            });
    }

    /**
     * What the person can record hours on: every open task, and the jobs they took from the board (#476).
     *
     * @param  Builder<static>  $query
     */
    public function scopeRecordableBy(Builder $query, Contact $person): void
    {
        $query->where(function (Builder $either) use ($person): void {
            /** @var Builder<Task> $either */
            $either->where(fn (Builder $open) => $open->scopes('open'))
                ->orWhere(fn (Builder $board) => $board->where('is_board', true)->whereHas('boardJob', function (Builder $job) use ($person): void {
                    /** @var Builder<BoardJob> $job */
                    $job->live()->where('state', JobState::Taken)->where('taken_by_contact_id', $person->id);
                }));
        });
    }

    /** Where an entry may be moved to (#417): open, in a group that is not withdrawn. One rule for the service and the picker. */
    public function scopeMoveTarget(Builder $query): void
    {
        $this->scopeOpen($query);
        $query->whereHas('project.group', Groups::onlyCurrent(...));
    }

    /** Where the task belongs, "Group › project": the first of the two lines a task is shown on (#466). */
    public function place(): string
    {
        return $this->project->group->label().' › '.$this->project->name;
    }

    /** "Group › project › task": how pages name a task. Needs the project and its group loaded to stay cheap. */
    public function path(): string
    {
        return $this->place().' › '.$this->name;
    }

    public function isDeclined(): bool
    {
        return $this->status === TaskStatus::Declined;
    }

    /** Hours on this task count when it is listed or closed and not withdrawn. */
    public function counts(): bool
    {
        return in_array($this->status, [TaskStatus::Listed, TaskStatus::Closed], true) && $this->withdrawn_at === null;
    }

    /** A decline note or a reason answers the person who added the task. */
    public function auditPersonOwner(): ?int
    {
        $id = $this->getAttribute('added_by');

        return $id === null ? null : (int) $id;
    }
}
