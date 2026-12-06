<?php

namespace App\Tallora\Import;

/**
 * A bank's CSV export, read into rows.
 *
 * Banks differ in the details: a byte-order mark, a few summary lines above
 * the header (Bank of America), or no header at all (Wells Fargo). The
 * header is the first of the opening lines that names a date column; a file
 * where none does is read as having no header.
 */
final class CsvFile
{
    /** The most rows one import reads. */
    public const MAX_ROWS = 5000;

    /**
     * @param  list<string>  $header  Column names, or `Column 1`… when the file has none.
     * @param  list<list<string>>  $rows  The data rows, each padded to the header's width.
     */
    public function __construct(
        public readonly array $header,
        public readonly array $rows,
        public readonly bool $hasHeader,
    ) {}

    public static function parse(string $text): self
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = [];

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cells = array_map(fn ($c) => trim((string) $c), str_getcsv($line, ',', '"', ''));

            // A trailing comma leaves an empty last cell on every line.
            while ($cells !== [] && end($cells) === '' && count($cells) > 1) {
                array_pop($cells);
            }

            $lines[] = $cells;
        }

        $headerAt = null;

        foreach (array_slice($lines, 0, 12, true) as $i => $cells) {
            if (count($cells) >= 2 && self::namesADate($cells)) {
                $headerAt = $i;
                break;
            }
        }

        if ($headerAt === null) {
            $width = $lines === [] ? 0 : max(array_map('count', $lines));
            $header = array_map(fn ($n) => 'Column '.($n + 1), range(0, max(0, $width - 1)));
            $data = $lines;
        } else {
            $header = $lines[$headerAt];
            $data = array_slice($lines, $headerAt + 1);
        }

        $width = count($header);
        $rows = [];

        foreach (array_slice($data, 0, self::MAX_ROWS) as $cells) {
            $rows[] = array_slice(array_pad($cells, $width, ''), 0, max($width, count($cells)));
        }

        return new self($header, $rows, $headerAt !== null);
    }

    /**
     * Identifies the bank's layout: its header, normalized, or its width when it has none.
     */
    public function signature(): string
    {
        if (! $this->hasHeader) {
            return 'columns:'.count($this->header);
        }

        return mb_substr(implode('|', array_map(fn ($h) => self::normalize($h), $this->header)), 0, 191);
    }

    /**
     * The column whose name matches any of these, as an index, or null.
     *
     * @param  list<string>  $names  Normalized names, most specific first.
     */
    public function find(array $names): ?int
    {
        $normalized = array_map(fn ($h) => self::normalize($h), $this->header);

        foreach ($names as $name) {
            $at = array_search($name, $normalized, true);

            if ($at !== false) {
                return $at;
            }
        }

        return null;
    }

    public static function normalize(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($name)) ?? '');
    }

    /**
     * @param  list<string>  $cells
     */
    private static function namesADate(array $cells): bool
    {
        foreach ($cells as $cell) {
            // "Date", "Transaction Date", "Trans. Date", "Posted Date"; not "Update".
            if (preg_match('/(^| )date$/', self::normalize($cell))) {
                return true;
            }
        }

        return false;
    }
}
