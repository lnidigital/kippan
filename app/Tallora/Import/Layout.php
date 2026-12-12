<?php

namespace App\Tallora\Import;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Where a bank's CSV keeps each field, and how to read it into Kippan's
 * convention: integer cents, spending negative, income positive.
 *
 * Banks disagree on all of it. Chase signs card purchases negative, Amex and
 * Discover positive; Capital One and Citi split money out and money in into
 * two columns; date formats vary. A layout is detected from the file, shown
 * to the user to confirm, and saved for that bank's next file.
 */
final class Layout
{
    /** The date formats offered, with how each looks. */
    public const DATE_FORMATS = [
        'm/d/Y' => '12/31/2026',
        'm/d/y' => '12/31/26',
        'Y-m-d' => '2026-12-31',
        'd/m/Y' => '31/12/2026',
        'd.m.Y' => '31.12.2026',
        'Y/m/d' => '2026/12/31',
    ];

    /**
     * Layouts of common US banks' exports, recognized by their header columns.
     * Taken from the layouts these banks are known to export; a bank that
     * changes its file is still caught by the guesses in {@see detect()}, and
     * the user confirms either way.
     *
     * @var list<array{name: string, columns: list<string>, spending: string, split?: bool}>
     */
    private const PRESETS = [
        ['name' => 'Chase credit card', 'columns' => ['transaction date', 'post date', 'description', 'category', 'type', 'amount'], 'spending' => 'negative'],
        ['name' => 'Chase checking', 'columns' => ['details', 'posting date', 'description', 'amount', 'type', 'balance'], 'spending' => 'negative'],
        ['name' => 'Capital One', 'columns' => ['transaction date', 'posted date', 'card no', 'description', 'category', 'debit', 'credit'], 'spending' => 'negative', 'split' => true],
        ['name' => 'Citi', 'columns' => ['status', 'date', 'description', 'debit', 'credit'], 'spending' => 'negative', 'split' => true],
        ['name' => 'Discover', 'columns' => ['trans date', 'post date', 'description', 'amount', 'category'], 'spending' => 'positive'],
        ['name' => 'American Express', 'columns' => ['date', 'description', 'card member', 'amount'], 'spending' => 'positive'],
        ['name' => 'Bank of America credit card', 'columns' => ['posted date', 'reference number', 'payee', 'address', 'amount'], 'spending' => 'negative'],
        ['name' => 'Bank of America checking', 'columns' => ['date', 'description', 'amount', 'running bal'], 'spending' => 'negative'],
    ];

    public function __construct(
        public string $name,
        public int $dateColumn,
        public string $dateFormat,
        /** single: one signed amount column. split: separate money-out and money-in columns. */
        public string $amountMode,
        public ?int $amountColumn,
        public ?int $debitColumn,
        public ?int $creditColumn,
        /** For a single amount column: whether spending is written negative or positive. */
        public string $spending,
        public int $descriptionColumn,
        public ?int $categoryColumn,
        // Optional details the bank gives, kept on the entry.
        public ?int $postedColumn = null,
        public ?int $referenceColumn = null,
        public ?int $checkColumn = null,
        public ?int $typeColumn = null,
        public ?int $foreignAmountColumn = null,
        public ?int $foreignCurrencyColumn = null,
        public ?int $balanceColumn = null,
        public ?int $locationColumn = null,
    ) {}

    /** The optional detail columns, with how the column mapping names them. */
    public const DETAIL_COLUMNS = [
        'postedColumn' => 'Posted date',
        'referenceColumn' => 'Reference / transaction ID',
        'checkColumn' => 'Check number',
        'typeColumn' => 'Type (card, transfer, Zelle…)',
        'locationColumn' => 'Location',
        'foreignAmountColumn' => 'Foreign amount',
        'foreignCurrencyColumn' => 'Foreign currency',
        'balanceColumn' => 'Balance after',
    ];

