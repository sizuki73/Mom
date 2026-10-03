<?php

namespace Tests\Feature\Settings;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsSlotTest extends TestCase
{
    use RefreshDatabase;

    public function test_for_user_defaults_fill_both_slots(): void
    {
        $setting = AiSetting::forUser(User::factory()->create());

        $this->assertSame(AiSetting::DEFAULT_BASE_URL, $setting->stt_base_url);
        $this->assertSame('9router', $setting->provider_chat);
        $this->assertSame('9router', $setting->provider_stt);
        $this->assertFalse($setting->hasValidConfig());
    }

    public function test_has_valid_config_requires_stt_api_key(): void
    {
        $setting = AiSetting::forUser(User::factory()->create());

        $setting->update([
            'api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $this->assertFalse($setting->fresh()->hasValidConfig());

        $setting->fresh()->update(['stt_api_key' => 'sk-stt-0001ABCD']);

        $this->assertTrue($setting->fresh()->hasValidConfig());
    }

    public function test_masked_stt_key(): void
    {
        $setting = AiSetting::forUser(User::factory()->create());

        $setting->update(['stt_api_key' => 'sk-stt-5678EFGH']);
        $this->assertSame('sk-…EFGH', $setting->fresh()->maskedSttKey());

        $setting->fresh()->update(['stt_api_key' => 'ab']);
        $this->assertNull($setting->fresh()->maskedSttKey());
    }

    public function test_backfill_legacy_slots_copies_ciphertext_and_detects_provider(): void
    {
        $user = User::factory()->create();
        $setting = AiSetting::forUser($user);

        $setting->update([
            'api_key' => 'sk-legacy-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        // Simulasi baris pre-migrasi: kolom slot masih NULL.
        DB::table('ai_settings')->where('user_id', $user->id)->update([
            'stt_base_url' => null,
            'stt_api_key' => null,
            'provider_chat' => null,
            'provider_stt' => null,
        ]);

        $this->assertFalse($setting->fresh()->hasValidConfig());

        AiSetting::backfillLegacySlots();

        $raw = DB::table('ai_settings')->where('user_id', $user->id)->first();

        $this->assertSame($raw->base_url, $raw->stt_base_url);
        $this->assertSame($raw->api_key, $raw->stt_api_key, 'Ciphertext harus disalin mentah (tanpa enkripsi ganda).');
        $this->assertSame('9router', $raw->provider_chat);
        $this->assertSame('9router', $raw->provider_stt);

        $fresh = $setting->fresh();
        $this->assertSame('sk-legacy-1234ABCD', $fresh->stt_api_key);
        $this->assertTrue($fresh->hasValidConfig());

        // Idempoten: jalankan ulang tanpa merusak nilai.
        AiSetting::backfillLegacySlots();

        $again = DB::table('ai_settings')->where('user_id', $user->id)->first();
        $this->assertSame($raw->stt_api_key, $again->stt_api_key);
        $this->assertSame('9router', $again->provider_chat);
    }

    public function test_update_saves_audio_slot_fields(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_chat' => 'gemini',
            'provider_stt' => 'groq',
            'stt_base_url' => '  https://api.groq.com/openai/v1  ',
            'stt_api_key' => 'sk-stt-0001ABCD',
        ])->assertOk();

        $setting = AiSetting::forUser($user);

        $this->assertSame('gemini', $setting->provider_chat);
        $this->assertSame('groq', $setting->provider_stt);
        $this->assertSame('https://api.groq.com/openai/v1', $setting->stt_base_url);
        $this->assertSame('sk-stt-0001ABCD', $setting->stt_api_key);
    }

    public function test_update_preserves_audio_key_when_empty_or_null(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'stt_api_key' => 'sk-stt-7777WXYZ',
        ])->assertOk();

        $this->actingAs($user)->postJson('/settings', ['stt_api_key' => ''])->assertOk();
        $this->assertSame('sk-stt-7777WXYZ', AiSetting::forUser($user)->stt_api_key);

        $this->actingAs($user)->postJson('/settings', ['stt_api_key' => null])->assertOk();
        $this->assertSame('sk-stt-7777WXYZ', AiSetting::forUser($user)->stt_api_key);
    }

    public function test_update_rejects_unknown_provider(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', ['provider_chat' => 'openai'])
            ->assertStatus(422)
            ->assertJsonPath('errors.provider_chat.0', 'Provider tidak dikenal.');
    }

    public function test_audio_base_url_max_500(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', ['stt_base_url' => str_repeat('x', 501)])
            ->assertStatus(422)
            ->assertJsonPath('errors.stt_base_url.0', 'Base URL terlalu panjang.');
    }

    public function test_show_returns_both_slots_and_catalog(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_chat' => 'gemini',
            'provider_stt' => 'groq',
            'stt_base_url' => 'https://api.groq.com/openai/v1',
            'stt_api_key' => 'sk-stt-5678EFGH',
        ])->assertOk();

        $this->actingAs($user)->getJson('/settings')
            ->assertOk()
            ->assertJsonPath('data.provider_chat', 'gemini')
            ->assertJsonPath('data.provider_stt', 'groq')
            ->assertJsonPath('data.stt_base_url', 'https://api.groq.com/openai/v1')
            ->assertJsonPath('data.stt_has_key', true)
            ->assertJsonPath('data.stt_api_key_masked', 'sk-…EFGH')
            ->assertJsonPath('data.stt_supported', true)
            ->assertJsonPath('data.providers.0.id', '9router')
            ->assertJsonPath('data.providers.0.label', '9Router')
            ->assertJsonPath('data.providers.4.id', 'kustom')
            ->assertJsonMissingPath('data.stt_api_key');
    }

    public function test_stt_supported_false_when_audio_provider_unsupported(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', ['provider_stt' => 'gemini'])->assertOk();

        $this->actingAs($user)->getJson('/settings')
            ->assertOk()
            ->assertJsonPath('data.provider_stt', 'gemini')
            ->assertJsonPath('data.stt_supported', false);
    }
}
