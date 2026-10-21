<?php

namespace Tests\Feature\Meeting;

use App\Exceptions\InsufficientStorageException;
use App\Jobs\ConvertMeetingAudio;
use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\User;
use App\Services\AudioConverter;
use App\Services\ChunkedUploadStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pipeline konversi audio: berkas asli → MP3 64 kbps → transkripsi.
 *
 * Lihat docs/adr/0007-konversi-audio-dan-unggah-bertahap.md.
 */
class AudioConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversion_produces_mp3_and_continues_to_transcription(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'converting',
            'follow_up' => 'transcribe',
            'audio_source_path' => 'uploads/meetings/asli.wav',
        ]);

        Storage::disk('local')->put('uploads/meetings/asli.wav', 'data-wav');

        $this->fakeConverter('MP3 hasil konversi');

        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('uploads/meetings/'.$meeting->id.'.mp3', $meeting->audio_path);
        $this->assertNull($meeting->audio_source_path, 'Berkas asli dihapus setelah konversi sukses.');
        $this->assertSame('queued', $meeting->status);
        Storage::disk('local')->assertMissing('uploads/meetings/asli.wav');

        Queue::assertPushed(TranscribeMeetingAudio::class, fn (TranscribeMeetingAudio $job): bool => $job->meetingId === $meeting->id);
    }

    public function test_transcription_does_not_start_before_conversion_finishes(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'converting',
            'follow_up' => 'transcribe',
            'audio_source_path' => 'uploads/meetings/asli.wav',
        ]);

        Storage::disk('local')->put('uploads/meetings/asli.wav', 'data-wav');

        $this->fakeConverter('MP3 hasil konversi');

        (new ConvertMeetingAudio($meeting->id))->handle();

        // Job transkripsi untuk meeting ini dipush sekali.
        Queue::assertPushed(TranscribeMeetingAudio::class, function (TranscribeMeetingAudio $job) use ($meeting): bool {
            return $job->meetingId === $meeting->id;
        }, 1);
    }

    public function test_follow_up_generate_continues_to_mom_generation(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'converting',
            'follow_up' => 'generate',
            'audio_source_path' => 'uploads/meetings/asli.wav',
        ]);

        Storage::disk('local')->put('uploads/meetings/asli.wav', 'data-wav');

        $this->fakeConverter('MP3 hasil konversi');

        (new ConvertMeetingAudio($meeting->id))->handle();

        Queue::assertPushed(GenerateMeetingMinutes::class, 1);
        Queue::assertNotPushed(TranscribeMeetingAudio::class);
    }

    public function test_failed_conversion_keeps_source_file_and_marks_failed(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'converting',
            'follow_up' => 'transcribe',
            'audio_source_path' => 'uploads/meetings/asli.wav',
        ]);

        Storage::disk('local')->put('uploads/meetings/asli.wav', 'data-wav');

        $this->mock(AudioConverter::class)
            ->shouldReceive('convert')
            ->once()
            ->andThrow(new \RuntimeException('ffmpeg gagal mengonversi audio ke MP3.'));

        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('failed', $meeting->status);
        $this->assertStringContainsString('ffmpeg', (string) $meeting->error_message);
        Storage::disk('local')->assertExists('uploads/meetings/asli.wav');
        Queue::assertNothingPushed();
    }

    public function test_conversion_reports_progress(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'converting',
            'follow_up' => 'transcribe',
            'audio_source_path' => 'uploads/meetings/asli.wav',
        ]);

        Storage::disk('local')->put('uploads/meetings/asli.wav', 'data-wav');

        $mockCalled = false;
        $exceptionThrown = null;
        $meetingId = $meeting->id;
        $mock = \Mockery::mock(AudioConverter::class);
        $mock->shouldReceive('convert')
            ->once()
            ->andReturnUsing(function (string $in, string $out, ?callable $onProgress = null) use (&$mockCalled, &$exceptionThrown, $meetingId) {
                $mockCalled = true;
                try {
                    if ($onProgress !== null) {
                        $onProgress(50);
                        $onProgress(100);
                    }

                    Storage::disk('local')->put('uploads/meetings/'.$meetingId.'.mp3', 'MP3');

                    return $out;
                } catch (Throwable $e) {
                    $exceptionThrown = $e;
                    throw $e;
                }
            });

        $this->app->instance(AudioConverter::class, $mock);

        // Debug: check what the container resolves
        $resolved = app(AudioConverter::class);
        $this->assertSame($mock, $resolved, 'Container did not return mock');

        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertTrue($mockCalled, 'Mock was not called');
        $this->assertNull($exceptionThrown, 'Exception thrown in mock: '.($exceptionThrown?->getMessage() ?? 'none'));
        $this->assertSame('queued', $meeting->status, 'Status: '.$meeting->status.', Error: '.$meeting->error_message);
        $this->assertNull($meeting->progress_percent);
    }

    public function test_chunked_upload_appends_parts_into_one_file(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $store = app(ChunkedUploadStore::class);
        $uploadId = $store->newUploadId();

        $first = $this->tempFile('bagian-pertama');
        $second = $this->tempFile('bagian-kedua');
        file_put_contents($first, 'ABCDEFGH');
        file_put_contents($second, 'IJKLMNOP');

        $received = $store->appendChunk($user->id, $uploadId, $first);
        $this->assertSame(8, $received);

        $received = $store->appendChunk($user->id, $uploadId, $second);
        $this->assertSame(16, $received);

        $final = $store->finalize($user->id, $uploadId, 'wav');

        $this->assertSame('ABCDEFGHIJKLMNOP', Storage::disk('local')->get($final));
    }

    public function test_chunked_upload_endpoint_accepts_parts(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $uploadId = app(ChunkedUploadStore::class)->newUploadId();

        $response = $this->actingAs($user)->post('/mom/audio/chunk', [
            'upload_id' => $uploadId,
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ABCDEFGH'),
        ]);

        $response->assertOk()
            ->assertJsonPath('data.bytes_received', 8);
    }

    public function test_chunk_upload_returns_clear_message_when_storage_quota_is_exhausted(): void
    {
        $user = $this->user();

        $this->mock(ChunkedUploadStore::class, function ($mock): void {
            $mock->shouldReceive('appendChunk')
                ->once()
                ->andThrow(new InsufficientStorageException('Kuota penyimpanan server habis.'));
        });

        $response = $this->actingAs($user)->post('/mom/audio/chunk', [
            'upload_id' => 'upload-uji',
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ABCDEFGH'),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(507)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Kuota penyimpanan server habis. Hapus audio lama atau tingkatkan kuota, lalu unggah ulang.');
    }

    public function test_upload_complete_creates_meeting_and_starts_conversion(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();
        $uploadId = app(ChunkedUploadStore::class)->newUploadId();

        $this->actingAs($user)->post('/mom/audio/chunk', [
            'upload_id' => $uploadId,
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'ABCDEFGH'),
        ])->assertOk();

        $response = $this->actingAs($user)->post('/mom/audio/upload/complete', [
            'upload_id' => $uploadId,
            'filename' => 'rekaman.wav',
            'title' => 'Rapat Uji',
            'follow_up' => 'transcribe',
        ]);

        $response->assertOk();

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        $this->assertSame('converting', $meeting->status);
        $this->assertSame('transcribe', $meeting->follow_up);
        $this->assertNotNull($meeting->audio_source_path);
        $this->assertTrue(str_ends_with((string) $meeting->audio_source_path, '.wav'));

        Queue::assertPushed(ConvertMeetingAudio::class, 1);
    }

    public function test_upload_complete_requires_authentication(): void
    {
        Storage::fake('local');

        $this->postJson('/mom/audio/upload/complete', [
            'upload_id' => 'abc',
            'filename' => 'x.wav',
        ])->assertUnauthorized();
    }

    public function test_transcribe_endpoint_queues_conversion_before_transcription(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->user();

        $response = $this->actingAs($user)->post('/mom/transcribe', [
            'audio' => UploadedFile::fake()->create('rekaman.wav', 64),
        ], ['Accept' => 'application/json']);

        $response->assertOk();

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        $this->assertSame('converting', $meeting->status);
        $this->assertNotNull($meeting->audio_source_path);
        $this->assertNull($meeting->audio_path, 'Audio belum terkonversi saat meeting dibuat.');

        Queue::assertPushed(ConvertMeetingAudio::class, 1);
        Queue::assertNotPushed(TranscribeMeetingAudio::class);
    }

    private function fakeConverter(string $result): void
    {
        $this->mock(AudioConverter::class)
            ->shouldReceive('convert')
            ->once()
            ->andReturnUsing(function (string $input, string $output) use ($result) {
                Storage::disk('local')->put('uploads/meetings/'.basename($output), $result);

                return $output;
            });
    }

    private function tempFile(string $name): string
    {
        $path = tempnam(sys_get_temp_dir(), 'chunk_');
        file_put_contents($path, '');

        return $path;
    }

    private function user(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'provider_chat' => '9router',
            'base_url' => 'http://localhost:20128/v1',
            'api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'provider_stt' => '9router',
            'stt_base_url' => 'http://localhost:20128/v1',
            'stt_api_key' => 'sk-test-1234ABCD',
            'stt_model' => 'whisper-1',
        ]);

        return $user;
    }
}
