<?php

namespace Modules\Core\Import;

/** The modules' importers of the old BMS, in the providers' order. */
class OldBmsImporters
{
    /** @var list<class-string<OldBmsImporter>> */
    private array $importers = [];

    /** @param class-string<OldBmsImporter> $importer */
    public function add(string $importer): void
    {
        $this->importers[] = $importer;
    }

    /** @return list<class-string<OldBmsImporter>> */
    public function all(): array
    {
        return $this->importers;
    }
}
