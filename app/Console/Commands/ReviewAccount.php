<?php

namespace App\Console\Commands;

use App\Actions\Tallora\RestoreBackup;
use App\Actions\Tallora\UpdateSettings;
use App\Models\Organization;
use App\Models\User;
use App\Tallora\Today;
use Database\Seeders\TestLedgerSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The account App Store and Google Play reviewers sign in with: a household
 * with a few months of believable spending ending today, and a partner who
 * shares it. Run it before each submission so the dates are current.
 *
 * Only ever touches this account, its demo household and the demo partner;
 * each run rebuilds the household's data from scratch.
 */
#[Signature('kippan:review-account {--email=demo@lnidigital.com} {--password=password}')]
#[Description('Create or refresh the app store review account and its demo data')]
class ReviewAccount extends Command
{
    public const HOUSEHOLD = 'Demo household';

    public const PARTNER_EMAIL = 'jamie.demo@example.com';

    public function handle(): int
    {
        $email = (string) $this->option('email');
        $password = (string) $this->option('password');

        if ($email === self::PARTNER_EMAIL) {
            $this->error('That address is the demo partner.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($email, $password): void {
            $user = $this->reviewer($email, $password);
            $partner = $this->partner();
            $household = $this->household($user, $partner);

            $user->switchOrganization($household);
            $stores = TestLedgerSeeder::stores(Today::for($user));
            (new UpdateSettings)->handle($user, ['currencySymbol' => '$', 'periodStartDay' => 1]);
            (new RestoreBackup)->handle($user, $stores);
            TestLedgerSeeder::extras($user, $stores['transactions']['items']);

            // A question from the partner, so shared use shows.
            $entry = $household->transactions()->where('note', 'Netflix')->latest('date')->first();
            $entry?->comments()->create(['user_id' => $partner->id, 'body' => 'Are we still watching this? We could cancel it.']);

            $user->notifications()->delete();

            $this->info(sprintf(
                'Review account %s is ready: %d entries in "%s", shared with %s.',
                $email,
                count($stores['transactions']['items']),
                self::HOUSEHOLD,
                $partner->name,
            ));
        });

        return self::SUCCESS;
    }

    /** Signs in with the given password; verified, with two-factor off. */
    private function reviewer(string $email, string $password): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => 'Kippan Demo',
            'password' => $password,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return $user;
    }

    /** A second member who cannot sign in: a random password, a reserved address. */
    private function partner(): User
    {
        $partner = User::firstOrNew(['email' => self::PARTNER_EMAIL]);
        if (! $partner->exists) {
            $partner->forceFill([
                'name' => 'Jamie',
                'password' => Str::random(48),
                'email_verified_at' => now(),
            ])->save();
        }

        return $partner;
    }

    /**
     * The reviewer's own household, owned by them, with only the partner as
     * another member: anyone a reviewer invited is removed again.
     */
    private function household(User $user, User $partner): Organization
    {
        $household = $user->organizations()
            ->wherePivot('role', Organization::OWNER)
            ->orderBy('organization_user.id')
            ->first();

        $household ??= $user->createOrganization(self::HOUSEHOLD);
        $household->update(['name' => self::HOUSEHOLD]);

        $household->users()->sync([
            $user->id => ['role' => Organization::OWNER],
            $partner->id => ['role' => Organization::MEMBER],
        ]);
        $household->invitations()->delete();

        return $household;
    }
}
