<?php

namespace App\Services;

use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Menyusun manifest chunk untuk satu file audio besar.
 *
 * Memotong audio menjadi segmen di `chunks/{run_id}/`, membuat run dan baris
 * chunk, lalu mengembalikan run yang siap dikembalikan ke pemanggil.
 * Kontrak identitas dan status mengikuti
 * docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
class ChunkPlanner
{
    public function __construct(private readonly AudioSegmenter $segmenter) {}

    /**
     * @param  callable(int): void|null  $onProgress  persen 0–100 saat ffmpeg memotong
     */
    public function plan(
        Meeting $meeting,
        string $sourceAudioPath,
        string $followUp = TranscriptionRun::FOLLOW_UP_NONE,
        ?callable $onProgress = null,
    ): TranscriptionRun {
        $runId = (string) Str::uuid();
        $relativeDir = 'chunks/'.$runId;

        $run = TranscriptionRun::create([
            'run_id' => $runId,
            'meeting_id' => $meeting->id,
            'status' => TranscriptionRun::STATUS_PENDING,
            'follow_up' => $followUp,
            'source_audio_path' => $sourceAudioPath,
            'total_chunks' => 0,
            'completed_chunks' => 0,
            'started_at' => now(),
        ]);

        $segments = $this->segmenter->segment(
            Storage::disk('local')->path($sourceAudioPath),
            Storage::disk('local')->path($relativeDir),
            600,
            $onProgress,
        );

        foreach ($segments as $index => $segmentPath) {
            TranscriptionChunk::create([
                'run_id' => $runId,
                'chunk_index' => $index + 1,
                'status' => TranscriptionChunk::STATUS_PENDING,
                'path' => $relativeDir.'/'.basename($segmentPath),
            ]);
        }

        $run->update([
            'status' => TranscriptionRun::STATUS_PROCESSING,
            'total_chunks' => count($segments),
        ]);

        return $run->refresh();
    }

    /**
     * Run aktif sebelumnya tidak boleh menulis transcript lagi setelah audio
     * baru replaces run tersebut. Artefak chunk run lama ikut dibersihkan.
     */
    public function supersedeActiveRuns(Meeting $meeting): void
    {
        $stale = TranscriptionRun::query()
            ->where('meeting_id', $meeting->id)
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->get(['run_id']);

        if ($stale->isEmpty()) {
            return;
        }

        TranscriptionRun::query()
            ->where('meeting_id', $meeting->id)
            ->whereIn('status', [
                TranscriptionRun::STATUS_PENDING,
                TranscriptionRun::STATUS_PROCESSING,
            ])
            ->update([
                'status' => TranscriptionRun::STATUS_SUPERSEDED,
                'finished_at' => now(),
            ]);

        foreach ($stale as $run) {
            Storage::disk('local')->deleteDirectory('chunks/'.$run->run_id);
        }
    }
}
