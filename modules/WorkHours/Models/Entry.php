<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Values\Hours;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Database\Factories\EntryFactory;
use Modules\WorkHours\Tasks\TaskWords;
use Modules\WorkHours\WorkHoursServiceProvider;

class Entry extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_entries';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** The group its worker joined by recording it (#460): set on the entry just saved, for the page to say so. */
    public ?Group $joinedGroup = null;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['note', 'withdrawal_reason'];

    protected static function newFactory(): EntryFactory
    {
        return EntryFactory::new();
    }

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'hours' => 'float',
            'count_in_period' => 'date',
            'double_kept_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * The note as a list shows it beside the task: none when it only repeats the task's name, as on the finished
     * tasks the old BMS's descriptions became (#442). The note itself stays, for when the entry is moved.
     */
    public function noteBesideTask(): ?string
    {
        return TaskWords::same($this->note, $this->task?->getAttribute('name')) ? null : $this->note;
    }

    /** The Move pop-up's title: whose hours, how many, which day (the worker is loaded). */
    public function moveTitle(): string
    {
        return 'Move '.$this->worker->getAttribute('name')."'s ".Format::hours($this->hoursValue()).' h on '.Format::date($this->asDateTime($this->getAttribute('work_date')));
    }

    /** Where the line came from: "online", or the paper sheet it was entered from. */
    public function source(): string
    {
        return $this->paper_sheet_id === null ? 'online' : 'paper sheet '.$this->paperSheet?->getAttribute('ref');
    }

    /** The hours as Hours, for adding up exactly (#206); the DECIMAL(5,2) column keeps two decimals. */
    public function hoursValue(): Hours
    {
        return Hours::fromFloat((float) $this->hours);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'worker_contact_id');
    }

    public function creditTo(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'credit_contact_id');
    }

    public function paperSheet(): BelongsTo
    {
        return $this->belongsTo(PaperSheet::class);
    }

    /** @return HasMany<EntryQuestion, $this> what officers asked about the entry as a possible double (#452) */
    public function questions(): HasMany
    {
        return $this->hasMany(EntryQuestion::class);
    }

    /** An entry's note and reasons are about the person who worked, else the person credited. */
    public function auditPersonOwner(): ?int
    {
        $id = $this->getAttribute('worker_contact_id') ?? $this->getAttribute('credit_contact_id');

        return $id === null ? null : (int) $id;
    }
}
