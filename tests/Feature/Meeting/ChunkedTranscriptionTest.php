<?php

namespace Tests\Feature\Meeting;

use App\Jobs\FinalizeMeetingTranscript;
use App\Jobs\GenerateMeetingMinutes;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ChunkedTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_audio_is_planned_into_chunks_and_dispatched(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);

        $this->mockSegmenter(3);

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $run = TranscriptionRun::where('meeting_id', $meeting->id)->firstOrFail();

        $this->assertSame(TranscriptionRun::STATUS_PROCESSING, $run->status);
        $this->assertSame(3, $run->total_chunks);
        $this->assertSame(0, $run->completed_chunks);
        $this->assertSame(TranscriptionRun::FOLLOW_UP_NONE, $run->follow_up);

        $chunks = TranscriptionChunk::where('run_id', $run->run_id)->orderBy('chunk_index')->get();

        $this->assertCount(3, $chunks);
        $this->assertSame([1, 2, 3], $chunks->pluck('chunk_index')->all());
        $this->assertSame(
            [TranscriptionChunk::STATUS_PENDING, TranscriptionChunk::STATUS_PENDING, TranscriptionChunk::STATUS_PENDING],
            $chunks->pluck('status')->all(),
        );

        foreach ($chunks as $chunk) {
            $this->assertStringStartsWith('chunks/'.$run->run_id.'/', (string) $chunk->path);
        }

        Queue::assertPushed(TranscribeMeetingChunk::class, 3);

        $meeting->refresh();

        $this->assertSame('transcribing', $meeting->status);
        $this->assertNull($meeting->transcript, 'Transcript belum boleh ditulis sebelum finalizer.');
    }

    public function test_chunk_claim_is_atomic_and_second_worker_skips(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response(['text' => 'Teks chunk']);
        });

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();

        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        $chunk->refresh();

        $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status, 'error: '.(string) $chunk->error_message);
        $this->assertSame('Teks chunk', $chunk->transcript);
        $this->assertSame(1, $chunk->attempts);
        $this->assertSame(1, $calls, 'Chunk hanya boleh diproses satu kali.');

        // Worker kedua menerima chunk yang sama: tidak boleh STT lagi.
        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        $chunk->refresh();

        $this->assertSame('Teks chunk', $chunk->transcript);
        $this->assertSame(1, $chunk->attempts);
        $this->assertSame(1, $calls, 'Chunk sukses tidak boleh diproses ulang.');
    }

    public function test_successful_chunks_are_not_reprocessed_after_retry(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 3);

        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response(['text' => 'Bagian '.$calls]);
        });

        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        // Simulasi worker mati: chunk 2 dan 3 dikembalikan ke pending.
        TranscriptionChunk::where('run_id', $run->run_id)
            ->whereIn('chunk_index', [2, 3])
            ->update(['status' => TranscriptionChunk::STATUS_PENDING]);

        (new TranscribeMeetingChunk($run->run_id, 2))->handle();
        (new TranscribeMeetingChunk($run->run_id, 3))->handle();

        $chunkOne = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();
        $chunkTwo = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->firstOrFail();

        $this->assertSame('Bagian 1', $chunkOne->transcript, 'Chunk yang sudah sukses tidak boleh ditulis ulang.');
        $this->assertSame('Bagian 2', $chunkTwo->transcript);
        $this->assertSame(1, $chunkOne->attempts);
        $this->assertSame(3, $calls, 'Tiga chunk diproses tepat satu kali each; tidak ada pemrosesan ulang.');
    }

    public function test_finalizer_merges_chunks_in_index_order_once(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 3);

        foreach ([1 => 'Satu', 2 => 'Dua', 3 => 'Tiga'] as $index => $text) {
            TranscriptionChunk::where('run_id', $run->run_id)
                ->where('chunk_index', $index)
                ->update([
                    'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                    'transcript' => $text,
                ]);
        }

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();
        $run->refresh();

        $this->assertSame("Satu\nDua\nTiga", $meeting->transcript);
        $this->assertSame('draft', $meeting->status);
        $this->assertSame(TranscriptionRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame(
            'uploads/meetings/besar.mp3',
            $meeting->audio_path,
            'Audio asli dipertahankan untuk playback (ADR 0008).',
        );

        // Finalizer kedua tidak boleh menulis transcript lagi.
        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertSame("Satu\nDua\nTiga", $meeting->transcript);
    }

    public function test_finalizer_waits_for_incomplete_chunks(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        TranscriptionChunk::where('run_id', $run->run_id)
            ->where('chunk_index', 1)
            ->update([
                'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                'transcript' => 'Satu',
            ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertNull($meeting->transcript, 'Transcript tidak boleh ditulis sebelum semua chunk selesai.');
        $this->assertNotSame(TranscriptionRun::STATUS_SUCCEEDED, $run->refresh()->status);
    }

    public function test_failed_chunk_marks_run_and_meeting_failed(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        TranscriptionChunk::where('run_id', $run->run_id)
            ->where('chunk_index', 1)
            ->update([
                'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                'transcript' => 'Satu',
            ]);

        TranscriptionChunk::where('run_id', $run->run_id)
            ->where('chunk_index', 2)
            ->update([
                'status' => TranscriptionChunk::STATUS_FAILED,
                'error_message' => 'Kunci API ditolak.',
            ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();
        $run->refresh();

        $this->assertSame('failed', $meeting->status);
        $this->assertStringContainsString('Kunci API ditolak', (string) $meeting->error_message);
        $this->assertSame(TranscriptionRun::STATUS_FAILED, $run->status);
        $this->assertNull($meeting->transcript);
    }

    public function test_new_audio_supersedes_previous_run(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);

        $first = $this->planRun($meeting, 2);

        $this->mockSegmenter(2);

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $first->refresh();

        $this->assertSame(TranscriptionRun::STATUS_SUPERSEDED, $first->status);

        $active = TranscriptionRun::where('meeting_id', $meeting->id)
            ->where('status', TranscriptionRun::STATUS_PROCESSING)
            ->firstOrFail();

        $this->assertNotSame($first->run_id, $active->run_id);
    }

    public function test_inline_audio_also_supersedes_previous_run(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);

        $first = $this->planRun($meeting, 2);

        // Audio baru memakai jalur inline.
        Storage::disk('local')->put('uploads/meetings/kecil.mp3', 'byte-audio');
        $meeting->update(['audio_path' => 'uploads/meetings/kecil.mp3']);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Transkrip baru'])]);

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $first->refresh();

        $this->assertSame(
            TranscriptionRun::STATUS_SUPERSEDED,
            $first->status,
            'Run lama harus berhenti meski pemrosesan baru memakai jalur inline.',
        );
    }

    public function test_superseded_run_cannot_write_transcript(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)
            ->where('chunk_index', 1)
            ->update([
                'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                'transcript' => 'Lama',
            ]);

        $run->update(['status' => TranscriptionRun::STATUS_SUPERSEDED]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertNull($meeting->transcript, 'Run superseded tidak boleh menulis transcript.');
    }

    public function test_chunk_job_ignores_superseded_run(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        $run->update(['status' => TranscriptionRun::STATUS_SUPERSEDED]);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Tidak boleh diproses'])]);

        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_PENDING, $chunk->status);
        Http::assertSentCount(0);
    }

    public function test_transient_chunk_error_releases_claim_and_is_retried(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        Http::fake(['*/audio/transcriptions' => Http::response('slow down', 429)]);

        $thrown = null;

        try {
            (new TranscribeMeetingChunk($run->run_id, 1))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Error transient harus dilempar agar queue mencoba ulang.');

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_PENDING, $chunk->status);
        $this->assertNull($chunk->claimed_at, 'Klaim harus dilepas agar chunk dapat dicoba ulang.');
        $this->assertSame(1, $chunk->attempts);
    }

    public function test_permanent_chunk_error_marks_chunk_failed(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        Http::fake(['*/audio/transcriptions' => Http::response('Unauthorized', 401)]);

        (new TranscribeMeetingChunk($run->run_id, 1))->handle();

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_FAILED, $chunk->status);
        $this->assertStringContainsString('HTTP 401', (string) $chunk->error_message);
    }

    public function test_persist_failure_releases_chunk_claim(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Teks'])]);

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();

        // Penyimpanan hasil chunk ke database gagal (trigger SQLite).
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER chunk_persist_boom BEFORE UPDATE ON meeting_transcription_chunks
            WHEN NEW.status = 'succeeded'
            BEGIN
                SELECT RAISE(FAIL, 'koneksi database terputus');
            END
            SQL);

        try {
            $thrown = null;

            try {
                (new TranscribeMeetingChunk($run->run_id, 1))->handle();
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'Kegagalan persist harus dilempar agar job diulang.');

            $chunk->refresh();

            $this->assertNotSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status);
            $this->assertSame(
                TranscriptionChunk::STATUS_PENDING,
                $chunk->status,
                'Klaim harus dilepas agar chunk dapat dicoba ulang.',
            );
            $this->assertNull($chunk->transcript);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS chunk_persist_boom');
        }
    }

    public function test_late_chunk_progress_does_not_downgrade_finished_meeting(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 2);

        // Finalizer sudah selesai menulis transcript dan status terminal.
        Meeting::whereKey($meeting->id)->update([
            'status' => 'draft',
            'transcript' => 'Satu',
        ]);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Dua'])]);

        // Chunk yang terlambat selesai lalu menulis progres susulan.
        (new TranscribeMeetingChunk($run->run_id, 2))->handle();

        $meeting->refresh();

        $this->assertSame(
            'draft',
            $meeting->status,
            'Progres chunk yang terlambat tidak boleh menurunkan status terminal meeting.',
        );
    }

    public function test_chunk_artifacts_are_removed_after_finalization(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->firstOrFail();

        Storage::disk('local')->put((string) $chunk->path, 'seg-1');

        TranscriptionChunk::where('id', $chunk->id)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Satu',
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        Storage::disk('local')->assertMissing('chunks/'.$run->run_id.'/seg_001.mp3');
    }

    public function test_chunked_generate_dispatches_generation_after_finalization(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);

        $this->mockSegmenter(1);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $run = TranscriptionRun::where('meeting_id', $meeting->id)->firstOrFail();

        $this->assertSame(TranscriptionRun::FOLLOW_UP_GENERATE, $run->follow_up);
        $this->assertSame(TranscriptionRun::STATUS_PROCESSING, $run->status);

        $meeting->refresh();

        $this->assertSame('transcribing', $meeting->status);
        $this->assertNull($meeting->transcript, 'Generasi belum jalan sebelum transkripsi selesai.');

        Queue::assertPushed(TranscribeMeetingChunk::class, 1);

        // Semua chunk selesai → finalizer menjadwalkan ulang job generate.
        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Transkrip hasil rapat.',
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertSame('Transkrip hasil rapat.', $meeting->transcript);
        $this->assertSame('draft', $meeting->status);

        Queue::assertPushed(GenerateMeetingMinutes::class, 1);
    }

    public function test_inline_audio_keeps_single_request_path(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        Storage::disk('local')->put('uploads/meetings/kecil.mp3', 'byte-audio');

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'audio_path' => 'uploads/meetings/kecil.mp3',
            'status' => 'queued',
        ]);

        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls++;

            return Http::response(['text' => 'Transkrip singkat']);
        });

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('Transkrip singkat', $meeting->transcript);
        $this->assertSame('draft', $meeting->status);
        $this->assertSame(1, $calls);
        $this->assertSame(
            'uploads/meetings/kecil.mp3',
            $meeting->audio_path,
            'Audio asli dipertahankan untuk playback (ADR 0008).',
        );
        $this->assertDatabaseCount('meeting_transcription_runs', 0);
        $this->assertDatabaseCount('meeting_transcription_chunks', 0);
    }

    public function test_recovery_returns_stale_chunk_to_pending(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_PROCESSING,
            'claimed_at' => now()->subHours(3),
        ]);

        $this->artisan('mom:recover-transcriptions', ['--stale-minutes' => 60])->assertSuccessful();

        $chunk = TranscriptionChunk::where('run_id', $run->run_id)->firstOrFail();

        $this->assertSame(TranscriptionChunk::STATUS_PENDING, $chunk->status);
        $this->assertNull($chunk->claimed_at);

        Queue::assertPushed(TranscribeMeetingChunk::class, 1);
    }

    public function test_recovery_finalizes_run_whose_chunks_are_done(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();
        $meeting = $this->meetingWithLargeAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Satu',
        ]);

        $this->artisan('mom:recover-transcriptions')->assertSuccessful();

        Queue::assertPushed(FinalizeMeetingTranscript::class, 1);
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

        // Dipaksa besar agar jalur chunked dipilih.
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
