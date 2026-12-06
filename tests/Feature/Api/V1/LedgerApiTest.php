<?php

namespace Tests\Feature\Api\V1;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LedgerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = Sanctum::actingAs(User::factory()->create());
    }

    public function test_guests_can_not_read_the_ledger(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/accounts', ['Authorization' => 'Bearer nope'])->assertUnauthorized();
    }

    public function test_put_creates_then_replaces_an_account_by_its_app_id(): void
    {
        $this->putJson('/api/v1/accounts/acc-1', ['name' => 'Current', 'kind' => 'checking', 'openingCents' => 125000])
            ->assertCreated()
            ->assertExactJson([
                'data' => [
                    'id' => 'acc-1',
                    'name' => 'Current',
                    'kind' => 'checking',
                    'openingCents' => 125000,
                    'archived' => false,
                    'updatedAt' => $this->user->accounts()->sole()->updated_at?->toIso8601String(),
                ],
            ]);

        $this->putJson('/api/v1/accounts/acc-1', ['name' => 'Main', 'kind' => 'checking', 'openingCents' => 0, 'archived' => true])
            ->assertOk()
            ->assertJsonPath('data.name', 'Main')
            ->assertJsonPath('data.archived', true);

        $this->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/accounts/acc-1')->assertOk()->assertJsonPath('data.id', 'acc-1');
    }

    public function test_records_are_validated(): void
    {
        $this->putJson('/api/v1/accounts/acc-1', ['kind' => 'crypto'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'kind', 'openingCents']);

        $this->putJson('/api/v1/bill-rules/bill-1', [
            'name' => 'Gym', 'amountCents' => -3000, 'accountId' => 'acc-missing',
            'cadence' => 'weekly', 'anchorDay' => 9, 'startsOn' => '2026-01-01', 'endsOn' => '2025-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['accountId', 'anchorDay', 'endsOn']);
    }

    public function test_users_can_not_see_or_use_each_others_records(): void
    {
        $other = User::factory()->create();
        $theirs = $other->accounts()->create(['client_id' => 'acc-1', 'name' => 'Theirs', 'kind' => 'cash']);
        $other->categories()->create(['client_id' => 'cat-1', 'name' => 'Theirs', 'hue_index' => 0]);

        $this->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/accounts/acc-1')->assertNotFound();
        $this->deleteJson('/api/v1/accounts/acc-1')->assertNotFound();

        $this->putJson('/api/v1/transactions/txn-1', [
            'date' => '2026-12-01', 'accountId' => 'acc-1', 'amountCents' => -500, 'kind' => 'expense', 'categoryId' => 'cat-1',
        ])->assertUnprocessable()->assertJsonValidationErrors(['accountId', 'categoryId']);

        // Same app id, separate rows: theirs is untouched.
        $this->putJson('/api/v1/accounts/acc-1', ['name' => 'Mine', 'kind' => 'cash', 'openingCents' => 0])->assertCreated();
        $this->assertSame('Theirs', $theirs->fresh()?->name);
    }

    public function test_transactions_are_written_and_listed_with_app_ids(): void
    {
        $this->seedLedger();

        $this->putJson('/api/v1/transactions/txn-1', [
            'date' => '2026-12-01', 'accountId' => 'acc-1', 'amountCents' => -4250,
            'kind' => 'expense', 'categoryId' => 'cat-1', 'note' => 'Market',
        ])->assertCreated()->assertJsonPath('data', [
            'id' => 'txn-1',
            'date' => '2026-12-01',
            'accountId' => 'acc-1',
            'amountCents' => -4250,
            'kind' => 'expense',
            'categoryId' => 'cat-1',
            'note' => 'Market',
            'transferId' => null,
            'isSample' => false,
            'updatedAt' => $this->user->transactions()->sole()->updated_at?->toIso8601String(),
        ]);

        $this->putJson('/api/v1/transactions/txn-2', [
            'date' => '2026-11-15', 'accountId' => 'acc-1', 'amountCents' => 300000, 'kind' => 'income',
        ])->assertCreated()->assertJsonPath('data.note', '');

        $this->getJson('/api/v1/transactions')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'txn-1')
            ->assertJsonPath('meta.total', 2);

        $this->getJson('/api/v1/transactions?from=2026-12-01&to=2026-12-31')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/transactions?category=cat-1')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/transactions?kind=income')->assertJsonPath('data.0.id', 'txn-2');
        $this->getJson('/api/v1/transactions?per_page=1')->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
    }

    public function test_transfers_are_written_and_deleted_as_a_pair(): void
    {
        $this->seedLedger();
        $this->putJson('/api/v1/accounts/acc-2', ['name' => 'Savings', 'kind' => 'savings', 'openingCents' => 0]);

        $transfer = [
            'date' => '2026-12-02', 'fromAccountId' => 'acc-1', 'toAccountId' => 'acc-2', 'amountCents' => 20000,
            'fromTransactionId' => 'txn-out', 'toTransactionId' => 'txn-in',
        ];

        $this->putJson('/api/v1/transfers/xfer-1', $transfer)
            ->assertCreated()
            ->assertJsonPath('data.0.amountCents', -20000)
            ->assertJsonPath('data.1.amountCents', 20000)
            ->assertJsonPath('data.1.transferId', 'xfer-1');

        $this->putJson('/api/v1/transfers/xfer-1', ['amountCents' => 5000] + $transfer)->assertOk();
        $this->assertSame([-5000, 5000], $this->user->transactions()->orderBy('amount_cents')->pluck('amount_cents')->all());

        // A half can not be edited on its own into an unbalanced pair.
        $this->putJson('/api/v1/transactions/txn-in', [
            'date' => '2026-12-02', 'accountId' => 'acc-2', 'amountCents' => 1, 'kind' => 'income',
        ])->assertConflict();

        // Deleting either half takes its partner with it.
        $this->deleteJson('/api/v1/transactions/txn-in')->assertNoContent();
        $this->assertDatabaseCount('transactions', 0);

        $this->deleteJson('/api/v1/transfers/xfer-1')->assertNotFound();
    }

    public function test_deleting_a_category_uncategorizes_entries_and_removes_its_envelope(): void
    {
        $this->seedLedger();
        $this->putJson('/api/v1/envelopes/env-1', ['categoryId' => 'cat-1', 'budgetCents' => 40000])
            ->assertCreated()
            ->assertJsonPath('data.categoryId', 'cat-1');
        $this->putJson('/api/v1/envelopes/env-2', ['categoryId' => 'cat-1', 'budgetCents' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('categoryId');
        $this->putJson('/api/v1/transactions/txn-1', [
            'date' => '2026-12-01', 'accountId' => 'acc-1', 'amountCents' => -4250, 'kind' => 'expense', 'categoryId' => 'cat-1',
        ]);

        $this->deleteJson('/api/v1/categories/cat-1')->assertNoContent();

        $this->getJson('/api/v1/envelopes')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/transactions/txn-1')->assertJsonPath('data.categoryId', null);
    }

    public function test_an_account_with_history_must_be_archived_instead_of_deleted(): void
    {
        $this->seedLedger();
        $this->putJson('/api/v1/bill-rules/bill-1', [
            'name' => 'Rent', 'amountCents' => -95000, 'accountId' => 'acc-1',
            'cadence' => 'monthly', 'anchorDay' => 31, 'startsOn' => '2026-01-31',
        ])->assertCreated()->assertJsonPath('data.anchorMonth', 1)->assertJsonPath('data.endsOn', null);

        $this->deleteJson('/api/v1/accounts/acc-1')->assertConflict();

        $this->deleteJson('/api/v1/bill-rules/bill-1')->assertNoContent();
        $this->deleteJson('/api/v1/accounts/acc-1')->assertNoContent();
    }

    public function test_settings_can_be_read_and_updated(): void
    {
        $this->getJson('/api/v1/settings')->assertExactJson(['data' => ['currencySymbol' => '$', 'periodStartDay' => 1]]);

        $this->patchJson('/api/v1/settings', ['periodStartDay' => 25])
            ->assertOk()
            ->assertJsonPath('data.periodStartDay', 25)
            ->assertJsonPath('data.currencySymbol', '$');

        $this->patchJson('/api/v1/settings', ['periodStartDay' => 30, 'currencySymbol' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['periodStartDay', 'currencySymbol']);
    }

    public function test_a_backup_from_the_app_replaces_everything_and_round_trips(): void
    {
        $this->seedLedger();
        $this->putJson('/api/v1/accounts/acc-old', ['name' => 'Old', 'kind' => 'cash', 'openingCents' => 0]);

        $backup = [
            'app' => 'Tallora',
            'kind' => 'backup',
            'exportedAt' => '2026-12-06T00:00:00.000Z',
            'stores' => [
                'accounts' => ['v' => 1, 'items' => [
                    ['id' => 'acc-1', 'name' => 'Current', 'kind' => 'checking', 'openingCents' => 125000, 'archived' => false],
                    ['id' => 'acc-2', 'name' => 'Savings', 'kind' => 'savings', 'openingCents' => 0, 'archived' => false],
                ]],
                'categories' => ['v' => 1, 'items' => [
                    ['id' => 'cat-1', 'name' => 'Groceries', 'hueIndex' => 2, 'isIncome' => false],
                ]],
                'envelopes' => ['v' => 1, 'items' => [
                    ['id' => 'env-1', 'categoryId' => 'cat-1', 'budgetCents' => 40000, 'rollover' => true],
                    // Points at a category the app has since deleted: dropped.
                    ['id' => 'env-2', 'categoryId' => 'cat-gone', 'budgetCents' => 100, 'rollover' => false],
                ]],
                'bills' => ['v' => 1, 'items' => [
                    ['id' => 'bill-1', 'name' => 'Rent', 'amountCents' => -95000, 'accountId' => 'acc-1', 'cadence' => 'monthly',
                        'anchorDay' => 31, 'anchorMonth' => 1, 'startsOn' => '2026-01-31', 'paused' => false],
                ]],
                'transactions' => ['v' => 1, 'items' => [
                    ['id' => 'txn-1', 'date' => '2026-12-01', 'accountId' => 'acc-1', 'amountCents' => -4250, 'kind' => 'expense',
                        'categoryId' => 'cat-1', 'note' => 'Market'],
                    // The app keeps entries of a deleted category: restored uncategorized.
                    ['id' => 'txn-2', 'date' => '2026-12-02', 'accountId' => 'acc-1', 'amountCents' => -900, 'kind' => 'expense',
                        'categoryId' => 'cat-gone', 'note' => '', 'isSample' => true],
                    ['id' => 'txn-3', 'date' => '2026-12-03', 'accountId' => 'acc-1', 'amountCents' => -20000, 'kind' => 'transfer',
                        'note' => '', 'transferId' => 'xfer-1'],
                    ['id' => 'txn-4', 'date' => '2026-12-03', 'accountId' => 'acc-2', 'amountCents' => 20000, 'kind' => 'transfer',
                        'note' => '', 'transferId' => 'xfer-1'],
                ]],
            ],
        ];

        $this->putJson('/api/v1/backup', $backup)
            ->assertOk()
            ->assertExactJson(['restored' => ['accounts' => 2, 'categories' => 1, 'envelopes' => 1, 'bills' => 1, 'transactions' => 4]]);

        $this->getJson('/api/v1/accounts/acc-old')->assertNotFound();
        $this->getJson('/api/v1/transactions/txn-2')->assertJsonPath('data.categoryId', null)->assertJsonPath('data.isSample', true);

        $export = $this->getJson('/api/v1/backup')->assertOk()->assertJsonPath('kind', 'backup');
        $this->assertSame(['txn-1', 'txn-2', 'txn-3', 'txn-4'], array_column($export->json('stores.transactions.items'), 'id'));
        $this->assertSame('acc-1', $export->json('stores.bills.items.0.accountId'));

        // The export is itself a valid backup.
        $this->putJson('/api/v1/backup', $export->json())->assertOk()->assertJsonPath('restored.transactions', 4);

        // Deleting one restored transfer half still takes its partner.
        Transaction::query()->where('client_id', 'txn-3')->sole()->delete();
        $this->assertSame(2, $this->user->transactions()->count());
    }

    public function test_an_incomplete_or_inconsistent_backup_is_refused_without_changes(): void
    {
        $this->seedLedger();

        $this->putJson('/api/v1/backup', [
            'kind' => 'backup',
            'stores' => [
                'accounts' => ['v' => 1, 'items' => []],
                'categories' => ['v' => 2, 'items' => []],
                'transactions' => ['v' => 1, 'items' => [
                    ['id' => 'txn-1', 'date' => '2026-12-01', 'accountId' => 'acc-missing', 'amountCents' => -1, 'kind' => 'expense'],
                ]],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'stores.envelopes', 'stores.bills', 'stores.categories.v', 'stores.transactions.items.0.accountId',
        ]);

        $this->getJson('/api/v1/accounts')->assertJsonCount(1, 'data');
    }

    private function seedLedger(): void
    {
        $this->putJson('/api/v1/accounts/acc-1', ['name' => 'Current', 'kind' => 'checking', 'openingCents' => 125000])->assertCreated();
        $this->putJson('/api/v1/categories/cat-1', ['name' => 'Groceries', 'hueIndex' => 2])->assertCreated();
    }
}
