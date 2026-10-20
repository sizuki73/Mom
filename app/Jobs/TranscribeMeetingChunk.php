<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Services\NineRouterClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Memproses satu chunk audio: klaim atomik, STT, simpan hasil per chunk.
 *
 * Chunk yang sudah berhasil tidak pernah diproses ulang. Klaim memakai
 * conditional update sehingga dua worker tidak memproses chunk yang sama.
 * Lihat docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
class TranscribeMeetingChunk implements ShouldQueue
{
    use Dispatchable;
    use HandlesMeetingFailures;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 7200;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public string $runId, public int $chunkIndex)
    {
        $this->onQueue('transcribe');
    }

    public function handle(): void
    {
        $chunk = TranscriptionChunk::query()
            ->where('run_id', $this->runId)
            ->where('chunk_index', $this->chunkIndex)
            ->first();

        if ($chunk === null || $chunk->status === TranscriptionChunk::STATUS_SUCCEEDED) {
            return;
        }

        $run = TranscriptionRun::query()->where('run_id', $this->runId)->first();

        if ($run === null || $run->status === TranscriptionRun::STATUS_SUPERSEDED) {
            return;
        }

        if (! $this->claim($chunk)) {
            return;
        }

        try {
            $result = $this->transcribe($chunk, $run);
        } catch (Throwable $e) {
            $this->releaseClaim($chunk);

            if ($this->isConnectionFailure($e) || $this->isTransientFailure($e)) {
                // Kegagalan sementara: biarkan queue mencoba ulang chunk ini.
                throw $e;
            }

            $this->failChunk($chunk, $run, $e);

            return;
        }

        $text = (string) ($result['text'] ?? '');
        $segments = is_array($result['segments'] ?? null) ? $result['segments'] : [];
        $durationMs = is_int($result['duration_ms'] ?? null) ? $result['duration_ms'] : null;

        try {
            TranscriptionChunk::query()
                ->where('id', $chunk->id)
                ->update([
                    'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                    'transcript' => $text,
                    'duration_ms' => $durationMs,
                    'segments' => $segments === [] ? null : json_encode($segments),
                    'error_message' => null,
                    'claimed_at' => null,
                    'finished_at' => now(),
                ]);
        } catch (Throwable $e) {
            // Penyimpanan hasil gagal: lepas klaim agar chunk dapat dicoba
            // ulang. Bila pelepasan klaim juga gagal, chunk akan dipulihkan
            // oleh perintah recovery.
            $this->releaseClaim($chunk);

            throw $e;
        }

        TranscriptionRun::query()
            ->where('run_id', $run->run_id)
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->increment('completed_chunks');

        $this->updateProgress($run, $chunk);

        if ($this->allChunksSettled($run->run_id)) {
            FinalizeMeetingTranscript::dispatch($run->run_id);
        }
    }

    /**
     * Klaim atomik: hanya satu worker yang bisa mengambil chunk.
     */
    private function claim(TranscriptionChunk $chunk): bool
    {
        $claimed = TranscriptionChunk::query()
            ->where('id', $chunk->id)
            ->where('status', TranscriptionChunk::STATUS_PENDING)
            ->update([
                'status' => TranscriptionChunk::STATUS_PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => now(),
                'started_at' => now(),
            ]);

        return $claimed === 1;
    }

    private function releaseClaim(TranscriptionChunk $chunk): void
    {
        TranscriptionChunk::query()
            ->where('id', $chunk->id)
            ->where('status', TranscriptionChunk::STATUS_PROCESSING)
            ->update([
                'status' => TranscriptionChunk::STATUS_PENDING,
                'claimed_at' => null,
            ]);
    }

    /**
     * @return array{text: string, duration_ms: int|null, segments: list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>}
     */
    private function transcribe(TranscriptionChunk $chunk, TranscriptionRun $run): array
    {
        $meeting = Meeting::find($run->meeting_id);

        if ($meeting === null) {
            throw new RuntimeException('Meeting tidak ditemukan — transkripsi dibatalkan.');
        }

        $path = (string) $chunk->path;

        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            throw new RuntimeException('Berkas bagian audio tidak ditemukan — transkripsi dibatalkan.');
        }

        $user = $meeting->user;
        $setting = AiSetting::forUser($user);

        return NineRouterClient::forUser($user)->transcribeWithSegments(
            Storage::disk('local')->path($path),
            (string) $setting->stt_model,
            (string) ($setting->rec_lang ?: 'id-ID'),
        );
    }

    /**
     * Chunk gagal permanen. Run ditandai gagal, tetapi chunk lain yang
     * sedang berjalan tetap boleh menyelesaikan pekerjaannya.
     */
    private function failChunk(TranscriptionChunk $chunk, TranscriptionRun $run, Throwable $e): void
    {
        $message = $e->getMessage() !== '' ? $e->getMessage() : 'Transkripsi bagian gagal.';

        TranscriptionChunk::query()
            ->where('id', $chunk->id)
            ->update([
                'status' => TranscriptionChunk::STATUS_FAILED,
                'error_message' => $message,
                'claimed_at' => null,
                'finished_at' => now(),
            ]);

        TranscriptionRun::query()
            ->where('run_id', $run->run_id)
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->update([
                'status' => TranscriptionRun::STATUS_FAILED,
                'error_message' => $message,
                'finished_at' => now(),
            ]);

        if ($this->allChunksSettled($run->run_id)) {
            FinalizeMeetingTranscript::dispatch($run->run_id);
        }
    }

    private function allChunksSettled(string $runId): bool
    {
        $remaining = TranscriptionChunk::query()
            ->where('run_id', $runId)
            ->whereIn('status', [
                TranscriptionChunk::STATUS_PENDING,
                TranscriptionChunk::STATUS_PROCESSING,
            ])
            ->count();

        return $remaining === 0;
    }

    private function updateProgress(TranscriptionRun $run, TranscriptionChunk $chunk): void
    {
        $total = max(1, (int) $run->total_chunks);
        $completed = TranscriptionChunk::query()
            ->where('run_id', $run->run_id)
            ->where('status', TranscriptionChunk::STATUS_SUCCEEDED)
            ->count();

        // Hanya perbarui selama meeting masih diproses. Finalizer dapat sudah
        // menulis status terminal bila chunk lain selesai lebih lambat, dan
        // progres tidak boleh menurunkannya kembali ke 'transcribing'.
        Meeting::query()
            ->whereKey($run->meeting_id)
            ->whereIn('status', ['queued', 'transcribing'])
            ->update([
                'status' => 'transcribing',
                'progress_note' => sprintf(
                    'Mentranskripsi bagian %d/%d…',
                    $completed,
                    $total,
                ),
                'progress_percent' => min(95, 45 + (int) round(50 * $completed / $total)),
            ]);
    }

    /**
     * Callback bila job gagal total: pastikan chunk tidak menggantung di
     * status processing supaya dapat direcovery.
     */
    public function failed(?Throwable $e): void
    {
        $chunk = TranscriptionChunk::query()
            ->where('run_id', $this->runId)
            ->where('chunk_index', $this->chunkIndex)
            ->first();

        if ($chunk === null) {
            return;
        }

        if ($chunk->status === TranscriptionChunk::STATUS_SUCCEEDED) {
            return;
        }

        $message = $e?->getMessage() !== null && $e->getMessage() !== ''
            ? $e->getMessage()
            : 'Transkripsi bagian gagal.';

        TranscriptionChunk::query()
            ->where('id', $chunk->id)
            ->where('status', TranscriptionChunk::STATUS_PROCESSING)
            ->update([
                'status' => TranscriptionChunk::STATUS_FAILED,
                'error_message' => $message,
                'claimed_at' => null,
                'finished_at' => now(),
            ]);

        $run = TranscriptionRun::query()->where('run_id', $this->runId)->first();

        if ($run === null) {
            return;
        }

        TranscriptionRun::query()
            ->where('run_id', $run->run_id)
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->update([
                'status' => TranscriptionRun::STATUS_FAILED,
                'error_message' => $message,
                'finished_at' => now(),
            ]);

        if ($this->allChunksSettled($run->run_id)) {
            FinalizeMeetingTranscript::dispatch($run->run_id);
        }
    }
}
