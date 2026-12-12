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

    /** How far a hand-made entry's amount can be from a row's and still be a possible match: a tip, a currency fee. */
    private const NEAR_AMOUNT = 0.25;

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

    /** @var array<string, string> The whole note, tidied => the category last used for it. */
    private array $exact = [];

    /**
     * @param  list<string>  $deletedKeys  Import keys of entries the user deleted.
     * @param  list<string>  $references  The bank's references already on this account's entries.
     * @param  (\Closure(string, int): ?string)|null  $rule  The category client id a rule gives a description and signed amount.
     */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly string $accountId,
        private readonly array $deletedKeys = [],
        private readonly array $references = [],
        private readonly ?\Closure $rule = null,
    ) {
        foreach ($ledger->txns() as $t) {
            $key = self::merchantKey($t->note);

            if ($t->categoryId === null || $t->kind === TransactionKind::Transfer) {
                continue;
            }

            // Newest first, so the category used most recently wins.
            if ($key !== '') {
                $this->memory[$t->kind->value.':'.$key] ??= $t->categoryId;
            }

            $note = self::tidy($t->note);

            if ($note !== '') {
                $this->exact[$t->kind->value.':'.$note] ??= $t->categoryId;
            }
        }
    }

    /**
     * @param  bool  $useHistory  give a row the category already used for the same item
     * @return list<array{line: int, key: string, date: string, description: string, cents: int, bankCategory: ?string, details: array<string, mixed>, kind: string, categoryId: ?string, learnedId: ?string, byRule: ?string, status: string, reason: string}>
     */
    public function rows(CsvFile $file, Layout $layout, bool $useHistory = true): array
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
        $deleted = array_flip($this->deletedKeys);
        $references = array_flip($this->references);
        $seen = [];
        $out = [];

        foreach ($file->rows as $i => $row) {
            $line = $i + 1;
            $read = $layout->read($row);

            if (is_string($read)) {
                $out[] = ['line' => $line, 'key' => '', 'date' => '', 'description' => implode(', ', array_filter($row)), 'cents' => 0, 'bankCategory' => null, 'details' => [], 'kind' => 'skip', 'categoryId' => null, 'learnedId' => null, 'byRule' => null, 'status' => 'error', 'reason' => $read];

                continue;
            }

            // Two identical rows (two coffees on one day) are told apart by their order in the file.
            $identity = implode('|', [$this->accountId, $read['date'], $read['cents'], self::merchantKey($read['description']) ?: mb_strtolower($read['description'])]);
            $seen[$identity] = ($seen[$identity] ?? 0) + 1;
            $key = 'txn-imp-'.substr(hash('sha256', $identity.'|'.$seen[$identity]), 0, 20);

            $kind = $read['cents'] < 0 ? 'expense' : 'income';
            $status = 'new';
            $reason = '';

            $reference = $read['details']['bank_reference'] ?? null;

            if (isset($existing[$key])) {
                [$kind, $status, $reason] = ['skip', 'imported', __('Imported before.')];
            } elseif ($reference !== null && isset($references[$reference])) {
                // The bank's own id is the surest sign: same reference, same charge.
                [$kind, $status, $reason] = ['skip', 'imported', __('Imported before (the bank’s reference :ref is already on this account).', ['ref' => $reference])];
            } elseif (isset($deleted[$key])) {
                [$kind, $status, $reason] = ['skip', 'deleted', __('Imported before and then deleted. Choose a kind to bring it back.')];
            } elseif ($match = $this->handMadeMatch($handMade, $claimed, $read)) {
                $claimed[$match->id] = true;
                [$kind, $status, $reason] = ['skip', 'duplicate', __('Looks like your entry on :date (:what).', [
                    'date' => Format::shortDate($match->date),
                    'what' => $match->note !== '' ? $match->note : $this->ledger->categoryName($match->categoryId),
                ])];
            } elseif (self::isCardPayment($read['description'])) {
                [$kind, $status, $reason] = ['skip', 'payment', __('A card payment. Enter it as a transfer between your accounts, so it is not counted as spending or income.')];
            } elseif ($near = $this->handMadeMatch($handMade, $claimed, $read, near: true)) {
                // Close but not exact: imported unless the user says otherwise.
                $claimed[$near->id] = true;
                $status = 'possible';
                $reason = __('Might be your entry on :date (:what, :amount). Set it to Skip if it is.', [
                    'date' => Format::shortDate($near->date),
                    'what' => $near->note !== '' ? $near->note : $this->ledger->categoryName($near->categoryId),
                    'amount' => Format::money(abs($near->amountCents)),
                ]);
            }

            $direction = $read['cents'] < 0 ? 'expense' : 'income';
            $learned = $this->learned($read['description'], $direction);
            $byRule = $this->rule === null ? null : ($this->rule)($read['description'], $read['cents']);

            $out[] = [
                'line' => $line,
                'key' => $key,
                'date' => $read['date'],
                'description' => $read['description'],
                'cents' => $read['cents'],
                'bankCategory' => $read['bankCategory'],
                'details' => $read['details'],
                'kind' => $kind,
                // A rule someone wrote beats what was picked before, which beats the bank's guess.
                'categoryId' => $byRule ?? ($useHistory && $learned !== null ? $learned : $this->fromBank($read['bankCategory'], $direction)),
                'learnedId' => $learned,
                'byRule' => $byRule,
                'status' => $status,
                'reason' => $reason,
            ];
        }

        return $out;
    }

    /**
     * A category for the row: the one already used for the same item, else
     * one named like the bank's category, else none.
     */
    public function suggest(string $description, ?string $bankCategory, string $kind, bool $useHistory = true): ?string
    {
        $byRule = $this->rule === null ? null : ($this->rule)($description, $kind === 'income' ? 1 : -1);

        return $byRule ?? ($useHistory ? $this->learned($description, $kind) : null) ?? $this->fromBank($bankCategory, $kind);
    }

    /**
     * The category already given to the same item: an entry with the same
     * note first (ignoring capitals and spacing), else the same merchant
     * ("STARBUCKS STORE 123" and "Starbucks Store 99").
     */
    public function learned(string $description, string $kind): ?string
    {
        foreach ([$this->exact[$kind.':'.self::tidy($description)] ?? null, $this->memory[$kind.':'.self::merchantKey($description)] ?? null] as $id) {
            if ($id !== null && $this->ledger->category($id) !== null) {
                return $id;
            }
        }

        return null;
    }

    /**
     * A category named like the bank's own, if the user has one.
     */
    public function fromBank(?string $bankCategory, string $kind): ?string
    {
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
    public static function tidy(string $note): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($note)));
    }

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
     * An entry made by hand on the same account, for the same amount (or,
     * with $near, within a quarter of it and the same way in or out), within
     * a few days, that no earlier row has matched.
     *
     * @param  list<Txn>  $handMade
     * @param  array<string, bool>  $claimed
     * @param  array{date: string, cents: int, description: string, bankCategory: ?string}  $read
     */
    private function handMadeMatch(array $handMade, array $claimed, array $read, bool $near = false): ?Txn
    {
        $date = Day::parse($read['date']);
        $best = null;

        foreach ($handMade as $t) {
            $amountFits = $near
                ? ($t->amountCents < 0) === ($read['cents'] < 0) && abs($t->amountCents - $read['cents']) <= abs($read['cents']) * self::NEAR_AMOUNT
                : $t->amountCents === $read['cents'];

            if (isset($claimed[$t->id]) || ! $amountFits) {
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
