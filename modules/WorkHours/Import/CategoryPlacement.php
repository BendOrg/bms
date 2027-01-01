<?php

namespace Modules\WorkHours\Import;

use InvalidArgumentException;

/** Decides where each old work category goes in the new tree. Pure: no database. */
final class CategoryPlacement
{
    private const GROUP_LENGTH = 150;

    private const PROJECT_LENGTH = 120;

    private const TASK_LENGTH = 160;

    /** @var array<int, array{id:int,parent_id:?int,title:string}> */
    private array $byId = [];

    /** @var list<string> */
    private array $problems = [];

    /** @var array<int, list<int>> id => ancestor ids from the top level down to itself */
    private array $chains = [];

    /**
     * @param  list<array{id:int,parent_id:?int,title:string}>  $categories
     */
    public function __construct(array $categories)
    {
        foreach ($categories as $category) {
            $category['title'] = trim($category['title']);
            $this->byId[$category['id']] = $category;
        }

        foreach ($this->byId as $id => $category) {
            if ($category['title'] === '') {
                $this->problems[] = "work category {$id} has no title";
            }
            $this->walk($id);
        }
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    public function nodeFor(int $id): TaskPath
    {
        $chain = $this->chainOf($id);

        return match (true) {
            count($chain) === 1 => new TaskPath($this->group($chain[0])),
            count($chain) === 2 => new TaskPath($this->group($chain[0]), $this->group($chain[1])),
            count($chain) === 3 => new TaskPath($this->group($chain[0]), $this->group($chain[1]), $this->project($chain[2])),
            default => new TaskPath(
                $this->group($chain[0]),
                $this->group($chain[1]),
                $this->project($chain[2]),
                $this->taskName(array_slice($chain, 3)),
            ),
        };
    }

    /**
     * Where the entries of a category go: its task when the category is one, else a project, in which each
     * entry's description names the task (FinishedTasks). A group's own entries go to its project General.
     */
    public function placeFor(?int $id): TaskPath
    {
        if ($id === null) {
            return new TaskPath('Uncategorised', null, 'General');
        }

        $node = $this->nodeFor($id);

        return $node->project === null ? new TaskPath($node->focusGroup, $node->team, 'General') : $node;
    }

    /** @return list<string> each name that is cut, once */
    public function cutNames(): array
    {
        $cuts = [];
        foreach (array_keys($this->byId) as $id) {
            if ($this->chainsFor($id) === null) {
                continue;
            }
            $chain = $this->chains[$id];
            $depth = count($chain);
            $title = $this->byId[$id]['title'];

            [$full, $limit] = match (true) {
                $depth <= 2 => [$title, self::GROUP_LENGTH],
                $depth === 3 => [$title, self::PROJECT_LENGTH],
                default => [$this->joined(array_slice($chain, 3)), self::TASK_LENGTH],
            };

            if (mb_strlen($full) > $limit) {
                $cuts["work category {$id} \"{$title}\" is cut to {$limit} characters"] = true;
            }
        }

        return array_keys($cuts);
    }

    /** @return list<int>|null */
    private function chainsFor(int $id): ?array
    {
        return $this->chains[$id] ?? null;
    }

    /** @return list<int> */
    private function chainOf(int $id): array
    {
        return $this->chains[$id]
            ?? throw new InvalidArgumentException("work category {$id} cannot be placed");
    }

    private function walk(int $id): void
    {
        $chain = [];
        $seen = [];
        $current = $id;

        while (true) {
            if (isset($seen[$current])) {
                $this->problems[] = "work category {$id} is part of a cycle";

                return;
            }
            $seen[$current] = true;
            array_unshift($chain, $current);
            $parent = $this->byId[$current]['parent_id'];
            if ($parent === null) {
                break;
            }
            if (! isset($this->byId[$parent])) {
                $this->problems[] = "work category {$current} has parent {$parent}, which is not in the file";

                return;
            }
            $current = $parent;
        }

        $this->chains[$id] = $chain;
    }

    private function title(int $id): string
    {
        return $this->byId[$id]['title'];
    }

    private function group(int $id): string
    {
        return mb_substr($this->title($id), 0, self::GROUP_LENGTH);
    }

    private function project(int $id): string
    {
        return mb_substr($this->title($id), 0, self::PROJECT_LENGTH);
    }

    /** @param  list<int>  $ids */
    private function joined(array $ids): string
    {
        return implode(' / ', array_map(fn (int $id): string => $this->title($id), $ids));
    }

    /** @param  list<int>  $ids */
    private function taskName(array $ids): string
    {
        return mb_substr($this->joined($ids), 0, self::TASK_LENGTH);
    }
}
