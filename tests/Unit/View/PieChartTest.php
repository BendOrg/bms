<?php

use App\View\PieChart;

/*
 * The pie on the GM report (#415): each part's share, colour and slice, worked out before the view draws it.
 */

it('gives each part its share, a colour in fixed order and a slice that starts at twelve o\'clock', function () {
    $slices = PieChart::slices([
        ['label' => 'Land', 'value' => 30.0],
        ['label' => 'Social', 'value' => 10.0],
    ]);

    expect($slices)->toHaveCount(2)
        ->and($slices[0])->toMatchArray(['label' => 'Land', 'value' => 30.0, 'percent' => 75, 'colour' => PieChart::COLOURS[0]])
        ->and($slices[1])->toMatchArray(['label' => 'Social', 'value' => 10.0, 'percent' => 25, 'colour' => PieChart::COLOURS[1]])
        // Land runs clockwise from the top (50,5) three quarters round to the left (5,50), the long way.
        ->and($slices[0]['path'])->toBe('M50,50 L50,5 A45,45 0 1,1 5,50 Z')
        ->and($slices[1]['path'])->toBe('M50,50 L5,50 A45,45 0 0,1 50,5 Z');
});

it('draws one part alone as a whole circle', function () {
    $slices = PieChart::slices([['label' => 'Land', 'value' => 12.5], ['label' => 'Social', 'value' => 0.0]]);

    expect($slices)->toHaveCount(1)->and($slices[0])->toMatchArray(['percent' => 100, 'path' => null]);
});

it('gives each of up to eight parts a colour of its own', function (int $count) {
    $parts = array_map(fn (int $n): array => ['label' => "G{$n}", 'value' => (float) $n], range(1, $count));

    $slices = PieChart::slices($parts);

    expect(array_column($slices, 'label'))->toBe(array_reverse(array_column($parts, 'label')))
        ->and(array_column($slices, 'colour'))->toBe(array_reverse(array_slice(PieChart::COLOURS, 0, $count)));
})->with([2, 5, 8]);

it('goes round largest first, each part keeping the colour of its place in the list it came in', function () {
    $slices = PieChart::slices([['label' => 'A', 'value' => 10.0], ['label' => 'B', 'value' => 30.0], ['label' => 'C', 'value' => 20.0]]);

    expect(array_column($slices, 'label'))->toBe(['B', 'C', 'A'])
        ->and(array_column($slices, 'percent'))->toBe([50, 33, 17])
        ->and(array_column($slices, 'colour'))->toBe([PieChart::COLOURS[1], PieChart::COLOURS[2], PieChart::COLOURS[0]]);
});

it('keeps the seven largest of more than eight parts and folds the rest into Other, in grey', function () {
    $parts = array_map(fn (int $n): array => ['label' => "G{$n}", 'value' => (float) $n], range(1, 11));

    $slices = PieChart::slices($parts);

    // Other comes last however large it is; the kept parts take their colours in the order they came.
    expect(array_column($slices, 'label'))->toBe(['G11', 'G10', 'G9', 'G8', 'G7', 'G6', 'G5', 'Other'])
        ->and(end($slices))->toMatchArray(['value' => 10.0, 'colour' => PieChart::OTHER])
        ->and($slices[0]['colour'])->toBe(PieChart::COLOURS[6])
        ->and($slices[6]['colour'])->toBe(PieChart::COLOURS[0]);
});

it('draws nothing when there is nothing to share', function () {
    expect(PieChart::slices([]))->toBe([])
        ->and(PieChart::slices([['label' => 'Land', 'value' => 0.0]]))->toBe([]);
});

it('rounds the shares so they add up to 100', function () {
    $slices = PieChart::slices([['label' => 'A', 'value' => 1.0], ['label' => 'B', 'value' => 1.0], ['label' => 'C', 'value' => 1.0]]);

    expect(array_sum(array_column($slices, 'percent')))->toBe(100);
});
