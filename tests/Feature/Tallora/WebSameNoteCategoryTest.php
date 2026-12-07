<?php

namespace Tests\Feature\Tallora;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WebSameNoteCategoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-07 12:00:00');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $account = $this->user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Card', 'kind' => 'card', 'opening_cents' => 0]);
        $this->user->categories()->create(['client_id' => 'cat-groceries', 'name' => 'Groceries', 'hue_index' => 1, 'is_income' => false]);
        $this->user->categories()->create(['client_id' => 'cat-fun', 'name' => 'Fun', 'hue_index' => 2, 'is_income' => false]);
        $fun = $this->user->categories()->where('client_id', 'cat-fun')->value('id');

        foreach ([
            ['txn-1', 'Costco', null, -5000, 'expense'],
            ['txn-2', 'COSTCO ', null, -7000, 'expense'],   // same note, other case and spacing
            ['txn-3', 'Costco', null, 2000, 'income'],      // a refund: other kind, left alone
            ['txn-4', 'Costco', $fun, -3000, 'expense'],    // already has a category
            ['txn-5', 'Target', null, -1000, 'expense'],    // different note
        ] as [$id, $note, $category, $cents, $kind]) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => '2026-12-0'.substr($id, -1), 'account_id' => $account->id,
                'amount_cents' => $cents, 'kind' => $kind, 'category_id' => $category, 'note' => $note]);
        }
    }

    private function category(string $id): ?string
    {
        $t = $this->user->transactions()->with('category')->where('client_id', $id)->sole();

        return $t->category?->client_id;
    }

    public function test_setting_a_category_offers_it_to_uncategorized_entries_with_the_same_note(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')->call('edit')
            ->set('categoryId', 'cat-groceries')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Set the others too?')
            ->assertSet('sameNote.ids', ['txn-2'])
            ->call('applySameNote', true)
            ->assertSet('sameNote', null);

        $this->assertSame('cat-groceries', $this->category('txn-1'));
        $this->assertSame('cat-groceries', $this->category('txn-2'));
        $this->assertNull($this->category('txn-3'));
        $this->assertSame('cat-fun', $this->category('txn-4'));
        $this->assertNull($this->category('txn-5'));
    }

    public function test_declining_changes_only_the_entry_and_no_question_when_nothing_matches(): void
    {
        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')->call('edit')
            ->set('categoryId', 'cat-groceries')
            ->call('save')
            ->call('applySameNote', false);

        $this->assertSame('cat-groceries', $this->category('txn-1'));
        $this->assertNull($this->category('txn-2'));

        // Target has no twin, and saving without changing the category asks nothing.
        Livewire::test('ledger.entry-form')->call('open', 'txn-5')->call('edit')
            ->set('categoryId', 'cat-groceries')->call('save')->assertSet('sameNote', null);
        Livewire::test('ledger.entry-form')->call('open', 'txn-4')->call('edit')
            ->set('note', 'Costco')->call('save')->assertSet('sameNote', null);
    }
}
