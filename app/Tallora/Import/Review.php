<?php

namespace App\Tallora\Import;

use App\Enums\TransactionKind;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Ledger;

/**
 * Turns a bank file into rows for the user to check before anything is
 * written: each with a suggested kind and category, and a flag when it was
 * imported before, looks like an entry made by hand, or is a card payment.
 */
final class Review
{
    /** How far apart, in days, a hand-made entry and a bank row can be and still match. */
    private const MATCH_DAYS = 3;

    /**
     * Bank category names and the Kippan category names they usually mean.
     * Used only when the user has a category of that name.
     */
    private const SYNONYMS = [
        'food drink' => ['Eating out', 'Restaurants', 'Dining'],
        'restaurants' => ['Eating out', 'Restaurants', 'Dining'],
        'dining' => ['Eating out', 'Restaurants', 'Dining'],
        'groceries' => ['Groceries'],
        'supermarkets' => ['Groceries'],
        'gas' => ['Transport', 'Gas', 'Fuel'],
        'gas automotive' => ['Transport', 'Gas', 'Fuel'],
        'automotive' => ['Transport'],
        'travel' => ['Travel', 'Transport'],
        'transportation' => ['Transport'],
        'health wellness' => ['Health'],
        'medical' => ['Health'],
        'entertainment' => ['Fun', 'Entertainment'],
        'shopping' => ['Shopping'],
        'merchandise' => ['Shopping'],
        'bills utilities' => ['Bills', 'Utilities'],
        'utilities' => ['Bills', 'Utilities'],
        'home' => ['Home'],
        'personal' => ['Personal'],
    ];

    /** @var array<string, string> Merchant key => the category last used for it. */
    private array $memory = [];

    public function __construct(
        private readonly Ledger $ledger,
        private readonly string $accountId,
    ) {
        foreach ($ledger->txns() as $t) {
            $key = self::merchantKey($t->note);

            if ($key !== '' && $t->categoryId !== null && $t->kind !== TransactionKind::Transfer) {
                $this->memory[$t->kind->value.':'.$key] ??= $t->categoryId;
            }
        }
    }

    /**
     * @return list<array{line: int, key: string, date: string, description: string, cents: int, bankCategory: ?string, kind: string, categoryId: ?string, status: string, reason: string}>
     */
    public function rows(CsvFile $file, Layout $layout): array
    {
        $existing = [];

        foreach ($this->ledger->data->txns as $t) {
            $existing[$t->id] = $t;
        }

        $handMade = array_values(array_filter(
            $this->ledger->data->txns,
            fn (Txn $t) => $t->accountId === $this->accountId && $t->transferId === null && ! str_starts_with($t->id, 'txn-imp-'),
        ));
        $claimed = [];
        $seen = [];
        $out = [];

        foreach ($file->rows as $i => $row) {
            $line = $i + 1;
            $read = $layout->read($row);

            if (is_string($read)) {
                $out[] = ['line' => $line, 'key' => '', 'date' => '', 'description' => implode(', ', array_filter($row)), 'cents' => 0, 'bankCategory' => null, 'kind' => 'skip', 'categoryId' => null, 'status' => 'error', 'reason' => $read];

                continue;
            }

            // Two identical rows (two coffees on one day) are told apart by their order in the file.
            $identity = implode('|', [$this->accountId, $read['date'], $read['cents'], self::merchantKey($read['description']) ?: mb_strtolower($read['description'])]);
            $seen[$identity] = ($seen[$identity] ?? 0) + 1;
            $key = 'txn-imp-'.substr(hash('sha256', $identity.'|'.$seen[$identity]), 0, 20);

            $kind = $read['cents'] < 0 ? 'expense' : 'income';
            $status = 'new';
            $reason = '';

            if (isset($existing[$key])) {
                [$kind, $status, $reason] = ['skip', 'imported', __('Imported before.')];
            } elseif ($match = $this->handMadeMatch($handMade, $claimed, $read)) {
                $claimed[$match->id] = true;
                [$kind, $status, $reason] = ['skip', 'duplicate', __('Looks like your entry on :date (:what).', [
                    'date' => Format::shortDate($match->date),
                    'what' => $match->note !== '' ? $match->note : $this->ledger->categoryName($match->categoryId),
                ])];
            } elseif (self::isCardPayment($read['description'])) {
                [$kind, $status, $reason] = ['skip', 'payment', __('A card payment. Enter it as a transfer between your accounts, so it is not counted as spending or income.')];
            }

            $out[] = [
                'line' => $line,
                'key' => $key,
                'date' => $read['date'],
                'description' => $read['description'],
                'cents' => $read['cents'],
                'bankCategory' => $read['bankCategory'],
                'kind' => $kind,
                'categoryId' => $this->suggest($read['description'], $read['bankCategory'], $read['cents'] < 0 ? 'expense' : 'income'),
                'status' => $status,
                'reason' => $reason,
            ];
        }

        return $out;
    }

    /**
     * A category for the row: the one last used for this merchant, else one
     * named like the bank's category, else none.
     */
    public function suggest(string $description, ?string $bankCategory, string $kind): ?string
    {
        $remembered = $this->memory[$kind.':'.self::merchantKey($description)] ?? null;

        if ($remembered !== null && $this->ledger->category($remembered) !== null) {
            return $remembered;
        }

        if ($bankCategory === null) {
            return null;
        }

        $wanted = CsvFile::normalize($bankCategory);
        $names = array_merge([$bankCategory], self::SYNONYMS[$wanted] ?? []);

        foreach ($names as $name) {
            foreach ($this->ledger->categories() as $category) {
                if ($category->isIncome === ($kind === 'income') && CsvFile::normalize($category->name) === CsvFile::normalize($name)) {
                    return $category->id;
                }
            }
        }

        return null;
    }

    /**
     * What identifies a merchant across rows: the first two words without
     * store numbers or reference codes. "STARBUCKS STORE 12345 SEATTLE" and
     * "Starbucks Store 99 Portland" are the same merchant.
     */
    public static function merchantKey(string $description): string
    {
        $words = preg_split('/\s+/', trim(preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($description)) ?? '')) ?: [];
        $words = array_values(array_filter($words, fn ($w) => $w !== '' && ! preg_match('/\d/', $w)));

        return implode(' ', array_slice($words, 0, 2));
    }

    public static function isCardPayment(string $description): bool
    {
        return (bool) preg_match('/\b(autopay|auto pay|payment thank you|thank you for your payment|online payment|mobile payment|epayment|card payment|crd pmt|pymt)\b|payment - thank|credit c(ar)?d.*(pay|pmt)/i', $description);
    }

    /**
     * An entry made by hand on the same account, for the same amount, within
     * a few days, that no earlier row has matched.
     *
     * @param  list<Txn>  $handMade
     * @param  array<string, bool>  $claimed
     * @param  array{date: string, cents: int, description: string, bankCategory: ?string}  $read
     */
    private function handMadeMatch(array $handMade, array $claimed, array $read): ?Txn
    {
        $date = Day::parse($read['date']);
        $best = null;

        foreach ($handMade as $t) {
            if (isset($claimed[$t->id]) || $t->amountCents !== $read['cents']) {
                continue;
            }

            $gap = abs(Day::between($t->date, $date));

            if ($gap <= self::MATCH_DAYS && ($best === null || $gap < abs(Day::between($best->date, $date)))) {
                $best = $t;
            }
        }

        return $best;
    }
}
