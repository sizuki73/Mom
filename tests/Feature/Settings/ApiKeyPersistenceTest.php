<?php

namespace Tests\Feature\Settings;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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

        $this->assertSame('sk-or-v1-abcdefghijklmnopqrstuvwxyz', $setting->api_key);
        $this->assertSame('sk-or-v1-abcdefghijklmnopqrstuvwxyz', $setting->stt_api_key);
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

        $this->assertSame('sk-or-v1-abcdefghijklmnopqrstuvwxyz', $setting->api_key);
        $this->assertSame('sk-or-v1-abcdefghijklmnopqrstuvwxyz', $setting->stt_api_key);
    }

    public function test_new_key_replaces_saved_key(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'api_key' => 'sk-baru-9999WXYZ',
        ])->assertOk();

        $this->assertSame('sk-baru-9999WXYZ', AiSetting::forUser($user)->api_key);
    }

    public function test_connection_test_sends_the_full_stored_key(): void
    {
        $user = $this->userWithKeys();

        Http::fake([
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'pong']]]]),
            '*/models/stt' => Http::response(['data' => [['id' => 'openai/whisper-1']]]),
        ]);

        $this->actingAs($user)->postJson('/settings/test')->assertOk();

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/chat/completions')) {
                return false;
            }

            return $request->hasHeader('Authorization', 'Bearer sk-or-v1-abcdefghijklmnopqrstuvwxyz');
        });
    }

    public function test_key_pasted_behind_stored_prefix_is_rejected(): void
    {
        $user = $this->userWithKeys();

        $response = $this->actingAs($user)->postJson('/settings', [
            'api_key' => 'sk-or-v1-abcdefghijklmnopqrstuvwxyz'.'-KEY-BARU',
        ]);

        $response->assertStatus(422);

        $this->assertStringContainsString(
            'ditempel di belakang',
            (string) $response->json('message'),
        );

        $this->assertSame(
            'sk-or-v1-abcdefghijklmnopqrstuvwxyz',
            AiSetting::forUser($user)->api_key,
            'Key rusak tidak boleh tersimpan.',
        );
    }

    public function test_replacing_key_with_a_fresh_one_is_allowed(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'api_key' => 'sk-or-v1-zzzzzzzzzz-abcdefghijklmnop',
        ])->assertOk();

        $this->assertSame(
            'sk-or-v1-zzzzzzzzzz-abcdefghijklmnop',
            AiSetting::forUser($user)->api_key,
        );
    }

    public function test_same_key_resubmitted_is_allowed(): void
    {
        $user = $this->userWithKeys();

        $this->actingAs($user)->postJson('/settings', [
            'api_key' => 'sk-or-v1-abcdefghijklmnopqrstuvwxyz',
        ])->assertOk();

        $this->assertSame(
            'sk-or-v1-abcdefghijklmnopqrstuvwxyz',
            AiSetting::forUser($user)->api_key,
        );
    }

    public function test_payload_exposes_twenty_digit_prefix_for_long_key(): void
    {
        $user = $this->userWithKeys();

        $response = $this->actingAs($user)->getJson('/settings');

        $response->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_prefix', 'sk-or-v1-abcdefghijk')
            ->assertJsonPath('data.stt_has_key', true)
            ->assertJsonPath('data.stt_api_key_prefix', 'sk-or-v1-abcdefghijk');
    }

    public function test_short_key_has_no_prefix_so_full_key_is_never_exposed(): void
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-pendek',
            'stt_api_key' => 'sk-pendek',
        ]);

        $response = $this->actingAs($user)->getJson('/settings');

        $response->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_prefix', null)
            ->assertJsonPath('data.stt_api_key_prefix', null);

        $this->assertStringNotContainsString(
            'sk-pendek',
            $response->getContent(),
            'Key yang lebih pendek dari 20 karakter tidak boleh terekspos.',
        );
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

    public function test_prefix_helper_shows_up_to_twenty_characters(): void
    {
        $setting = new AiSetting;

        $setting->api_key = null;
        $this->assertNull($setting->keyPrefix());

        // Key pendek tidak boleh diberi prefix: 20 karakter = seluruh key.
        $setting->api_key = 'sk-pendek';
        $this->assertNull($setting->keyPrefix());

        $setting->stt_api_key = 'abcd';
        $this->assertNull($setting->sttKeyPrefix());

        // Key panjang dipotong 20 karakter.
        $setting->api_key = 'sk-or-v1-1234567890abcdefghij-KLMNOP';
        $this->assertSame('sk-or-v1-1234567890a', $setting->keyPrefix());
        $this->assertSame(20, strlen((string) $setting->keyPrefix()));
    }

    private function userWithKeys(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'provider_chat' => 'openrouter',
            'base_url' => 'https://openrouter.ai/api/v1',
            'api_key' => 'sk-or-v1-abcdefghijklmnopqrstuvwxyz',
            'chat_model' => 'deepseek/deepseek-chat',
            'provider_stt' => 'openrouter',
            'stt_base_url' => 'https://openrouter.ai/api/v1',
            'stt_api_key' => 'sk-or-v1-abcdefghijklmnopqrstuvwxyz',
            'stt_model' => 'openai/whisper-1',
        ]);

        return $user;
    }
}
