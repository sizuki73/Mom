<?php

namespace App\Services;

use App\Jobs\TranscribeMeetingChunk;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Menjalankan transkripsi untuk satu meeting.
 *
 * Berkas kecil diproses dalam satu permintaan STT (jalur inline, tanpa tabel
 * run/chunk). Berkas besar dipecah menjadi chunk yang diproses job terpisah
 * agar dapat dilanjutkan. Kontrak mengikuti
 * docs/adr/0001-storage-dan-retensi-artefak.md dan
 * docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
class MeetingTranscriber
{
    public function __construct(
        private readonly AudioTranscriber $transcriber,
        private readonly ChunkPlanner $planner,
    ) {}

    /**
     * @param  callable(int, int): void|null  $onProgress  progres per chunk selesai
     * @param  callable(int): void|null  $onSegmenting  persen 0–100 saat audio dipecah
     * @return TranscriptionRun|null null bila diproses inline (sudah selesai seketika)
     */
    public function transcribe(
        Meeting $meeting,
        User $user,
        AiSetting $setting,
        string $followUp = TranscriptionRun::FOLLOW_UP_NONE,
        ?callable $onProgress = null,
        ?callable $onSegmenting = null,
    ): ?TranscriptionRun {
        $relativePath = (string) $meeting->audio_path;

        if ($relativePath === '') {
            return null;
        }

        $absolutePath = Storage::disk('local')->path($relativePath);
        $size = @filesize($absolutePath);

        // Run sebelumnya harus berhenti sebelum audio baru diproses, supaya
        // transcript lama tidak menimpa hasil baru.
        $this->planner->supersedeActiveRuns($meeting);

        if ($size === false || $size <= AudioTranscriber::INLINE_MAX_BYTES) {
            $text = $this->transcriber->transcribe(
                NineRouterClient::forUser($user),
                $absolutePath,
                $setting,
            );

            $meeting->update([
                'transcript' => $text,
                'progress_percent' => null,
                'progress_note' => 'Transkripsi selesai ('.mb_strlen($text).' karakter)',
            ]);

            $this->forgetSourceAudio($meeting);

            return null;
        }

        $run = $this->planner->plan($meeting, $relativePath, $followUp, $onSegmenting);

        foreach (TranscriptionChunk::query()
            ->where('run_id', $run->run_id)
            ->orderBy('chunk_index')
            ->get() as $chunk) {
            TranscribeMeetingChunk::dispatch($run->run_id, $chunk->chunk_index);
        }

        return $run;
    }

    /**
     * Audio asli dihapus setelah transcript berhasil disimpan, sesuai
     * keputusan retensi pada ADR 0001.
     */
    public function forgetSourceAudio(Meeting $meeting): void
    {
        $storedPath = (string) $meeting->audio_path;

        if ($storedPath === '') {
            return;
        }

        Storage::disk('local')->delete($storedPath);
        $meeting->update(['audio_path' => null]);
    }
}
