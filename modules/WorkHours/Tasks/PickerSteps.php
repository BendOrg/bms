<?php

namespace Modules\WorkHours\Tasks;

use Modules\Groups\Models\Group;

/**
 * The step names of a choice in a step picker (#417, resources/ts/picker.ts): the committee or focus group, then
 * "On the group itself" or the team, then whatever follows (a project, or "Project › Task"), as the JSON an
 * option's data-steps holds.
 */
final class PickerSteps
{
    public const OWN = 'On the group itself';

    public static function of(Group $group, string ...$rest): string
    {
        $head = $group->kind === 'team' && $group->parent !== null ? $group->parent : $group;

        return json_encode([$head->name, $group->is($head) ? self::OWN : $group->name, ...$rest], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** A choice that stands on its own in the first step, such as "Something not on the list". */
    public static function alone(string $name): string
    {
        return json_encode([$name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
