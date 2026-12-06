<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The web's Insights and its backup, CSV and delete-everything page, on the
 * app's sample ledger as of its pinned date (18 Sep 2026).
 */
class WebInsightsAndDataTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** @var array<string, mixed> */
    private array $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/cashflow_parity.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->scenario = collect($fixture['scenarios'])->firstWhere('name', 'sample');

        $this->user = User::factory()->create(['period_start_day' => $this->scenario['periodStartDay']]);
        $this->user->forceFill(['timezone' => 'UTC'])->save();
        (new RestoreBackup)->handle($this->user, $this->scenario['stores']);

        $this->travelTo(now()->setDate(2026, 9, 18)->setTime(12, 0));
        $this->actingAs($this->user);
    }

    public function test_insights_shows_the_projection_and_the_treemap(): void
    {
        $expected = $this->scenario['expected'];
        $low = $expected['ladder']['points'][$expected['ladder']['lowIndex']];

        $this->get(route('insights'))
            ->assertOk()
            ->assertDontSee('@js(', false)
            ->assertSee('Balance ahead')
            ->assertSee('Lowest point')
            ->assertSee('$'.number_format($low['balance'] / 100, 2))
            ->assertSee('September 2026')
            ->assertSee('$'.number_format($expected['spentIn'] / 100, 2))
            ->assertSee('data-test="treemap-cell"', false);
    }

    public function test_insights_steps_back_and_lists_a_blocks_entries(): void
    {
        $previous = $this->scenario['expected']['previousPeriod'];

        Livewire::test('pages::ledger.insights')
            ->call('setHorizon', 60)
            ->assertSet('horizon', 60)
            ->call('step', -1)
            ->assertSet('periodsBack', 1)
            ->assertSee('August 2026')
            ->assertSee('$'.number_format($previous['spentIn'] / 100, 2))
            ->call('step', 1)
            ->call('step', 1)
            ->assertSet('periodsBack', 0)
            ->call('pick', 'cat-groceries')
            ->assertSee('Corner shop');
    }

    public function test_a_ledger_without_bills_says_there_is_nothing_to_project(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('insights'))
            ->assertOk()
            ->assertSee('nothing to project')
            ->assertSee('Nothing was spent in this period.');
    }

    public function test_the_csv_download_is_the_apps_export(): void
    {
        $response = $this->get(route('ledger.csv'))->assertOk();

        $this->assertSame($this->scenario['expected']['csv'], $response->streamedContent());
        $this->assertStringContainsString('kippan-2026-09-18.csv', (string) $response->headers->get('content-disposition'));
    }

    public function test_a_downloaded_backup_restores_to_the_same_ledger(): void
    {
        $response = $this->get(route('ledger.backup'))->assertOk();
        $this->assertStringContainsString('kippan-backup-2026-09-18.json', (string) $response->headers->get('content-disposition'));

        $backup = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('backup', $backup['kind']);
        $this->assertCount(158, $backup['stores']['transactions']['items']);

        // Wipe, then restore the downloaded file through the page.
        Livewire::test('pages::settings.data')->call('deleteEverything')->assertDispatched('ledger-changed');
        $this->assertSame(0, $this->user->transactions()->count());
        $this->assertSame(0, $this->user->accounts()->count());

        $file = UploadedFile::fake()->createWithContent('kippan-backup.json', json_encode($backup, JSON_THROW_ON_ERROR));

        Livewire::test('pages::settings.data')
            ->set('file', $file)
            ->assertHasNoErrors()
            ->assertSet('preview.counts.transactions', 158)
            ->assertSee('158 transactions')
            ->call('restore')
            ->assertDispatched('ledger-changed');

        $this->assertSame(158, $this->user->transactions()->count());
        $this->get(route('today'))->assertSee('$17.89');
    }

    public function test_a_file_that_is_not_a_whole_backup_is_refused_before_anything_changes(): void
    {
        $cases = [
            'not json' => 'hello',
            'other json' => json_encode(['hello' => 'world']),
            'missing a store' => json_encode(['kind' => 'backup', 'stores' => ['accounts' => ['v' => 1, 'items' => []]]]),
            'bad rows' => json_encode(['kind' => 'backup', 'stores' => array_fill_keys(
                ['accounts', 'categories', 'envelopes', 'bills', 'transactions'],
                ['v' => 1, 'items' => [['id' => 'x']]],
            )]),
        ];

        foreach ($cases as $label => $content) {
            Livewire::test('pages::settings.data')
                ->set('file', UploadedFile::fake()->createWithContent('backup.json', (string) $content))
                ->assertHasErrors('file')
                ->assertSet('preview', null);

            $this->assertSame(158, $this->user->transactions()->count(), $label);
        }
    }
}
