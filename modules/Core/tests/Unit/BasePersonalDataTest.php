<?php

use Modules\Core\Models\Contact;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\ContactReference;

it('answers nothing here for every question a module does not override', function () {
    $d = new class extends BasePersonalData
    {
        public function module(): string
        {
            return 'example';
        }

        public function references(): array
        {
            return [new ContactReference('example_rows', 'contact_id', ContactReference::KEPT)];
        }
    };
    $c = new Contact;
    $d->endOnRemoval($c, 'Removal request #1');

    expect($d->module())->toBe('example')
        ->and($d->references())->toHaveCount(1)
        ->and($d->blockers($c))->toBe([])
        ->and($d->wipeFiles($c))->toBe(0)
        ->and($d->isOnRoll($c))->toBeFalse()
        ->and($d->leftRollOn($c))->toBeNull()
        ->and($d->hadBills($c))->toBeFalse()
        ->and($d->billsStillOpen($c))->toBeFalse()
        ->and($d->billsClosedAt($c))->toBeNull();
});
