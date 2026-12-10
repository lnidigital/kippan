<?php

namespace Tests\Feature;

use App\Console\Commands\ReviewAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReviewAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_builds_a_shared_demo_household_and_can_be_run_again(): void
    {
        $someone = User::factory()->create();
        $theirEntries = $someone->organization()->transactions()->count();

        $this->artisan('kippan:review-account')->assertSuccessful();

        $demo = User::where('email', 'demo@lnidigital.com')->firstOrFail();
        $this->assertTrue(Hash::check('password', $demo->password));
        $this->assertNotNull($demo->email_verified_at);
        $this->assertFalse($demo->hasEnabledTwoFactorAuthentication());

        $household = $demo->organization();
        $this->assertSame(ReviewAccount::HOUSEHOLD, $household->name);
        $this->assertEqualsCanonicalizing(['demo@lnidigital.com', ReviewAccount::PARTNER_EMAIL], $household->users()->pluck('email')->all());
        $entries = $household->transactions()->count();
        $this->assertGreaterThan(50, $entries);
        $this->assertGreaterThan(0, $household->cardPerks()->count());

        // A reviewer changes things; the next run puts it back.
        $household->users()->attach($someone->id, ['role' => 'member']);
        $household->transactions()->limit(10)->delete();
        $demo->forceFill(['password' => 'changed-it'])->save();

        $this->artisan('kippan:review-account')->assertSuccessful();

        $this->assertSame($entries, $household->transactions()->count());
        $this->assertFalse($household->users()->whereKey($someone->id)->exists());
        $this->assertTrue(Hash::check('password', $demo->refresh()->password));
        $this->assertSame(1, User::where('email', 'demo@lnidigital.com')->count());
        $this->assertSame($theirEntries, $someone->organization()->transactions()->count());

        $this->postJson('/api/v1/auth/login', ['email' => 'demo@lnidigital.com', 'password' => 'password', 'device_name' => 'review'])->assertOk();
    }
}
