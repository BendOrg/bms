<?php

namespace Tests\Support;

use RuntimeException;

/**
 * The made-up export of the old BMS (tests/Support/OldBms/*.csv), copied to a fresh temporary folder
 * for a test of the import. A test changes a file through an edit before it is written.
 */
final class OldBmsFixture
{
    public const FILES = [
        'people', 'lots', 'lot_owners', 'households', 'occupants',
        'work_categories', 'work_periods', 'work_entries',
    ];

    /**
     * @param  array<string, callable(list<array<string, string|null>>): list<array<string, string|null>>>  $edits  file name (with or without .csv) => change of its rows; a null value is written as NULL
     */
    public static function folder(array $edits = []): string
    {
        $folder = sys_get_temp_dir().'/old-bms-'.bin2hex(random_bytes(6));
        if (! mkdir($folder, 0700) && ! is_dir($folder)) {
            throw new RuntimeException("Cannot create $folder");
        }

        $byName = [];
        foreach ($edits as $name => $edit) {
            $byName[preg_replace('/\.csv$/', '', $name)] = $edit;
        }

        foreach (self::FILES as $name) {
            [$header, $rows] = self::read(__DIR__."/OldBms/$name.csv");
            if (isset($byName[$name])) {
                $rows = $byName[$name]($rows);
            }
            self::write("$folder/$name.csv", $header, $rows);
        }

        return $folder;
    }

    /**
     * @return array{0: list<string>, 1: list<array<string, string>>}
     */
    private static function read(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot read $path");
        }
        /** @var list<string> $header */
        $header = fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_combine($header, $line);
        }
        fclose($handle);

        return [$header, $rows];
    }

    /**
     * @param  list<string>  $header
     * @param  list<array<string, string|null>>  $rows
     */
    private static function write(string $path, array $header, array $rows): void
    {
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new RuntimeException("Cannot write $path");
        }
        fputcsv($handle, $header, ',', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach ($header as $column) {
                $value = $row[$column] ?? null;
                $line[] = $value === null ? 'NULL' : (string) $value;
            }
            fputcsv($handle, $line, ',', '"', '');
        }
        fclose($handle);
    }
}
