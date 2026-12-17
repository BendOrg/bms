<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Contact;
use Modules\Register\RegisterServiceProvider;

/** The to-do raised when someone who lived here long term moves out. */
class FinalAccount extends Model
{
    use RecordsAudit;

    protected $table = 'final_accounts';

    protected string $auditModule = RegisterServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['notes', 'withdrawal_reason'];

    protected static function booted(): void
    {
        // Who received the household's bills is stamped when the account is raised, and never changed (#191).
        static::updating(function (self $account) {
            if ($account->isDirty('recipient_contact_id')) {
                throw new LogicException('The recipient of a final account is kept as it was when the account was raised.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'raised_on' => 'date',
            'done_on' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function occupancy(): BelongsTo
    {
        return $this->belongsTo(Occupancy::class);
    }

    /** The notes and reasons are about the person whose stay the account closes. */
    /**
     * Who received the household's bills when the account was raised (#191); null for an account raised
     * before recipients were stamped, or when nobody was ticked.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'recipient_contact_id');
    }

    public function auditPersonOwner(): ?int
    {
        $id = Occupancy::query()->whereKey($this->getAttribute('occupancy_id'))->value('contact_id');

        return $id === null ? null : (int) $id;
    }
}
