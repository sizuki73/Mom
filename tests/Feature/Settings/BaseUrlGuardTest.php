<?php

namespace Tests\Feature\Settings;

use App\Exceptions\InvalidBaseUrlException;
use App\Models\AiSetting;
use App\Models\User;
use App\Services\BaseUrlValidator;
use App\Services\NineRouterClient;
use App\Services\ProviderCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BaseUrlGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_blocked_base_url_is_rejected_on_save(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://169.254.169.254/latest',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('base_url');

        $this->assertStringContainsString(
            'tidak diizinkan',
            (string) $response->json('errors.base_url.0'),
        );
    }

    public function test_private_network_base_url_is_rejected_on_save(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://192.168.1.10/v1',
        ])->assertStatus(422)->assertJsonValidationErrors('base_url');

        $this->actingAs($user)->postJson('/settings', [
            'stt_base_url' => 'http://10.0.0.5/v1',
        ])->assertStatus(422)->assertJsonValidationErrors('stt_base_url');
    }

    public function test_non_http_scheme_is_rejected_on_save(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'file:///etc/passwd',
        ])->assertStatus(422)->assertJsonValidationErrors('base_url');
    }

    public function test_url_with_credentials_is_rejected_on_save(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://user:pass@example.com/v1',
        ])->assertStatus(422)->assertJsonValidationErrors('base_url');
    }

    public function test_local_router_base_url_is_accepted(): void
    {
        $user = $this->user();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://localhost:20128/v1',
        ])->assertOk();

        $this->assertSame(
            'http://localhost:20128/v1',
            AiSetting::forUser($user)->base_url,
        );
    }

    public function test_stored_blocked_url_fails_when_used(): void
    {
        $user = $this->user();

        // Meniru data lama yang tersimpan sebelum aturan ini ada.
        AiSetting::forUser($user)->update([
            'base_url' => 'http://169.254.169.254/latest',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $this->expectException(InvalidBaseUrlException::class);

        NineRouterClient::forUser($user);
    }

    public function test_probe_endpoint_rejects_blocked_base_url_param(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode('http://169.254.169.254/latest'));

        $response->assertOk()->assertJsonPath('success', false);

        $this->assertStringContainsString(
            'tidak diizinkan',
            (string) $response->json('message'),
        );
    }

    public function test_connection_test_rejects_blocked_stored_url(): void
    {
        $user = $this->user();

        AiSetting::forUser($user)->update([
            'base_url' => 'http://10.0.0.5/v1',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $response = $this->actingAs($user)->postJson('/settings/test');

        $response->assertOk()->assertJsonPath('success', false);

        $this->assertStringContainsString(
            'tidak diizinkan',
            (string) $response->json('message'),
        );
    }

    public function test_all_builtin_provider_presets_pass_validation(): void
    {
        foreach (['openrouter', '9router', 'opencode', 'groq', 'gemini'] as $provider) {
            $base = ProviderCatalog::PROVIDERS[$provider]['base'];

            $this->assertNull(
                BaseUrlValidator::problem($base),
                "Preset {$provider} harus lolos validasi.",
            );
        }
    }

    private function user(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        return $user;
    }
}
