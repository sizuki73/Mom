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

    public function test_mom_page_loads_dom_purify_before_mom_js(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()->assertSee('js/vendor/purify.min.js', false);

        $content = (string) $response->getContent();
        $purify = strpos($content, 'js/vendor/purify.min.js');
        $momJs = strpos($content, 'js/mom.js');

        $this->assertNotFalse($purify, 'Tag script purify.min.js tidak ditemukan.');
        $this->assertNotFalse($momJs, 'Tag script mom.js tidak ditemukan.');
        $this->assertLessThan($momJs, $purify, 'DOMPurify harus dimuat sebelum mom.js.');
    }

    public function test_admin_sees_manajemen_user_link_in_topbar(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get('/mom');

        $response->assertOk()
            ->assertSee(route('admin.users.index'), false)
            ->assertSee('Manajemen User', false);
    }

    public function test_regular_user_does_not_see_manajemen_user_link(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertDontSee('Manajemen User', false)
            ->assertDontSee(route('admin.users.index'), false);
    }

    public function test_mom_page_contains_transcribe_progress_bar_under_button(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('id="transcribeProgress"', false)
            ->assertSee('id="transcribeFill"', false)
            ->assertSee('id="transcribePct"', false)
            ->assertSee('class="tp-track"', false);

        $content = (string) $response->getContent();
        $btn = strpos($content, 'id="transcribeAudioBtn"');
        $bar = strpos($content, 'id="transcribeProgress"');

        $this->assertNotFalse($btn, 'Tombol transcribe tidak ditemukan.');
        $this->assertNotFalse($bar, 'Elemen progress bar tidak ditemukan.');
        $this->assertGreaterThan($btn, $bar, 'Bar harus berada setelah tombol Transkrip File Audio.');
    }
}
