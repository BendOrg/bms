<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Board\JobPostingRules;

/** A job posted on the board: where it is for ("group:<id>" or "project:<id>") and the JobPostingRules. */
class PostBoardJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('use-board');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['where' => ['required', 'string']] + JobPostingRules::rules();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['where.required' => 'Pick the group the job is for.'] + JobPostingRules::messages();
    }
}
