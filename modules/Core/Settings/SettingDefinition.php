<?php

namespace Modules\Core\Settings;

use Closure;
use InvalidArgumentException;

/**
 * Describes a policy setting. It holds no value: each version of the setting's policy holds one
 * (policy_version_settings), and PolicySettings reads the one in force on a date.
 */
final class SettingDefinition
{
    public const KINDS = ['number', 'money', 'yesno', 'choice', 'text', 'months'];

    /**
     * @param  list<string>  $choices
     * @param  (Closure(string, string): ?string)|null  $check  given the value and the start date; returns an error message, or null when fine
     */
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $label,
        public readonly string $kind,
        public readonly array $choices = [],
        public readonly string $help = '',
        public readonly ?Closure $check = null,
        public readonly string $policy = '',
    ) {
        if ($policy === '') {
            throw new InvalidArgumentException("Setting '{$key}' must name the policy it belongs to.");
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Setting '{$key}' has unknown kind '{$kind}'.");
        }
        if ($kind === 'choice' && $choices === []) {
            throw new InvalidArgumentException("Setting '{$key}' is a choice and needs its choices.");
        }
        if (strlen($key) > 60) {
            throw new InvalidArgumentException("Setting key '{$key}' is longer than 60 characters.");
        }
    }
}
