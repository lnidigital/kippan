<?php

namespace Tests\Feature;

use App\Actions\Tallora\RestoreBackup;
use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Recurring\RecurringFinder;
use App\Tallora\Today;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestLedgerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_creates_the_admin_login_once_with_the_starter_set(): void
    {
        $this->artisan('db:seed')->expectsConfirmation('Add test data to admin@admin.com? It replaces that account\'s ledger.', 'no')->assertSuccessful();
        $this->artisan('db:seed')->expectsConfirmation('Add test data to admin@admin.com? It replaces that account\'s ledger.', 'no')->assertSuccessful();

        $admin = User::where('email', 'admin@admin.com')->sole();
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertNotNull($admin->email_verified_at);
        $this->assertSame(11, $admin->categories()->count());
        $this->assertSame(2, $admin->accounts()->count());

        $this->post(route('login.store'), ['email' => 'admin@admin.com', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_test_data_is_added_when_asked_for(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));

        $this->artisan('db:seed')->expectsConfirmation('Add test data to admin@admin.com? It replaces that account\'s ledger.', 'yes')->assertSuccessful();

        $admin = User::where('email', 'admin@admin.com')->sole();
        $this->assertSame(4, $admin->accounts()->count());
        $this->assertGreaterThan(150, $admin->transactions()->count());

        $ledger = Today::ledger($admin);
        $this->assertCount(2, $ledger->goalStates());

        $names = array_map(fn ($s) => $s->name, (new RecurringFinder($ledger, $admin->recurringDismissals()->pluck('key')->all()))->find());
        $this->assertEqualsCanonicalizing(['Netflix.com', 'Planet Fitness', 'Spotify'], $names);

        $this->actingAs($admin)->get(route('today'))->assertOk();
    }

    public function test_the_test_ledger_is_a_valid_backup_for_any_day(): void
    {
        foreach (['2026-01-01', '2026-03-31', '2027-02-28', '2028-12-31'] as $date) {
            $stores = TestLedgerSeeder::stores(Day::parse($date));
            $validator = Validator::make(['kind' => 'backup', 'stores' => $stores], RestoreBackup::rules(['stores' => $stores]));

            $this->assertTrue($validator->passes(), $date.': '.json_encode($validator->errors()->all()));
            $this->assertLessThanOrEqual($date, max(array_column($stores['transactions']['items'], 'date')));
        }
    }

    public function test_nothing_is_seeded_on_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $this->artisan('db:seed', ['--class' => TestLedgerSeeder::class, '--force' => true])->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => DatabaseSeeder::ADMIN_EMAIL]);
    }
}
