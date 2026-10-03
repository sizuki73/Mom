<?php

namespace App\Services;

use App\Models\AiSetting;

/**
 * Satu-sumber kebenaran provider OpenAI-compatible yang didukung:
 * label UI, Base URL preset, kemampuan transkripsi, deteksi dari Base URL,
 * dan pesan error koneksi berlabel.
 */
class ProviderCatalog
{
    /**
     * @var array<string, array{label: string, base: string, stt: bool}>
     */
    public const array PROVIDERS = [
        '9router' => ['label' => '9Router', 'base' => 'http://localhost:20128/v1', 'stt' => true],
        'groq' => ['label' => 'Groq', 'base' => 'https://api.groq.com/openai/v1', 'stt' => true],
        'gemini' => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai/', 'stt' => false],
        'openrouter' => ['label' => 'OpenRouter', 'base' => 'https://openrouter.ai/api/v1', 'stt' => false],
        'kustom' => ['label' => 'Kustom / Lainnya', 'base' => '', 'stt' => true],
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

    public static function supportsStt(string $id): bool
    {
        $id = array_key_exists($id, self::PROVIDERS) ? $id : 'kustom';

        return self::PROVIDERS[$id]['stt'];
    }

    /**
     * Katalog untuk API/UI: daftar {id, label, base, stt}.
     *
     * @return array<int, array{id: string, label: string, base: string, stt: bool}>
     */
    public static function all(): array
    {
        $all = [];

        foreach (self::PROVIDERS as $id => $meta) {
            $all[] = ['id' => $id, 'label' => $meta['label'], 'base' => $meta['base'], 'stt' => $meta['stt']];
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
