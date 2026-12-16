<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** The claim of a board job: the day it was finished, the total hours, a note and a photo. */
class ClaimBoardJobRequest extends FormRequest
{
    /** Who may claim this job (its taker) is BoardJobs' to check; someone who may not use the board is refused first. */
    public function authorize(): bool
    {
        return Gate::allows('use-board');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'work_date' => ['required', 'string'],
            'hours' => ['required', 'numeric'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:5120'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'work_date.required' => 'Give the date the job was finished.',
            'hours.*' => 'Give the total hours as a number, for example 2.5.',
            'note.max' => 'Keep the note to 255 characters.',
            'photo.mimes' => 'The photo must be an image: JPEG, PNG, WebP or HEIC.',
            'photo.max' => 'The photo must be 5 MB or smaller.',
            'photo.file' => 'The photo did not upload; try again.',
        ];
    }
}
