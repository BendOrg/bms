<?php

namespace Modules\WorkHours\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Database\Factories\CurrencyChoiceFactory;
use Modules\WorkHours\WorkHoursServiceProvider;

/**
 * The currency a lot owner pays their work-hour bill in, from a date: Australian dollars, or the
 * alternative currency that the policy setting wh.alt_currency_name names. It belongs to an ownership in the
 * register (lot_owner_id); the table keeps its name, and its trail entries their module, from when Register held it.
 */
class CurrencyChoice extends Model
{
    /** @use HasFactory<CurrencyChoiceFactory> */
    use HasFactory, RecordsAudit;

    public const CURRENCIES = ['dollars', 'alternative'];

    protected $table = 'currency_choices';

    protected string $auditModule = WorkHoursServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['notes', 'withdrawal_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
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
    /** The alternative currency's name today, or null when the policy setting is missing. */
    public static function alternativeName(): ?string
    {
        try {
            return trim(setting('wh.alt_currency_name', BendDate::now())) ?: null;
        } catch (MissingPolicySetting) {
            return null;
        }
    }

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

    /** The lot of the ownership the choice belongs to. */
    public function lotId(): int
    {
        return (int) app(RegisterReader::class)->ownership((int) $this->lot_owner_id, withdrawnToo: true)?->lotId;
    }

    /** The notes and reasons are about the lot owner who made the choice. */
    public function auditPersonOwner(): ?int
    {
        return app(RegisterReader::class)->ownership((int) $this->getAttribute('lot_owner_id'), withdrawnToo: true)?->contactId;
    }
}
