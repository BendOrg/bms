<?php

namespace Modules\Core\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Settings\PolicySettings;

/**
 * The value of one setting in one policy version, kept as text and read through PolicySettings. Written
 * once with its version and never changed: a new value means a new version.
 *
 * A line goes only into a draft, which a second person then reviews (#171). The few writers that put
 * lines into a version that is already accepted do so inside outsideDraft(), and the architecture tests
 * keep that list short: the seeders and test fixtures (made-up data), the take-over of the old dated
 * lines (values reviewed before), and AddSettingToVersions, which adds a new setting blank only.
 */
class PolicyVersionSetting extends Model
{
    use RecordsAudit;

    protected string $auditModule = 'core';

    /** Text columns that go into the trail as they are: codes, and names and notes of the organisation's own records (#166). */
    protected array $auditSafe = ['setting_key', 'value'];

    protected $guarded = [];

    private static int $outsideDraft = 0;

    /**
     * Runs $write with lines allowed into versions that are not drafts. Only for the writers named in the
     * class comment; everything else adds its values through a draft (PolicyDrafts).
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function outsideDraft(Closure $write): mixed
    {
        self::$outsideDraft++;
        try {
            return $write();
        } finally {
            self::$outsideDraft--;
        }
    }

    protected static function booted(): void
    {
        static::creating(function (self $line) {
            if (self::$outsideDraft > 0) {
                return;
            }
            $status = PolicyVersion::query()->whereKey($line->policy_version_id)->value('status');
            if ($status !== PolicyVersion::DRAFT) {
                throw new LogicException('A setting value goes only into a draft, which a second person reviews; a new value needs a new version.');
            }
        });
        static::saved(fn () => PolicySettings::forget());
        static::updating(function () {
            throw new LogicException('The settings of a policy version are written once and never changed.');
        });
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PolicyVersion::class, 'policy_version_id');
    }

    public function auditSummary(string $action): string
    {
        return Str::limit("Policy version #{$this->policy_version_id} setting {$this->setting_key} = '".AuditTrail::freeText((string) $this->value)."' ({$action}).", 255, '');
    }
}
