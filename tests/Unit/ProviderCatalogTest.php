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
        $this->assertSame('kustom', ProviderCatalog::detect('http://router.local/v1'));
        $this->assertSame('kustom', ProviderCatalog::detect(''));
    }

    #[Test]
    public function test_supports_stt_only_for_audio_capable_providers(): void
    {
        $this->assertTrue(ProviderCatalog::supportsStt('9router'));
        $this->assertTrue(ProviderCatalog::supportsStt('groq'));
        $this->assertTrue(ProviderCatalog::supportsStt('kustom'));
        $this->assertFalse(ProviderCatalog::supportsStt('gemini'));
        $this->assertFalse(ProviderCatalog::supportsStt('openrouter'));
        $this->assertTrue(ProviderCatalog::supportsStt('unknown-id'));
    }

    #[Test]
    public function test_label_and_all_catalog(): void
    {
        $this->assertSame('Google Gemini', ProviderCatalog::label('gemini'));
        $this->assertSame('Kustom / Lainnya', ProviderCatalog::label('unknown-id'));

        $all = ProviderCatalog::all();

        $this->assertSame(['9router', 'groq', 'gemini', 'openrouter', 'kustom'], array_column($all, 'id'));
        $this->assertSame('9Router', $all[0]['label']);
        $this->assertTrue($all[0]['stt']);
        $this->assertFalse($all[2]['stt']);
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
