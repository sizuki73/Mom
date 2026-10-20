<?php

namespace App\Jobs;

use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Services\TranscriptSegmentWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Menggabungkan hasil seluruh chunk satu run menjadi transcript meeting.
 *
 * Finalizer adalah satu-satunya penulis `meetings.transcript`. Job ini idempoten:
 * menjalankan dua kali untuk run yang sama tidak menulis transcript dua kali.
 * Lihat docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
class FinalizeMeetingTranscript implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public string $runId)
    {
        $this->onQueue('transcribe');
    }

    public function handle(): void
    {
        $run = TranscriptionRun::query()->where('run_id', $this->runId)->first();

        if ($run === null) {
            return;
        }

        if (in_array($run->status, [
            TranscriptionRun::STATUS_SUCCEEDED,
            TranscriptionRun::STATUS_SUPERSEDED,
        ], true)) {
            return;
        }

        $chunks = TranscriptionChunk::query()
            ->where('run_id', $this->runId)
            ->orderBy('chunk_index')
            ->get();

        if ($chunks->isEmpty()) {
            return;
        }

        $failed = $chunks->firstWhere('status', TranscriptionChunk::STATUS_FAILED);

        if ($failed !== null) {
            $this->failRun($run, (string) ($failed->error_message ?? 'Sebagian bagian gagal ditranskripsi.'));

            return;
        }

        $notSucceeded = $chunks->firstWhere('status', '!=', TranscriptionChunk::STATUS_SUCCEEDED);

        if ($notSucceeded !== null) {
            // Masih ada chunk yang belum selesai; finalizer dijalankan ulang
            // oleh chunk terakhir yang selesai.
            return;
        }

        $text = $this->merge($chunks->pluck('transcript')->all());

        $claimed = DB::transaction(function () use ($run, $text): bool {
            $affected = TranscriptionRun::query()
                ->where('run_id', $run->run_id)
                ->whereIn('status', [
                    TranscriptionRun::STATUS_PENDING,
                    TranscriptionRun::STATUS_PROCESSING,
                ])
                ->update([
                    'status' => TranscriptionRun::STATUS_SUCCEEDED,
                    'finished_at' => now(),
                ]);

            if ($affected !== 1) {
                return false;
            }

            Meeting::query()
                ->whereKey($run->meeting_id)
                ->update([
                    'transcript' => $text,
                    'status' => 'draft',
                    'progress_percent' => null,
                    'progress_note' => 'Transkripsi selesai ('.mb_strlen($text).' karakter)',
                    'error_message' => null,
                ]);

            return true;
        });

        if (! $claimed) {
            return;
        }

        $this->writeSegments($run, $chunks);

        $this->cleanup($run);

        if ($run->follow_up === TranscriptionRun::FOLLOW_UP_GENERATE) {
            GenerateMeetingMinutes::dispatch($run->meeting_id);
        }
    }

    /**
     * Simpan segmen bertimestamp (bila provider menyediakannya).
     *
     * @param  Collection<int, TranscriptionChunk>  $chunks
     */
    private function writeSegments(TranscriptionRun $run, $chunks): void
    {
        $meeting = Meeting::find($run->meeting_id);

        if ($meeting === null) {
            return;
        }

        $global = app(TranscriptSegmentWriter::class)->globalSegments($chunks);

        if ($global === []) {
            return;
        }

        app(TranscriptSegmentWriter::class)->write($meeting, $run->run_id, $global);
    }

    /**
     * @param  list<string|null>  $parts
     */
    private function merge(array $parts): string
    {
        $texts = array_map(fn (?string $part): string => (string) $part, $parts);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $texts)));
    }

    private function failRun(TranscriptionRun $run, string $message): void
    {
        DB::transaction(function () use ($run, $message): void {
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

            Meeting::query()
                ->whereKey($run->meeting_id)
                ->update([
                    'status' => 'failed',
                    'error_message' => $message,
                ]);
        });

        // Artefak chunk sengaja dipertahankan agar bagian yang gagal dapat
        // dicoba lagi tanpa memotong ulang audio. Lihat ADR 0003.
    }

    /**
     * Artefak chunk dibersihkan setelah run berhasil.
     *
     * Saat run gagal permanen artefak justru dipertahankan agar chunk yang
     * gagal dapat dicoba lagi tanpa memotong ulang audio. Lihat ADR 0003.
     *
     * Audio asli **tidak** dihapus: audio asli dipertahankan untuk playback.
     * Lihat ADR 0008.
     */
    private function cleanup(TranscriptionRun $run): void
    {
        Storage::disk('local')->deleteDirectory('chunks/'.$run->run_id);
    }
}
