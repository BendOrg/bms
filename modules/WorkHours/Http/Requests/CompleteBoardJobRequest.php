<?php

namespace Modules\WorkHours\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class CompleteBoardJobRequest extends FormRequest
{
    /** A photo of the finished job, here and on Record time. */
    public const PHOTO_RULES = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:5120'];

    public const PHOTO_MESSAGES = [
        'photo.mimes' => 'The photo must be an image: JPEG, PNG, WebP or HEIC.',
        'photo.max' => 'The photo must be 5 MB or smaller.',
        'photo.file' => 'The photo did not upload; try again.',
        'photo.uploaded' => 'The photo did not upload; try again.',
    ];

    /** Who may complete this job (whoever took it) is BoardJobs' to check; someone who may not use the board is refused first. */
    public function authorize(): bool
    {
        return Gate::allows('use-board');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['photo' => self::PHOTO_RULES];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::PHOTO_MESSAGES;
    }
}
