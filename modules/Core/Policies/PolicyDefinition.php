<?php

namespace Modules\Core\Policies;

use Closure;
use InvalidArgumentException;

/**
 * A settings policy declared in code by Core or a module. What was decided
 * (title, description, versions) lives in the database.
 *
 * $draftCheck is fn (array $values, string $inEffectFrom, ?PolicyVersion $inForce, bool $isFirst): ?string,
 * returning an error message or null.
 */
/**
 * `$draftCheck` checks a whole draft of a settings policy:
 * `fn (array $values, string $inEffectFrom, ?PolicyVersion $inForce, bool $isFirst, ?PolicyVersion $next): ?string`
 * where `$inForce` is the accepted version in force on the draft's date and `$next` the accepted version
 * with the earliest start after it. It returns a message, or null when the draft passes.
 */
final class PolicyDefinition
{
    public const SIGNED_BY = ['nobody', 'everyone', 'invoice_recipients'];

    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $title,
        public readonly string $signedBy = 'nobody',
        public readonly ?Closure $draftCheck = null,
    ) {
        if (strlen($key) > 60 || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key)) {
            throw new InvalidArgumentException("Policy key '{$key}' must be lower-case words joined by hyphens, up to 60 characters.");
        }
        if (str_starts_with($key, 'doc-')) {
            throw new InvalidArgumentException("Policy key '{$key}' starts with doc-, which is kept for document policies.");
        }
        if (! in_array($signedBy, self::SIGNED_BY, true)) {
            throw new InvalidArgumentException("Policy '{$key}' has unknown signed_by '{$signedBy}'.");
        }
    }
}
