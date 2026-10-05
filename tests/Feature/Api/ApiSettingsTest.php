<?php

namespace Tests\Feature\Api;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_update_and_get_roundtrip(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/settings', [
            'base_url' => str_repeat('x', 501),
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['success', 'message', 'errors' => ['base_url']])
            ->assertJsonPath('errors.base_url.0', 'Base URL terlalu panjang.');

        $this->putJson('/api/v1/settings', [
            'base_url' => 'http://localhost:20128/v1',
            'api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
            'quality_tier_full' => 'complex',
            'quality_tier_quick' => 'quick',
            'rec_lang' => 'id-ID',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD');

        $this->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.base_url', 'http://localhost:20128/v1')
            ->assertJsonPath('data.chat_model', 'gpt-4o-mini')
            ->assertJsonPath('data.stt_model', 'whisper-1')
            ->assertJsonPath('data.quality_tier_full', 'complex')
            ->assertJsonPath('data.quality_tier_quick', 'quick')
            ->assertJsonPath('data.rec_lang', 'id-ID')
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'provider_chat', 'base_url', 'chat_model', 'quality_tier_full',
                    'quality_tier_quick', 'rec_lang', 'has_key', 'api_key_masked',
                    'provider_stt', 'stt_base_url', 'stt_model', 'stt_has_key',
                    'stt_api_key_masked', 'stt_supported', 'providers',
                ],
            ]);

        // Key slot audio belum bisa dikirim via PUT (validasi field baru → Task 3).
        AiSetting::forUser($user)->update(['stt_api_key' => 'sk-test-1234ABCD']);

        $setting = AiSetting::forUser($user);
        $this->assertSame('sk-test-1234ABCD', $setting->api_key);
        $this->assertTrue($setting->hasValidConfig());

        Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

        $this->getJson('/api/v1/settings/models')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke OpenRouter gagal — periksa Base URL & API Key.');

        $this->postJson('/api/v1/settings/test')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke OpenRouter gagal — periksa Base URL & API Key.');

        $this->getJson('/api/v1/settings/models/stt')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke Groq gagal — periksa Base URL & API Key.');
    }

    public function test_settings_response_contains_masked_key_only(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $save = $this->putJson('/api/v1/settings', ['api_key' => 'sk-test-1234ABCD']);

        $save->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD');

        $this->assertStringNotContainsString('sk-test-1234ABCD', $save->getContent());

        $response = $this->getJson('/api/v1/settings');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD')
            ->assertJsonMissingPath('data.api_key');

        $content = $response->getContent();

        $this->assertStringNotContainsString('sk-test-1234ABCD', $content);
        $this->assertStringNotContainsString('"api_key"', $content);

        $stored = DB::table('ai_settings')->where('user_id', $user->id)->value('api_key');
        $this->assertStringNotContainsString('sk-test-1234ABCD', (string) $stored);
    }
}
