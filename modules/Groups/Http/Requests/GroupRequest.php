<?php

namespace Modules\Groups\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Groups\Models\Group;

/**
 * What the group pages accept: adding a group, renaming it, moving a team, and withdrawing a group, a membership
 * or a role. Who may do it is the route's middleware or the controller's gate (#188); where a group may sit is
 * the tree's rule (GroupTree), not this one's.
 */
class GroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'groups.store' => [
                'name' => ['required', 'string', 'max:150'],
                'kind' => ['required', Rule::in(array_keys(Group::KINDS))],
                'parent_id' => ['nullable', 'integer'],
            ],
            'groups.rename' => ['name' => ['required', 'string', 'max:150']],
            'groups.move' => ['parent_id' => ['required', 'integer']],
            'groups.withdraw', 'groups.memberships.withdraw', 'groups.roles.withdraw' => ['reason' => ['required', 'string', 'max:200']],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the group a name.',
            'kind.required' => 'Say whether it is a focus group, a team or a committee.',
            'kind.in' => 'Say whether it is a focus group, a team or a committee.',
            'parent_id.required' => 'Choose where the team goes.',
            'reason.required' => 'Give a reason for withdrawing it.',
        ];
    }

    /** The reason for withdrawing, trimmed: not blank, at most 200 characters, as the register asks it of every withdrawal (#189). */
    public function reason(): string
    {
        $reason = trim((string) $this->validated('reason'));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for withdrawing it.']);
        }

        return $reason;
    }
}
