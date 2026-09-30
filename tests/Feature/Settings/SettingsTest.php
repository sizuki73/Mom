<?php

namespace Tests\Feature\Settings;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_response_contains_masked_key_only(): void
    {
        $user = User::factory()->create();

        $save = $this->actingAs($user)
            ->postJson('/settings', ['api_key' => 'sk-test-1234ABCD']);

        $save->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD');

        $this->assertStringNotContainsString('sk-test-1234ABCD', $save->getContent());

        $response = $this->actingAs($user)->getJson('/settings');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…ABCD')
            ->assertJsonStructure([
                'success',
                'data' => [
                    'base_url', 'chat_model', 'stt_model', 'quality_tier_full',
                    'quality_tier_quick', 'rec_lang', 'has_key', 'api_key_masked',
                ],
            ]);

        $this->assertStringNotContainsString('sk-test-1234ABCD', $response->getContent());

        $stored = DB::table('ai_settings')->where('user_id', $user->id)->value('api_key');
        $this->assertStringNotContainsString('sk-test-1234ABCD', (string) $stored);
    }

    public function test_empty_api_key_on_update_preserves_old_key(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/settings', ['api_key' => 'sk-old-key-7777', 'chat_model' => 'model-lama'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($user)
            ->postJson('/settings', ['base_url' => 'http://localhost:20128/v1'])
            ->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…7777');

        $setting = AiSetting::forUser($user);
        $this->assertSame('sk-old-key-7777', $setting->api_key);
        $this->assertSame('model-lama', $setting->chat_model);

        $this->actingAs($user)
            ->postJson('/settings', ['api_key' => ''])
            ->assertOk()
            ->assertJsonPath('data.has_key', true);

        $fresh = AiSetting::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('sk-old-key-7777', $fresh->api_key);
    }

    public function test_has_valid_config_false_until_models_chosen(): void
    {
        $user = User::factory()->create();

        $setting = AiSetting::forUser($user);
        $this->assertFalse($setting->hasValidConfig());

        $setting->update(['api_key' => 'sk-test-1234ABCD']);
        $this->assertFalse($setting->fresh()->hasValidConfig());

        $setting->fresh()->update(['chat_model' => 'gpt-4o-mini', 'stt_model' => 'whisper-1']);
        $this->assertTrue($setting->fresh()->hasValidConfig());

        $withoutKey = AiSetting::forUser(User::factory()->create());
        $withoutKey->update(['chat_model' => 'gpt-4o-mini', 'stt_model' => 'whisper-1']);
        $this->assertFalse($withoutKey->fresh()->hasValidConfig());
    }

    public function test_models_proxy_returns_ids(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://localhost:20128',
            'api_key' => 'sk-test-1234ABCD',
        ])->assertOk();

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout) {
            $timeout = $options['timeout'] ?? null;

            return Http::response(['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini']]]);
        });

        $response = $this->actingAs($user)->getJson('/settings/models');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.models.0', 'gpt-4o')
            ->assertJsonPath('data.models.1', 'gpt-4o-mini');

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'http://localhost:20128/v1/models'
                && $request->hasHeader('Authorization', 'Bearer sk-test-1234ABCD');
        });

        $this->assertSame(10, $timeout);
    }

    public function test_stt_models_endpoint_fallback_to_manual(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://localhost:20128/v1',
            'api_key' => 'sk-test-1234ABCD',
        ])->assertOk();

        Http::fake(['*' => Http::response(['error' => 'not found'], 404)]);

        $response = $this->actingAs($user)->getJson('/settings/models/stt');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.manual', true)
            ->assertJsonPath('data.models', []);

        Http::assertSent(
            fn (Request $request) => $request->url() === 'http://localhost:20128/v1/models/stt'
        );
    }
}
