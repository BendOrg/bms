<?php

namespace Modules\Core\Import;

/** What an import check or write found and made: problems stop it, warnings are for a person to read. */
class ImportReport
{
    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function problem(string $text): void
    {
        $this->problems[] = $text;
    }

    public function warning(string $text): void
    {
        $this->warnings[] = $text;
    }

    public function made(string $what, int $count): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $count;
    }

    public function hasProblems(): bool
    {
        return $this->problems !== [];
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->counts;
    }
}
