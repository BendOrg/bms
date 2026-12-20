<?php

namespace Modules\Core\Import;

/** The CSV files of the old BMS export in one folder: comma-separated, header row, UTF-8, NULL for empty. */
class OldBmsData
{
    /**
     * UTF-8 read as Latin-1 and saved as UTF-8 again, as a latin1 column holding UTF-8 exports: "ë" turns into
     * "Ã«", "’" into "â€™". Valid UTF-8, so only a warning: a real name could hold such a pair.
     */
    private const ENCODED_TWICE = '/Ã[\x{80}-\x{BF}]|Â[\x{80}-\x{BF}]|â€/u';

    /** @var array<string, list<array<string, ?string>>> */
    private array $cache = [];

    public function __construct(private readonly string $folder) {}

    /** @return list<array<string, ?string>> the rows keyed by the header; NULL is null (require() tells whether the file is sound) */
    public function rows(string $file): array
    {
        if (isset($this->cache[$file])) {
            return $this->cache[$file];
        }
        $content = $this->content($file);
        if ($content === null) {
            return $this->cache[$file] = [];
        }

        [$header, $records] = $this->parse($content);
        $rows = [];
        foreach ($records as [, $fields]) {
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
     * @return bool true when the file can be read, is UTF-8, has every column and every row has as many fields as the header
     */
    public function require(string $file, array $columns, ImportReport $report): bool
    {
        $content = $this->content($file);
        if ($content === null) {
            $report->problem("{$file} is missing or cannot be read.");

            return false;
        }

        $ok = true;
        // The UTF-8 check runs over the physical lines, so a line number is the line in the file.
        $twice = 0;
        $firstTwice = null;
        foreach (preg_split('/\n/', $content) ?: [] as $i => $line) {
            if (! mb_check_encoding($line, 'UTF-8')) {
                $report->problem("{$file} line ".($i + 1).' is not UTF-8');
                $ok = false;
            } elseif (preg_match(self::ENCODED_TWICE, $line) === 1) {
                $twice++;
                $firstTwice ??= $i + 1;
            }
        }
        if ($twice > 0) {
            $report->warning("{$file} has {$twice} ".($twice === 1 ? 'line' : 'lines')." with text that looks encoded twice (such as \"Ã«\" for \"ë\"), the first on line {$firstTwice}. Export it again as utf-8 and look at those names before the write.");
        }

        [$header, $records, $unterminatedAt] = $this->parse($content);
        if ($header === []) {
            $report->problem("{$file} is empty.");

            return false;
        }
        foreach ($columns as $column) {
            if (! in_array($column, $header, true)) {
                $report->problem("{$file} has no column {$column}.");
                $ok = false;
            }
        }
        foreach ($records as [$line, $fields]) {
            if (count($fields) !== count($header)) {
                $report->problem("{$file} line {$line} has ".count($fields).' fields, expected '.count($header));
                $ok = false;
            }
        }
        if ($unterminatedAt !== null) {
            $report->problem("{$file} line {$unterminatedAt} has a quote that is never closed");
            $ok = false;
        }

        return $ok;
    }

    /**
     * The file without its byte order mark, with a carriage return that ends a line on its own
     * (old Mac line endings, which phpMyAdmin may export and fgetcsv does not split on) made a
     * line feed; or null when it is missing or unreadable.
     */
    private function content(string $file): ?string
    {
        $path = rtrim($this->folder, '/').'/'.(str_ends_with($file, '.csv') ? $file : $file.'.csv');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;

        return (string) preg_replace('/\r(?!\n)/', "\n", $content);
    }

    /**
     * @return array{0: list<string>, 1: list<array{0: int, 1: list<string|null>}>, 2: int|null} the header, the records with the line each starts on, and the line of a quote left open at the end
     */
    private function parse(string $content): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [[], [], null];
        }
        fwrite($stream, $content);
        rewind($stream);

        $header = [];
        $records = [];
        $unterminatedAt = null;
        $line = 1;
        $offset = 0;
        while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $end = (int) ftell($stream);
            $raw = substr($content, $offset, $end - $offset);
            $start = $line;
            $line += substr_count($raw, "\n");
            $offset = $end;

            if ($fields === [null]) { // a blank line
                continue;
            }
            if (feof($stream) && substr_count(rtrim($raw, "\r\n"), "\n") > 0 && substr_count($raw, '"') % 2 === 1) {
                $unterminatedAt = $start;
            }
            if ($header === []) {
                $header = array_map(fn ($name) => (string) $name, $fields);

                continue;
            }
            $records[] = [$start, $fields];
        }
        fclose($stream);

        return [$header, $records, $unterminatedAt];
    }
}
