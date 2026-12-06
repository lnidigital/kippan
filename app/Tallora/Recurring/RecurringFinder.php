<?php

namespace App\Tallora\Recurring;

use App\Enums\Cadence;
use App\Enums\TransactionKind;
use App\Tallora\Data\BillRule;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Import\Review;
use App\Tallora\Ledger;

/**
 * Finds charges that repeat in the user's entries: the same merchant on the
 * same account, at a steady interval, for about the same amount. Each one is
 * offered as a recurring rule, or, when a rule already covers it at an old
 * price, as a price update.
 *
 * Built for imported bank rows, whose descriptions are the merchant's name;
 * entries typed by hand repeat too when their notes do.
 */
final class RecurringFinder
{
    /**
     * Days allowed between two charges for each cadence. Monthly is wide
     * because a charge due on a weekend often posts a day or two later.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const GAPS = [
        'weekly' => [6, 8],
        'monthly' => [26, 35],
        'yearly' => [355, 376],
    ];

    /** How many charges in a row it takes. A yearly charge has to be believed sooner. */
    private const MIN_CHARGES = ['weekly' => 3, 'monthly' => 3, 'yearly' => 2];

    /** Only the most recent charges are looked at, so an old pattern does not mask a new one. */
    private const RECENT = 6;

    /** How far the earlier charges may be from the latest one and still count as the same bill. */
    private const AMOUNT_TOLERANCE = 0.25;

    /**
     * @param  list<string>  $dismissed  Keys of suggestions the user turned down.
     */
    public function __construct(
        private readonly Ledger $ledger,
        private readonly array $dismissed = [],
    ) {}

    /**
     * @return list<Suggestion> Most recent charge first.
     */
    public function find(): array
    {
        $groups = [];

        foreach ($this->ledger->data->txns as $t) {
            if ($t->kind === TransactionKind::Transfer || $t->transferId !== null) {
                continue;
            }

            $merchant = Review::merchantKey($t->note);

            if ($merchant === '') {
                continue;
            }

            $groups[implode('|', [$t->accountId, $t->kind->value, $merchant])][] = $t;
        }

        $out = [];

        foreach ($groups as $key => $txns) {
            $suggestion = $this->suggest($key, $txns);

            if ($suggestion !== null && ! in_array($suggestion->key, $this->dismissed, true)) {
                $out[] = $suggestion;
            }
        }

        usort($out, fn (Suggestion $a, Suggestion $b) => $b->lastDate <=> $a->lastDate ?: strcmp($a->name, $b->name));

        return $out;
    }

    /**
     * A tidy rule name from a bank description: words with digits dropped,
     * "NETFLIX.COM" becomes "Netflix.com", "SPOTIFY USA 1234" "Spotify Usa",
     * "AMAZON PRIME*AB12C" "Amazon Prime".
     */
    public static function nameFrom(string $description): string
    {
        $words = array_filter(preg_split('/[\s*]+/', trim($description)) ?: [], fn ($w) => $w !== '' && ! preg_match('/\d/', $w) && ! preg_match('/^[^a-z]+$/i', $w));
        $name = ucwords(mb_strtolower(implode(' ', array_slice(array_values($words), 0, 3))));

        return $name !== '' ? $name : trim($description);
    }

    /**
     * @param  list<Txn>  $txns
     */
    private function suggest(string $groupKey, array $txns): ?Suggestion
    {
        usort($txns, fn (Txn $a, Txn $b) => $a->date <=> $b->date ?: strcmp($a->id, $b->id));
        $recent = array_slice($txns, -self::RECENT);
        $last = $recent[count($recent) - 1];

        $cadence = $this->cadenceOf($recent);

        if ($cadence === null) {
            return null;
        }

        // Still going: the next charge is not overdue.
        if (Day::between($last->date, $this->ledger->today) > self::GAPS[$cadence->value][1] + 5) {
            return null;
        }

        $previous = $recent[count($recent) - 2]->amountCents;
        $days = array_map(fn (Txn $t) => Day::day($t->date), $recent);
        $counts = array_count_values($days);
        arsort($counts);
        // The usual day of the month; the latest when there is no usual one.
        $usual = (int) array_key_first($counts);
        $monthDay = $counts[$usual] > 1 ? $usual : Day::day($last->date);

        $anchorDay = match ($cadence) {
            Cadence::Weekly => Day::weekday($last->date),
            Cadence::Monthly => $monthDay,
            Cadence::Yearly => Day::day($last->date),
        };
        $anchorMonth = Day::month($last->date);

        $probe = new BillRule('probe', '', $last->amountCents, $last->accountId, $cadence, $anchorDay, Day::plus($last->date, 1), $anchorMonth);
        $next = $this->ledger->engine()->occurrences($probe, Day::plus($last->date, 1), Day::plus($last->date, 400))[0]->date ?? null;

        $common = [
            'name' => self::nameFrom($last->note),
            'accountId' => $last->accountId,
            'categoryId' => $last->categoryId,
            'amountCents' => $last->amountCents,
            'cadence' => $cadence,
            'anchorDay' => $anchorDay,
            'anchorMonth' => $anchorMonth,
            'count' => count($txns),
            'firstDate' => $txns[0]->date,
            'lastDate' => $last->date,
            'nextDate' => $next,
        ];

        $rule = $this->ruleFor($groupKey, $last, $cadence);

        if ($rule !== null) {
            if ($rule->paused || $rule->amountCents === $last->amountCents) {
                return null;
            }

            return new Suggestion(...['name' => $rule->name] + $common, key: 'price|'.$rule->id.'|'.$last->amountCents, kind: Suggestion::PRICE, previousCents: $rule->amountCents, ruleId: $rule->id);
        }

        return new Suggestion(...$common, key: 'new|'.$groupKey, kind: Suggestion::NEW, previousCents: $previous !== $last->amountCents ? $previous : null);
    }

    /**
     * The cadence every gap between the charges fits, if the amounts are
     * steady enough to be one bill.
     *
     * @param  list<Txn>  $recent
     */
    private function cadenceOf(array $recent): ?Cadence
    {
        $latest = abs($recent[count($recent) - 1]->amountCents);

        foreach ($recent as $t) {
            if (abs(abs($t->amountCents) - $latest) > $latest * self::AMOUNT_TOLERANCE) {
                return null;
            }
        }

        foreach (self::GAPS as $cadence => [$min, $max]) {
            if (count($recent) < self::MIN_CHARGES[$cadence]) {
                continue;
            }

            $fits = true;

            for ($i = 1; $i < count($recent); $i++) {
                $gap = Day::between($recent[$i - 1]->date, $recent[$i]->date);

                if ($gap < $min || $gap > $max) {
                    $fits = false;

                    break;
                }
            }

            if ($fits) {
                return Cadence::from($cadence);
            }
        }

        return null;
    }

    /**
     * The rule that already covers these charges: one on the account whose
     * name starts with the merchant's first word ("Spotify" for "SPOTIFY USA
     * 1234"), or one for the same amount and cadence.
     */
    private function ruleFor(string $groupKey, Txn $last, Cadence $cadence): ?BillRule
    {
        [, , $merchant] = explode('|', $groupKey, 3);
        $first = explode(' ', $merchant)[0];

        foreach ($this->ledger->bills() as $rule) {
            if ($rule->accountId !== $last->accountId) {
                continue;
            }

            if (explode(' ', Review::merchantKey($rule->name))[0] === $first
                || ($rule->amountCents === $last->amountCents && $rule->cadence === $cadence)) {
                return $rule;
            }
        }

        return null;
    }
}
