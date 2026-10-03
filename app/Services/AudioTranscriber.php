<?php

namespace App\Services;

use App\Models\AiSetting;
use Closure;
use Illuminate\Support\Facades\Storage;

/**
 * Layanan transkripsi bersama kedua job: jalur langsung untuk file kecil,
 * potong + transkripsi per segmen untuk file besar. Segmen sementara selalu
 * dibersihkan; file asli tidak pernah disentuh di sini (tanggung jawab job).
 */
class AudioTranscriber
{
    /** Ambang byte: di atas ini audio dipecah agar aman dari limit STT 25 MB. */
    public const INLINE_MAX_BYTES = 24 * 1024 * 1024;

    public function __construct(private readonly AudioSegmenter $segmenter) {}

    /**
     * @param  Closure(int, int): void|null  $onProgress  dipanggil sebelum STT segmen ke-$i (1-based)
     * @param  Closure(int): void|null  $onSegmenting  dipanggil dengan persen 0–100 selama ffmpeg memecah file besar
     */
    public function transcribe(
        NineRouterClient $client,
        string $filePath,
        AiSetting $setting,
        ?Closure $onProgress = null,
        ?Closure $onSegmenting = null,
    ): string {
        $model = (string) $setting->stt_model;
        $language = (string) ($setting->rec_lang ?: 'id-ID');

        if ((int) @filesize($filePath) <= self::INLINE_MAX_BYTES) {
            return $client->transcribe($filePath, $model, $language);
        }

        $relativeDir = 'tmp/segment-'.uniqid();

        try {
            if ($onSegmenting !== null) {
                $onSegmenting(0);
            }

            $segments = $this->segmenter->segment(
                $filePath,
                Storage::disk('local')->path($relativeDir),
                600,
                $onSegmenting,
            );
            $total = count($segments);
            $parts = [];

            foreach ($segments as $index => $segmentPath) {
                if ($onProgress !== null) {
                    $onProgress($index + 1, $total);
                }

                $parts[] = $client->transcribe($segmentPath, $model, $language);
            }

            return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $parts)));
        } finally {
            Storage::disk('local')->deleteDirectory($relativeDir);
        }
    }
}
