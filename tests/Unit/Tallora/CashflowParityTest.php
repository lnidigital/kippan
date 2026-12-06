<?php

namespace Tests\Unit\Tallora;

use App\Tallora\BudgetPeriod;
use App\Tallora\Data\LedgerData;
use App\Tallora\Day;
use App\Tallora\Ledger;
use App\Tallora\Results\BillOccurrence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the PHP engine to the figures the app's Dart engine produces.
 *
 * `tests/Fixtures/cashflow_parity.json` is generated in the app by
 * `test/cashflow_parity_test.dart` and copied here by the app's
 * `tools/sync_parity_fixture.sh`. Never edit it by hand: when the engines
 * disagree, the Dart engine is the reference and this port is what changes.
 */
class CashflowParityTest extends TestCase
{
    private const FLOAT_DELTA = 1e-6;

    /**
     * @return array<string, mixed>
     */
    private static function fixture(): array
    {
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/cashflow_parity.json'), true, flags: JSON_THROW_ON_ERROR);

        return $fixture;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function scenarios(): array
    {
        $out = [];

        foreach (self::fixture()['scenarios'] as $scenario) {
            $out[$scenario['name']] = [$scenario];
        }

        return $out;
    }

    public function test_budget_periods_match(): void
    {
        $rows = self::fixture()['periods'];
        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $date = Day::parse($row['date']);
            $period = BudgetPeriod::containing($date, $row['startDay']);
            $label = "{$row['date']} starting day {$row['startDay']}";

            $this->assertSame($row['start'], Day::encode($period->start), $label);
            $this->assertSame($row['end'], Day::encode($period->end), $label);
            $this->assertSame($row['labelMonth'], Day::encode($period->labelMonth()), $label);
            $this->assertSame($row['daysRemaining'], $period->daysRemainingFrom($date), $label);
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     */
    #[DataProvider('scenarios')]
    public function test_every_figure_matches_the_app(array $scenario): void
    {
        $ledger = new Ledger(
            LedgerData::fromStores($scenario['stores']),
            $scenario['periodStartDay'],
            Day::parse($scenario['today']),
        );
        $expected = $scenario['expected'];
        $period = $ledger->period();

        // The period.
        $this->assertSame($expected['period'], [
            'start' => Day::encode($period->start),
            'end' => Day::encode($period->end),
            'length' => $period->length(),
            'labelMonth' => Day::encode($period->labelMonth()),
            'daysRemaining' => $period->daysRemainingFrom($ledger->today),
            'previous' => ['start' => Day::encode($period->previous()->start), 'end' => Day::encode($period->previous()->end)],
            'next' => ['start' => Day::encode($period->next()->start), 'end' => Day::encode($period->next()->end)],
        ], 'period');

        // How lists are ordered on screen.
        $ids = fn (array $items) => array_map(fn ($item) => $item->id, $items);
        $this->assertSame($expected['order'], [
            'accounts' => $ids($ledger->accounts()),
            'liveAccounts' => $ids($ledger->liveAccounts()),
            'categories' => $ids($ledger->categories()),
            'envelopes' => $ids($ledger->envelopes()),
            'bills' => $ids($ledger->bills()),
            'txns' => $ids($ledger->txns()),
        ], 'order');

        // Safe to spend.
        $safe = $ledger->safeToSpend();
        $this->assertSame($expected['safeToSpend'], $safe === null ? null : [
            'pool' => $safe->poolCents,
            'spent' => $safe->spentCents,
            'committed' => $safe->committedCents,
            'daysRemaining' => $safe->daysRemaining,
            'left' => $safe->leftCents(),
            'perDay' => $safe->perDayCents(),
        ], 'safeToSpend');

        // Envelopes.
        $states = $ledger->envelopeStates();
        $this->assertCount(count($expected['envelopeStates']), $states, 'envelope count');

        foreach ($expected['envelopeStates'] as $i => $want) {
            $state = $states[$i];
            $this->assertSame(
                array_diff_key($want, ['fill' => 0]),
                [
                    'id' => $state->envelope->id,
                    'budget' => $state->budgetCents,
                    'carried' => $state->carriedCents,
                    'spent' => $state->spentCents,
                    'available' => $state->availableCents(),
                    'remaining' => $state->remainingCents(),
                    'overspent' => $state->isOverspent(),
                ],
                "envelope {$want['id']}",
            );
            $this->assertEqualsWithDelta($want['fill'], $state->fill(), self::FLOAT_DELTA, "fill of {$want['id']}");
        }

        // Goals.
        $goals = $ledger->goalStates();
        $this->assertCount(count($expected['goalStates']), $goals, 'goal count');

        foreach ($expected['goalStates'] as $i => $want) {
            $goal = $goals[$i];
            $this->assertSame(
                array_diff_key($want, ['progress' => 0]),
                [
                    'id' => $goal->envelope->id,
                    'periodsSaved' => $goal->periodsSaved,
                    'saved' => $goal->savedCents,
                    'spent' => $goal->spentCents,
                    'balance' => $goal->balanceCents(),
                    'remaining' => $goal->remainingCents(),
                    'reached' => $goal->isReached(),
                    'periodsToTarget' => $goal->periodsToTarget,
                    'periodsToDate' => $goal->periodsToDate,
                    'onPace' => $goal->isOnPace(),
                    'neededPerPeriod' => $goal->neededPerPeriodCents(),
                ],
                "goal {$want['id']}",
            );
            $this->assertEqualsWithDelta($want['progress'], $goal->progress(), self::FLOAT_DELTA, "progress of {$want['id']}");
        }

        // Balances.
        $balances = [];

        foreach ($ledger->accounts() as $account) {
            $balances[$account->id] = $ledger->balanceOf($account);
        }

        $this->assertSame($expected['balances'], $balances, 'balances');
        $this->assertSame($expected['totalBalance'], $ledger->totalBalance(), 'totalBalance');

        // Bills.
        $occ = fn (array $list) => array_map(fn (BillOccurrence $o) => Day::encode($o->date).' '.$o->rule->id, $list);
        $this->assertSame($expected['upcoming'], $occ($ledger->upcoming()), 'upcoming');
        $this->assertSame($expected['dueToday'], $occ($ledger->dueToday()), 'dueToday');

        $engine = $ledger->engine();
        $from = Day::plus($ledger->today, -400);
        $to = Day::plus($ledger->today, 400);

        foreach ($ledger->data->bills as $bill) {
            $this->assertSame(
                $expected['occurrences'][$bill->id],
                array_map(fn (BillOccurrence $o) => Day::encode($o->date), $engine->occurrences($bill, $from, $to)),
                "occurrences of {$bill->id}",
            );
        }

        // The projected balance.
        $ladder = $ledger->ladder();
        $this->assertSame($expected['ladder'], [
            'lowIndex' => $ladder->lowIndex,
            'min' => $ladder->minCents(),
            'max' => $ladder->maxCents(),
            'goesNegative' => $ladder->goesNegative(),
            'points' => array_map(fn ($p) => [
                'date' => Day::encode($p->date),
                'balance' => $p->balanceCents,
                'events' => array_map(fn (BillOccurrence $o) => $o->rule->id, $p->events),
            ], $ladder->points),
        ], 'ladder');

        // Where the period's money went.
        $spend = $ledger->spendByCategory($period);
        $this->assertSame(array_column($expected['spendByCategory'], 'id'), array_column($spend, 'id'), 'spendByCategory ids');
        $this->assertEqualsWithDelta(array_column($expected['spendByCategory'], 'value'), array_column($spend, 'value'), self::FLOAT_DELTA, 'spendByCategory values');
        $this->assertSame($expected['spentIn'], $ledger->spentIn($period), 'spentIn');
        $this->assertSame($expected['earnedIn'], $ledger->earnedIn($period), 'earnedIn');
        $this->assertSame($expected['txnsInPeriod'], $ids($ledger->txnsIn($period)), 'txnsInPeriod');
        $this->assertSame($expected['ownEntryCount'], $ledger->ownEntryCount(), 'ownEntryCount');

        // The longer projection Insights offers.
        $ladder60 = $ledger->ladder(60);
        $this->assertSame($expected['ladder60'], [
            'lowIndex' => $ladder60->lowIndex,
            'min' => $ladder60->minCents(),
            'max' => $ladder60->maxCents(),
            'balances' => array_map(fn ($p) => $p->balanceCents, $ladder60->points),
        ], 'ladder60');

        // An earlier period, as Insights shows when stepping back.
        $previous = $period->previous();
        $spendBefore = $ledger->spendByCategory($previous);
        $this->assertSame(array_column($expected['previousPeriod']['spendByCategory'], 'id'), array_column($spendBefore, 'id'), 'previous spendByCategory ids');
        $this->assertEqualsWithDelta(array_column($expected['previousPeriod']['spendByCategory'], 'value'), array_column($spendBefore, 'value'), self::FLOAT_DELTA, 'previous spendByCategory values');
        $this->assertSame($expected['previousPeriod']['spentIn'], $ledger->spentIn($previous), 'previous spentIn');
        $this->assertSame($expected['previousPeriod']['earnedIn'], $ledger->earnedIn($previous), 'previous earnedIn');

        // The CSV export.
        $this->assertSame($expected['csv'], $ledger->csv(), 'csv');

        // The treemap layout.
        $cells = $engine->squarify($spend, 360, 240);
        $this->assertCount(count($expected['treemap']), $cells, 'treemap cells');

        foreach ($expected['treemap'] as $i => $want) {
            $cell = $cells[$i];
            $this->assertSame($want['id'], $cell->id, "treemap cell $i");

            foreach (['value', 'left', 'top', 'width', 'height'] as $field) {
                $this->assertEqualsWithDelta($want[$field], $cell->{$field}, self::FLOAT_DELTA, "treemap {$want['id']} $field");
            }
        }
    }
}
