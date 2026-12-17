<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Core\CoreServiceProvider;
use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Settings\PolicySettings;

/**
 * One version of a policy, with its dates (adopted, accepted, in effect from), the decision behind it and,
 * for a settings policy, a value for every setting (PolicyVersionSetting). Its content is never edited;
 * only the status, the reviewer, the acceptance date and the reason change, through PolicyDrafts:
 *
 * - DRAFT: entered by someone who may draft. It changes nothing yet.
 * - ACCEPTED: accepted by a second person who may review, never the author. Its values are in force from
 *   in_effect_from until a later accepted version starts. Only a policy's first version may start in
 *   the past.
 * - REJECTED: turned down by a reviewer, with a reason. Final.
 * - WITHDRAWN: a draft withdrawn by its author, or an accepted version withdrawn before it took effect,
 *   with a reason. Final. A version already in effect can no longer be withdrawn.
 *
 * So the only ways out of DRAFT are ACCEPTED, REJECTED and WITHDRAWN, and the only way out of ACCEPTED is
 * WITHDRAWN, before the start date. inForce() picks the accepted version that applies on a date.
 *
 * @property-read Carbon $adopted_on
 * @property-read Carbon|null $accepted_on
 * @property-read Carbon $in_effect_from
 * @property-write \DateTimeInterface|string $adopted_on
 * @property-write \DateTimeInterface|string|null $accepted_on
 * @property-write \DateTimeInterface|string $in_effect_from
 */
class PolicyVersion extends Model
{
    use AuditsChanges;

    public const DRAFT = 'draft';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    /** The only moves of status there are (#177); PolicyDrafts adds who may make them and when. */
    public const MOVES = [
        self::DRAFT => [self::ACCEPTED, self::REJECTED, self::WITHDRAWN],
        self::ACCEPTED => [self::WITHDRAWN],
        self::REJECTED => [],
        self::WITHDRAWN => [],
    ];

    protected string $auditModule = CoreServiceProvider::KEY;

    /** Typed text, kept in slots of nobody (auditPersonOwner() is null), never hashed in clear (#165, #166). */
    protected array $auditPersonal = ['adopted_by', 'note', 'status_reason'];

    /** Text columns that go into the trail as they are: codes and names of things, each reviewed in AuditColumnsDeclaredTest (#166). */
    protected array $auditSafe = ['status', 'file_path'];

    protected static function booted(): void
    {
        // A new version or a change of status changes what is in force.
        static::saved(fn () => PolicySettings::forget());
        static::updating(function (self $version) {
            $allowed = ['status', 'reviewed_by', 'accepted_on', 'status_reason', 'updated_at'];
            if (array_diff(array_keys($version->getDirty()), $allowed) !== []) {
                throw new LogicException('A policy version is never edited; only its status, reviewer, acceptance date and reason change.');
            }
            // Those change only with the status, and the status only along MOVES.
            $from = (string) $version->getOriginal('status');
            if (! $version->isDirty('status')) {
                throw new LogicException("A {$from} policy version changes only with its status.");
            }
            if (! in_array($version->status, self::MOVES[$from] ?? [], true)) {
                throw new LogicException("A {$from} policy version cannot become {$version->status}.");
            }
        });
    }

    protected function casts(): array
    {
        return [
            'adopted_on' => 'date:Y-m-d',
            'accepted_on' => 'date:Y-m-d',
            'in_effect_from' => 'date:Y-m-d',
            // Whole numbers whatever the driver returns, so "is this the author" never fails open (#177).
            'policy_id' => 'integer',
            'number' => 'integer',
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Policy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(PolicyVersionSetting::class);
    }

    public static function inForce(Policy $policy, string $ymd): ?self
    {
        return static::query()
            ->where('policy_id', $policy->id)
            ->where('status', self::ACCEPTED)
            ->where('in_effect_from', '<=', $ymd)
            ->orderByDesc('in_effect_from')
            ->orderByDesc('id')
            ->first();
    }

    /** @return array<string, string> */
    public function values(): array
    {
        return $this->settings()->pluck('value', 'setting_key')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    public function auditSummary(string $action): string
    {
        $key = $this->policy?->key ?? "#{$this->policy_id}";

        return "Policy {$key} version {$this->number} ({$this->status}), {$action}d";
    }

    /** The record belongs to no person: its typed text goes into slots with no owner (#165). */
    public function auditPersonOwner(): ?int
    {
        return null;
    }
}
