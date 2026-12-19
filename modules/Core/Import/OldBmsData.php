<?php

namespace Modules\Core\Import;

use SplFileObject;

/** The CSV files of the old BMS export in one folder: comma-separated, header row, UTF-8, NULL for empty. */
class OldBmsData
{
    /** @var array<string, list<array<string, ?string>>> */
    private array $cache = [];

    public function __construct(private readonly string $folder) {}

    /** @return list<array<string, ?string>> the rows keyed by the header; NULL is null */
    public function rows(string $file): array
    {
        if (isset($this->cache[$file])) {
            return $this->cache[$file];
        }
        $path = $this->path($file);
        if (! is_file($path) || ! is_readable($path)) {
            return $this->cache[$file] = [];
        }

        $rows = [];
        $header = null;
        $csv = new SplFileObject($path, 'r');
        while (! $csv->eof()) {
            $line = $csv->fgets();
            if (trim($line, "\r\n") === '') {
                continue;
            }
            // A quoted value may run over several lines: read on until the quotes balance.
            while (substr_count($line, '"') % 2 === 1 && ! $csv->eof()) {
                $line .= $csv->fgets();
            }
            $fields = str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
            if ($header === null) {
                $header = array_map(fn ($name) => ltrim((string) $name, "\xEF\xBB\xBF"), $fields);

                continue;
            }
            $row = [];
            foreach ($header as $i => $name) {
                $value = $fields[$i] ?? null;
                $row[$name] = $value === 'NULL' ? null : $value;
            }
            $rows[] = $row;
        }

        return $this->cache[$file] = $rows;
    }

    /**
     * @param  list<string>  $columns
     * @return bool true when the file can be read, is UTF-8 and has every column
     */
    public function require(string $file, array $columns, ImportReport $report): bool
    {
        $path = $this->path($file);
        if (! is_file($path) || ! is_readable($path)) {
            $report->problem("{$file} is missing or cannot be read.");

            return false;
        }

        $csv = new SplFileObject($path, 'r');
        $number = 0;
        $header = null;
        $ok = true;
        while (! $csv->eof()) {
            $line = $csv->fgets();
            $number++;
            if (! mb_check_encoding($line, 'UTF-8')) {
                $report->problem("{$file} line {$number} is not UTF-8");
                $ok = false;
            }
            if ($header === null && trim($line, "\r\n") !== '') {
                $header = array_map(fn ($name) => ltrim((string) $name, "\xEF\xBB\xBF"), str_getcsv(rtrim($line, "\r\n"), ',', '"', ''));
            }
        }
        if ($header === null) {
            $report->problem("{$file} is empty.");

            return false;
        }
        foreach ($columns as $column) {
            if (! in_array($column, $header, true)) {
                $report->problem("{$file} has no column {$column}.");
                $ok = false;
            }
        }

        return $ok;
    }

    private function path(string $file): string
    {
        return rtrim($this->folder, '/').'/'.(str_ends_with($file, '.csv') ? $file : $file.'.csv');
    }
}
