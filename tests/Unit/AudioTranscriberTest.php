<?php

namespace Tests\Unit;

use App\Exceptions\NineRouterException;
use App\Models\AiSetting;
use App\Models\User;
use App\Services\AudioSegmenter;
use App\Services\AudioTranscriber;
use App\Services\NineRouterClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class AudioTranscriberTest extends TestCase
{
    use RefreshDatabase;

    public function test_small_file_takes_fast_path_without_segmenting(): void
    {
        Storage::fake('local');
        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Halo'])]);

        $user = $this->userWithSettings();
        $setting = AiSetting::forUser($user);

        Storage::disk('local')->put('uploads/kecil.mp3', 'audio-kecil');

        $segmenter = Mockery::mock(AudioSegmenter::class);
        $segmenter->shouldNotReceive('segment');

        $progress = [];

        $out = (new AudioTranscriber($segmenter))->transcribe(
            NineRouterClient::forUser($user),
            Storage::disk('local')->path('uploads/kecil.mp3'),
            $setting,
            function (int $i, int $total) use (&$progress): void {
                $progress[] = [$i, $total];
            },
        );

        $this->assertSame('Halo', $out);
        $this->assertSame([], $progress);
    }

    public function test_large_file_is_chunked_and_progress_reported(): void
    {
        Storage::fake('local');
        Http::fake(['*/audio/transcriptions' => Http::sequence()
            ->push(['text' => 'Bagian satu.'])
            ->push(['text' => 'Bagian dua.'])
            ->push(['text' => 'Bagian tiga.'])]);

        $user = $this->userWithSettings();
        $setting = AiSetting::forUser($user);

        $original = $this->putLargeOriginal('uploads/besar.mp3');

        $segmenter = Mockery::mock(AudioSegmenter::class);
        $segmenter->shouldReceive('segment')->once()->andReturnUsing(
            function (string $input, string $outputDir): array {
                @mkdir($outputDir, 0755, true);

                $files = [];

                foreach ([1, 2, 3] as $n) {
                    $path = $outputDir.DIRECTORY_SEPARATOR.'seg_'.sprintf('%03d', $n).'.mp3';
                    file_put_contents($path, 'seg-'.$n);
                    $files[] = $path;
                }

                return $files;
            },
        );

        $progress = [];

        $out = (new AudioTranscriber($segmenter))->transcribe(
            NineRouterClient::forUser($user),
            $original,
            $setting,
            function (int $i, int $total) use (&$progress): void {
                $progress[] = [$i, $total];
            },
        );

        $this->assertSame("Bagian satu.\nBagian dua.\nBagian tiga.", $out);
        $this->assertSame([[1, 3], [2, 3], [3, 3]], $progress);
        $this->assertSame([], Storage::disk('local')->allFiles('tmp'), 'Direktori segmen harus dibersihkan.');
    }

    public function test_stt_failure_cleans_segments_but_keeps_original(): void
    {
        Storage::fake('local');
        Http::fake(['*/audio/transcriptions' => Http::response('Unauthorized', 401)]);

        $user = $this->userWithSettings();
        $setting = AiSetting::forUser($user);

        $original = $this->putLargeOriginal('uploads/besar.mp3');

        $segmenter = Mockery::mock(AudioSegmenter::class);
        $segmenter->shouldReceive('segment')->once()->andReturnUsing(
            function (string $input, string $outputDir): array {
                @mkdir($outputDir, 0755, true);

                $path = $outputDir.DIRECTORY_SEPARATOR.'seg_001.mp3';
                file_put_contents($path, 'seg-1');

                return [$path];
            },
        );

        try {
            (new AudioTranscriber($segmenter))->transcribe(
                NineRouterClient::forUser($user),
                $original,
                $setting,
            );

            $this->fail('Seharusnya melempar NineRouterException.');
        } catch (NineRouterException) {
            // expected
        }

        $this->assertSame([], Storage::disk('local')->allFiles('tmp'), 'Direktori segmen harus dibersihkan.');
        Storage::disk('local')->assertExists('uploads/besar.mp3');
    }

    public function test_merge_collapses_extra_blank_lines(): void
    {
        Storage::fake('local');
        Http::fake(['*/audio/transcriptions' => Http::sequence()
            ->push(['text' => 'A'])
            ->push(['text' => "B\n\n\n"])]);

        $user = $this->userWithSettings();
        $setting = AiSetting::forUser($user);

        $original = $this->putLargeOriginal('uploads/besar.mp3');

        $segmenter = Mockery::mock(AudioSegmenter::class);
        $segmenter->shouldReceive('segment')->once()->andReturnUsing(
            function (string $input, string $outputDir): array {
                @mkdir($outputDir, 0755, true);

                $files = [];

                foreach ([1, 2] as $n) {
                    $path = $outputDir.DIRECTORY_SEPARATOR.'seg_'.sprintf('%03d', $n).'.mp3';
                    file_put_contents($path, 'seg-'.$n);
                    $files[] = $path;
                }

                return $files;
            },
        );

        $out = (new AudioTranscriber($segmenter))->transcribe(
            NineRouterClient::forUser($user),
            $original,
            $setting,
        );

        $this->assertSame("A\nB", $out);
    }

    /**
     * File asli berukuran di atas INLINE_MAX_BYTES tanpa mengalokasikan byte nyata.
     */
    private function putLargeOriginal(string $relativePath): string
    {
        $absolute = Storage::disk('local')->path($relativePath);
        @mkdir(dirname($absolute), 0755, true);

        $handle = fopen($absolute, 'wb');
        ftruncate($handle, AudioTranscriber::INLINE_MAX_BYTES + 1);
        fclose($handle);

        return $absolute;
    }

    private function userWithSettings(array $overrides = []): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update(array_merge([
            'base_url' => 'http://localhost:20128/v1',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ], $overrides));

        return $user;
    }
}
