<?php

namespace App\Services;

use RuntimeException;

/**
 * Mengonversi berkas audio menjadi MP3 64 kbps mono 16 kHz.
 *
 * Semua format yang diterima (mp3, wav, m4a, webm, ogg, flac) dikonversi ke
 * satu format seragam. Hasilnya:
 * - jauh lebih kecil dari WAV (sekitar 5–10x lebih kecil), sehingga unggahan
 *   dan pengiriman ke provider jauh lebih cepat;
 * - konsisten dengan segmen audio besar, sehingga perilaku provider sama
 *   untuk rekaman pendek maupun panjang.
 *
 * Durasi sumber dibaca lebih dulu lewat ffprobe agar progres dapat
 * dihitung sebagai persentase.
 */
class AudioConverter
{
    public const string TARGET_BITRATE = '64k';

    public const int TARGET_SAMPLE_RATE = 16000;

    public function __construct(private readonly string $binary = 'ffmpeg') {}

    /**
     * Konversi berkas audio.
     *
     * @param  callable(int): void|null  $onProgress  persentase 0–100 selama konversi
     * @return string path absolut hasil konversi
     */
    public function convert(string $inputPath, string $outputPath, ?callable $onProgress = null): string
    {
        $this->assertBinaryAvailable();

        if (! is_readable($inputPath)) {
            throw new RuntimeException('Berkas audio tidak dapat dibaca untuk dikonversi.');
        }

        $directory = dirname($outputPath);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Tidak dapat membuat direktori hasil konversi: {$directory}");
        }

        $duration = $this->durationSeconds($inputPath);
        $progressFile = tempnam(sys_get_temp_dir(), 'ffconv_');

        try {
            $command = [
                $this->binary, '-y',
                '-i', $inputPath,
                '-vn',
                '-c:a', 'libmp3lame',
                '-b:a', self::TARGET_BITRATE,
                '-ac', '1',
                '-ar', (string) self::TARGET_SAMPLE_RATE,
                '-progress', 'file:'.$progressFile,
                '-nostats',
                $outputPath,
            ];

            $descriptors = [
                1 => ['file', $this->tempFile('ffcout_'), 'w'],
                2 => ['file', $this->tempFile('ffcerr_'), 'w'],
            ];

            $process = @proc_open($command, $descriptors, $pipes);

            if (! is_resource($process)) {
                throw new RuntimeException('Tidak dapat menjalankan ffmpeg untuk mengonversi audio.');
            }

            $exitCode = null;

            while (true) {
                $status = proc_get_status($process);

                if (! $status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }

                if ($onProgress !== null && $duration > 0) {
                    $percent = $this->progressPercent($progressFile, $duration);

                    if ($percent !== null) {
                        $onProgress($percent);
                    }
                }

                usleep(300_000);
            }

            proc_close($process);

            if ($exitCode !== 0) {
                throw new RuntimeException('ffmpeg gagal mengonversi audio ke MP3.');
            }

            if (! is_file($outputPath) || filesize($outputPath) === 0) {
                throw new RuntimeException('Hasil konversi audio kosong.');
            }

            if ($onProgress !== null) {
                $onProgress(100);
            }

            return $outputPath;
        } finally {
            @unlink($progressFile);
        }
    }

    /**
     * Durasi berkas dalam detik; 0.0 bila tidak terbaca.
     */
    public function durationSeconds(string $inputPath): float
    {
        $probe = preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', $this->binary) ?: 'ffprobe';
        $outFile = $this->tempFile('ffdur_');
        $errFile = $this->tempFile('ffderr_');

        $command = [
            $probe, '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $inputPath,
        ];

        $descriptors = [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']];

        $process = @proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            return 0.0;
        }

        proc_close($process);

        $value = trim((string) @file_get_contents($outFile));

        @unlink($outFile);
        @unlink($errFile);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * Persentase konversi dari file progres ffmpeg; null bila belum terbaca.
     */
    private function progressPercent(string $progressFile, float $duration): ?int
    {
        $content = @file_get_contents($progressFile);

        if (! is_string($content) || $content === '') {
            return null;
        }

        if (preg_match('/^out_time_ms=(\d+)/m', $content, $matches) === 1) {
            $milliseconds = (int) $matches[1];
            $seconds = $milliseconds / 1000;

            return max(0, min(100, (int) round(($seconds / $duration) * 100)));
        }

        return null;
    }

    private function assertBinaryAvailable(): void
    {
        $process = @proc_open([$this->binary, '-version'], [1 => ['file', $this->tempFile('ffv_'), 'w'], 2 => ['file', $this->tempFile('ffe_'), 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio dapat dikonversi.');
        }

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio dapat dikonversi.');
        }
    }

    private function tempFile(string $prefix): string
    {
        return tempnam(sys_get_temp_dir(), $prefix) ?: (sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.uniqid());
    }
}
