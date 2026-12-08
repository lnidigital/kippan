<?php

namespace Tests\Feature\Tallora;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrganizationMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_ledgers_move_back_to_their_owners_and_forward_again(): void
    {
        $user = User::factory()->withLedgerSettings(15, '£')->create();
        $user->accounts()->create(['client_id' => 'acc-1', 'name' => 'Main', 'kind' => 'checking', 'opening_cents' => 100]);

        // Back to just before the organizations migration, however many came after it.
        $files = array_map('basename', glob(database_path('migrations/*.php')));
        sort($files);
        $steps = count($files) - (int) array_search('2026_12_08_100000_move_ledgers_to_organizations.php', $files, true);
        $this->artisan('migrate:rollback', ['--step' => $steps])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('organizations'));
        $this->assertSame([$user->id, 15, '£'], [
            DB::table('accounts')->value('user_id'),
            (int) DB::table('users')->value('period_start_day'),
            DB::table('users')->value('currency_symbol'),
        ]);

        $this->artisan('migrate')->assertSuccessful();

        $organization = DB::table('organizations')->first();
        $this->assertSame('Personal', $organization?->name);
        $this->assertSame([15, '£'], [(int) $organization?->period_start_day, $organization?->currency_symbol]);
        $this->assertSame($organization?->id, DB::table('accounts')->value('organization_id'));
        $this->assertSame($organization?->id, DB::table('users')->value('current_organization_id'));
    }
}
