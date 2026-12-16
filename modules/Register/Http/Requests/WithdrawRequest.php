<?php

namespace Modules\Register\Http\Requests;

use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ConcreteValidator;

/**
 * The reason a wrong entry is withdrawn (or a log-in switched off): required, not blank, at most 200
 * characters (#189). The route has checked who may do it. Actions that must find the record first, or
 * that answer htmx with a panel, use reasonFrom() or reasonValidator(): the same rule, at their own moment.
 */
class WithdrawRequest extends FormRequest
{
    public const MESSAGE = 'Give a reason for withdrawing it.';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return self::ruleSet();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reason.required' => self::MESSAGE];
    }

    /** @return list<callable(ConcreteValidator): void> */
    public function after(): array
    {
        return [self::notBlank(self::MESSAGE)];
    }

    /** The reason given, trimmed. */
    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    /** A validator of the reason in the input, with the action's own message. */
    public static function reasonValidator(array $input, string $message = self::MESSAGE): ValidatorContract
    {
        return Validator::make($input, self::ruleSet(), ['reason.required' => $message])->after(self::notBlank($message));
    }

    /** Validates the reason in the request (throwing as a failed validation does) and returns it trimmed. */
    public static function reasonFrom(Request $request, string $message = self::MESSAGE): string
    {
        return trim((string) self::reasonValidator($request->all(), $message)->validate()['reason']);
    }

    /** @return array<string, list<string>> */
    private static function ruleSet(): array
    {
        return ['reason' => ['required', 'string', 'max:200']];
    }

    /** @return callable(ConcreteValidator): void */
    private static function notBlank(string $message): callable
    {
        return function (ConcreteValidator $validator) use ($message) {
            $reason = $validator->getData()['reason'] ?? null;
            if (! $validator->errors()->has('reason') && is_string($reason) && trim($reason) === '') {
                $validator->errors()->add('reason', $message);
            }
        };
    }
}
