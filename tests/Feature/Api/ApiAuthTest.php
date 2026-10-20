<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_bearer_token(): void
    {
        $user = User::factory()->create([
            'name' => 'Budi Santoso',
            'email' => 'budi@local.test',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'budi@local.test',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => ['token', 'user' => ['id', 'name', 'email', 'role']],
                'message',
            ])
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', 'Budi Santoso')
            ->assertJsonPath('data.user.email', 'budi@local.test')
            ->assertJsonPath('data.user.role', User::ROLE_USER);

        $token = $response->json('data.token');

        $this->assertIsString($token);
        $this->assertNotSame('', $token);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id]);

        $this->resetAuthState();

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.name', 'Budi Santoso')
            ->assertJsonPath('data.email', 'budi@local.test')
            ->assertJsonPath('data.role', User::ROLE_USER);

        $this->resetAuthState();

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->resetAuthState();

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_login_wrong_password_returns_401_json(): void
    {
        $user = User::factory()->create(['email' => 'budi@local.test']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'budi@local.test',
            'password' => 'salah-sandi',
        ]);

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonPath('message', 'Email atau kata sandi salah.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_is_rate_limited(): void
    {
        User::factory()->create(['email' => 'budi@local.test']);

        // Rate limit: 6 percobaan per menit, percobaan ke-7 ditolak.
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'budi@local.test',
                'password' => 'salah-sandi',
            ])->assertUnauthorized();
        }

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'budi@local.test',
            'password' => 'salah-sandi',
        ]);

        $response->assertStatus(429);
    }

    public function test_me_requires_token(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Harap login terlebih dahulu.');
    }

    public function test_post_api_register_returns_404(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Penyusup Baru',
            'email' => 'penyusup@local.test',
            'password' => 'password',
        ])->assertNotFound();

        $this->assertDatabaseCount('users', 0);
    }

    private function resetAuthState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }
}
