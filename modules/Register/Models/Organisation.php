<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\Database\Factories\OrganisationFactory;

class Organisation extends Model
{
    /** @use HasFactory<OrganisationFactory> */
    use HasFactory, RecordsAudit;

    protected $table = 'organisations';

    protected $guarded = [];

    protected string $auditModule = 'register';

    protected static function newFactory(): OrganisationFactory
    {
        return OrganisationFactory::new();
    }

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
