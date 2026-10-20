<?php

namespace App\Services;

use App\Jobs\TranscribeMeetingChunk;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use RuntimeException;

/**
 * Mencoba lagi chunk yang gagal pada satu run transkripsi.
 *
 * Hanya chunk `failed` yang di-reset; chunk `succeeded` tidak pernah
 * disentuh. Percobaan dibatasi keras agar biaya STT terkendali.
 * Kontrak dalam docs/adr/0003-retry-chunk-gagal-dan-kontrak-resume.md.
 */
class ChunkRetry
{
    /** Maksimum percobaan STT per chunk. */
    public const int MAX_ATTEMPTS = 3;

    /**
     * @return array{run: TranscriptionRun, retried: list<int>} daftar index chunk yang dijadwalkan ulang
     *
     * @throws RuntimeException bila tidak ada yang bisa dicoba lagi
     */
    public function retry(Meeting $meeting): array
    {
        $run = TranscriptionRun::query()
            ->where('meeting_id', $meeting->id)
            ->where('status', TranscriptionRun::STATUS_FAILED)
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            throw new RuntimeException('Tidak ada transkripsi gagal yang bisa diulang.');
        }

        $failed = TranscriptionChunk::query()
            ->where('run_id', $run->run_id)
            ->where('status', TranscriptionChunk::STATUS_FAILED)
            ->orderBy('chunk_index')
            ->get();

        if ($failed->isEmpty()) {
            throw new RuntimeException('Tidak ada bagian yang gagal untuk diulang.');
        }

        $retryable = $failed->filter(
            fn (TranscriptionChunk $chunk): bool => $chunk->attempts < self::MAX_ATTEMPTS,
        );

        if ($retryable->isEmpty()) {
            throw new RuntimeException(sprintf(
                'Semua bagian yang gagal sudah dicoba %d kali. Unggah ulang audio untuk memulai dari awal.',
                self::MAX_ATTEMPTS,
            ));
        }

        $exhausted = $failed->count() - $retryable->count();

        TranscriptionChunk::query()
            ->whereIn('id', $retryable->pluck('id')->all())
            ->update([
                'status' => TranscriptionChunk::STATUS_PENDING,
                'error_message' => null,
                'claimed_at' => null,
                'finished_at' => null,
            ]);

        TranscriptionRun::query()
            ->where('run_id', $run->run_id)
            ->update([
                'status' => TranscriptionRun::STATUS_PROCESSING,
                'error_message' => null,
                'finished_at' => null,
            ]);

        Meeting::query()
            ->whereKey($meeting->id)
            ->update([
                'status' => 'transcribing',
                'error_message' => null,
                'progress_note' => sprintf(
                    'Mengulang %d dari %d bagian yang gagal…',
                    $retryable->count(),
                    $failed->count(),
                ),
            ]);

        $retried = [];

        foreach ($retryable as $chunk) {
            TranscribeMeetingChunk::dispatch($run->run_id, (int) $chunk->chunk_index);
            $retried[] = (int) $chunk->chunk_index;
        }

        if ($exhausted > 0) {
            Meeting::query()
                ->whereKey($meeting->id)
                ->update([
                    'progress_note' => sprintf(
                        'Mengulang %d dari %d bagian yang gagal (%d bagian sudah habis percobaan).',
                        $retryable->count(),
                        $failed->count(),
                        $exhausted,
                    ),
                ]);
        }

        return ['run' => $run->refresh(), 'retried' => $retried];
    }
}
