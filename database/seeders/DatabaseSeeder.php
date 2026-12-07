<?php

namespace Database\Seeders;

use App\Actions\Tallora\SeedStarterLedger;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Local development only: the admin@admin.com login ("password"), and,
 * if asked for, a few months of test data in its ledger.
 *
 *   php artisan db:seed                          asks whether to add test data
 *   SEED_TEST_DATA=true php artisan db:seed      adds it without asking
 *   php artisan db:seed --class=TestLedgerSeeder  (re)builds just the test data
 */
class DatabaseSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'admin@admin.com';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('Not seeding: this is production, and the admin login has a known password.');

            return;
        }

        $admin = User::firstOrCreate(['email' => self::ADMIN_EMAIL], [
            'name' => 'Admin',
            'password' => Hash::make('password'),
        ]);

        if ($admin->wasRecentlyCreated) {
            $admin->forceFill(['email_verified_at' => now()])->save();
            $this->command->info('Created '.self::ADMIN_EMAIL.' with the password "password".');
        } else {
            $this->command->info(self::ADMIN_EMAIL.' already exists; left as it is.');
        }

        if ($this->wantsTestData()) {
            $this->call(TestLedgerSeeder::class);

            return;
        }

        (new SeedStarterLedger)->handle($admin);
    }

    private function wantsTestData(): bool
    {
        // Read from the command line's environment, not .env: it's a one-off choice.
        $env = getenv('SEED_TEST_DATA');

        if ($env !== false) {
            return filter_var($env, FILTER_VALIDATE_BOOL);
        }

        return $this->command->confirm('Add test data to '.self::ADMIN_EMAIL.'? It replaces that account\'s ledger.', false);
    }
}