    /** Header names that usually hold each detail. */
    private const DETAIL_NAMES = [
        'postedColumn' => ['post date', 'posted date', 'posting date', 'settlement date'],
        'referenceColumn' => ['reference number', 'reference', 'reference no', 'ref no', 'transaction id', 'transaction reference', 'confirmation number', 'fitid'],
        'checkColumn' => ['check or slip', 'check number', 'check no', 'check', 'cheque number', 'cheque no'],
        'typeColumn' => ['type', 'transaction type', 'payment type', 'payment method', 'method'],
        'locationColumn' => ['address', 'location', 'merchant location', 'merchant address', 'city state', 'city'],
        'foreignAmountColumn' => ['foreign amount', 'foreign spend amount', 'foreign transaction amount', 'original amount', 'local amount', 'amount in foreign currency'],
        'foreignCurrencyColumn' => ['foreign currency', 'original currency', 'local currency', 'currency'],
        'balanceColumn' => ['balance', 'running bal', 'running balance', 'available balance', 'ending balance'],
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $int = fn (string $key) => isset($data[$key]) && $data[$key] !== '' ? (int) $data[$key] : null;

        return new self(
            name: (string) ($data['name'] ?? ''),
            dateColumn: $int('dateColumn') ?? 0,
            dateFormat: array_key_exists((string) ($data['dateFormat'] ?? ''), self::DATE_FORMATS) ? (string) $data['dateFormat'] : 'm/d/Y',
            amountMode: ($data['amountMode'] ?? 'single') === 'split' ? 'split' : 'single',
            amountColumn: $int('amountColumn'),
            debitColumn: $int('debitColumn'),
            creditColumn: $int('creditColumn'),
            spending: ($data['spending'] ?? 'negative') === 'positive' ? 'positive' : 'negative',
            descriptionColumn: $int('descriptionColumn') ?? 0,
            categoryColumn: $int('categoryColumn'),
            postedColumn: $int('postedColumn'),
            referenceColumn: $int('referenceColumn'),
            checkColumn: $int('checkColumn'),
            typeColumn: $int('typeColumn'),
            foreignAmountColumn: $int('foreignAmountColumn'),
            foreignCurrencyColumn: $int('foreignCurrencyColumn'),
            balanceColumn: $int('balanceColumn'),
            locationColumn: $int('locationColumn'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'dateColumn' => $this->dateColumn,
            'dateFormat' => $this->dateFormat,
            'amountMode' => $this->amountMode,
            'amountColumn' => $this->amountColumn,
            'debitColumn' => $this->debitColumn,
            'creditColumn' => $this->creditColumn,
            'spending' => $this->spending,
            'descriptionColumn' => $this->descriptionColumn,
            'categoryColumn' => $this->categoryColumn,
            'postedColumn' => $this->postedColumn,
            'referenceColumn' => $this->referenceColumn,
            'checkColumn' => $this->checkColumn,
            'typeColumn' => $this->typeColumn,
            'foreignAmountColumn' => $this->foreignAmountColumn,
            'foreignCurrencyColumn' => $this->foreignCurrencyColumn,
            'balanceColumn' => $this->balanceColumn,
            'locationColumn' => $this->locationColumn,
        ];
    }

    /**
     * A first guess at the file's layout: a known bank's, or one worked out
     * from the column names and, for a file without a header, the values.
     */
    public static function detect(CsvFile $file): self
    {
        $normalized = array_map(fn ($h) => CsvFile::normalize($h), $file->header);

        if (! $file->hasHeader) {
            return self::guessWithoutHeader($file);
        }

        $preset = null;

        foreach (self::PRESETS as $candidate) {
            if (array_diff($candidate['columns'], $normalized) === []) {
                $preset = $candidate;
                break;
            }
        }

        $date = $file->find(['transaction date', 'trans date', 'date', 'posting date', 'posted date', 'post date']) ?? 0;
        $amount = $file->find(['amount', 'transaction amount']);
        $debit = $file->find(['debit', 'debit amount', 'withdrawal', 'withdrawals', 'money out']);
        $credit = $file->find(['credit', 'credit amount', 'deposit', 'deposits', 'money in']);
        $split = $preset['split'] ?? ($amount === null && ($debit !== null || $credit !== null));

        $layout = new self(
            name: $preset['name'] ?? '',
            dateColumn: $date,
            dateFormat: self::guessDateFormat($file, $date),
            amountMode: $split ? 'split' : 'single',
            amountColumn: $split ? null : ($amount ?? self::firstNumericColumn($file, [$date])),
            debitColumn: $split ? $debit : null,
            creditColumn: $split ? $credit : null,
            spending: 'negative',
            descriptionColumn: $file->find(['description', 'payee', 'merchant', 'transaction description', 'name', 'memo']) ?? self::longestTextColumn($file, [$date]),
            categoryColumn: $file->find(['category', 'transaction category']),
        );

        $layout->spending = $preset['spending'] ?? $layout->guessSpending($file);

        // Details: a column already used for the date, amount, description or
        // category is never also a detail.
        $taken = array_filter([$layout->dateColumn, $layout->amountColumn, $layout->debitColumn, $layout->creditColumn, $layout->descriptionColumn, $layout->categoryColumn], fn ($c) => $c !== null);

        foreach (self::DETAIL_NAMES as $property => $names) {
            foreach ($names as $name) {
                $at = $file->find([$name]);

                if ($at !== null && ! in_array($at, $taken, true)) {
                    $layout->{$property} = $at;
                    $taken[] = $at;
                    break;
                }
            }
        }

        return $layout;
    }

    /**
     * Reads one row. Returns the fields in Kippan's convention, or a sentence
     * saying why the row could not be read.
     *
     * @param  list<string>  $row
     * @return array{date: string, cents: int, description: string, bankCategory: ?string, details: array<string, mixed>}|string
     */
    public function read(array $row): array|string
    {
        $date = self::parseDate($row[$this->dateColumn] ?? '', $this->dateFormat);

        if ($date === null) {
            return __('The date “:value” is not in the :format format.', ['value' => $row[$this->dateColumn] ?? '', 'format' => self::DATE_FORMATS[$this->dateFormat]]);
        }

        if ($this->amountMode === 'split') {
            $out = self::parseAmount($row[$this->debitColumn ?? -1] ?? '');
            $in = self::parseAmount($row[$this->creditColumn ?? -1] ?? '');

            if ($out === null && $in === null) {
                return __('There is no amount in either column.');
            }

            $cents = abs($in ?? 0) - abs($out ?? 0);
        } else {
            $amount = self::parseAmount($row[$this->amountColumn ?? -1] ?? '');

            if ($amount === null) {
                return __('The amount “:value” is not a number.', ['value' => $row[$this->amountColumn ?? -1] ?? '']);
            }

            $cents = $this->spending === 'negative' ? $amount : -$amount;
        }

        if ($cents === 0) {
            return __('The amount is zero.');
        }

        $description = trim(preg_replace('/\s+/', ' ', $row[$this->descriptionColumn] ?? '') ?? '');
        $category = $this->categoryColumn === null ? null : trim($row[$this->categoryColumn] ?? '');

        return [
            'date' => $date->format('Y-m-d'),
            'cents' => $cents,
            'description' => mb_substr($description, 0, 2000),
            'bankCategory' => $category === '' ? null : $category,
            'details' => $this->details($row, $category === '' ? null : $category, $description),
        ];
    }

    /**
     * What else the bank said about the row, as the entry's bank fields. Empty
     * cells are left out; nothing here stops a row from importing.
     *
     * @param  list<string>  $row
     * @return array<string, mixed>
     */
    private function details(array $row, ?string $category, string $description): array
    {
        $cell = function (?int $column, int $max) use ($row): ?string {
            if ($column === null) {
                return null;
            }

            $value = trim(preg_replace('/\s+/', ' ', $row[$column] ?? '') ?? '');

            return $value === '' ? null : mb_substr($value, 0, $max);
        };

        $posted = $cell($this->postedColumn, 40);
        $posted = $posted === null ? null : self::parseDate($posted, $this->dateFormat)?->format('Y-m-d');
        $balance = $cell($this->balanceColumn, 40);
        [$foreign, $currency] = self::parseForeign($cell($this->foreignAmountColumn, 60));

        $details = [
            'bank_description' => $description === '' ? null : $description,
            'bank_reference' => $cell($this->referenceColumn, 191),
            'posted_on' => $posted,
            'check_number' => $cell($this->checkColumn, 32),
            'bank_category' => $category === null ? null : mb_substr($category, 0, 120),
            'payment_type' => $cell($this->typeColumn, 60),
            'foreign_amount' => $foreign,
            'foreign_currency' => $cell($this->foreignCurrencyColumn, 10) ?? $currency,
            'balance_cents' => $balance === null ? null : self::parseAmount($balance),
            'location' => $cell($this->locationColumn, 255),
        ];

        return array_filter($details, fn ($v) => $v !== null);
    }

    /**
     * `12.50 EUR`, `€12.50`, `JPY 1,200`, `-8.00`: the amount as a plain decimal
     * string and the currency when the cell names one.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function parseForeign(?string $value): array
    {
        if ($value === null || ! preg_match('/-?\(?[0-9][0-9,]*(?:\.[0-9]+)?\)?/', $value, $m)) {
            return [null, null];
        }

        $number = str_replace([',', '(', ')'], '', $m[0]);
        $negative = str_starts_with($m[0], '(') || str_starts_with($number, '-');
        $number = ltrim($number, '-');

        if (! is_numeric($number) || (float) $number >= 1e11) {
            return [null, null];
        }

        $currency = trim(str_replace($m[0], '', $value), " \t-:");

        return [($negative ? '-' : '').$number, $currency === '' ? null : mb_substr($currency, 0, 10)];
    }

    /**
     * `$1,234.56`, `-12.50`, `(12.50)`, `+5`: in cents, or null when empty or not a number.
     */
    public static function parseAmount(string $value): ?int
    {
        $value = trim(str_replace(['$', '£', '€', ',', ' ', "\u{00A0}"], '', $value));

        if ($value === '') {
            return null;
        }

        $negative = false;

        if (preg_match('/^\((.*)\)$/', $value, $m)) {
            [$negative, $value] = [true, $m[1]];
        }

        if (preg_match('/^([+-])(.*)$/', $value, $m)) {
            [$negative, $value] = [$negative xor $m[1] === '-', $m[2]];
        } elseif (str_ends_with($value, '-')) {
            [$negative, $value] = [! $negative, substr($value, 0, -1)];
        }

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) {
            return null;
        }

        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $negative ? -$cents : $cents;
    }

