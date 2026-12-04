<?php

namespace Modules\WorkHours\Obligations\Facts;

use Carbon\CarbonImmutable;

final readonly class PersonFact
{
    public function __construct(
        public int $id,
        public string $name,
        public ?CarbonImmutable $birthDate,
    ) {}
}
