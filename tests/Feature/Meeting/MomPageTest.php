<?php

namespace Tests\Feature\Meeting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MomPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_mom_page_contains_layout_landmarks(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('class="layout"', false)
            ->assertSee('id="generateBtn"', false)
            ->assertSee('id="docBody"', false)
            ->assertSee('id="settingsOverlay"', false)
            ->assertSee('id="historyOverlay"', false)
            ->assertSee('class="topbar"', false)
            ->assertSee('id="transkrip"', false);
    }

    public function test_mom_page_requires_auth(): void
    {
        $response = $this->get('/mom');

        $response->assertRedirect('/login');
    }
}
