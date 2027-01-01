<?php

use Modules\WorkHours\Tasks\TaskWords;

it('takes words as the same whatever the case, the spacing or the end punctuation', function () {
    expect(TaskWords::same('Weeding', '  weeding. '))->toBeTrue()
        ->and(TaskWords::same("Weeding\n the  beds", 'weeding the beds!'))->toBeTrue()
        ->and(TaskWords::same('ÉCLAIRAGE', 'éclairage'))->toBeTrue()
        ->and(TaskWords::same('Weeding', 'Weeding the beds'))->toBeFalse()
        ->and(TaskWords::same('Lot 1.5', 'Lot 15'))->toBeFalse()
        ->and(TaskWords::same(null, ''))->toBeTrue();
});

it('knows words that say nothing', function () {
    expect(TaskWords::saysNothing(null))->toBeTrue()
        ->and(TaskWords::saysNothing('  '))->toBeTrue()
        ->and(TaskWords::saysNothing('-'))->toBeTrue()
        ->and(TaskWords::saysNothing('...'))->toBeTrue()
        ->and(TaskWords::saysNothing('7'))->toBeFalse()
        ->and(TaskWords::saysNothing('Été'))->toBeFalse();
});
