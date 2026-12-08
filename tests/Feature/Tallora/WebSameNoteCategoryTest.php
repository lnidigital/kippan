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

    public function test_the_details_view_sets_the_category_without_the_edit_form_and_stays_open(): void
    {
        $form = Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->assertSet('viewing', true)
            ->set('categoryId', 'cat-groceries')
            ->assertSet('viewing', true)
            ->assertNotDispatched('ledger-changed');

        $this->assertSame('cat-groceries', $this->category('txn-1'));
        $this->assertSame(['txn-2'], $form->get('sameNote')['ids']);

        // Answering keeps the details open; the page refreshes when it closes.
        $form->call('applySameNote', true)
            ->assertSet('sameNote', null)
            ->assertSet('viewing', true)
            ->assertNotDispatched('ledger-changed')
            ->call('closed')
            ->assertDispatched('ledger-changed');

        $this->assertSame('cat-groceries', $this->category('txn-2'));
        $this->assertNull($this->category('txn-3'));
    }

    public function test_the_details_view_moves_an_entry_to_another_account(): void
    {
        $this->user->accounts()->create(['client_id' => 'acc-2', 'name' => 'Checking', 'kind' => 'checking', 'opening_cents' => 0]);

        Livewire::test('ledger.entry-form')
            ->call('open', 'txn-5')
            ->assertSee('Checking')
            ->set('accountId', 'acc-2')
            ->assertSet('viewing', true)
            ->assertHasNoErrors();

        $t = $this->user->transactions()->with('account')->where('client_id', 'txn-5')->sole();
        $this->assertSame('acc-2', $t->account->client_id);
        $this->assertSame(-1000, $t->amount_cents);
        $this->assertSame('Target', $t->note);
    }

    public function test_an_unticked_entry_is_left_alone(): void
    {
        $this->user->transactions()->create(['client_id' => 'txn-6', 'date' => '2026-12-06', 'account_id' => $this->user->accounts()->value('id'),
            'amount_cents' => -900, 'kind' => 'expense', 'note' => 'Costco']);

        $form = Livewire::test('ledger.entry-form')
            ->call('open', 'txn-1')
            ->set('categoryId', 'cat-groceries');

        $this->assertEqualsCanonicalizing(['txn-2', 'txn-6'], $form->get('sameNoteChecked'));

        $form->set('sameNoteChecked', ['txn-2'])
            ->assertSee('Set 1 more')
            ->call('applySameNote', true);

        $this->assertSame('cat-groceries', $this->category('txn-2'));
        $this->assertNull($this->category('txn-6'));
    }
}
