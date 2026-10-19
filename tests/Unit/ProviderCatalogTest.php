<?php

namespace Tests\Unit;

use App\Models\AiSetting;
use App\Services\ProviderCatalog;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProviderCatalogTest extends TestCase
{
    #[Test]
    public function test_detect_maps_known_hosts(): void
    {
        $this->assertSame('9router', ProviderCatalog::detect('http://localhost:20128/v1'));
        $this->assertSame('9router', ProviderCatalog::detect('http://127.0.0.1:20128'));
        $this->assertSame('groq', ProviderCatalog::detect('https://api.groq.com/openai/v1'));
        $this->assertSame('gemini', ProviderCatalog::detect('https://generativelanguage.googleapis.com/v1beta/openai/'));
        $this->assertSame('openrouter', ProviderCatalog::detect('https://openrouter.ai/api/v1'));
        $this->assertSame('opencode', ProviderCatalog::detect('https://opencode.ai/zen/v1'));
        $this->assertSame('kustom', ProviderCatalog::detect('https://dev.opencode.ai/docs/zen'));
        $this->assertSame('kustom', ProviderCatalog::detect('http://router.local/v1'));
        $this->assertSame('kustom', ProviderCatalog::detect(''));
    }

    #[Test]
    public function test_supports_stt_only_for_audio_capable_providers(): void
    {
        $this->assertTrue(ProviderCatalog::supportsStt('9router'));
        $this->assertTrue(ProviderCatalog::supportsStt('groq'));
        $this->assertTrue(ProviderCatalog::supportsStt('kustom'));
        $this->assertTrue(ProviderCatalog::supportsStt('gemini'));
        $this->assertTrue(ProviderCatalog::supportsStt('openrouter'));
        $this->assertFalse(ProviderCatalog::supportsStt('opencode'));
        $this->assertTrue(ProviderCatalog::supportsStt('unknown-id'));
    }

    #[Test]
    public function test_stt_strategy_static_and_models_per_provider(): void
    {
        $this->assertSame('static', ProviderCatalog::sttStrategy('gemini'));
        $this->assertTrue(ProviderCatalog::supportsStt('gemini'));
        $this->assertSame(['gemini-3.5-transcribe'], ProviderCatalog::sttModels('gemini'));
        $this->assertSame([], ProviderCatalog::sttModels('groq'));
        $this->assertSame([], ProviderCatalog::sttModels('unknown-id'));
    }

    #[Test]
    public function test_normalize_base_appends_v1_only_when_versionless(): void
    {
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/openai',
            ProviderCatalog::normalizeBase('https://generativelanguage.googleapis.com/v1beta/openai/'));
        $this->assertSame('https://openrouter.ai/api/v1',
            ProviderCatalog::normalizeBase('https://openrouter.ai/api/v1'));
        $this->assertSame('https://api.groq.com/openai/v1',
            ProviderCatalog::normalizeBase('https://api.groq.com/openai/v1/'));
        $this->assertSame('http://localhost:20128/v1', ProviderCatalog::normalizeBase('http://localhost:20128'));
    }

    #[Test]
    public function test_stt_strategy_per_provider(): void
    {
        $this->assertSame('endpoint', ProviderCatalog::sttStrategy('9router'));
        $this->assertSame('keyword', ProviderCatalog::sttStrategy('groq'));
        $this->assertSame('output_modality', ProviderCatalog::sttStrategy('openrouter'));
        $this->assertSame('none', ProviderCatalog::sttStrategy('opencode'));
        $this->assertSame('static', ProviderCatalog::sttStrategy('gemini'));
        $this->assertSame('probe', ProviderCatalog::sttStrategy('kustom'));
        $this->assertSame('probe', ProviderCatalog::sttStrategy('unknown-id'));
    }

    #[Test]
    public function test_keyword_patterns(): void
    {
        $this->assertTrue(ProviderCatalog::isAudioOnly('groq-audio/whisper-large-v3'));
        $this->assertTrue(ProviderCatalog::isAudioOnly('playai-tts'));
        $this->assertTrue(ProviderCatalog::isAudioOnly('gpt-4o-audio-preview'));
        $this->assertFalse(ProviderCatalog::isAudioOnly('openai/gpt-oss-120b'));
        $this->assertFalse(ProviderCatalog::isAudioOnly('hermes-mimo'));

        $this->assertTrue(ProviderCatalog::isTranscription('whisper-large-v3-turbo'));
        $this->assertTrue(ProviderCatalog::isTranscription('openai/gpt-4o-transcribe'));
        $this->assertFalse(ProviderCatalog::isTranscription('playai-tts'));
        $this->assertFalse(ProviderCatalog::isTranscription('gpt-4o-mini'));
    }

    #[Test]
    public function test_label_and_all_catalog(): void
    {
        $this->assertSame('Google Gemini', ProviderCatalog::label('gemini'));
        $this->assertSame('Custom Router', ProviderCatalog::label('unknown-id'));

        $all = ProviderCatalog::all();

        $this->assertSame(['openrouter', '9router', 'opencode', 'groq', 'gemini', 'kustom'], array_column($all, 'id'));
        $this->assertSame('OpenRouter', $all[0]['label']);
        $this->assertSame('output_modality', $all[0]['stt_strategy']);
        $this->assertSame('endpoint', $all[1]['stt_strategy']);
        $this->assertSame('probe', $all[5]['stt_strategy']);
    }

    #[Test]
    public function test_label_for_falls_back_to_detect(): void
    {
        // Kolom provider_* / stt_* dibuat di Task 2 — di sini cukup attribute in-memory.
        $setting = new AiSetting(['base_url' => 'https://api.groq.com/openai/v1']);

        $this->assertSame('Groq', ProviderCatalog::labelFor($setting, 'chat'));

        $setting->provider_chat = 'gemini';

        $this->assertSame('Google Gemini', ProviderCatalog::labelFor($setting, 'chat'));

        $setting->stt_base_url = 'http://localhost:20128/v1';

        $this->assertSame('9Router', ProviderCatalog::labelFor($setting, 'stt'));

        $setting->provider_stt = 'groq';

        $this->assertSame('Groq', ProviderCatalog::labelFor($setting, 'stt'));
    }

    #[Test]
    public function test_connection_message_format(): void
    {
        $this->assertSame(
            'Koneksi ke Groq gagal — periksa Base URL & API Key.',
            ProviderCatalog::connectionMessage('Groq'),
        );
    }
}
