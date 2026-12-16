<?php

namespace Modules\WorkHours\Board;

use Illuminate\Support\Facades\Validator;

/**
 * The rules of a job posted on the board, stated once (#207): PostBoardJobRequest checks them on
 * the form, and BoardJobs::post() for every other caller. Whether the group and project still
 * take jobs depends on the records and stays in BoardJobs.
 */
final class JobPostingRules
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'what' => ['required', 'string', 'max:160'],
            'details' => ['nullable', 'string', 'max:1000'],
            'est_hours' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:999.99'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'what.required' => 'Say what the job is.',
            'what.max' => 'Say what the job is in up to 160 characters.',
            'details.max' => 'Keep the details to 1000 characters.',
            'est_hours.*' => 'Give the estimated hours as a number more than 0, for example 2.5, or leave it empty.',
            'needed_by.date_format' => 'Give the date it is needed by, or leave it empty.',
            'needed_by.after_or_equal' => 'The date it is needed by cannot be in the past.',
        ];
    }

    /** @param  array<string, mixed>  $input */
    public static function check(array $input): void
    {
        Validator::make($input, self::rules(), self::messages())->validate();
    }
}
