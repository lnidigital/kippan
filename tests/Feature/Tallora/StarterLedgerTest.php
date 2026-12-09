<?php

namespace Tests\Feature\Tallora;

use App\Actions\Tallora\SeedStarterLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StarterLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function assertStarterSet(User $user): void
    {
        $this->assertSame(['Everyday', 'Cash'], $user->accounts()->orderBy('id')->pluck('name')->all());
        $this->assertSame(
            ['Groceries', 'Eating out', 'Transport', 'Home', 'Health', 'Fun', 'Shopping', 'Rent', 'Bills', 'Salary', 'Freelance'],
            $user->categories()->orderBy('id')->pluck('name')->all(),
        );
        $this->assertSame(['Salary', 'Freelance'], $user->categories()->where('is_income', true)->orderBy('id')->pluck('name')->all());
        $this->assertSame(0, $user->envelopes()->count());
        $this->assertSame(0, $user->billRules()->count());
    }

    public function test_signing_up_on_the_web_starts_with_the_starter_set(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Sam Sample',
            'email' => 'sam@example.com',
            'password' => 'A-long-Passw0rd!x',
            'password_confirmation' => 'A-long-Passw0rd!x',
        ])->assertRedirect();

        $this->assertStarterSet(User::where('email', 'sam@example.com')->sole());
    }

    public function test_signing_up_in_the_app_starts_with_the_starter_set_and_the_api_returns_it(): void
    {
        $token = $this->postJson('/api/v1/auth/register', [
            'name' => 'Sam Sample',
            'email' => 'sam@example.com',
            'password' => 'A-long-Passw0rd!x',
            'password_confirmation' => 'A-long-Passw0rd!x',
            'device_name' => 'test',
        ])->assertCreated()->json('token');

        $this->assertStarterSet(User::where('email', 'sam@example.com')->sole());

        $this->withToken($token)->getJson('/api/v1/categories')->assertJsonCount(11, 'data');
        $this->withToken($token)->getJson('/api/v1/accounts')->assertJsonCount(2, 'data');
    }

    public function test_a_ledger_with_anything_in_it_is_left_alone(): void
    {
        $user = User::factory()->create();
        $user->categories()->create(['client_id' => 'cat-mine', 'name' => 'Mine', 'hue_index' => 0, 'is_income' => false]);

        $this->assertFalse((new SeedStarterLedger)->handle($user));
        $this->assertSame(['Mine'], $user->categories()->pluck('name')->all());
        $this->assertSame(0, $user->accounts()->count());
    }

    public function test_an_existing_user_with_no_categories_is_offered_the_defaults(): void
    {
        $user = User::factory()->create();
        $user->accounts()->create(['client_id' => 'acc-mine', 'name' => 'My bank', 'kind' => 'checking', 'opening_cents' => 0]);
        $this->actingAs($user);

        Livewire::test('pages::settings.categories')
            ->assertSee('Start with the default categories?')
            ->assertSee('Groceries, Eating out')
            ->call('addDefaults')
            ->assertDispatched('ledger-changed')
            ->assertDontSee('Start with the default categories?');

        $this->assertSame(11, $user->categories()->count());
        // Only categories: the user's own account is the only one.
        $this->assertSame(['My bank'], $user->accounts()->pluck('name')->all());

        // Asking twice adds nothing.
        Livewire::test('pages::settings.categories')->call('addDefaults');
        $this->assertSame(11, $user->categories()->count());
    }

    public function test_the_offer_is_not_shown_once_there_is_a_category(): void
    {
        $user = User::factory()->create();
        $user->categories()->create(['client_id' => 'cat-mine', 'name' => 'Mine', 'hue_index' => 0, 'is_income' => true]);
        $this->actingAs($user);

        Livewire::test('pages::settings.categories')->assertDontSee('Start with the default categories?');
    }

    public function test_starter_categories_come_with_a_description(): void
    {
        $user = User::factory()->create();
        $user->categories()->delete();
        (new SeedStarterLedger)->categoriesOnly($user);

        $this->assertSame(
            'Regular household bills: electricity, water, gas, internet, phone, insurance and subscriptions.',
            $user->categories()->where('name', 'Bills')->value('description'),
        );
        $this->assertSame(0, $user->categories()->whereNull('description')->count());
    }
}
