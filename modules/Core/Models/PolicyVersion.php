<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Modules\Core\Models\Concerns\RecordsAudit;

class PolicyVersion extends Model
{
    use RecordsAudit;

    public const DRAFT = 'draft';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['status', 'adopted_by', 'note', 'file_path', 'status_reason'];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $version) {
            $allowed = ['status', 'reviewed_by', 'accepted_on', 'status_reason', 'updated_at'];
            if (array_diff(array_keys($version->getDirty()), $allowed) !== []) {
                throw new LogicException('A policy version is never edited; only its status, reviewer, acceptance date and reason change.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'adopted_on' => 'date:Y-m-d',
            'accepted_on' => 'date:Y-m-d',
            'in_effect_from' => 'date:Y-m-d',
        ];
    }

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
}
