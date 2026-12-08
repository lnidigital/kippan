<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\DeleteTransaction;
use App\Actions\Tallora\RestoreBackup;
use App\Actions\Tallora\UpsertAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Importing a bank's CSV through the web, on the app's sample ledger
 * (18 Sep 2026), into a Chase card account.
 */
class WebImportTest extends TestCase
{
    use RefreshDatabase;

    private const CHASE_HEADER = "Transaction Date,Post Date,Description,Category,Type,Amount,Memo\n";

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/cashflow_parity.json')), true, flags: JSON_THROW_ON_ERROR);
        $scenario = collect($fixture['scenarios'])->firstWhere('name', 'sample');

        $this->user = User::factory()->withLedgerSettings($scenario['periodStartDay'])->create();
        $this->user->forceFill(['timezone' => 'UTC'])->save();
        (new RestoreBackup)->handle($this->user, $scenario['stores']);
        (new UpsertAccount)->handle($this->user, 'acc-chase', ['name' => 'Chase Freedom', 'kind' => 'card', 'openingCents' => 0]);

        $this->travelTo(now()->setDate(2026, 9, 18)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    private function chase(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Chase_Activity.CSV', self::CHASE_HEADER.$rows);
    }

    public function test_the_page_opens_with_a_card_account_chosen(): void
    {
        $this->get(route('ledger.import'))->assertOk()->assertDontSee('@js(', false)->assertSee('Bank file (CSV)');

        Livewire::test('pages::settings.import')->assertSet('accountId', 'acc-chase');
    }

    public function test_a_first_file_is_confirmed_reviewed_and_imported_and_its_layout_remembered(): void
    {
        $page = Livewire::test('pages::settings.import')
            ->set('file', $this->chase(
                "09/17/2026,09/18/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n".
                "09/16/2026,09/17/2026,WHOLEFDS MKT 10234,Groceries,Sale,-82.10,\n".
                "09/15/2026,09/15/2026,Payment Thank You-Mobile,,Payment,250.00,\n".
                "09/14/2026,09/15/2026,AMAZON MKTPL*AB12C,Shopping,Return,19.99,\n"
            ))
            ->assertHasNoErrors()
            ->assertSet('step', 'layout')
            ->assertSet('layout.name', 'Chase credit card')
            ->assertSee('This looks like a Chase credit card file')
            ->call('review')
            ->assertSet('step', 'review');

        $rows = collect($page->get('rows'))->keyBy('description');

        // Bank categories map onto the user's own.
        $this->assertSame(['expense', 'cat-eating-out'], [$rows['STARBUCKS STORE 12345']['kind'], $rows['STARBUCKS STORE 12345']['categoryId']]);
        $this->assertSame('cat-groceries', $rows['WHOLEFDS MKT 10234']['categoryId']);
        // The card payment is left out by default; the refund comes in as money received.
        $this->assertSame(['skip', 'payment'], [$rows['Payment Thank You-Mobile']['kind'], $rows['Payment Thank You-Mobile']['status']]);
        $this->assertSame(['income', 1999], [$rows['AMAZON MKTPL*AB12C']['kind'], $rows['AMAZON MKTPL*AB12C']['cents']]);

        $page->assertSee('3 entries to import')->call('import')->assertDispatched('ledger-changed')->assertSet('step', 'upload');

        $imported = $this->user->transactions()->whereHas('account', fn ($q) => $q->where('client_id', 'acc-chase'))->get()->keyBy('note');
        $this->assertCount(3, $imported);
        $this->assertSame(-575, $imported['STARBUCKS STORE 12345']->amount_cents);
        $this->assertSame('expense', $imported['STARBUCKS STORE 12345']->kind->value);
        $this->assertStringStartsWith('txn-imp-', $imported['STARBUCKS STORE 12345']->client_id);

        $saved = $this->user->importLayouts()->sole();
        $this->assertSame('Chase credit card', $saved->name);
    }

    public function test_the_next_file_skips_the_layout_and_adds_only_new_rows(): void
    {
        $first = "09/17/2026,09/18/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n".
            "09/16/2026,09/17/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n";

        Livewire::test('pages::settings.import')->set('file', $this->chase($first))->call('review')->call('import');
        $this->assertSame(2, $this->user->transactions()->where('note', 'STARBUCKS STORE 12345')->count());

        // An overlapping file: the two rows from before, and one new one.
        $page = Livewire::test('pages::settings.import')
            ->set('file', $this->chase("09/18/2026,09/18/2026,SHELL OIL 5744,Gas,Sale,-41.07,\n".$first))
            ->assertSet('step', 'review')
            ->assertSet('savedLayout', true)
            ->assertSee('2 imported before');

        $statuses = array_column($page->get('rows'), 'status', 'description');
        $this->assertSame('new', $statuses['SHELL OIL 5744']);

        $page->call('import');

        $this->assertSame(2, $this->user->transactions()->where('note', 'STARBUCKS STORE 12345')->count());
        $this->assertSame(1, $this->user->transactions()->where('note', 'SHELL OIL 5744')->count());
    }

    public function test_a_row_matching_an_entry_made_by_hand_is_left_out_and_merchants_are_remembered(): void
    {
        // Entered by hand in the app two days before the bank posted it.
        $this->user->transactions()->create([
            'client_id' => 'txn-hand-1',
            'date' => '2026-09-15',
            'account_id' => $this->user->accounts()->where('client_id', 'acc-chase')->value('id'),
            'amount_cents' => -2340,
            'kind' => 'expense',
            'category_id' => $this->user->categories()->where('client_id', 'cat-fun')->value('id'),
            'note' => 'Cinema',
        ]);
        // An earlier entry filed "Corner shop" under Groceries.
        $page = Livewire::test('pages::settings.import')
            ->set('file', $this->chase(
                "09/17/2026,09/17/2026,AMC THEATRES 0456,Entertainment,Sale,-23.40,\n".
                "09/17/2026,09/17/2026,CORNER SHOP,Merchandise,Sale,-3.20,\n"
            ))
            ->call('review');

        $rows = collect($page->get('rows'))->keyBy('description');
        $this->assertSame(['skip', 'duplicate'], [$rows['AMC THEATRES 0456']['kind'], $rows['AMC THEATRES 0456']['status']]);
        $this->assertStringContainsString('Cinema', $rows['AMC THEATRES 0456']['reason']);
        $this->assertSame('cat-groceries', $rows['CORNER SHOP']['categoryId']);
    }

    public function test_rows_take_the_category_already_used_for_the_same_item_unless_unticked(): void
    {
        $chase = $this->user->accounts()->where('client_id', 'acc-chase')->value('id');
        // Filed by hand before: the exact note, and only a matching merchant.
        foreach ([['txn-a', 'Blue Bottle Coffee', 'cat-eating-out'], ['txn-b', 'WHOLEFDS MKT 10234', 'cat-home']] as [$id, $note, $cat]) {
            $this->user->transactions()->create(['client_id' => $id, 'date' => '2026-08-02', 'account_id' => $chase,
                'amount_cents' => -1000, 'kind' => 'expense', 'note' => $note,
                'category_id' => $this->user->categories()->where('client_id', $cat)->value('id')]);
        }

        $page = Livewire::test('pages::settings.import')
            ->assertSet('useHistory', true)
            ->set('file', $this->chase(
                "09/16/2026,09/16/2026,blue bottle  COFFEE,Food & Drink,Sale,-6.25,\n".
                "09/16/2026,09/16/2026,WHOLEFDS MKT 10555,Shopping,Sale,-42.00,\n".
                "09/16/2026,09/16/2026,NEW PLACE,Food & Drink,Sale,-9.00,\n"
            ))
            ->call('review')
            ->assertSeeHtml('data-test="import-use-history"');

        $rows = fn () => collect($page->get('rows'))->keyBy('description');
        $this->assertSame('cat-eating-out', $rows()['blue bottle COFFEE']['categoryId'], 'same note, ignoring case and spacing');
        $this->assertSame('cat-home', $rows()['WHOLEFDS MKT 10555']['categoryId'], 'same merchant, not the bank\'s Shopping');
        $this->assertNull($rows()['NEW PLACE']['learnedId']);
        $page->assertSee('2 set this way');

        // The user picks a category for one row, then unticks: only the other goes back to the bank's.
        $index = collect($page->get('rows'))->search(fn ($r) => $r['description'] === 'blue bottle COFFEE');
        $page->set("rows.{$index}.categoryId", 'cat-groceries')->set('useHistory', false);
        $this->assertSame('cat-groceries', $rows()['blue bottle COFFEE']['categoryId'], 'a category the user chose is kept');
        $this->assertNotSame('cat-home', $rows()['WHOLEFDS MKT 10555']['categoryId']);

        $page->set('useHistory', true);
        $this->assertSame('cat-home', $rows()['WHOLEFDS MKT 10555']['categoryId']);
        $this->assertSame('cat-groceries', $rows()['blue bottle COFFEE']['categoryId']);

        // Unticked before reviewing: nothing comes from earlier entries.
        $fresh = Livewire::test('pages::settings.import')
            ->set('useHistory', false)
            ->set('file', $this->chase("09/16/2026,09/16/2026,WHOLEFDS MKT 10555,Shopping,Sale,-42.00,\n"))
            ->call('review');
        $this->assertNotSame('cat-home', $fresh->get('rows')[0]['categoryId']);
    }

    public function test_a_row_close_to_an_entry_made_by_hand_is_flagged_but_still_imported(): void
    {
        // Entered as $20 before the tip; the bank posts $24.
        $this->user->transactions()->create([
            'client_id' => 'txn-hand-2',
            'date' => '2026-09-15',
            'account_id' => $this->user->accounts()->where('client_id', 'acc-chase')->value('id'),
            'amount_cents' => -2000,
            'kind' => 'expense',
            'note' => 'Dinner',
        ]);

        $page = Livewire::test('pages::settings.import')
            ->set('file', $this->chase("09/16/2026,09/17/2026,THAI PALACE,Food & Drink,Sale,-24.00,\n09/16/2026,09/17/2026,BIG PURCHASE,Shopping,Sale,-90.00,\n"))
            ->call('review')
            ->assertSee('1 might be entries you made');

        $rows = collect($page->get('rows'))->keyBy('description');
        $this->assertSame(['expense', 'possible'], [$rows['THAI PALACE']['kind'], $rows['THAI PALACE']['status']]);
        $this->assertStringContainsString('Dinner, $20.00', $rows['THAI PALACE']['reason']);
        $this->assertSame('new', $rows['BIG PURCHASE']['status']);
    }

    public function test_a_deleted_import_is_not_brought_back_unless_chosen(): void
    {
        $file = fn () => $this->chase("09/17/2026,09/18/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n");

        Livewire::test('pages::settings.import')->set('file', $file())->call('review')->call('import');
        $id = $this->user->transactions()->where('note', 'STARBUCKS STORE 12345')->value('client_id');

        (new DeleteTransaction)->handle($this->user, $id);
        $this->assertTrue($this->user->deletedImports()->where('key', $id)->exists());

        $page = Livewire::test('pages::settings.import')->set('file', $file())->assertSet('step', 'review')->assertSee('1 you deleted before');
        $this->assertSame(['skip', 'deleted'], [$page->get('rows')[0]['kind'], $page->get('rows')[0]['status']]);
        $page->call('import');
        $this->assertFalse($this->user->transactions()->where('client_id', $id)->exists());

        // Chosen on purpose: it comes back, and is no longer remembered as deleted.
        Livewire::test('pages::settings.import')->set('file', $file())->set('rows.0.kind', 'expense')->call('import');
        $this->assertTrue($this->user->transactions()->where('client_id', $id)->exists());
        $this->assertFalse($this->user->deletedImports()->exists());
    }

    public function test_the_user_can_change_a_rows_kind_and_category_before_importing(): void
    {
        Livewire::test('pages::settings.import')
            ->set('file', $this->chase("09/15/2026,09/15/2026,Payment Thank You-Mobile,,Payment,250.00,\n09/14/2026,09/14/2026,MYSTERY SHOP,,Sale,-9.99,\n"))
            ->call('review')
            ->set('rows.0.kind', 'income')
            ->assertSet('rows.0.kind', 'income')
            ->set('rows.1.categoryId', 'cat-shopping')
            ->call('import');

        $this->assertSame(25000, $this->user->transactions()->where('note', 'Payment Thank You-Mobile')->value('amount_cents'));
        $this->assertSame('cat-shopping', $this->user->transactions()->where('note', 'MYSTERY SHOP')->sole()->category?->client_id);
    }

    public function test_an_unknown_banks_layout_is_set_by_hand_and_saved_for_next_time(): void
    {
        $file = fn () => UploadedFile::fake()->createWithContent('bank.csv', "Booking Date,Merchant,Value\n17/09/2026,Corner Cafe,4.20\n16/09/2026,Bakery,3.10\n15/09/2026,Refund,-10.00\n");

        Livewire::test('pages::settings.import')
            ->set('file', $file())
            ->assertSet('step', 'layout')
            ->assertSet('layout.dateFormat', 'd/m/Y')
            ->assertSet('layout.spending', 'positive')
            ->set('layout.name', 'Credit union')
            ->call('review')
            ->call('import');

        $this->assertSame(-420, $this->user->transactions()->where('note', 'Corner Cafe')->value('amount_cents'));
        $this->assertSame('Credit union', $this->user->importLayouts()->sole()->name);

        Livewire::test('pages::settings.import')->set('file', $file())->assertSet('step', 'review')->assertSee('read as Credit union');
    }

    public function test_files_that_cannot_be_read_say_why(): void
    {
        Livewire::test('pages::settings.import')
            ->set('file', UploadedFile::fake()->createWithContent('empty.csv', ''))
            ->assertHasErrors('file')
            ->assertSet('step', 'upload');

        $page = Livewire::test('pages::settings.import')
            ->set('file', $this->chase("not a date,09/18/2026,X,,Sale,-1.00,\n09/17/2026,09/18/2026,Y,,Sale,abc,\n"))
            ->call('review');

        $this->assertSame(['error', 'error'], array_column($page->get('rows'), 'status'));
        $page->assertSee('could not be read');
    }

    public function test_each_import_is_kept_with_its_dates_and_can_be_downloaded(): void
    {
        $rows = "09/17/2026,09/18/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n".
            "09/02/2026,09/03/2026,WHOLEFDS MKT 10234,Groceries,Sale,-82.10,\n".
            "08/28/2026,08/28/2026,Payment Thank You-Mobile,,Payment,250.00,\n";

        Livewire::test('pages::settings.import')->set('file', $this->chase($rows))->call('review')->call('import')
            ->assertSee('Earlier imports')
            ->assertSee('28 Aug 2026 – 17 Sep 2026')
            ->assertSee('Chase_Activity.CSV')
            ->assertSee('2 of 3');

        $batch = $this->user->organization()->importBatches()->sole();
        $this->assertSame('Chase Freedom', $batch->account_name);
        $this->assertSame(self::CHASE_HEADER.$rows, $batch->bytes());
        $this->assertArrayNotHasKey('contents', $batch->toArray());

        $download = $this->get(route('ledger.import.file', $batch->id))->assertOk();
        $this->assertSame(self::CHASE_HEADER.$rows, $download->streamedContent());
        $this->assertStringContainsString('Chase_Activity.CSV', (string) $download->headers->get('content-disposition'));

        // Nobody outside the organization can download it.
        $this->actingAs(User::factory()->create())->get(route('ledger.import.file', $batch->id))->assertNotFound();
    }

    public function test_removing_a_file_from_the_history_keeps_its_entries(): void
    {
        Livewire::test('pages::settings.import')
            ->set('file', $this->chase("09/17/2026,09/18/2026,STARBUCKS STORE 12345,Food & Drink,Sale,-5.75,\n"))
            ->call('review')->call('import');
        $batch = $this->user->organization()->importBatches()->sole();

        Livewire::test('pages::settings.import')->call('forgetImport', $batch->id)->assertDontSee('Chase_Activity.CSV');

        $this->assertSame(0, $this->user->organization()->importBatches()->count());
        $this->assertSame(1, $this->user->transactions()->where('note', 'STARBUCKS STORE 12345')->count());
    }
}
