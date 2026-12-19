<?php

namespace Modules\Core\Import;

/** A module's part of the old BMS import: check reads and reports, write saves through models. */
interface OldBmsImporter
{
    public function check(OldBmsData $data, ImportReport $report): void;

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void;
}
