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
        // Written plainly: digits and a decimal point, no exponent or hex (#172). A sign only where the
        // definition allows a value below zero. No 'numeric' rule: beside it, max:255 would cap the value.
        $sign = $definition->min !== null && $definition->min < 0 ? '-?' : '';
        $bounds = function ($attribute, $value, $fail) use ($definition) {
            if (! is_numeric($value)) {
                return;
            }
            if ($definition->min !== null && (float) $value < $definition->min) {
                $fail("The :attribute must be at least {$definition->min}.");
            } elseif ($definition->max !== null && (float) $value > $definition->max) {
                $fail("The :attribute must be at most {$definition->max}.");
            }
        };

        return match ($definition->kind) {
            'number' => [...$empty, 'regex:/^\s*'.$sign.'\d+(\.\d+)?\s*$/', $bounds],
            'money' => [...$empty, 'regex:/^\d+(\.\d{1,2})?$/', $bounds],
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
