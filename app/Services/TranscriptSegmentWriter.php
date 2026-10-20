<?php

namespace App\Services;

use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptSegment;
use Illuminate\Support\Facades\DB;

/**
 * Menyusun baris `meeting_transcript_segments` dari hasil transkripsi.
 *
 * Segmen per chunk bersifat relatif terhadap awal chunk. Offset global dihitung
 * dari durasi kumulatif chunk sebelumnya, sehingga waktu selalu relatif
 * terhadap awal audio meeting. Lihat
 * docs/adr/0008-retensi-audio-dan-transkript-timestamp.md.
 */
class TranscriptSegmentWriter
{
    /**
     * Tulis segmen untuk satu meeting dan perbarui proyeksi `meetings.transcript`.
     *
     * @param  list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>  $segments  sudah dalam koordinat global
     */
    public function write(Meeting $meeting, ?string $runId, array $segments): void
    {
        $text = $this->mergeText($segments);

        DB::transaction(function () use ($meeting, $runId, $segments, $text): void {
            TranscriptSegment::query()->where('meeting_id', $meeting->id)->delete();

            foreach ($segments as $index => $segment) {
                TranscriptSegment::create([
                    'meeting_id' => $meeting->id,
                    'run_id' => $runId,
                    'seq' => $index + 1,
                    'start_ms' => $segment['start_ms'],
                    'end_ms' => $segment['end_ms'],
                    'text' => $segment['text'],
                    'speaker' => $segment['speaker'],
                ]);
            }

            Meeting::query()->whereKey($meeting->id)->update([
                'transcript' => $text,
            ]);
        });
    }

    /**
     * Gabungkan segmen chunk menjadi koordinat global.
     *
     * @return list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>
     */
    public function globalSegments(iterable $chunks): array
    {
        $offset = 0;
        $global = [];

        foreach ($chunks as $chunk) {
            $segments = $this->decodeSegments($chunk);

            foreach ($segments as $segment) {
                $global[] = [
                    'start_ms' => $segment['start_ms'] === null ? null : $segment['start_ms'] + $offset,
                    'end_ms' => $segment['end_ms'] === null ? null : $segment['end_ms'] + $offset,
                    'text' => $segment['text'],
                    'speaker' => $segment['speaker'],
                ];
            }

            $offset += $this->chunkDuration($chunk, $segments);
        }

        return $global;
    }

    /**
     * @return list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>
     */
    private function decodeSegments(TranscriptionChunk $chunk): array
    {
        $raw = $chunk->segments;

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return [];
        }

        $segments = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $text = $item['text'] ?? '';

            if (! is_string($text) || trim($text) === '') {
                continue;
            }

            $segments[] = [
                'start_ms' => isset($item['start_ms']) && is_int($item['start_ms']) ? $item['start_ms'] : null,
                'end_ms' => isset($item['end_ms']) && is_int($item['end_ms']) ? $item['end_ms'] : null,
                'text' => $text,
                'speaker' => isset($item['speaker']) && is_string($item['speaker']) ? $item['speaker'] : null,
            ];
        }

        return $segments;
    }

    /**
     * Durasi chunk dalam ms: pakai nilai provider bila ada, jika tidak
     * pakai ujung terakhir segmen, jika tidak lagi 0.
     *
     * @param  list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>  $segments
     */
    private function chunkDuration(TranscriptionChunk $chunk, array $segments): int
    {
        if ($chunk->duration_ms !== null) {
            return $chunk->duration_ms;
        }

        $max = 0;

        foreach ($segments as $segment) {
            if ($segment['end_ms'] !== null) {
                $max = max($max, $segment['end_ms']);
            }
        }

        return $max;
    }

    /**
     * @param  list<array{start_ms: int|null, end_ms: int|null, text: string, speaker: string|null}>  $segments
     */
    private function mergeText(array $segments): string
    {
        $texts = array_map(fn (array $segment): string => (string) $segment['text'], $segments);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $texts)));
    }
}
