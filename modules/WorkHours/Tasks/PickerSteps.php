<?php

namespace Modules\WorkHours\Tasks;

use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;

/**
 * The step names of a choice in a step picker (#417, resources/ts/picker.ts): the committee or focus group, then
 * "On the group itself" or the team, then whatever follows (a project, or "Project › Task"), as the JSON an
 * option's data-steps holds.
 */
final class PickerSteps
{
    public const OWN = 'On the group itself';

    /**
     * Each project's or task's name as a step shows it, by its id. The picker tells choices apart by name only, so
     * a repeated name gets a number, the oldest keeping the plain one: "Gutters", "Gutters (2)".
     *
     * @param  iterable<Project|Task>  $items
     * @param  list<string>  $taken  names the same step also shows
     * @return array<int, string>
     */
    public static function names(iterable $items, array $taken = []): array
    {
        $plain = [];
        foreach ($items as $item) {
            $plain[$item->id] = $item->name;
        }
        ksort($plain);

        $names = [];
        foreach ($plain as $id => $name) {
            $shown = $name;
            for ($n = 2; in_array($shown, $taken, true) || ($shown !== $name && in_array($shown, $plain, true)); $n++) {
                $shown = "{$name} ({$n})";
            }
            $taken[] = $names[$id] = $shown;
        }

        return $names;
    }

    /** @return list<string> */
    public static function list(Group $group, string ...$rest): array
    {
        $head = $group->kind === 'team' && $group->parent !== null ? $group->parent : $group;

        return [$head->name, $group->is($head) ? self::OWN : $group->name, ...array_values($rest)];
    }

    public static function of(Group $group, string ...$rest): string
    {
        return self::json(self::list($group, ...$rest));
    }

    /**
     * Choices the script adds to the real select, for a page with the script only (data-picker-extra).
     *
     * @param  list<array{value: string, steps: list<string>}>  $choices
     */
    public static function extra(array $choices): string
    {
        return self::json($choices);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
