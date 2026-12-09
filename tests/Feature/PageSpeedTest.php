<?php

namespace Tests\Feature;

use App\Models\User;
use App\Tallora\Today;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestLedgerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pages stay fast as features are added: the ledger is loaded once per
 * request however many parts of the page use it, and each page keeps to a
 * small number of queries. Measured with the seeded test ledger.
 */
class PageSpeedTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGETS = [
        '/today' => 15,
        '/activity' => 14,
        '/budgets' => 9,
        '/insights' => 10,
        '/perks' => 12,
        '/notifications' => 7,
        '/settings/categories' => 9,
        '/settings/recurring' => 10,
        '/settings/import' => 12,
        '/' => 1,
    ];

    private function admin(): User
    {
        putenv('SEED_TEST_DATA=false');
        $this->seed(DatabaseSeeder::class);
        $this->seed(TestLedgerSeeder::class);
        putenv('SEED_TEST_DATA');

        return User::where('email', 'admin@admin.com')->sole();
    }

    public function test_each_page_loads_the_ledger_once_and_keeps_to_its_query_budget(): void
    {
        $this->actingAs($this->admin());

        foreach (self::BUDGETS as $path => $budget) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($path)->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            $entryLoads = count(array_filter($queries, fn ($q) => str_starts_with($q, 'select * from "transactions" where "transactions"."organization_id" = ?') && str_contains($q, 'order by "date"')));
            $this->assertLessThanOrEqual(1, $entryLoads, "{$path} loaded every entry {$entryLoads} times");
            $this->assertLessThanOrEqual($budget, count($queries), "{$path} ran ".count($queries)." queries:\n".implode("\n", $queries));
        }
    }

    public function test_a_write_in_the_middle_of_a_request_is_seen_straight_away(): void
    {
        $user = $this->admin();
        $before = count(Today::ledger($user)->txns());

        $user->transactions()->create([
            'client_id' => 'txn-speed-check', 'date' => now()->toDateString(), 'kind' => 'expense', 'amount_cents' => -100,
            'account_id' => $user->accounts()->value('id'), 'note' => 'Written mid-request',
        ]);
        $this->assertCount($before + 1, Today::ledger($user)->txns());

        // A bulk change that fires no model events is caught too.
        DB::table('transactions')->where('client_id', 'txn-speed-check')->delete();
        $this->assertCount($before, Today::ledger($user)->txns());
    }
}
