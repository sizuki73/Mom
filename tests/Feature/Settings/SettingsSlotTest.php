<?php

namespace Tests\Feature\Settings;

use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SettingsSlotTest extends TestCase
{
    use RefreshDatabase;

    public function test_for_user_defaults_fill_both_slots(): void
    {
        $setting = AiSetting::forUser(User::factory()->create());

        $this->assertSame('https://openrouter.ai/api/v1', $setting->base_url);
        $this->assertSame('openrouter', $setting->provider_chat);
        $this->assertSame('https://api.groq.com/openai/v1', $setting->stt_base_url);
        $this->assertSame('groq', $setting->provider_stt);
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
        $this->assertSame('openrouter', $raw->provider_chat);
        $this->assertSame('openrouter', $raw->provider_stt);

        $fresh = $setting->fresh();
        $this->assertSame('sk-legacy-1234ABCD', $fresh->stt_api_key);
        $this->assertTrue($fresh->hasValidConfig());

        // Idempoten: jalankan ulang tanpa merusak nilai.
        AiSetting::backfillLegacySlots();

        $again = DB::table('ai_settings')->where('user_id', $user->id)->first();
        $this->assertSame($raw->stt_api_key, $again->stt_api_key);
        $this->assertSame('openrouter', $again->provider_chat);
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

    public function test_update_accepts_opencode_provider(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_chat' => 'opencode',
            'provider_stt' => 'opencode',
        ])->assertOk();

        $this->actingAs($user)->getJson('/settings')
            ->assertOk()
            ->assertJsonPath('data.provider_chat', 'opencode')
            ->assertJsonPath('data.provider_stt', 'opencode');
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
            ->assertJsonPath('data.providers.0.id', 'openrouter')
            ->assertJsonPath('data.providers.0.label', 'OpenRouter')
            ->assertJsonPath('data.providers.5.id', 'kustom')
            ->assertJsonMissingPath('data.stt_api_key');
    }

    public function test_stt_supported_false_when_audio_provider_unsupported(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', ['provider_stt' => 'opencode'])->assertOk();

        $this->actingAs($user)->getJson('/settings')
            ->assertOk()
            ->assertJsonPath('data.provider_stt', 'opencode')
            ->assertJsonPath('data.stt_supported', false);
    }

    public function test_models_endpoints_use_their_own_slot_credentials(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://chat.local/v1',
            'api_key' => 'sk-chat-AAAA1111',
            'stt_base_url' => 'http://audio.local/v1',
            'stt_api_key' => 'sk-stt-BBBB2222',
        ])->assertOk();

        Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

        $this->actingAs($user)->getJson('/settings/models')->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://chat.local/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-chat-AAAA1111'));

        $this->actingAs($user)->getJson('/settings/models/stt')->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://audio.local/v1/models/stt'
            && $request->hasHeader('Authorization', 'Bearer sk-stt-BBBB2222'));
    }

    public function test_models_returns_combo_ids_and_keeps_plain_list(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'openai/gpt-oss-120b', 'owned_by' => 'openai'],
            ['id' => 'hermes-mimo', 'owned_by' => 'combo'],
            ['id' => 'tokenharbor', 'owned_by' => 'combo'],
            'legacy-string-id',
        ]])]);

        $this->actingAs($user)->getJson('/settings/models')
            ->assertOk()
            ->assertJsonPath('data.models', ['openai/gpt-oss-120b', 'hermes-mimo', 'tokenharbor', 'legacy-string-id'])
            ->assertJsonPath('data.combos', ['hermes-mimo', 'tokenharbor']);
    }

    public function test_models_prefers_request_params_over_saved_config(): void
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'base_url' => 'http://saved.local/v1', 'api_key' => 'sk-saved-1111',
        ]);

        Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

        $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode('http://form.local/v1').'&api_key='.urlencode('sk-form-2222'))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://form.local/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-form-2222'));
    }

    public function test_models_uses_saved_key_when_only_base_url_sent(): void
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'base_url' => 'http://saved.local/v1', 'api_key' => 'sk-saved-1111',
        ]);

        Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

        $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode('http://form.local/v1'))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://form.local/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-saved-1111'));
    }

    public function test_models_excludes_audio_models_and_keeps_combos(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'openai/gpt-oss-120b', 'owned_by' => 'openai'],
            ['id' => 'groq-audio/whisper-large-v3', 'owned_by' => 'groq'],
            ['id' => 'playai-tts', 'owned_by' => 'groq'],
            ['id' => 'hermes-mimo', 'owned_by' => 'combo'],
            ['id' => 'combo-audio-summarizer', 'owned_by' => 'combo'],
        ]])]);

        $this->actingAs($user)->getJson('/settings/models')
            ->assertOk()
            ->assertJsonPath('data.models', ['openai/gpt-oss-120b', 'hermes-mimo'])
            ->assertJsonPath('data.combos', ['hermes-mimo']);
    }

    public function test_models_rejects_oversized_base_url_param(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode(str_repeat('x', 501)))
            ->assertStatus(422)
            ->assertJsonPath('errors.base_url.0', 'Base URL terlalu panjang.');
    }

    public function test_models_stt_endpoint_strategy_uses_models_stt(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [['id' => 'whisper-large-v3']]])]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('http://localhost:20128/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', ['whisper-large-v3'])
            ->assertJsonPath('data.manual', false);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:20128/v1/models/stt');
    }

    public function test_models_stt_output_modality_lists_all_transcription_models(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'openai/whisper-large-v3-turbo'],
            ['id' => 'google/chirp-3'],
            ['id' => 'deepgram/nova-3'],
        ]])]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', ['openai/whisper-large-v3-turbo', 'google/chirp-3', 'deepgram/nova-3'])
            ->assertJsonPath('data.manual', false)
            ->assertJsonMissingPath('data.unsupported');

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://openrouter.ai/api/v1/models?output_modalities=transcription');
    }

    public function test_models_stt_output_modality_ignores_entries_without_id(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [['id' => 'a'], ['name' => 'x'], []]])]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', ['a'])
            ->assertJsonPath('data.manual', false);

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://openrouter.ai/api/v1/models?output_modalities=transcription');
    }

    public function test_models_stt_output_modality_follows_base_not_provider_dropdown(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', ['provider_stt' => '9router'])->assertOk();

        Http::fake(['*' => Http::response(['data' => [['id' => 'openai/whisper-1']]])]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', ['openai/whisper-1']);

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://openrouter.ai/api/v1/models?output_modalities=transcription');
    }

    public function test_stt_output_modality_requires_model_without_http_call(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_stt' => 'openrouter',
            'stt_base_url' => 'https://openrouter.ai/api/v1',
            'stt_api_key' => 'sk-or-test',
        ])->assertOk();

        Http::fake();

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('data.stt', false)
            ->assertJsonPath('data.stt_message', 'Pilih model STT dulu.');

        Http::assertNothingSent();
    }

    public function test_stt_output_modality_pings_transcription_endpoint(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_stt' => 'openrouter',
            'stt_base_url' => 'https://openrouter.ai/api/v1',
            'stt_api_key' => 'sk-or-test',
            'stt_model' => 'openai/whisper-large-v3-turbo',
        ])->assertOk();

        Http::fake(['*' => Http::response(['text' => ''])]);

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('data.stt', true)
            ->assertJsonPath('data.stt_message', 'STT OK.');

        Http::assertSent(function (Request $r): bool {
            $parts = collect($r->data())->keyBy('name');

            return $r->method() === 'POST'
                && $r->url() === 'https://openrouter.ai/api/v1/audio/transcriptions'
                && $r->hasHeader('Authorization', 'Bearer sk-or-test')
                && ($parts['model']['contents'] ?? null) === 'openai/whisper-large-v3-turbo'
                && ($parts['response_format']['contents'] ?? null) === 'json'
                && ($parts['file']['filename'] ?? null) === 'silence.wav'
                && strlen((string) ($parts['file']['contents'] ?? '')) === 32044;
        });
    }

    public function test_stt_output_modality_reports_http_status_and_connection_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_stt' => 'openrouter',
            'stt_base_url' => 'https://openrouter.ai/api/v1',
            'stt_api_key' => 'sk-or-salah',
            'stt_model' => 'openai/whisper-1',
        ])->assertOk();

        Http::fake(['*' => Http::response(['error' => 'Unauthorized'], 401)]);

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('data.stt', false)
            ->assertJsonPath('data.stt_message', 'STT gagal (HTTP 401).');

        Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke OpenRouter gagal — periksa Base URL & API Key.');
    }

    public function test_models_stt_keyword_strategy_filters_audio_ids(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [
            ['id' => 'whisper-large-v3-turbo'],
            ['id' => 'distil-whisper-large-v3-en'],
            ['id' => 'openai/gpt-4o-transcribe'],
            ['id' => 'playai-tts'],
            ['id' => 'gpt-4o-mini'],
        ]])]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://api.groq.com/openai/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', ['whisper-large-v3-turbo', 'distil-whisper-large-v3-en', 'openai/gpt-4o-transcribe'])
            ->assertJsonPath('data.manual', false);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.groq.com/openai/v1/models');
    }

    public function test_models_stt_none_strategy_returns_unsupported_without_upstream_call(): void
    {
        $user = User::factory()->create();

        Http::fake();

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://opencode.ai/zen/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', [])
            ->assertJsonPath('data.manual', true)
            ->assertJsonPath('data.unsupported', true);

        Http::assertNothingSent();
    }

    public function test_models_stt_static_strategy_returns_models_without_upstream_call(): void
    {
        $user = User::factory()->create();

        Http::fake();

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://generativelanguage.googleapis.com/v1beta/openai/'))
            ->assertOk()
            ->assertJsonPath('data.models', ['gemini-3.5-transcribe'])
            ->assertJsonPath('data.manual', false);

        Http::assertNothingSent();
    }

    public function test_connection_check_static_strategy_uses_models_endpoint(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
            'chat_model' => 'gemini-2.5-flash',
            'stt_base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
            'stt_api_key' => 'AIzaSyTestKey123',
        ])->assertOk();

        Http::fake(['*' => Http::response(['data' => [['id' => 'gemini-3.5-transcribe']]])]);

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('data.stt', true)
            ->assertJsonPath('data.stt_message', 'STT OK.');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET'
            && $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/models');
    }

    public function test_models_base_url_version_segment_kept(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

        $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode('https://generativelanguage.googleapis.com/v1beta/openai/'))
            ->assertOk();

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/models');
    }

    public function test_models_stt_probe_404_returns_manual(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response('not found', 404)]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('http://router.local/v1'))
            ->assertOk()
            ->assertJsonPath('data.models', [])
            ->assertJsonPath('data.manual', true)
            ->assertJsonMissingPath('data.unsupported');
    }

    public function test_models_stt_probe_405_returns_manual(): void
    {
        $user = User::factory()->create();

        Http::fake(['*' => Http::response('method not allowed', 405)]);

        $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('http://router.local/v1'))
            ->assertOk()
            ->assertJsonPath('data.manual', true);
    }

    public function test_models_stt_with_empty_base_returns_connection_error(): void
    {
        $user = User::factory()->create();

        // '' via HTTP diubah middleware jadi null (=pertahankan); kosongkan langsung seperti baris legacy.
        AiSetting::forUser($user)->update(['stt_base_url' => '']);

        $this->actingAs($user)->getJson('/settings/models/stt')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke Groq gagal — periksa Base URL & API Key.');
    }

    public function test_connection_error_uses_slot_provider_label(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_stt' => 'groq',
            'stt_base_url' => 'http://audio.local/v1',
        ])->assertOk();

        Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

        $this->actingAs($user)->getJson('/settings/models/stt')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke Groq gagal — periksa Base URL & API Key.');
    }

    public function test_connection_checks_each_slot_against_its_own_base(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'base_url' => 'http://chat.local/v1',
            'api_key' => 'sk-chat-AAAA1111',
            'chat_model' => 'gpt-4o-mini',
            'stt_base_url' => 'http://audio.local/v1',
            'stt_api_key' => 'sk-stt-BBBB2222',
        ])->assertOk();

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'http://audio.local/')) {
                return Http::response(['error' => 'unauthorized'], 401);
            }

            return Http::response(['choices' => []]);
        });

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('data.chat', true)
            ->assertJsonPath('data.stt', false)
            ->assertJsonPath('data.chat_message', 'Chat OK.')
            ->assertJsonPath('data.stt_message', 'STT gagal (HTTP 401).')
            ->assertJsonPath('data.message', 'Chat OK. STT gagal (HTTP 401).');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://chat.local/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer sk-chat-AAAA1111'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://audio.local/v1/models/stt'
            && $request->hasHeader('Authorization', 'Bearer sk-stt-BBBB2222'));
    }

    public function test_connection_error_uses_failing_slot_label(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/settings', [
            'provider_stt' => 'groq',
            'chat_model' => 'gpt-4o-mini',
            'stt_base_url' => 'http://audio.local/v1',
            'stt_api_key' => 'sk-stt-BBBB2222',
        ])->assertOk();

        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'http://audio.local/')) {
                throw new ConnectionException('cURL error 7: Connection refused');
            }

            return Http::response(['choices' => []]);
        });

        $this->actingAs($user)->postJson('/settings/test')
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Koneksi ke Groq gagal — periksa Base URL & API Key.');
    }

    public function test_settings_modal_contains_slot_fields(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/mom')
            ->assertOk()
            ->assertSee('id="providerChatSetting"', false)
            ->assertSee('id="providerSttSetting"', false)
            ->assertSee('id="sttBaseUrlSetting"', false)
            ->assertSee('id="sttApiKeySetting"', false)
            ->assertSee('id="connChatDot"', false)
            ->assertSee('id="connSttDot"', false)
            ->assertSee('id="connProviderHint"', false)
            ->assertSee('value="opencode"', false)
            ->assertSee('Custom Router', false)
            ->assertSee('id="sttUnsupportedWarn"', false);
    }
}
