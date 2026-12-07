<?php

namespace Tests\Feature\Tallora;

use App\Enums\AccountKind;
use App\Enums\Cadence;
use App\Enums\TransactionKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerSchemaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->account = $this->user->accounts()->create([
            'client_id' => 'acc-1',
            'name' => 'Current',
            'kind' => AccountKind::Checking,
            'opening_cents' => 125_000,
        ]);
        $this->groceries = $this->user->categories()->create([
            'client_id' => 'cat-1',
            'name' => 'Groceries',
            'hue_index' => 2,
        ]);
    }

    public function test_new_users_get_default_settings(): void
    {
        $user = User::factory()->create()->fresh();

        $this->assertSame('$', $user?->organization()->currency_symbol);
        $this->assertSame(1, $user?->organization()->period_start_day);
    }

    public function test_records_cast_to_enums_and_dates(): void
    {
        $txn = $this->expense('txn-1', -4_250)->fresh();
        $rule = $this->user->billRules()->create([
            'client_id' => 'bill-1',
            'name' => 'Rent',
            'amount_cents' => -95_000,
            'account_id' => $this->account->id,
            'cadence' => Cadence::Monthly,
            'anchor_day' => 31,
            'starts_on' => '2026-01-31',
        ])->fresh();

        $this->assertSame(TransactionKind::Expense, $txn?->kind);
        $this->assertSame('2026-12-01', $txn?->date->toDateString());
        $this->assertSame(-4_250, $txn?->amount_cents);
        $this->assertSame(Cadence::Monthly, $rule?->cadence);
        $this->assertSame(1, $rule?->anchor_month);
        $this->assertFalse((bool) $rule?->paused);
    }

    public function test_client_ids_are_unique_per_user_only(): void
    {
        User::factory()->create()->accounts()->create([
            'client_id' => 'acc-1',
            'name' => 'Someone else’s',
            'kind' => AccountKind::Cash,
        ]);

        $this->expectException(QueryException::class);

        $this->user->accounts()->create([
            'client_id' => 'acc-1',
            'name' => 'Duplicate',
            'kind' => AccountKind::Cash,
        ]);
    }

    public function test_a_category_holds_at_most_one_envelope(): void
    {
        $this->user->envelopes()->create(['client_id' => 'env-1', 'category_id' => $this->groceries->id, 'budget_cents' => 40_000]);

        $this->expectException(QueryException::class);

        $this->user->envelopes()->create(['client_id' => 'env-2', 'category_id' => $this->groceries->id, 'budget_cents' => 10_000]);
    }

    public function test_deleting_a_category_uncategorizes_entries_and_removes_its_envelope(): void
    {
        $this->user->envelopes()->create(['client_id' => 'env-1', 'category_id' => $this->groceries->id, 'budget_cents' => 40_000]);
        $txn = $this->expense('txn-1', -4_250);

        $this->groceries->delete();

        $this->assertDatabaseCount('envelopes', 0);
        $this->assertNull($txn->fresh()?->category_id);
    }

    public function test_an_account_with_history_can_not_be_deleted(): void
    {
        $this->expense('txn-1', -4_250);

        $this->expectException(QueryException::class);

        $this->account->delete();
    }

    public function test_deleting_one_half_of_a_transfer_deletes_both(): void
    {
        $savings = $this->user->accounts()->create(['client_id' => 'acc-2', 'name' => 'Savings', 'kind' => AccountKind::Savings]);
        $out = $this->transferHalf('txn-out', $this->account, -20_000);
        $this->transferHalf('txn-in', $savings, 20_000);
        $unrelated = $this->expense('txn-3', -1_000);

        $out->delete();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertModelExists($unrelated);
    }

    public function test_deleting_a_user_deletes_their_ledger(): void
    {
        $this->expense('txn-1', -4_250);

        $this->user->delete();

        foreach (['accounts', 'categories', 'transactions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    private function expense(string $clientId, int $cents): Transaction
    {
        return $this->user->transactions()->create([
            'client_id' => $clientId,
            'date' => '2026-12-01',
            'account_id' => $this->account->id,
            'amount_cents' => $cents,
            'kind' => TransactionKind::Expense,
            'category_id' => $this->groceries->id,
        ]);
    }

    private function transferHalf(string $clientId, Account $account, int $cents): Transaction
    {
        return $this->user->transactions()->create([
            'client_id' => $clientId,
            'date' => '2026-12-01',
            'account_id' => $account->id,
            'amount_cents' => $cents,
            'kind' => TransactionKind::Transfer,
            'transfer_id' => 'xfer-1',
        ]);
    }
}
