<?php

it('answers the health check', function () {
    $this->get('/up')->assertOk();
});

it('runs in the Sydney timezone', function () {
    expect(config('app.timezone'))->toBe('Australia/Sydney');
});
