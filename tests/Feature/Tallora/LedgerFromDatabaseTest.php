<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use App\Tallora\ClientId;
use App\Tallora\Data\LedgerData;
use App\Tallora\Day;
use App\Tallora\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The web reads a user's ledger from the database rather than from a backup
 * file. A scenario stored through the restore path and read back has to give
 * the same figures as the app.
 */
class LedgerFromDatabaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string}>
     */
    public static function scenarios(): array
    {
        return [
            'the worked example' => ['sample'],
            'leap day edge cases' => ['edges-leap-day'],
            'long history' => ['edges-long-history'],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_a_stored_ledger_gives_the_apps_figures(string $name): void
    {
        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/cashflow_parity.json')), true, flags: JSON_THROW_ON_ERROR);
        $scenario = collect($fixture['scenarios'])->firstWhere('name', $name);
        $expected = $scenario['expected'];

        $user = User::factory()->create(['period_start_day' => $scenario['periodStartDay']]);
        (new RestoreBackup)->handle($user, $scenario['stores']);

        $fromFile = LedgerData::fromStores($scenario['stores']);
        $fromDatabase = LedgerData::forUser($user->refresh());
        $this->assertEquals($fromFile->accounts, $fromDatabase->accounts);
        $this->assertEquals($fromFile->categories, $fromDatabase->categories);
        $this->assertEquals($fromFile->envelopes, $fromDatabase->envelopes);
        $this->assertEquals($fromFile->bills, $fromDatabase->bills);
        $this->assertEqualsCanonicalizing(
            array_map(fn ($t) => serialize($t), $fromFile->txns),
            array_map(fn ($t) => serialize($t), $fromDatabase->txns),
        );

        $ledger = Ledger::forUser($user, Day::parse($scenario['today']));
        $safe = $ledger->safeToSpend();

        $this->assertSame($expected['safeToSpend']['perDay'] ?? null, $safe?->perDayCents());
        $this->assertSame($expected['safeToSpend']['left'] ?? null, $safe?->leftCents());
        $this->assertSame($expected['totalBalance'], $ledger->totalBalance());
        $this->assertSame($expected['ladder']['lowIndex'], $ledger->ladder()->lowIndex);
        $this->assertSame($expected['ladder']['min'], $ledger->ladder()->minCents());
        $this->assertSame($expected['order']['txns'], array_map(fn ($t) => $t->id, $ledger->txns()));
        $this->assertSame(
            array_column($expected['envelopeStates'], 'remaining'),
            array_map(fn ($s) => $s->remainingCents(), $ledger->envelopeStates()),
        );
    }

    public function test_web_ids_follow_the_apps_format_and_do_not_repeat(): void
    {
        $ids = array_map(fn () => ClientId::next('txn'), range(1, 50));

        $this->assertCount(50, array_unique($ids));

        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^txn-[0-9a-z]+-\d{3}$/', $id);
        }
    }
}
