<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Concerns\NeverDeleted;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Database\Factories\PaperSheetFactory;

class PaperSheet extends Model
{
    use HasFactory, NeverDeleted, RecordsAudit;

    protected $table = 'wh_paper_sheets';

    protected $guarded = [];

    protected string $auditModule = 'workhours';

    /** Set while the files are wiped on a removal, so the entry says why the path went. */
    public bool $removedWithPersonalData = false;

    protected static function newFactory(): PaperSheetFactory
    {
        return PaperSheetFactory::new();
    }

    protected function casts(): array
    {
        return [
            'received_date' => 'date',
            'hours_on_sheet' => 'float',
            'checked_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function auditSummary(string $action): string
    {
        return $this->removedWithPersonalData ? 'Paper sheet #'.$this->getKey().' removed with personal data' : class_basename($this).' #'.$this->getKey().' '.($action === 'create' ? 'created' : 'changed');
    }
}
