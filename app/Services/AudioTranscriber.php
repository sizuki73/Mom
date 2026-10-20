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
    /**
     * Ambang ukuran berkas (dalam byte) untuk memilih jalur inline.
     *
     * Nilainya 24.000.000 byte (24 MB desimal) — sengaja di bawah limit
     * unggah provider 25 MB, sehingga berkas yang lolos jalur inline selalu
     * muat di sisi provider. Badge lama 24 * 1024 * 1024 = 25.165.824 byte
     * (24 MiB) ternyata melebihi 25.000.000 byte, sehingga berkas pada
     * rentang 25.000.001–25.165.824 byte ditolak provider dengan HTTP 413.
     *
     * Berkas di atas ambang ini dipotong menjadi segmen MP3 64 kbps mono
     * 16 kHz, sehingga aman terhadap limit byte provider.
     */
    public const INLINE_MAX_BYTES = 24000000;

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
