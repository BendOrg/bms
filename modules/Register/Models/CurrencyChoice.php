<?php

namespace Modules\Register\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Register\Database\Factories\CurrencyChoiceFactory;

/**
 * The currency a lot owner pays their work-hour bill in, from a date: Australian dollars, or the
 * alternative currency that the policy setting wh.alt_currency_name names.
 */
class CurrencyChoice extends Model
{
    /** @use HasFactory<CurrencyChoiceFactory> */
    use HasFactory, RecordsAudit;

    public const CURRENCIES = ['dollars', 'alternative'];

    protected $table = 'currency_choices';

    protected $guarded = [];

    protected string $auditModule = 'register';

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['notes', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['currency'];

    protected static function newFactory(): CurrencyChoiceFactory
    {
        return CurrencyChoiceFactory::new();
    }

    /** The owner's choice in force on the day: the latest not withdrawn that starts on or before it. */
    public static function inForce(int $lotOwnerId, string $day): ?self
    {
        return self::current()->where('lot_owner_id', $lotOwnerId)->where('effective_from', '<=', $day)
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    /** The currency's name for people: "Dollars", or the alternative's name from the policy setting. */
    public static function label(string $currency, ?string $alternativeName): string
    {
        return $currency === 'dollars' ? 'Dollars' : ($alternativeName ?? 'the alternative currency');
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LotOwner, $this> */
    public function lotOwner(): BelongsTo
    {
        return $this->belongsTo(LotOwner::class);
    }

    /** The notes and reasons are about the lot owner who made the choice. */
    public function auditPersonOwner(): ?int
    {
        $id = LotOwner::query()->whereKey($this->getAttribute('lot_owner_id'))->value('contact_id');

        return $id === null ? null : (int) $id;
    }
}
