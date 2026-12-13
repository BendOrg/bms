<?php

namespace Modules\WorkHours\Obligations\Facts;

final readonly class PersonFact
{
    public function __construct(
        public int $id,
        public string $name,
    ) {}
}
