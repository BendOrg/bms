<?php

namespace Modules\WorkHours\Reports;

use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Obligations\Period;

/**
 * Hours that count in a period, added up per group and by Bend's tree as it stands on the day the report runs:
 * a focus group's total is its own hours plus its teams', the committee's the sum of its teams'. It names no person.
 */
final class HoursByGroup
{
    /**
     * @return list<array{group: string, name: string, team: bool, depth: int, own: Hours, total: Hours}> in tree order;
     *                                                                                                    a group appears when it or one of its teams has hours
     */
    public static function for(Period $p): array
    {
        /** @var array<int, Group> $groups */
        $groups = [];
        /** @var array<int, Hours> $own */
        $own = [];
        /** @var array<int, Hours> $total */
        $total = [];

        $entries = PeriodEntries::query($p)->with('task.project.group.parent.parent')->get();
        foreach ($entries as $entry) {
            if ($entry->task === null || ! $entry->task->counts()) {
                continue;
            }
            $group = $entry->task->project->group;
            $hours = $entry->hoursValue();
            $groups[$group->id] = $group;
            $own[$group->id] = ($own[$group->id] ?? Hours::zero())->plus($hours);
            $total[$group->id] = ($total[$group->id] ?? Hours::zero())->plus($hours);
            if ($group->kind === 'team' && $group->parent !== null) {
                $groups[$group->parent->id] = $group->parent;
                $total[$group->parent->id] = ($total[$group->parent->id] ?? Hours::zero())->plus($hours);
            }
        }

        $rows = [];
        foreach (Groups::inTreeOrder($groups) as $group) {
            $depth = 0;
            for ($up = $group->parent; $up !== null; $up = $up->parent) {
                $depth++;
            }
            $rows[] = [
                'group' => $group->label(),
                'name' => $group->name,
                'team' => $group->kind === 'team',
                'depth' => $depth,
                'own' => $own[$group->id] ?? Hours::zero(),
                'total' => $total[$group->id],
            ];
        }

        return $rows;
    }

    /**
     * The rows as the screen shows them (#415): each committee or focus group heads a block, and the teams that
     * follow it in tree order sit in that block. The blocks go most hours first, tree order between equals, and
     * so does each block's breakdown: its teams and the hours on the group itself (`own` true), when there are any.
     *
     * @param  list<array{group: string, name: string, team: bool, depth: int, own: Hours, total: Hours}>  $rows
     * @return list<array{head: array{group: string, name: string, team: bool, depth: int, own: Hours, total: Hours}, teams: list<array{group: string, name: string, team: bool, depth: int, own: Hours, total: Hours}>, parts: list<array{name: string, hours: Hours, own: bool}>}>
     */
    public static function blocks(array $rows): array
    {
        $blocks = [];
        foreach ($rows as $row) {
            if ($row['team'] && $blocks !== []) {
                $blocks[array_key_last($blocks)]['teams'][] = $row;
            } else {
                $blocks[] = ['head' => $row, 'teams' => []];
            }
        }

        foreach ($blocks as $i => $block) {
            $parts = $block['teams'] === [] || ! $block['head']['own']->isPositive() ? [] : [['name' => 'On the group itself', 'hours' => $block['head']['own'], 'own' => true]];
            foreach ($block['teams'] as $team) {
                $parts[] = ['name' => $team['name'], 'hours' => $team['total'], 'own' => false];
            }
            $blocks[$i]['parts'] = self::mostFirst($parts, fn (array $part): int => $part['hours']->hundredths);
        }

        return self::mostFirst($blocks, fn (array $block): int => $block['head']['total']->hundredths);
    }

    /**
     * The items, most hours first, keeping their order between equals.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): int  $hundredths
     * @return list<T>
     */
    private static function mostFirst(array $items, callable $hundredths): array
    {
        $order = array_keys($items);
        usort($order, fn (int $a, int $b): int => [$hundredths($items[$b]), $a] <=> [$hundredths($items[$a]), $b]);

        return array_map(fn (int $i) => $items[$i], $order);
    }
}
