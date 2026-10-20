<?php

namespace App\Services;

use App\Models\AiSetting;

/**
 * Transkripsi satu berkas audio dalam satu permintaan STT.
 *
 * Pemecahan audio besar dan pemrosesan per chunk ditangani
 * {@see MeetingTranscriber} beserta {@see ChunkPlanner}, bukan di sini.
 */
class AudioTranscriber
{
    /** Ambang byte: di atas ini audio dipecah agar aman dari limit STT 25 MB. */
    public const INLINE_MAX_BYTES = 24 * 1024 * 1024;

    public function transcribe(NineRouterClient $client, string $filePath, AiSetting $setting): string
    {
        $model = (string) $setting->stt_model;
        $language = (string) ($setting->rec_lang ?: 'id-ID');

        return $client->transcribe($filePath, $model, $language);
    }

    /**
     * Transkripsi satu berkas sekaligus mengembalikan segmen bertimestamp bila
     * provider mendukungnya.
     *
     * @return array{text: string, duration_ms: int|null, segments: list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>}
     */
    public function transcribeWithSegments(NineRouterClient $client, string $filePath, AiSetting $setting): array
    {
        $model = (string) $setting->stt_model;
        $language = (string) ($setting->rec_lang ?: 'id-ID');

        return $client->transcribeWithSegments($filePath, $model, $language);
    }
}
