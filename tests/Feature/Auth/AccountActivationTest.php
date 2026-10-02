<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class AccountActivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_user_sends_activation_email(): void
    {
        Notification::fake();

        $this->seed(AdminUserSeeder::class);
        $admin = User::where('email', 'admin@local.test')->firstOrFail();

        $response = $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Budi Santoso',
            'email' => 'budi@local.test',
            'password' => 'rahasia123',
            'role' => 'user',
        ]);

        $response->assertRedirect('/admin/users');

        $created = User::where('email', 'budi@local.test')->firstOrFail();
        $this->assertNull($created->email_verified_at, 'User baru harus belum aktif.');

        Notification::assertSentTo($created, VerifyEmail::class);
    }

    public function test_activation_email_content_is_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $mail = (new VerifyEmail)->toMail($user);
        $html = $mail->render();

        $this->assertStringContainsString('Aktivasi Akun', $mail->subject);
        $this->assertStringContainsString('Aktifkan Akun Sekarang', $html);
        $this->assertStringContainsString('/email/verify/'.$user->id.'/', $html);
        $this->assertStringContainsString($user->email, $html);
    }

    public function test_unverified_user_cannot_login(): void
    {
        $user = User::factory()->unverified()->create(['password' => 'rahasia123']);

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'rahasia123',
        ]);

        $response->assertRedirect('/login');
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(
            'Email belum diaktifkan. Periksa email Anda untuk tautan aktivasi.',
            $response->getSession()->get('errors')->first('email'),
        );
    }

    public function test_activation_link_verifies_account_and_allows_login(): void
    {
        $user = User::factory()->unverified()->create(['password' => 'rahasia123']);

        $url = URL::signedRoute('verification.verify', [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $response = $this->get($url);

        $response->assertRedirect('/login');
        $this->assertNotNull($user->fresh()->email_verified_at, 'Akun harus teraktivasi.');

        $login = $this->post('/login', [
            'email' => $user->email,
            'password' => 'rahasia123',
        ]);

        $login->assertRedirect('/mom');
        $this->assertAuthenticated();
    }

    public function test_activation_link_requires_valid_signature(): void
    {
        $user = User::factory()->unverified()->create();

        $unsigned = route('verification.verify', [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->get($unsigned)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);

        $tampered = $unsigned.'&extra=1';

        $this->get($tampered)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_seeded_admin_is_active_without_activation(): void
    {
        $this->seed(AdminUserSeeder::class);

        $admin = User::where('email', 'admin@local.test')->firstOrFail();

        $this->assertNotNull($admin->email_verified_at);
    }

    public function test_api_login_blocked_until_activated(): void
    {
        $user = User::factory()->unverified()->create(['password' => 'rahasia123']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'rahasia123',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('message', 'Akun belum diaktifkan. Periksa email Anda untuk tautan aktivasi.');
        $this->assertGuest();
    }
}
