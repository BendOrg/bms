<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\TwoStep\Authenticator;

/**
 * A contact's two-step log-in: the encrypted authenticator secret. Never edited, except last_used_step
 * (which stops a code being used twice); withdrawn with a reason instead.
 */
class TwoStepLogin extends Model
{
    use RecordsAudit;

    protected $table = 'two_step_logins';

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text about the person auditPersonOwner() names: kept in their slots, wiped with them (#166). */
    protected array $auditPersonal = ['withdrawal_reason'];

    protected array $auditHidden = ['secret', 'last_used_step'];

    protected $hidden = ['secret'];

    protected static function booted(): void
    {
        static::updating(function (self $row) {
            $dirty = array_keys($row->getDirty());
            $withdrawal = ['withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'updated_at'];
            $step = ['last_used_step', 'updated_at'];
            $ok = $row->withdrawing ? array_diff($dirty, $withdrawal) === [] : array_diff($dirty, $step) === [];
            if (! $ok) {
                throw new LogicException('A two-step log-in is never edited; withdraw it instead.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'confirmed_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public static function currentFor(Contact $contact): ?self
    {
        return static::query()->current()->where('contact_id', $contact->getKey())->latest('id')->first();
    }

    /**
     * Which of these contacts use two-step log-in now (have a current record), in one query, for lists.
     *
     * @param  iterable<int>  $contactIds
     * @return list<int>
     */
    public static function contactIdsWithCurrent(iterable $contactIds): array
    {
        $ids = collect($contactIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        return static::query()->current()->whereIn('contact_id', $ids)->distinct()->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function everHad(Contact $contact): bool
    {
        return static::query()->where('contact_id', $contact->getKey())->exists();
    }

    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(TwoStepRecoveryCode::class, 'two_step_login_id')->current();
    }

    public function codesLeft(): int
    {
        return $this->recoveryCodes()->whereNull('used_at')->count();
    }

    public function useStep(int $step): void
    {
        $this->last_used_step = $step;
        $this->save();
    }

    /**
     * Accepts an authenticator code once. The row is locked and its step re-read first, so two requests with
     * the same code cannot both pass.
     */
    public function acceptCode(string $code): bool
    {
        return DB::transaction(function () use ($code) {
            $row = static::query()->whereKey($this->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $step = app(Authenticator::class)->acceptedStep($row->secret, $code, $row->last_used_step);
            if ($step === null) {
                return false;
            }
            $row->useStep($step);
            $this->last_used_step = $step;
            $this->syncOriginalAttribute('last_used_step');

            return true;
        });
    }

    /** Withdraws the login and all its current recovery codes together. */
    public function withdrawWithCodes(string $reason): void
    {
        DB::transaction(function () use ($reason) {
            foreach ($this->recoveryCodes()->get() as $code) {
                $code->withdraw($reason);
            }
            $this->withdraw($reason);
        });
    }

    public function auditSummary(string $action): string
    {
        return "{contact:{$this->contact_id}} set up two-step log-in.";
    }

    public function withdrawalSummary(string $reason): string
    {
        return "Two-step log-in of {contact:{$this->contact_id}} was withdrawn: {$reason}";
    }
}
