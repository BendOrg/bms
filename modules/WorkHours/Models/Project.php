<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Models\Group;
use Modules\WorkHours\Database\Factories\ProjectFactory;

class Project extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_projects';

    protected $guarded = [];

    protected string $auditModule = 'workhours';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['name', 'budget_line_ref', 'withdrawal_reason'];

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

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
