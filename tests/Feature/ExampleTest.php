<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_landing_page_invites_visitors_to_sign_up(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Kippan is a simple tool for budgeting and expense tracking.')
            ->assertSee(route('register'))
            ->assertSee(route('login'))
            ->assertDontSee('Open Kippan');
    }

    public function test_a_signed_in_person_is_sent_on_to_the_app(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Open Kippan')
            ->assertSee(route('today'));
    }
}
