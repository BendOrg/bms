<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Api\Groups;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Database\Factories\BoardJobFactory;
use Modules\WorkHours\Tasks\TaskStatus;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * @property JobState $state
 */
class BoardJob extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_board_jobs';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['claim_photo_path', 'check_note', 'details', 'withdrawal_reason'];

    /** Set while the files are wiped on a removal, so the entry says why the path went. */
    public bool $removedWithPersonalData = false;

    protected static function newFactory(): BoardJobFactory
    {
        return BoardJobFactory::new();
    }

    protected function casts(): array
    {
        return [
            'state' => JobState::class,
            'est_hours' => 'float',
            'needed_by' => 'date',
            'taken_at' => 'datetime',
            'claimed_at' => 'datetime',
            'checked_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * Jobs that can still be taken and claimed: not withdrawn, with a listed task that is not withdrawn,
     * in a project that is neither completed nor withdrawn, under a group that is not withdrawn.
     *
     * @param  Builder<static>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('withdrawn_at'))
            ->whereHas('task', fn (Builder $task) => $task->whereNull('withdrawn_at')->where('status', TaskStatus::Listed)
                ->whereHas('project', fn (Builder $project) => $project->whereNull('completed_at')->whereNull('withdrawn_at')
                    ->whereHas('group', Groups::onlyCurrent(...))));
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function taker(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'taken_by_contact_id');
    }

    public function claimEntry(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'claim_entry_id');
    }

    /** Whether the claimed hours are more than the estimate. A job with no estimate or no claim is never over. */
    public function isTaken(): bool
    {
        return $this->state === JobState::Taken;
    }

    public function isClaimed(): bool
    {
        return $this->state === JobState::Claimed;
    }

    public function isDone(): bool
    {
        return $this->state === JobState::Done;
    }

    public function overEstimate(): bool
    {
        $hours = $this->claimEntry?->hours;

        return $this->est_hours !== null && $hours !== null && $hours > $this->est_hours;
    }

    public function auditSummary(string $action): string
    {
        return $this->removedWithPersonalData ? 'Board job #'.$this->getKey().' removed with personal data' : class_basename($this).' #'.$this->getKey().' '.($action === 'create' ? 'created' : 'changed');
    }

    /** The claim photo, the check note and a reason are about the person who took the job; none before it is taken. */
    public function auditPersonOwner(): ?int
    {
        $id = $this->getAttribute('taken_by_contact_id');

        return $id === null ? null : (int) $id;
    }
}
