<?php

namespace Modules\Core\Settings;

use Illuminate\Validation\Rule;

/**
 * What a value of each kind of setting must look like, shared by every place a value is entered.
 */
final class SettingValueRules
{
    /** The kinds whose value may be left blank. */
    public const BLANK_KINDS = ['number', 'money', 'text', 'months'];

    public static function blankAllowed(SettingDefinition $definition): bool
    {
        return in_array($definition->kind, self::BLANK_KINDS, true);
    }

    public static function rules(SettingDefinition $definition): array
    {
        $empty = ['nullable', 'string', 'max:255'];

        return match ($definition->kind) {
            'number' => [...$empty, 'numeric'],
            'money' => [...$empty, 'regex:/^\d+(\.\d{1,2})?$/'],
            'yesno' => ['required', Rule::in(['yes', 'no'])],
            'choice' => ['required', Rule::in($definition->choices)],
            'months' => [...$empty, function ($attribute, $value, $fail) {
                $seen = [];
                foreach (explode(',', (string) $value) as $part) {
                    $part = trim($part);
                    if (in_array((int) $part, $seen, true)) {
                        $fail('Each month may appear only once.');

                        return;
                    }
                    $seen[] = (int) $part;
                    if (! ctype_digit($part) || (int) $part < 1 || (int) $part > 12) {
                        $fail('Give months as numbers from 1 to 12, separated by commas.');

                        return;
                    }
                }
            }],
            default => $empty,
        };
    }

    public static function normalise(SettingDefinition $definition, string $value): string
    {
        $value = trim($value);

        return $definition->kind === 'months' ? preg_replace('/\s+/', '', $value) : $value;
    }
}
