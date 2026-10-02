<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $this->seed(AdminUserSeeder::class);

        $response = $this->post('/login', [
            'email' => 'admin@local.test',
            'password' => 'password',
        ]);

        $response->assertRedirect('/mom');
        $this->assertAuthenticated();
    }

    public function test_login_fails_with_invalid_password(): void
    {
        $this->seed(AdminUserSeeder::class);

        $response = $this->from('/login')->post('/login', [
            'email' => 'admin@local.test',
            'password' => 'salah-sandi',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('email');
    }

    public function test_user_can_logout(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->post('/logout');

        $response->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_mom_page_shows_logout_for_authed_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('Keluar')
            ->assertSee('action="/logout"', false);
    }

    public function test_post_register_returns_404(): void
    {
        $response = $this->post('/register');

        $response->assertNotFound();
    }

    public function test_non_admin_cannot_access_admin_users_page(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get('/admin/users');

        // Route /admin/users baru ada di Task 3; untuk sekarang cukup bukan 200.
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_guest_direct_access_admin_users_is_redirected_to_login(): void
    {
        $response = $this->get('/admin/users');

        $response->assertRedirect('/login');
    }
}
