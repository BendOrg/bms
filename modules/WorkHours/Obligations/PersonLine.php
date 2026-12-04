<?php

namespace Modules\WorkHours\Obligations;

/**
 * One person's hours on one lot of the period overview.
 */
final readonly class PersonLine
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public int $personId,
        public string $name,
        public float $owed,
        public float $done,
        public float $short,
        public array $notes,
    ) {}
}
