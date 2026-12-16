<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\GroupFactory;

class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'groups';

    protected $guarded = [];

    protected string $auditModule = 'register';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['name', 'withdrawal_reason'];

    protected static function newFactory(): GroupFactory
    {
        return GroupFactory::new();
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<Group, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function label(): string
    {
        return $this->parent_id === null ? $this->name : $this->parent->name.' › '.$this->name;
    }
}
