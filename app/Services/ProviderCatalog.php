<?php

namespace App\Services;

use App\Models\AiSetting;

/**
 * Satu-sumber kebenaran provider OpenAI-compatible yang didukung:
 * label UI, Base URL preset, strategi kemampuan transkripsi, deteksi dari Base URL,
 * pola keyword pemisah chat/audio, dan pesan error koneksi berlabel.
 */
class ProviderCatalog
{
    /**
     * Id model yang mengandung pola ini BUKAN model chat murni (audio/TTS/transkripsi).
     */
    public const string CHAT_EXCLUDE_PATTERN = '/whisper|transcribe|tts|audio/i';

    /**
     * Id model yang mengandung pola ini adalah model transkripsi (strategi keyword).
     */
    public const string AUDIO_INCLUDE_PATTERN = '/whisper|transcribe/i';

    /**
     * Query string OpenRouter untuk daftar model yang mendukung output transkripsi.
     */
    public const string STT_MODEL_QUERY = 'output_modalities=transcription';

    /**
     * @var array<string, array{label: string, base: string, stt_strategy: string, stt_models?: list<string>}>
     */
    public const array PROVIDERS = [
        'openrouter' => ['label' => 'OpenRouter', 'base' => 'https://openrouter.ai/api/v1', 'stt_strategy' => 'output_modality'],
        '9router' => ['label' => '9Router', 'base' => 'http://localhost:20128/v1', 'stt_strategy' => 'endpoint'],
        'opencode' => ['label' => 'OpenCode Zen', 'base' => 'https://opencode.ai/zen/v1', 'stt_strategy' => 'none'],
        'groq' => ['label' => 'Groq', 'base' => 'https://api.groq.com/openai/v1', 'stt_strategy' => 'keyword'],
        'gemini' => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai/', 'stt_strategy' => 'static', 'stt_models' => ['gemini-3.5-transcribe']],
        'kustom' => ['label' => 'Custom Router', 'base' => '', 'stt_strategy' => 'probe'],
    ];

    /**
     * Deteksi provider dari Base URL; host tak dikenal → kustom.
     */
    public static function detect(string $baseUrl): string
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        if ($host === '') {
            return 'kustom';
        }

        if ($host === 'localhost' || $host === '127.0.0.1' || str_contains($host, '9router')) {
            return '9router';
        }

        if ($host === 'opencode.ai') {
            return 'opencode';
        }

        return match ($host) {
            'api.groq.com' => 'groq',
            'generativelanguage.googleapis.com' => 'gemini',
            'openrouter.ai' => 'openrouter',
            default => 'kustom',
        };
    }

    public static function label(string $id): string
    {
        $id = array_key_exists($id, self::PROVIDERS) ? $id : 'kustom';

        return self::PROVIDERS[$id]['label'];
    }

    /**
     * Strategi pengambilan daftar model transkripsi; id tak dikenal → probe.
     */
    public static function sttStrategy(string $id): string
    {
        return self::PROVIDERS[$id]['stt_strategy'] ?? 'probe';
    }

    /**
     * Daftar model transkripsi statis (tanpa panggilan upstream); id tanpa daftar → [].
     *
     * @return list<string>
     */
    public static function sttModels(string $id): array
    {
        return self::PROVIDERS[$id]['stt_models'] ?? [];
    }

    /**
     * Normalisasi Base URL: rtrim '/' lalu tambah '/v1' kecuali path sudah
     * mengandung segmen versi (v1, v1beta, v1alpha, dst).
     */
    public static function normalizeBase(string $raw): string
    {
        $base = rtrim(trim($raw), '/');

        if (preg_match('~/(v\d+(?:beta|alpha)?)(/|$)~i', $base) === 1) {
            return $base;
        }

        return "{$base}/v1";
    }

    public static function supportsStt(string $id): bool
    {
        return self::sttStrategy($id) !== 'none';
    }

    /**
     * Id model termasuk kategori audio/TTS/transkripsi (bukan chat murni).
     */
    public static function isAudioOnly(string $id): bool
    {
        return preg_match(self::CHAT_EXCLUDE_PATTERN, $id) === 1;
    }

    /**
     * Id model termasuk kategori transkripsi.
     */
    public static function isTranscription(string $id): bool
    {
        return preg_match(self::AUDIO_INCLUDE_PATTERN, $id) === 1;
    }

    /**
     * Katalog untuk API/UI: daftar {id, label, base, stt_strategy}.
     *
     * @return array<int, array{id: string, label: string, base: string, stt_strategy: string}>
     */
    public static function all(): array
    {
        $all = [];

        foreach (self::PROVIDERS as $id => $meta) {
            $all[] = ['id' => $id, 'label' => $meta['label'], 'base' => $meta['base'], 'stt_strategy' => $meta['stt_strategy']];
        }

        return $all;
    }

    /**
     * Label provider untuk slot tertentu ('chat'|'stt'); provider NULL → deteksi dari Base URL slot.
     */
    public static function labelFor(AiSetting $setting, string $slot): string
    {
        if ($slot === 'stt') {
            $id = $setting->provider_stt;

            if ($id === null || $id === '') {
                $id = self::detect((string) $setting->stt_base_url);
            }
        } else {
            $id = $setting->provider_chat;

            if ($id === null || $id === '') {
                $id = self::detect((string) $setting->base_url);
            }
        }

        return self::label((string) $id);
    }

    public static function connectionMessage(string $label): string
    {
        return "Koneksi ke {$label} gagal — periksa Base URL & API Key.";
    }
}
