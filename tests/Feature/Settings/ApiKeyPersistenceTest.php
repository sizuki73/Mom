<?php

namespace Tests\Feature\Settings;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiKeyPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_key_survives_provider_change(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'provider_chat' => 'groq',
            'base_url' => 'https://api.groq.com/openai/v1',
            'chat_model' => 'gpt-4o-mini',
        ])->assertOk();

        $setting = AiSetting::forUser($user);

        $this->assertSame('sk-test-1234ABCD', $setting->api_key);
        $this->assertSame('sk-test-1234ABCD', $setting->stt_api_key);
        $this->assertSame('groq', $setting->provider_chat);
    }

    public function test_empty_key_does_not_wipe_saved_key(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'api_key' => '',
            'stt_api_key' => '   ',
            'provider_stt' => 'openrouter',
        ])->assertOk();

        $setting = AiSetting::forUser($user);

        $this->assertSame('sk-test-1234ABCD', $setting->api_key);
        $this->assertSame('sk-test-1234ABCD', $setting->stt_api_key);
    }

    public function test_new_key_replaces_saved_key(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'api_key' => 'sk-baru-9999WXYZ',
        ])->assertOk();

        $this->assertSame('sk-baru-9999WXYZ', AiSetting::forUser($user)->api_key);
    }

    public function test_payload_exposes_four_digit_prefix(): void
    {
        $user = $this->userWithKeys();

        $response = $this->actingAs($user)->getJson('/settings');

        $response->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_prefix', 'sk-t')
            ->assertJsonPath('data.stt_has_key', true)
            ->assertJsonPath('data.stt_api_key_prefix', 'sk-t');
    }

    public function test_payload_prefix_is_null_without_key(): void
    {
        $user = User::factory()->create();
        AiSetting::forUser($user);

        $this->actingAs($user)->getJson('/settings')
            ->assertOk()
            ->assertJsonPath('data.has_key', false)
            ->assertJsonPath('data.api_key_prefix', null)
            ->assertJsonPath('data.stt_has_key', false)
            ->assertJsonPath('data.stt_api_key_prefix', null);
    }

    public function test_prefix_helper_masks_short_keys(): void
    {
        $setting = new AiSetting;

        $setting->api_key = 'sk-';
        $this->assertSame('sk-', $setting->keyPrefix());

        $setting->api_key = null;
        $this->assertNull($setting->keyPrefix());

        $setting->stt_api_key = 'abcd';
        $this->assertSame('abcd', $setting->sttKeyPrefix());
    }

    private function userWithKeys(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'provider_chat' => 'openrouter',
            'base_url' => 'https://openrouter.ai/api/v1',
            'api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'deepseek/deepseek-chat',
            'provider_stt' => 'openrouter',
            'stt_base_url' => 'https://openrouter.ai/api/v1',
            'stt_api_key' => 'sk-test-1234ABCD',
            'stt_model' => 'openai/whisper-1',
        ]);

        return $user;
    }
}
