<?php

namespace App\Tallora\Perks;

use App\Models\CardPerk;
use App\Tallora\Ledger;
use DateTimeImmutable;

/**
 * How much of each statement credit has been used this period.
 *
 * A credit is used by spending on its card whose note contains the
 * credit's merchant (Uber, Saks), or, when no merchant is given, spending
 * in its category. Periods are calendar ones, as most issuers reset them:
 * the month, the quarter, the half year, the year.
 */
final class CreditTracker
{
    /**
     * @param  iterable<CardPerk>  $perks
     * @return list<CreditState>
     */
    public static function states(Ledger $ledger, iterable $perks): array
    {
        $today = $ledger->today;
        $states = [];

        foreach ($perks as $perk) {
            if ($perk->kind !== 'credit' || ! $perk->amount_cents) {
                continue;
            }

            $card = $ledger->account($perk->account_client_id);

            if ($card === null) {
                continue;
            }

            [$start, $end] = self::window((string) $perk->cadence, $today);
            $merchant = mb_strtolower(trim((string) $perk->merchant));
            $tracked = $merchant !== '' || $perk->category_client_id !== null;
            $used = 0;
            $matched = [];

            if ($tracked) {
                foreach ($ledger->txns() as $t) {
                    if ($t->accountId !== $card->id || $t->transferId !== null || $t->amountCents >= 0
                        || $t->date < $start || $t->date > $end) {
                        continue;
                    }

                    $matches = $merchant !== ''
                        ? str_contains(mb_strtolower($t->note), $merchant)
                        : $t->categoryId === $perk->category_client_id;

                    if ($matches) {
                        $used += -$t->amountCents;
                        $matched[] = $t->id;
                    }
                }
            }

            $states[] = new CreditState(
                perk: $perk,
                cardName: $card->name,
                start: $start,
                end: $end,
                usedCents: $used,
                daysLeft: (int) $today->diff($end)->days,
                tracked: $tracked,
                matched: $matched,
            );
        }

        usort($states, fn (CreditState $a, CreditState $b) => [$b->endingSoon(), $a->end] <=> [$a->endingSoon(), $b->end]);

        return $states;
    }

    /**
     * The calendar period containing $day.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    public static function window(string $cadence, DateTimeImmutable $day): array
    {
        $year = (int) $day->format('Y');
        $month = (int) $day->format('n');

        [$first, $months] = match ($cadence) {
            'quarterly' => [intdiv($month - 1, 3) * 3 + 1, 3],
            'semiannual' => [$month <= 6 ? 1 : 7, 6],
            'yearly' => [1, 12],
            default => [$month, 1],
        };

        $start = $day->setDate($year, $first, 1)->setTime(0, 0);
        $end = $start->modify('+'.$months.' months')->modify('-1 day');

        return [$start, $end];
    }
}
