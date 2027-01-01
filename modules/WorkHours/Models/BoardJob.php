<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\WorkHours\Board\JobState;
use Modules\WorkHours\Database\Factories\BoardJobFactory;
use Modules\WorkHours\Tasks\TaskStatus;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * @property JobState $state
 * @property ?Carbon $finished_on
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
            'finished_on' => 'date',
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

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function taker(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'taken_by_contact_id');
    }

    public function isTaken(): bool
    {
        return $this->state === JobState::Taken;
    }

    /** Completed by the person who took it: nobody checks it (#462). A job claimed before #476 is done too. */
    public function isDone(): bool
    {
        return in_array($this->state, [JobState::Done, JobState::Claimed], true);
    }

    /** The hours recorded on the job so far, whoever had it: needs its task read with BoardLists::withHours(). */
    public function hoursDone(): Hours
    {
        return Hours::fromFloat((float) $this->task->getAttribute('hours_done'));
    }

    /** Whether more hours are recorded than estimated. A job with no estimate is never over. */
    public function overEstimate(): bool
    {
        return $this->est_hours !== null && $this->hoursDone()->greaterThan(Hours::fromFloat($this->est_hours));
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
