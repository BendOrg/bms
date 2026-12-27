<?php

use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Tasks\PickerSteps;

/** @param array<int, string> $names by id */
function pkNamed(array $names): array
{
    return array_map(fn (int $id) => (new Project)->forceFill(['id' => $id, 'name' => $names[$id]]), array_keys($names));
}

it('numbers repeated names by id, whatever order they come in, and steers clear of names already taken', function () {
    expect(PickerSteps::names(pkNamed([9 => 'Gutters', 4 => 'Gutters', 6 => 'Roof'])))->toEqual([4 => 'Gutters', 6 => 'Roof', 9 => 'Gutters (2)'])
        ->and(PickerSteps::names(pkNamed([1 => 'Gutters', 2 => 'Gutters', 3 => 'Gutters (2)'])))->toEqual([1 => 'Gutters', 2 => 'Gutters (3)', 3 => 'Gutters (2)'])
        ->and(PickerSteps::names(pkNamed([1 => 'New one']), ['New one']))->toEqual([1 => 'New one (2)'])
        ->and(PickerSteps::names([]))->toBe([]);
});
