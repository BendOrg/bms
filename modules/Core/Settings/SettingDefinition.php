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
     * @param  float|int|null  $min  for a number or money: the smallest value a draft may give (a number is never negative unless this is)
     * @param  float|int|null  $max  for a number or money: the largest value a draft may give
     * @param  string  $blank  for a kind that may be left blank: what blank means, shown beside an empty value ("no limit", "none")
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
        public readonly float|int|null $min = null,
        public readonly float|int|null $max = null,
        public readonly string $blank = '',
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
        if (($min !== null || $max !== null) && ! in_array($kind, ['number', 'money'], true)) {
            throw new InvalidArgumentException("Setting '{$key}' is a {$kind}; only a number or money has bounds.");
        }
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("Setting '{$key}' has its smallest value above its largest.");
        }
        if ($blank !== '' && ! in_array($kind, SettingValueRules::BLANK_KINDS, true)) {
            throw new InvalidArgumentException("Setting '{$key}' is a {$kind}, which is never blank.");
        }
        if (strlen($key) > 60) {
            throw new InvalidArgumentException("Setting key '{$key}' is longer than 60 characters.");
        }
    }
}
