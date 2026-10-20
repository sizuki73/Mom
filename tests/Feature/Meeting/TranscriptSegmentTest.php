<?php

namespace Tests\Feature\Meeting;

use App\Jobs\FinalizeMeetingTranscript;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Services\AudioSegmenter;
use App\Services\ChunkPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class TranscriptSegmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_verbose_json_segments_are_stored_with_global_offsets(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);
        $run = $this->planRun($meeting, 2);

        // Chunk 1: segmen relatif terhadap awal chunk.
        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 1)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => "Satu.\nDua.",
            'duration_ms' => 600000,
            'segments' => json_encode([
                ['start_ms' => 0, 'end_ms' => 3000, 'text' => 'Satu.', 'speaker' => 'Pembicara 1'],
                ['start_ms' => 3000, 'end_ms' => 6000, 'text' => 'Dua.', 'speaker' => null],
            ]),
        ]);

        // Chunk 2: offset 600000 ms dari chunk sebelumnya.
        TranscriptionChunk::where('run_id', $run->run_id)->where('chunk_index', 2)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Tiga.',
            'duration_ms' => 600000,
            'segments' => json_encode([
                ['start_ms' => 0, 'end_ms' => 2500, 'text' => 'Tiga.', 'speaker' => null],
            ]),
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $segments = TranscriptSegment::where('meeting_id', $meeting->id)->orderBy('seq')->get();

        $this->assertCount(3, $segments);
        $this->assertSame([1, 2, 3], $segments->pluck('seq')->all());

        $this->assertSame(0, $segments[0]->start_ms);
        $this->assertSame(3000, $segments[0]->end_ms);
        $this->assertSame('Satu.', $segments[0]->text);
        $this->assertSame('Pembicara 1', $segments[0]->speaker);

        $this->assertSame(3000, $segments[1]->start_ms);
        $this->assertSame(6000, $segments[1]->end_ms);

        // Chunk kedua digeser 600000 ms.
        $this->assertSame(600000, $segments[2]->start_ms);
        $this->assertSame(602500, $segments[2]->end_ms);
        $this->assertSame('Tiga.', $segments[2]->text);

        $meeting->refresh();

        $this->assertSame("Satu.\nDua.\nTiga.", $meeting->transcript);
    }

    public function test_transcript_without_segments_stays_usable(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);
        $run = $this->planRun($meeting, 1);

        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Transkrip polos tanpa waktu.',
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertSame('Transkrip polos tanpa waktu.', $meeting->transcript);
        $this->assertDatabaseCount('meeting_transcript_segments', 0);
    }

    public function test_transcript_keeps_provider_text_not_segment_merge(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);
        $run = $this->planRun($meeting, 1);

        // Teks provider memakai spasi; segmen provider memotong per kalimat.
        TranscriptionChunk::where('run_id', $run->run_id)->update([
            'status' => TranscriptionChunk::STATUS_SUCCEEDED,
            'transcript' => 'Selamat pagi. Mari kita mulai rapat.',
            'segments' => json_encode([
                ['start_ms' => 0, 'end_ms' => 1000, 'text' => 'Selamat pagi.', 'speaker' => null],
                ['start_ms' => 1000, 'end_ms' => 2000, 'text' => 'Mari kita mulai rapat.', 'speaker' => null],
            ]),
        ]);

        (new FinalizeMeetingTranscript($run->run_id))->handle();

        $meeting->refresh();

        $this->assertSame(
            'Selamat pagi. Mari kita mulai rapat.',
            $meeting->transcript,
            'Transcript harus memakai teks provider apa adanya, bukan gabungan ulang teks segmen.',
        );

        $this->assertDatabaseCount('meeting_transcript_segments', 2);
    }

    public function test_audio_is_retained_after_transcription(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Teks'])]);

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('uploads/meetings/besar.mp3', $meeting->audio_path);
        Storage::disk('local')->assertExists('uploads/meetings/besar.mp3');
    }

    public function test_audio_endpoint_serves_file_to_owner(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        $response = $this->actingAs($user)->get("/mom/{$meeting->id}/audio");

        $response->assertOk();
        $this->assertStringContainsString('audio/mpeg', (string) $response->headers->get('content-type'));
    }

    public function test_audio_endpoint_is_hidden_from_other_users(): void
    {
        Storage::fake('local');

        $owner = $this->user();
        $other = User::factory()->create();
        $meeting = $this->meetingWithAudio($owner);

        $this->actingAs($other)->get("/mom/{$meeting->id}/audio")->assertNotFound();
    }

    public function test_audio_endpoint_404_without_file(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = Meeting::factory()->for($user)->create(['audio_path' => null]);

        $this->actingAs($user)->get("/mom/{$meeting->id}/audio")->assertNotFound();
    }

    public function test_segments_endpoint_returns_segments_and_audio_url(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        TranscriptSegment::create([
            'meeting_id' => $meeting->id,
            'run_id' => null,
            'seq' => 1,
            'start_ms' => 0,
            'end_ms' => 1200,
            'text' => 'Selamat pagi.',
            'speaker' => 'Pembicara 1',
        ]);

        $response = $this->actingAs($user)->get("/mom/{$meeting->id}/segments");

        $response->assertOk()
            ->assertJsonPath('data.segments.0.text', 'Selamat pagi.')
            ->assertJsonPath('data.segments.0.start_ms', 0)
            ->assertJsonPath('data.segments.0.speaker', 'Pembicara 1');

        $this->assertStringContainsString(
            "/mom/{$meeting->id}/audio",
            (string) $response->json('data.audio_url'),
        );
    }

    public function test_segments_endpoint_404_without_segments(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        $this->actingAs($user)->get("/mom/{$meeting->id}/segments")->assertNotFound();
    }

    public function test_api_segments_endpoint_matches_web(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        TranscriptSegment::create([
            'meeting_id' => $meeting->id,
            'run_id' => null,
            'seq' => 1,
            'start_ms' => 0,
            'end_ms' => 900,
            'text' => 'Halo.',
            'speaker' => null,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/meetings/{$meeting->id}/segments")
            ->assertOk()
            ->assertJsonPath('data.segments.0.text', 'Halo.');
    }

    public function test_deleting_meeting_removes_audio_file(): void
    {
        Storage::fake('local');

        $user = $this->user();
        $meeting = $this->meetingWithAudio($user);

        $this->actingAs($user)->deleteJson("/mom/{$meeting->id}")->assertOk();

        Storage::disk('local')->assertMissing('uploads/meetings/besar.mp3');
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

    private function meetingWithAudio(User $user): Meeting
    {
        Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');

        return Meeting::factory()->for($user)->create([
            'transcript' => null,
            'markdown' => null,
            'audio_path' => 'uploads/meetings/besar.mp3',
            'status' => 'queued',
        ]);
    }

    private function planRun(Meeting $meeting, int $chunkCount): TranscriptionRun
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

        return app(ChunkPlanner::class)->plan($meeting, (string) $meeting->audio_path);
    }
}
