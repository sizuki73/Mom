<?php

namespace Tests\Unit;

use App\Services\AudioSegmenter;
use RuntimeException;
use Tests\TestCase;

class AudioSegmenterTest extends TestCase
{
    public function test_segments_small_wav_into_multiple_files(): void
    {
        if (! $this->ffmpegAvailable()) {
            $this->markTestSkipped('ffmpeg tidak ada di PATH');
        }

        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mom-seg-'.uniqid();
        $outputDir = $base.DIRECTORY_SEPARATOR.'out';
        mkdir($base, 0755, true);

        $wav = $base.DIRECTORY_SEPARATOR.'input.wav';
        $this->writeSilentWav($wav, 6, 8000);

        try {
            $segments = (new AudioSegmenter)->segment($wav, $outputDir, 2);

            $this->assertGreaterThanOrEqual(3, count($segments), 'Audio 6 detik dengan segmen 2 detik harus terpecah.');

            foreach ($segments as $segment) {
                $this->assertFileExists($segment);
                $this->assertGreaterThan(0, (int) filesize($segment));
            }

            $this->assertStringEndsWith('seg_001.mp3', $segments[0]);
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function test_missing_ffmpeg_throws_clear_error(): void
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mom-seg-'.uniqid();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/ffmpeg/');

        (new AudioSegmenter('ffmpeg-tidak-ada-xyz'))->segment(
            $base.DIRECTORY_SEPARATOR.'input.wav',
            $base.DIRECTORY_SEPARATOR.'out',
        );
    }

    public function test_reports_segmentation_progress(): void
    {
        if (! $this->ffmpegAvailable()) {
            $this->markTestSkipped('ffmpeg tidak ada di PATH');
        }

        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mom-seg-'.uniqid();
        $outputDir = $base.DIRECTORY_SEPARATOR.'out';
        mkdir($base, 0755, true);

        $wav = $base.DIRECTORY_SEPARATOR.'input.wav';
        $this->writeSilentWav($wav, 3600, 8000);

        try {
            $percents = [];

            $segments = (new AudioSegmenter)->segment($wav, $outputDir, 600, function (int $percent) use (&$percents): void {
                $percents[] = $percent;
            });

            $this->assertNotEmpty($segments);
            $this->assertGreaterThanOrEqual(2, count($percents), 'Callback progres harus terpanggil selama encoding (termasuk akhir 100).');
            $this->assertSame(100, end($percents), 'Progres terakhir setelah encoding sukses harus 100.');

            $previous = -1;

            foreach ($percents as $percent) {
                $this->assertGreaterThanOrEqual(0, $percent);
                $this->assertLessThanOrEqual(100, $percent);
                $this->assertGreaterThanOrEqual($previous, $percent, 'Progres tidak boleh mundur.');
                $previous = $percent;
            }
        } finally {
            $this->removeDirectory($base);
        }
    }

    private function ffmpegAvailable(): bool
    {
        $process = @proc_open(['ffmpeg', '-version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            return false;
        }

        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }

    /**
     * Tulis WAV PCM mono 16-bit senyap (header 44 byte + data nol).
     */
    private function writeSilentWav(string $path, int $seconds, int $sampleRate): void
    {
        $dataSize = $sampleRate * 2 * $seconds;

        $header = 'RIFF'
            .pack('V', 36 + $dataSize)
            .'WAVE'
            .'fmt '
            .pack('V', 16)
            .pack('v', 1)
            .pack('v', 1)
            .pack('V', $sampleRate)
            .pack('V', $sampleRate * 2)
            .pack('v', 2)
            .pack('v', 16)
            .'data'
            .pack('V', $dataSize);

        file_put_contents($path, $header.str_repeat("\x00", $dataSize));
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }
}
