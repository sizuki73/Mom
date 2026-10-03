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
     * @param  callable(int): void|null  $onProgress  dipanggil 0–100 selama encoding berlangsung
     * @return list<string> path segmen, urut berdasarkan nama
     */
    public function segment(string $inputPath, string $outputDir, int $segmentSeconds = 600, ?callable $onProgress = null): array
    {
        $this->assertBinaryAvailable();

        if (! is_dir($outputDir) && ! @mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
            throw new RuntimeException("Tidak dapat membuat direktori segmen: {$outputDir}");
        }

        $duration = $onProgress !== null ? $this->durationSeconds($inputPath) : 0.0;
        $progressFile = ($onProgress !== null && $duration > 0) ? $this->tempFile('ffprog_') : null;

        $pattern = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.'seg_%03d.mp3';

        $command = [$this->binary, '-y'];

        if ($progressFile !== null) {
            $command[] = '-progress';
            $command[] = 'file:'.$progressFile;
            $command[] = '-nostats';
        }

        $command = [...$command,
            '-i', $inputPath,
            '-map', '0:a',
            '-c:a', 'libmp3lame', '-b:a', '64k', '-ac', '1', '-ar', '16000',
            '-f', 'segment', '-segment_time', (string) $segmentSeconds, '-reset_timestamps', '1',
            '-segment_start_number', '1',
            $pattern,
        ];

        $stdoutFile = $this->tempFile('ffout_');
        $stderrFile = $this->tempFile('fferr_');

        // Stdout & stderr dialihkan ke file: pipe bisa penuh saat ffmpeg
        // menulis statistik proses → proses macet (deadlock) dan job menggantung.
        $descriptors = [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']];
        $process = @proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            $this->cleanupFiles([$stdoutFile, $stderrFile, $progressFile]);

            throw new RuntimeException('Tidak dapat menjalankan ffmpeg untuk memecah audio.');
        }

        $exitCode = null;

        if ($progressFile !== null && $onProgress !== null) {
            $lastSent = -1;

            while (true) {
                $status = proc_get_status($process);

                if (! $status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }

                $percent = $this->progressPercent($progressFile, $duration);

                if ($percent !== null && $percent > $lastSent) {
                    $lastSent = $percent;
                    $onProgress($percent);
                }

                usleep(500_000);
            }
        }

        if ($exitCode === null) {
            $exitCode = proc_close($process);
        } else {
            proc_close($process);
        }

        $stdout = (string) @file_get_contents($stdoutFile);
        $stderr = (string) @file_get_contents($stderrFile);
        $this->cleanupFiles([$stdoutFile, $stderrFile, $progressFile]);

        if ($exitCode !== 0) {
            throw new RuntimeException('ffmpeg gagal memecah audio: '.$this->shortError($stderr ?: $stdout));
        }

        if ($onProgress !== null) {
            $onProgress(100);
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
        $stdoutFile = $this->tempFile('ffvout_');
        $stderrFile = $this->tempFile('ffverr_');
        $descriptors = [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']];
        $process = @proc_open([$this->binary, '-version'], $descriptors, $pipes);

        if (! is_resource($process)) {
            $this->cleanupFiles([$stdoutFile, $stderrFile]);

            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.');
        }

        $exitCode = proc_close($process);
        $this->cleanupFiles([$stdoutFile, $stderrFile]);

        if ($exitCode !== 0) {
            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.');
        }
    }

    /**
     * Durasi audio (detik) via ffprobe; 0.0 bila tidak diketahui (progres dimatikan).
     */
    private function durationSeconds(string $inputPath): float
    {
        $probe = preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', $this->binary) ?: 'ffprobe';
        $outFile = $this->tempFile('ffdur_');
        $errFile = $this->tempFile('ffdurerr_');
        $descriptors = [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']];
        $process = @proc_open([$probe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $inputPath], $descriptors, $pipes);

        if (! is_resource($process)) {
            $this->cleanupFiles([$outFile, $errFile]);

            return 0.0;
        }

        proc_close($process);
        $value = trim((string) @file_get_contents($outFile));
        $this->cleanupFiles([$outFile, $errFile]);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * Baca file `-progress` ffmpeg → persen 0–100; null bila belum ada data.
     */
    private function progressPercent(string $progressFile, float $duration): ?int
    {
        if ($duration <= 0) {
            return null;
        }

        $content = @file_get_contents($progressFile);

        if (! is_string($content) || $content === '') {
            return null;
        }

        if (! preg_match('/^out_time=([0-9]+):([0-9]{2}):([0-9]{2}(?:\.[0-9]+)?)$/m', $content, $matches)) {
            return null;
        }

        $seconds = ((int) $matches[1]) * 3600 + ((int) $matches[2]) * 60 + (float) $matches[3];

        return max(0, min(100, (int) round($seconds / $duration * 100)));
    }

    /**
     * @param  list<string|null>  $files
     */
    private function cleanupFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_string($file) && $file !== '') {
                @unlink($file);
            }
        }
    }

    private function tempFile(string $prefix): string
    {
        return tempnam(sys_get_temp_dir(), $prefix) ?: (sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.uniqid());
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
