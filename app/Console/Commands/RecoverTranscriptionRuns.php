<?php

namespace App\Console\Commands;

use App\Jobs\FinalizeMeetingTranscript;
use App\Jobs\TranscribeMeetingChunk;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use Illuminate\Console\Command;

/**
 * Memulihkan pekerjaan transkripsi yang menggantung.
 *
 * Chunk yang diklaim worker yang mati (claim terlalu lama) dikembalikan ke
 * status pending lalu dijadwalkan ulang. Run yang seluruh chunk-nya selesai
 * tetapi finalizer belum dijalankan juga diselesaikan.
 */
class RecoverTranscriptionRuns extends Command
{
    protected $signature = 'mom:recover-transcriptions
                            {--stale-minutes=90 : Umur claim (menit) sebelum dianggap menggantung}
                            {--dry-run : Tampilkan rencana tanpa mengubah data}';

    protected $description = 'Pulihkan chunk transkripsi yang menggantung dan finalisasi run yang belum selesai';

    public function handle(): int
    {
        $staleMinutes = max(1, (int) $this->option('stale-minutes'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subMinutes($staleMinutes);

        $stale = TranscriptionChunk::query()
            ->where('status', TranscriptionChunk::STATUS_PROCESSING)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<', $cutoff)
            ->get(['run_id', 'chunk_index']);

        foreach ($stale as $chunk) {
            $this->info(sprintf(
                'Mengembalikan chunk %s#%d ke pending.',
                $chunk->run_id,
                $chunk->chunk_index,
            ));

            if ($dryRun) {
                continue;
            }

            $released = TranscriptionChunk::query()
                ->where('run_id', $chunk->run_id)
                ->where('chunk_index', $chunk->chunk_index)
                ->where('status', TranscriptionChunk::STATUS_PROCESSING)
                ->update([
                    'status' => TranscriptionChunk::STATUS_PENDING,
                    'claimed_at' => null,
                ]);

            if ($released === 1) {
                TranscribeMeetingChunk::dispatch($chunk->run_id, $chunk->chunk_index);
            }
        }

        $unfinished = TranscriptionRun::query()
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->get(['run_id', 'total_chunks', 'completed_chunks']);

        foreach ($unfinished as $run) {
            $pending = TranscriptionChunk::query()
                ->where('run_id', $run->run_id)
                ->whereIn('status', [
                    TranscriptionChunk::STATUS_PENDING,
                    TranscriptionChunk::STATUS_PROCESSING,
                ])
                ->count();

            if ($pending > 0) {
                continue;
            }

            $this->info(sprintf('Menjalankan finalizer untuk run %s.', $run->run_id));

            if (! $dryRun) {
                FinalizeMeetingTranscript::dispatch($run->run_id);
            }
        }

        $this->info(sprintf(
            'Selesai. %d chunk stale, %d run diperiksa.',
            $stale->count(),
            $unfinished->count(),
        ));

        return self::SUCCESS;
    }
}
