<?php

use Modules\WorkHours\Import\CategoryPlacement;
use Modules\WorkHours\Import\TaskPath;

function placementTree(): CategoryPlacement
{
    return new CategoryPlacement([
        ['id' => 1, 'parent_id' => null, 'title' => ' Garden '],
        ['id' => 2, 'parent_id' => 1, 'title' => 'Orchard'],
        ['id' => 3, 'parent_id' => 2, 'title' => 'Pruning'],
        ['id' => 4, 'parent_id' => 3, 'title' => 'Winter'],
        ['id' => 5, 'parent_id' => 4, 'title' => 'Apples'],
    ]);
}

it('maps depth one to four', function () {
    $p = placementTree();

    expect($p->problems())->toBe([])
        ->and($p->nodeFor(1))->toEqual(new TaskPath('Garden'))
        ->and($p->nodeFor(2))->toEqual(new TaskPath('Garden', 'Orchard'))
        ->and($p->nodeFor(3))->toEqual(new TaskPath('Garden', 'Orchard', 'Pruning'))
        ->and($p->nodeFor(4))->toEqual(new TaskPath('Garden', 'Orchard', 'Pruning', 'Winter'));
});

it('joins deeper titles into one task name', function () {
    expect(placementTree()->nodeFor(5))->toEqual(new TaskPath('Garden', 'Orchard', 'Pruning', 'Winter / Apples'));
});

it('sends entries on a focus group or team to General / General', function () {
    $p = placementTree();

    expect($p->taskFor(1))->toEqual(new TaskPath('Garden', 'Garden', 'General', 'General'))
        ->and($p->taskFor(2))->toEqual(new TaskPath('Garden', 'Orchard', 'General', 'General'));
});

it('sends entries on a project to its General task', function () {
    expect(placementTree()->taskFor(3))->toEqual(new TaskPath('Garden', 'Orchard', 'Pruning', 'General'))
        ->and(placementTree()->taskFor(5))->toEqual(new TaskPath('Garden', 'Orchard', 'Pruning', 'Winter / Apples'));
});

it('sends entries without a category to Old BMS / Uncategorised / General', function () {
    expect(placementTree()->taskFor(null))->toEqual(new TaskPath('Old BMS', null, 'Uncategorised', 'General'));
});

it('reports a missing parent, a cycle and an empty title', function () {
    $p = new CategoryPlacement([
        ['id' => 1, 'parent_id' => 99, 'title' => 'Lost'],
        ['id' => 2, 'parent_id' => 3, 'title' => 'A'],
        ['id' => 3, 'parent_id' => 2, 'title' => 'B'],
        ['id' => 4, 'parent_id' => null, 'title' => '  '],
    ]);

    $text = implode("\n", $p->problems());
    expect($text)->toContain('parent 99')
        ->and($text)->toContain('cycle')
        ->and($text)->toContain('work category 4 has no title');
    expect(fn () => $p->nodeFor(1))->toThrow(InvalidArgumentException::class);
});

it('cuts and lists names longer than their column', function () {
    $long = str_repeat('é', 200);
    $p = new CategoryPlacement([
        ['id' => 1, 'parent_id' => null, 'title' => $long],
        ['id' => 2, 'parent_id' => 1, 'title' => 'Team'],
        ['id' => 3, 'parent_id' => 2, 'title' => $long],
        ['id' => 4, 'parent_id' => 3, 'title' => $long],
    ]);

    expect($p->nodeFor(1)->focusGroup)->toBe(str_repeat('é', 150))
        ->and($p->nodeFor(3)->project)->toBe(str_repeat('é', 120))
        ->and($p->nodeFor(4)->task)->toBe(str_repeat('é', 160));

    $cuts = $p->cutNames();
    expect($cuts)->toHaveCount(3)
        ->and($cuts[0])->toContain('work category 1')->toContain($long);
});

it('gives every path its own key', function () {
    $a = new TaskPath('a/b', 'c');
    $b = new TaskPath('a', 'b/c');
    expect($a->key())->not->toBe($b->key())
        ->and((new TaskPath('a', null, 'b'))->key())->not->toBe((new TaskPath('a', 'b'))->key());
});
