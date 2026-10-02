<?php

namespace App\Services;

use RuntimeException;

/**
 * Wrapper ffmpeg: memecah satu file audio menjadi segmen mp3 16 kHz mono.
 * Tidak tahu soal STT — hanya menghasilkan daftar file segmen.
 */
class AudioSegmenter
{
    public function __construct(private readonly string $binary = 'ffmpeg') {}

    /**
     * @return list<string> path segmen, urut berdasarkan nama
     */
    public function segment(string $inputPath, string $outputDir, int $segmentSeconds = 600): array
    {
        $this->assertBinaryAvailable();

        if (! is_dir($outputDir) && ! @mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
            throw new RuntimeException("Tidak dapat membuat direktori segmen: {$outputDir}");
        }

        $pattern = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.'seg_%03d.mp3';

        $command = [
            $this->binary, '-y', '-i', $inputPath,
            '-map', '0:a',
            '-c:a', 'libmp3lame', '-b:a', '64k', '-ac', '1', '-ar', '16000',
            '-f', 'segment', '-segment_time', (string) $segmentSeconds, '-reset_timestamps', '1',
            '-segment_start_number', '1',
            $pattern,
        ];

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Tidak dapat menjalankan ffmpeg untuk memecah audio.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException('ffmpeg gagal memecah audio: '.$this->shortError($stderr ?: $stdout));
        }

        $segments = glob(rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.'seg_*.mp3') ?: [];
        sort($segments);

        if ($segments === []) {
            throw new RuntimeException('ffmpeg tidak menghasilkan segmen dari audio ini.');
        }

        return array_values($segments);
    }

    private function assertBinaryAvailable(): void
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open([$this->binary, '-version'], $descriptors, $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.');
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.');
        }
    }

    private function shortError(string $output): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $output) ?: []));

        if ($lines === []) {
            return 'tanpa keterangan.';
        }

        return mb_substr(implode(' ', array_slice($lines, -2)), 0, 300);
    }
}
