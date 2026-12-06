<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;

/** A correction a resident asks the Secretary to make, such as where they live. */
class ChangeRequest extends Model
{
    use RecordsAudit;

    protected $table = 'change_requests';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected function casts(): array
    {
        return [
            'done_on' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
