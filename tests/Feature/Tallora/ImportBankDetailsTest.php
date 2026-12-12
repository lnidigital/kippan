<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\ExportBackup;
use App\Actions\Tallora\RestoreBackup;
use App\Actions\Tallora\UpsertAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Tallora\Import\Layout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The extra details in a bank's CSV (reference, type, location, foreign
 * amount, balance…) are mapped, kept on each entry and shown in its details.
 */
class ImportBankDetailsTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "Date,Post Date,Reference Number,Description,Type,Address,Foreign Amount,Balance,Amount\n";

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00:00');
        $this->user = User::factory()->create(['timezone' => 'UTC']);
        (new UpsertAccount)->handle($this->user, 'acc-card', ['name' => 'Travel card', 'kind' => 'card', 'openingCents' => 0]);
        $this->actingAs($this->user);
    }

    private function file(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('activity.csv', self::HEADER.$rows);
    }

    public function test_details_are_detected_kept_shown_and_a_known_reference_is_not_imported_twice(): void
    {
        $page = Livewire::test('pages::settings.import')
            ->set('accountId', 'acc-card')
            ->set('file', $this->file(
                "12/05/2026,12/06/2026,REF-1001,CAFE DE FLORE PARIS,Sale,\"172 Bd Saint-Germain, Paris\",12.50 EUR,-1250.00,-13.70\n".
                "12/07/2026,12/08/2026,REF-1002,ZELLE TO JAMIE,Zelle,,,-1300.00,-50.00\n"
            ))
            ->assertSet('step', 'layout');

        $layout = $page->get('layout');
        $this->assertSame([1, 2, 4, 5, 6, 7], [$layout['postedColumn'], $layout['referenceColumn'], $layout['typeColumn'], $layout['locationColumn'], $layout['foreignAmountColumn'], $layout['balanceColumn']]);
        $page->assertSee('More details to keep (optional)');

        $page->call('review')->call('import');

        $cafe = Transaction::where('note', 'CAFE DE FLORE PARIS')->sole();
        $this->assertSame('REF-1001', $cafe->bank_reference);
        $this->assertSame('2026-12-06', $cafe->posted_on->toDateString());
        $this->assertSame('Sale', $cafe->payment_type);
        $this->assertSame('172 Bd Saint-Germain, Paris', $cafe->location);
        $this->assertSame('12.5000', $cafe->foreign_amount);
        $this->assertSame('EUR', $cafe->foreign_currency);
        $this->assertSame(-125000, $cafe->balance_cents);
        $this->assertSame('CAFE DE FLORE PARIS', $cafe->bank_description);
        $this->assertSame('Zelle', Transaction::where('note', 'ZELLE TO JAMIE')->sole()->payment_type);

        // Renamed by hand; the bank's text stays.
        $cafe->update(['note' => 'Coffee in Paris']);

        Livewire::test('ledger.entry-form')->call('open', $cafe->client_id)
            ->assertSee('From the bank')->assertSee('CAFE DE FLORE PARIS')->assertSee('12.5 EUR')
            ->assertSee('172 Bd Saint-Germain, Paris')->assertSee('REF-1001');

        // The bank wrote the description differently this time, but the reference is the same charge.
        $again = Livewire::test('pages::settings.import')
            ->set('accountId', 'acc-card')
            ->set('file', $this->file("12/05/2026,12/06/2026,REF-1001,CAFE DE FLORE 75006,Sale,,,-1250.00,-13.70\n"));
        $row = collect($again->get('rows'))->sole();
        $this->assertSame(['skip', 'imported'], [$row['kind'], $row['status']]);

        // Entries added by hand show no bank section.
        $this->assertSame([], (new Transaction)->bankDetails('$'));
    }

    public function test_the_app_and_backups_carry_the_details(): void
    {
        Livewire::test('pages::settings.import')->set('accountId', 'acc-card')
            ->set('file', $this->file("12/05/2026,12/06/2026,REF-9,MUSEUM SHOP,Sale,Kyoto,\"JPY 1,200\",-80.00,-8.10\n"))
            ->call('review')->call('import');

        Sanctum::actingAs($this->user);
        $bank = collect($this->getJson('/api/v1/transactions')->assertOk()->json('data'))->firstWhere('note', 'MUSEUM SHOP')['bank'];
        $this->assertSame(['description' => 'MUSEUM SHOP', 'reference' => 'REF-9', 'postedOn' => '2026-12-06', 'type' => 'Sale',
            'foreignAmount' => '1200.0000', 'foreignCurrency' => 'JPY', 'balanceCents' => -8000, 'location' => 'Kyoto'], $bank);

        $backup = (new ExportBackup)->handle($this->user);
        $other = User::factory()->create();
        (new RestoreBackup)->handle($other, $backup['stores'] ?? $backup);
        $this->assertSame('Kyoto', $other->transactions()->where('note', 'MUSEUM SHOP')->sole()->location);
    }

    public function test_foreign_amounts_read_in_common_shapes(): void
    {
        $this->assertSame(['12.50', 'EUR'], Layout::parseForeign('12.50 EUR'));
        $this->assertSame(['12.50', '€'], Layout::parseForeign('€12.50'));
        $this->assertSame(['1200', 'JPY'], Layout::parseForeign('JPY 1,200'));
        $this->assertSame(['-8.00', null], Layout::parseForeign('(8.00)'));
        $this->assertSame([null, null], Layout::parseForeign('n/a'));
    }
}
