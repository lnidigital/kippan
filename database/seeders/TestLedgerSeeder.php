<?php

namespace Database\Seeders;

use App\Actions\Tallora\RestoreBackup;
use App\Actions\Tallora\UpdateSettings;
use App\Models\ImportBatch;
use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Today;
use DateTimeImmutable;
use Illuminate\Database\Seeder;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * About three months of made-up but believable spending in admin@admin.com's
 * ledger, ending today: accounts, envelopes, two goals, recurring bills, card
 * payments and transfers. Netflix and the gym repeat with no rule, so
 * Recurring has suggestions; Spotify's rule is at an old price.
 *
 * Replaces whatever the account had. The same date gives the same data.
 */
class TestLedgerSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('Not seeding test data on production.');

            return;
        }

        $user = User::where('email', DatabaseSeeder::ADMIN_EMAIL)->first();

        if ($user === null) {
            $this->command->error(DatabaseSeeder::ADMIN_EMAIL.' does not exist. Run php artisan db:seed first.');

            return;
        }

        $stores = self::stores(Today::for($user));

        (new UpdateSettings)->handle($user, ['currencySymbol' => '$', 'periodStartDay' => 1]);
        (new RestoreBackup)->handle($user, $stores);
        self::extras($user, $stores['transactions']['items']);

        $this->command->info(sprintf(
            'Test data for %s: %d accounts, %d categories, %d envelopes, %d recurring rules, %d entries.',
            DatabaseSeeder::ADMIN_EMAIL,
            count($stores['accounts']['items']),
            count($stores['categories']['items']),
            count($stores['envelopes']['items']),
            count($stores['bills']['items']),
            count($stores['transactions']['items']),
        ));
    }

    /**
     * What a backup does not carry: an open question with a comment, and two
     * bank files in the import history built from the card's own entries.
     *
     * @param  list<array<string, mixed>>  $txns
     */
    public static function extras(User $user, array $txns): void
    {
        $organization = $user->organization();

        $lunch = collect($txns)->last(fn ($t) => $t['categoryId'] === 'cat-eating-out' && $t['note'] !== 'Starbucks');
        if ($lunch !== null) {
            $entry = $organization->transactions()->where('client_id', $lunch['id'])->first();
            if ($entry !== null) {
                $entry->comments()->create(['user_id' => $user->id, 'body' => 'Was this the team lunch? It might be a work expense.']);
                $entry->flagForLook($user);
            }
        }

        // Perks on the card: a credit Spotify uses most of, a dining reward, the fee.
        $organization->cardPerks()->delete();
        foreach ([
            ['kind' => 'credit', 'name' => 'Streaming credit', 'amount_cents' => 1500, 'cadence' => 'monthly', 'merchant' => 'Spotify'],
            ['kind' => 'credit', 'name' => 'Rideshare credit', 'amount_cents' => 1000, 'cadence' => 'monthly', 'merchant' => 'Uber'],
            ['kind' => 'reward', 'name' => '3% on dining', 'rate_bp' => 300, 'category_client_id' => 'cat-eating-out'],
            ['kind' => 'reward', 'name' => '1% on everything else', 'rate_bp' => 100],
            ['kind' => 'fee', 'name' => 'Annual fee', 'amount_cents' => 9500, 'month' => 3],
        ] as $perk) {
            $organization->cardPerks()->create($perk + ['account_client_id' => 'acc-card']);
        }

        $organization->importBatches()->delete();
        $card = array_values(array_filter($txns, fn ($t) => $t['accountId'] === 'acc-card' && ($t['transferId'] ?? null) === null));
        $today = Today::for($user);

        foreach ([[60, 31], [30, 0]] as [$from, $to]) {
            $first = Day::encode(Day::plus($today, -$from));
            $last = Day::encode(Day::plus($today, -$to));
            $rows = array_values(array_filter($card, fn ($t) => $t['date'] >= $first && $t['date'] <= $last));
            usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

            $csv = "Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n";
            foreach ($rows as $t) {
                $date = Day::parse($t['date']);
                $csv .= sprintf("%s,%s,%s,,Sale,%.2f,\n", $date->format('m/d/Y'), Day::plus($date, 1)->format('m/d/Y'), strtoupper($t['note']), $t['amountCents'] / 100);
            }

            $organization->importBatches()->create([
                'user_id' => $user->id,
                'account_client_id' => 'acc-card',
                'account_name' => 'Chase Freedom',
                'filename' => 'Chase_Activity_'.str_replace('-', '', $first).'_'.str_replace('-', '', $last).'.CSV',
                'bank' => 'Chase credit card',
                'row_count' => count($rows),
                'imported_count' => count($rows),
                'first_date' => $rows === [] ? null : $rows[count($rows) - 1]['date'],
                'last_date' => $rows[0]['date'] ?? null,
                'size' => strlen($csv),
                'contents' => ImportBatch::pack($csv),
                'created_at' => Day::plus($today, -$to)->setTime(19, 30),
                'updated_at' => Day::plus($today, -$to)->setTime(19, 30),
            ]);
        }
    }

    /**
     * The whole ledger, in the backup format, for the three calendar months
     * before $today's month and the month so far.
     *
     * @return array<string, array{v: int, items: list<array<string, mixed>>}>
     */
    public static function stores(DateTimeImmutable $today): array
    {
        $random = new Randomizer(new Mt19937((int) $today->format('Ymd')));
        $start = $today->modify('first day of this month')->modify('-3 months');
        $since = Day::encode($start);

        $accounts = [
            ['id' => 'acc-checking', 'name' => 'Chase Checking', 'kind' => 'checking', 'openingCents' => 280000],
            ['id' => 'acc-card', 'name' => 'Chase Freedom', 'kind' => 'card', 'openingCents' => -32000],
            ['id' => 'acc-savings', 'name' => 'Savings', 'kind' => 'savings', 'openingCents' => 500000],
            ['id' => 'acc-cash', 'name' => 'Cash', 'kind' => 'cash', 'openingCents' => 12000],
        ];

        $categories = [];

        foreach ([
            ['groceries', 'Groceries', 4], ['eating-out', 'Eating out', 3], ['transport', 'Transport', 6],
            ['home', 'Home', 0], ['health', 'Health', 5], ['fun', 'Fun', 1], ['shopping', 'Shopping', 2],
            ['rent', 'Rent', 7], ['bills', 'Bills', 9], ['subscriptions', 'Subscriptions', 8],
            ['vacation', 'Vacation', 12], ['car', 'Car', 13],
            ['salary', 'Salary', 11, true], ['freelance', 'Freelance', 10, true],
        ] as $c) {
            $categories[] = ['id' => 'cat-'.$c[0], 'name' => $c[1], 'hueIndex' => $c[2], 'isIncome' => $c[3] ?? false];
        }

        $envelopes = [];

        foreach ([
            ['groceries', 60000, true], ['eating-out', 25000, false], ['transport', 18000, false],
            ['fun', 15000, true], ['shopping', 20000, false], ['health', 10000, false],
        ] as [$category, $budget, $rollover]) {
            $envelopes[] = ['id' => 'env-'.$category, 'categoryId' => 'cat-'.$category, 'budgetCents' => $budget, 'rollover' => $rollover];
        }

        $envelopes[] = ['id' => 'env-vacation', 'categoryId' => 'cat-vacation', 'budgetCents' => 30000, 'rollover' => false,
            'targetCents' => 300000, 'targetDate' => Day::encode($today->modify('first day of this month')->modify('+9 months')), 'startsOn' => $since];
        $envelopes[] = ['id' => 'env-car', 'categoryId' => 'cat-car', 'budgetCents' => 10000, 'rollover' => false,
            'targetCents' => 120000, 'targetDate' => null, 'startsOn' => $since];

        // Monthly rules: id, name, cents, account, category, day of month.
        $monthly = [
            ['bill-rent', 'Rent', -210000, 'acc-checking', 'cat-rent', 1],
            ['bill-pay-1', 'Paycheck', 170000, 'acc-checking', 'cat-salary', 1],
            ['bill-pay-15', 'Paycheck', 170000, 'acc-checking', 'cat-salary', 15],
            ['bill-internet', 'Comcast Internet', -7000, 'acc-card', 'cat-bills', 12],
            ['bill-phone', 'Verizon Wireless', -5500, 'acc-card', 'cat-bills', 20],
            ['bill-spotify', 'Spotify', -1199, 'acc-card', 'cat-subscriptions', 8],
        ];

        $bills = [];

        foreach ($monthly as [$id, $name, $cents, $account, $category, $day]) {
            $bills[] = ['id' => $id, 'name' => $name, 'amountCents' => $cents, 'accountId' => $account, 'categoryId' => $category,
                'cadence' => 'monthly', 'anchorDay' => $day, 'startsOn' => $since, 'endsOn' => null, 'paused' => false];
        }

        $bills[] = ['id' => 'bill-car-insurance', 'name' => 'Car insurance', 'amountCents' => -96000, 'accountId' => 'acc-checking',
            'categoryId' => 'cat-car', 'cadence' => 'yearly', 'anchorDay' => 5, 'anchorMonth' => (int) $start->modify('+5 months')->format('n'),
            'startsOn' => $since, 'endsOn' => null, 'paused' => false];

        $txns = [];
        $n = 0;
        $add = function (string $date, int $cents, string $account, ?string $category, string $note) use (&$txns, &$n) {
            $txns[] = ['id' => sprintf('txn-test-%04d', ++$n), 'date' => $date, 'accountId' => $account, 'amountCents' => $cents,
                'kind' => $cents < 0 ? 'expense' : 'income', 'categoryId' => $category, 'note' => $note];
        };
        $transfer = function (string $date, int $cents, string $from, string $to, string $note) use (&$txns, &$n) {
            $id = sprintf('xfer-test-%04d', ++$n);

            foreach ([[$from, -$cents, 'a'], [$to, $cents, 'b']] as [$account, $amount, $leg]) {
                $txns[] = ['id' => $id.$leg, 'date' => $date, 'accountId' => $account, 'amountCents' => $amount,
                    'kind' => 'transfer', 'categoryId' => null, 'note' => $note, 'transferId' => $id];
            }
        };
        $pick = fn (array $list) => $list[$random->getInt(0, count($list) - 1)];
        $cents = fn (int $min, int $max) => $random->getInt($min, $max);
        $chance = fn (float $p) => $random->getFloat(0, 1) < $p;

        for ($day = $start; $day <= $today; $day = Day::plus($day, 1)) {
            $date = Day::encode($day);
            $dom = (int) $day->format('j');
            $weekday = (int) $day->format('N');
            $monthIndex = ((int) $day->format('Y') - (int) $start->format('Y')) * 12 + (int) $day->format('n') - (int) $start->format('n');

            foreach ($monthly as [, $name, $amount, $account, $category, $anchor]) {
                if ($dom === $anchor) {
                    // Spotify went up a dollar a month ago; its rule still has the old price.
                    $add($date, $name === 'Spotify' && $monthIndex >= 2 ? -1299 : $amount, $account, $category, $name);
                }
            }

            // Repeating charges with no rule: Recurring suggests them.
            if ($dom === 4) {
                $add($date, -1549, 'acc-card', 'cat-subscriptions', 'NETFLIX.COM');
            }
            if ($dom === 17) {
                $add($date, -3900, 'acc-checking', 'cat-health', 'Planet Fitness');
            }

            if ($dom === 2) {
                $transfer($date, 40000, 'acc-checking', 'acc-savings', 'Monthly savings');
            }
            if ($dom === 22) {
                $transfer($date, $cents(90000, 140000), 'acc-checking', 'acc-card', 'Chase card payment');
            }
            if ($dom === 6) {
                $transfer($date, 10000, 'acc-checking', 'acc-cash', 'ATM withdrawal');
            }
            if ($dom === 18 && $chance(0.7)) {
                $add($date, $cents(45000, 90000), 'acc-checking', 'cat-freelance', $pick(['Upwork payout', 'Client invoice']));
            }

            if ($chance(2 / 7)) {
                $add($date, -$cents(3500, 14000), 'acc-card', 'cat-groceries', $pick(["Trader Joe's", 'Whole Foods', 'Safeway', 'Costco']));
            }
            if ($chance(3 / 7)) {
                $add($date, -$cents(900, 6500), 'acc-card', 'cat-eating-out', $pick(['Chipotle', 'Sweetgreen', 'Thai Palace', 'Pizza My Heart', 'Sushi Ran']));
            }
            if ($weekday <= 5 && $chance(0.5)) {
                $add($date, -$cents(450, 725), 'acc-card', 'cat-eating-out', 'Starbucks');
            }
            if ($weekday === 6) {
                $add($date, -$cents(2200, 7000), 'acc-card', 'cat-transport', 'Shell');
            }
            if ($chance(0.08)) {
                $add($date, -$cents(1200, 3800), 'acc-card', 'cat-transport', 'Uber');
            }
            if ($chance(0.1)) {
                $add($date, -$cents(1500, 9000), 'acc-card', 'cat-shopping', $pick(['Amazon', 'Target', 'Uniqlo']));
            }
            if ($chance(0.07)) {
                $add($date, -$cents(1200, 6000), 'acc-card', 'cat-fun', $pick(['AMC Theatres', 'Steam', 'Bowling', 'Concert tickets']));
            }
            if ($chance(0.05)) {
                $add($date, -$cents(800, 4500), 'acc-card', 'cat-health', 'CVS Pharmacy');
            }
            if ($chance(0.05)) {
                $add($date, -$cents(1500, 12000), 'acc-card', 'cat-home', $pick(['Home Depot', 'IKEA']));
            }
            if ($chance(0.12)) {
                $add($date, -$cents(300, 2000), 'acc-cash', $pick(['cat-eating-out', 'cat-fun', 'cat-transport']), $pick(['Farmers market', 'Food truck', 'Parking']));
            }
        }

        // Left uncategorized, as a bank import often leaves them: the same note
        // more than once, so setting one offers to set the rest.
        foreach ([
            [2, -6842, "Trader Joe's"], [9, -5120, "TRADER JOE'S"], [16, -7433, "Trader Joe's "],
            [4, -4890, 'Shell'], [11, -5210, 'shell'],
            [6, -3299, 'Amazon'], [13, -1899, 'Amazon'], [13, 1899, 'Amazon'],
            [3, -625, 'Blue Bottle Coffee'], [8, -575, 'Blue Bottle Coffee'],
            [5, -4000, 'Venmo'], [12, -2500, 'Venmo'],
        ] as $i => [$daysAgo, $amount, $note]) {
            $txns[] = ['id' => sprintf('txn-uncat-%03d', $i + 1), 'date' => Day::encode(Day::plus($today, -$daysAgo)),
                'accountId' => $note === 'Venmo' ? 'acc-checking' : 'acc-card', 'amountCents' => $amount,
                'kind' => $amount < 0 ? 'expense' : 'income', 'categoryId' => null, 'note' => $note];
        }

        return [
            'accounts' => ['v' => RestoreBackup::SCHEMA_VERSION, 'items' => $accounts],
            'categories' => ['v' => RestoreBackup::SCHEMA_VERSION, 'items' => $categories],
            'envelopes' => ['v' => RestoreBackup::SCHEMA_VERSION, 'items' => $envelopes],
            'bills' => ['v' => RestoreBackup::SCHEMA_VERSION, 'items' => $bills],
            'transactions' => ['v' => RestoreBackup::SCHEMA_VERSION, 'items' => $txns],
        ];
    }
}
