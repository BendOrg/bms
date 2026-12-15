<?php

namespace Modules\WorkHours\Reports;

use Modules\WorkHours\Entries\RecordEntry;

/** How a page shows owed, done and left hours: "48 h owed, 7.5 h done, 40.5 h left". */
trait ShowsHours
{
    public function owedHours(): string
    {
        return self::hours($this->owed);
    }

    public function doneHours(): string
    {
        return self::hours($this->done);
    }

    public function leftHours(): string
    {
        return self::hours($this->left);
    }

    public function summary(): string
    {
        return $this->owedHours().' owed, '.$this->doneHours().' done, '.$this->leftHours().' left';
    }

    private static function hours(float $value): string
    {
        return RecordEntry::number($value).' h';
    }
}