    public static function parseDate(string $value, string $format): ?DateTimeImmutable
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // Some exports add a time after the date.
        $value = preg_split('/[ T]/', $value)[0] ?? $value;
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        $year = (int) $date->format('Y');

        return $year >= 1970 && $year <= 2100 ? $date : null;
    }

    /**
     * The first format every sampled date reads in. Day-first only wins when
     * a value could not be month-first, like 31/12/2026.
     */
    public static function guessDateFormat(CsvFile $file, int $column): string
    {
        $sample = array_slice(array_filter(array_map(fn ($row) => $row[$column] ?? '', $file->rows), fn ($v) => trim($v) !== ''), 0, 60);

        foreach (array_keys(self::DATE_FORMATS) as $format) {
            if ($sample !== [] && array_filter($sample, fn ($v) => self::parseDate($v, $format) === null) === []) {
                return $format;
            }
        }

        return 'm/d/Y';
    }

    /**
     * The sign most rows carry is taken to be spending's: most lines on a
     * statement are purchases.
     */
    private function guessSpending(CsvFile $file): string
    {
        if ($this->amountMode === 'split' || $this->amountColumn === null) {
            return 'negative';
        }

        [$negative, $positive] = [0, 0];

        foreach (array_slice($file->rows, 0, 200) as $row) {
            $amount = self::parseAmount($row[$this->amountColumn] ?? '');

            if ($amount !== null && $amount !== 0) {
                $amount < 0 ? $negative++ : $positive++;
            }
        }

        return $positive > $negative ? 'positive' : 'negative';
    }

    /**
     * For a file with no header row (Wells Fargo's, for one): the date is the
     * first column of dates, the amount the first column of numbers, and the
     * description the column with the most text.
     */
    private static function guessWithoutHeader(CsvFile $file): self
    {
        $date = 0;

        foreach (array_keys($file->header) as $column) {
            $format = self::guessDateFormat($file, $column);
            $sample = $file->rows[0][$column] ?? '';

            if (self::parseDate($sample, $format) !== null) {
                $date = $column;
                break;
            }
        }

        $amount = self::firstNumericColumn($file, [$date]);

        $layout = new self(
            name: '',
            dateColumn: $date,
            dateFormat: self::guessDateFormat($file, $date),
            amountMode: 'single',
            amountColumn: $amount,
            debitColumn: null,
            creditColumn: null,
            spending: 'negative',
            descriptionColumn: self::longestTextColumn($file, array_filter([$date, $amount], fn ($c) => $c !== null)),
            categoryColumn: null,
        );

        $layout->spending = $layout->guessSpending($file);

        return $layout;
    }

    /**
     * @param  list<int>  $except
     */
    private static function firstNumericColumn(CsvFile $file, array $except): ?int
    {
        $sample = array_slice($file->rows, 0, 30);

        foreach (array_keys($file->header) as $column) {
            if (in_array($column, $except, true)) {
                continue;
            }

            $values = array_filter(array_map(fn ($row) => $row[$column] ?? '', $sample), fn ($v) => trim($v) !== '');

            if ($values !== [] && array_filter($values, fn ($v) => self::parseAmount($v) === null) === []) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<int, int>  $except
     */
    private static function longestTextColumn(CsvFile $file, array $except): int
    {
        $best = 0;
        $bestLength = -1;

        foreach (array_keys($file->header) as $column) {
            if (in_array($column, $except, true)) {
                continue;
            }

            $length = array_sum(array_map(fn ($row) => mb_strlen($row[$column] ?? ''), array_slice($file->rows, 0, 30)));

            if ($length > $bestLength) {
                [$best, $bestLength] = [$column, $length];
            }
        }

        return $best;
    }
}
