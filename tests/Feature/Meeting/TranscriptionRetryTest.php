<?php

namespace Tests\Feature\Meeting;

use App\Jobs\FinalizeMeetingTranscript;
use App\Jobs\TranscribeMeetingAudio;
use App\Jobs\TranscribeMeetingChunk;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\User;
use App\Services\AudioSegmenter;
use App\Services\AudioTranscriber;
use App\Services\ChunkPlanner;
use App\Services\ChunkRetry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class TranscriptionRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_resets_only_failed_chunks(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 3);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Bagian satu',
        ]);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'error_message' => 'Kunci API ditolak.',
            'attempts' => 1,
        ]);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 3)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'error_message' => 'Kunci API ditolak.',
            'attempts' => 1,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update([
            'status' => TranscriptionRun::STATUS_FAILED,
            'error_message' => 'Kunci API ditolak.',
        ]);

        Meeting::whereKey($meeting->id)->update([
            'status' => 'failed',
            'error_message' => 'Kunci API ditolak.',
        ]);

        $response = $this->actingAs($user)->postJson("/mom/{$meeting->id}/retry-transcription");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.retried_chunks', [2, 3]);

        $chunkOne = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();
        $chunkTwo = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunkOne->status);
        $this->assertSame('Bagian satu', $chunkOne->transcript);
        $this->assertSame(TranscriptionChunk::STATUS_PENDING, $chunkTwo->status);
        $this->assertNull($chunkTwo->error_message);
        $this->assertSame(1, $chunkTwo->attempts, 'Percobaan tidak boleh direset.');

        $run->refresh();
        $meeting->refresh();

        $this->assertSame(TranscriptionRun::STATUS_PROCESSING, $run->status);
        $this->assertNull($run->error_message);
        $this->assertSame('transcribing', $meeting->status);
        $this->assertNull($meeting->error_message);

        Queue::assertPushed(TranscribeMeetingChunk::class, 2);
        Queue::assertPushed(TranscribeMeetingChunk::class, fn (TranscribeMeetingChunk $job): bool => $job->chunkIndex === 2);
    }

    public function test_retry_does_not_touch_succeeded_chunks(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Bagian satu',
            'attempts' => 1,
        ]);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => 1,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $this->actingAs($user)->postJson("/mom/{$meeting->id}/retry-transcription")->assertOk();

        $chunkOne = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunkOne->status);
        $this->assertSame('Bagian satu', $chunkOne->transcript);
        $this->assertSame(1, $chunkOne->attempts);

        Queue::assertPushed(TranscribeMeetingChunk::class, 1);
    }

    public function test_retry_is_rejected_when_attempts_exhausted(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => ChunkRetry::MAX_ATTEMPTS,
            'error_message' => 'Kunci API ditolak.',
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $response = $this->actingAs($user)->postJson("/mom/{$meeting->id}/retry-transcription");

        $response->assertStatus(422);
        $this->assertStringContainsString('3 kali', (string) $response->json('message'));

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_FAILED, $chunk->status);
        Queue::assertNothingPushed();
    }

    public function test_retry_is_rejected_without_failed_run(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = Meeting::factory()->for($user)->create(['status' => 'draft']);

        $response = $this->actingAs($user)->postJson("/mom/{$meeting->id}/retry-transcription");

        $response->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_retry_rejected_for_other_user(): void
    {
        Storage::fake('local');
        Queue::fake();

        $owner = $this->userWithAiConfig();
        $other = User::factory()->create();

        $meeting = Meeting::factory()->for($owner)->create(['status' => 'failed']);

        $this->actingAs($other)->postJson("/mom/{$meeting->id}/retry-transcription")->assertNotFound();
    }

    public function test_api_retry_endpoint_matches_web_behavior(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => 1,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $response = $this->actingAs($user, 'sanctum')->postJson("/api/v1/meetings/{$meeting->id}/retry-transcription");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.retried_chunks', [2]);

        Queue::assertPushed(TranscribeMeetingChunk::class, 1);
    }

    public function test_status_exposes_transcription_progress(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 3);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Satu',
        ]);

        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => 1,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $response = $this->actingAs($user)->get("/mom/{$meeting->id}/status");

        $response->assertOk()->assertJsonPath('transcription.run_status', 'failed')
            ->assertJsonPath('transcription.total_chunks', 3)
            ->assertJsonPath('transcription.completed_chunks', 1)
            ->assertJsonPath('transcription.failed_chunks', 1)
            ->assertJsonPath('transcription.can_retry', true);
    }

    public function test_status_transcription_is_null_without_run(): void
    {
        $user = $this->userWithAiConfig();
        $meeting = Meeting::factory()->for($user)->create(['status' => 'draft']);

        $this->actingAs($user)->get("/mom/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonPath('transcription', null);
    }

    public function test_can_retry_false_when_attempts_exhausted(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => ChunkRetry::MAX_ATTEMPTS,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $this->actingAs($user)->get("/mom/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonPath('transcription.can_retry', false);
    }

    public function test_chunk_artifacts_survive_failure_for_retry(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();
        Storage::disk('local')->put((string) $chunk->path, 'seg-1');

        TranscriptionChunk::where('id', $chunk->id)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'error_message' => 'Gagal.',
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        Storage::disk('local')->assertExists((string) $chunk->path);
    }

    public function test_chunk_artifacts_removed_after_successful_retry(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();
        Storage::disk('local')->put((string) $chunk->path, 'seg-1');

        TranscriptionChunk::where('id', $chunk->id)->update([
            'status' => TranscriptionChunk::STATUS_FAILED,
            'attempts' => 1,
        ]);

        TranscriptionRun::where('run_id', $run->run_id)->update(['status' => TranscriptionRun::STATUS_FAILED]);

        $this->actingAs($user)->postJson("/mom/{$meeting->id}/retry-transcription")->assertOk();

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Satu'])]);

        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        Storage::disk('local')->assertMissing((string) $chunk->path);

        $meeting->refresh();

        $this->assertSame('Satu', $meeting->transcript);
        $this->assertSame('draft', $meeting->status);
    }

    public function test_superseding_run_removes_previous_artifacts(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $first = $this->planRun($meeting, 1);

        $chunk = TranscriptionChunk::where('run_id', $first->run_id)->firstOrFail();
        Storage::disk('local')->put((string) $chunk->path, 'seg-1');

        $this->mockSegmenter(1);

        (new TranscribeMeetingAudio($meeting->id))->handle();

        Storage::disk('local')->assertMissing((string) $chunk->path);
    }

    private function planRun(Meeting $meeting, int $chunkCount): TranscriptionRun
    {
        $this->mockSegmenter($chunkCount);

        return app(ChunkPlanner::class)->plan($meeting, (string) $meeting->audio_path);
    }

    private function mockSegmenter(int $chunkCount): void
    {
        $segmenter = Mockery::mock(AudioSegmenter::class);
        $segmenter->shouldReceive('segment')->andReturnUsing(
            function (string $input, string $outputDir) use ($chunkCount): array {
                @mkdir($outputDir, 0755, true);

                $files = [];

                for ($n = 1; $n <= $chunkCount; $n++) {
                    $path = $outputDir.DIRECTORY_SEPARATOR.'seg_'.sprintf('%03d', $n).'.mp3';
                    file_put_contents($path, 'seg-'.$n);
                    $files[] = $path;
                }

                return $files;
            },
        );

        $this->app->instance(AudioSegmenter::class, $segmenter);
    }

    private function meetingWithLargeAudio(User $user): Meeting
    {
        Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'markdown' => null,
            'audio_path' => 'uploads/meetings/besar.mp3',
            'status' => 'queued',
        ]);

        $path = Storage::disk('local')->path('uploads/meetings/besar.mp3');
        $handle = fopen($path, 'wb');
        ftruncate($handle, AudioTranscriber::INLINE_MAX_BYTES + 1);
        fclose($handle);

        return $meeting;
    }

    private function userWithAiConfig(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'provider_chat' => '9router',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        return $user;
    }
}
