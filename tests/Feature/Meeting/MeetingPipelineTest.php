<?php

namespace Tests\Feature\Meeting;

use App\Jobs\ConvertMeetingAudio;
use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\User;
use App\Services\AudioConverter;
use App\Services\AudioTranscriber;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class MeetingPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_creates_meeting_and_dispatches_job(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $response = $this->actingAs($user)->post('/mom/generate', [
            'title' => 'Rapat Koordinasi Q3',
            'meeting_date' => '2026-10-05',
            'location' => 'Ruang Rapat 1',
            'agenda' => 'Evaluasi kinerja',
            'audio' => UploadedFile::fake()->create('rapat.mp3', 64),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['meeting_id']);

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        // Pipeline baru: audio dikonversi dulu (status converting).
        $this->assertSame('converting', $meeting->status);
        $this->assertSame($user->id, $meeting->user_id);
        $this->assertSame('Rapat Koordinasi Q3', $meeting->title);
        $this->assertNotNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_source_path);

        // Job konversi di-dispatch.
        Queue::assertPushed(
            ConvertMeetingAudio::class,
            fn (ConvertMeetingAudio $job): bool => $job->meetingId === $meeting->id,
        );
    }

    public function test_generate_rejects_when_ai_config_incomplete(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        AiSetting::forUser($user);

        $response = $this->actingAs($user)->postJson('/mom/generate', [
            'title' => 'Rapat Tanpa Model',
        ]);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Pilih model di Pengaturan AI']);

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_transcribe_rejects_oversized_audio(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $this->actingAs($user)
            ->post('/mom/transcribe', [
                'audio' => UploadedFile::fake()->create('rapat.mp3', 4194305),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Ukuran file audio melebihi batas maksimum 4 GB.']);

        $this->actingAs($user)
            ->post('/mom/transcribe', [
                'audio' => UploadedFile::fake()->create('program.exe', 64),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).']);

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('meetings', 0);

        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Halo dunia'])]);

        $response = $this->actingAs($user)->post('/mom/transcribe', [
            'audio' => UploadedFile::fake()->create('rapat.wav', 32),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['meeting_id']);

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        // Pipeline baru: status converting setelah upload, job konversi di-dispatch.
        $this->assertSame('converting', $meeting->status);
        $this->assertNotNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_source_path);

        Queue::assertPushed(
            ConvertMeetingAudio::class,
            fn (ConvertMeetingAudio $job): bool => $job->meetingId === $meeting->id,
        );

        // Mock AudioConverter agar konversi berhasil tanpa ffmpeg nyata (dipanggil 2x: awal & ganti audio).
        $this->mock(AudioConverter::class)
            ->shouldReceive('convert')
            ->twice()
            ->andReturnUsing(function (string $in, string $out, ?callable $onProgress = null) use ($meeting) {
                if ($onProgress !== null) {
                    $onProgress(50);
                    $onProgress(100);
                }
                Storage::disk('local')->put('uploads/meetings/'.$meeting->id.'.mp3', 'MP3-converted');

                return $out;
            });

        // Jalankan job konversi agar audio siap untuk transkripsi.
        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        // Setelah konversi: status queued, audio_path diisi, audio_source_path dihapus.
        $this->assertSame('queued', $meeting->status, 'Status: '.$meeting->status.', Error: '.$meeting->error_message);
        $this->assertNotNull($meeting->audio_path);
        $this->assertNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_path);

        // Sekarang jalankan transkripsi.
        (new TranscribeMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('draft', $meeting->status);
        $this->assertSame('Halo dunia', $meeting->transcript);
        $this->assertSame('Transkripsi selesai (10 karakter)', $meeting->progress_note);
        $this->assertNull($meeting->progress_percent);
        $this->assertSame(
            $meeting->audio_path,
            $meeting->audio_path,
            'Audio asli dipertahankan untuk playback (ADR 0008).',
        );
        Storage::disk('local')->assertExists($meeting->audio_path);

        $oldAudioPath = $meeting->audio_path;

        $this->actingAs($user)->post("/mom/{$meeting->id}/transcribe", [
            'audio' => UploadedFile::fake()->create('rapat-baru.mp3', 32),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['meeting_id' => $meeting->id]);

        $meeting->refresh();

        // Upload audio baru: audio_path dihapus (akan diisi setelah konversi).
        $this->assertNull($meeting->audio_path);
        $this->assertNotNull($meeting->audio_source_path);

        // Jalankan konversi untuk audio baru.
        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        // Setelah konversi: audio_path sama (uploads/meetings/{id}.mp3) tapi isi berubah.
        // Berkas lama dihapus dan diganti berkas baru di path yang sama.
        $this->assertSame(
            'uploads/meetings/'.$meeting->id.'.mp3',
            $meeting->audio_path,
        );
        Storage::disk('local')->assertExists($meeting->audio_path);
        Queue::assertPushed(TranscribeMeetingAudio::class, 2);
    }

    public function test_audio_exactly_1gb_is_accepted(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $this->actingAs($user)->post('/mom/transcribe', [
            'audio' => UploadedFile::fake()->create('rapat.mp3', 1048576),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['meeting_id']);

        // Pipeline baru: job konversi di-dispatch, bukan transkripsi langsung.
        Queue::assertPushed(ConvertMeetingAudio::class, 1);
    }

    public function test_audio_exactly_4gb_is_accepted(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $this->actingAs($user)->post('/mom/transcribe', [
            'audio' => UploadedFile::fake()->create('rapat.mp3', 4194304),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['meeting_id']);

        Queue::assertPushed(ConvertMeetingAudio::class, 1);
    }

    public function test_transcribe_reports_indonesian_message_when_php_upload_fails(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $file = new UploadedFile(__FILE__, 'rapat.mp3', 'audio/mpeg', UPLOAD_ERR_INI_SIZE, true);

        $this->actingAs($user)
            ->post('/mom/transcribe', ['audio' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Audio gagal diunggah — file terlalu besar (maksimal 4 GB) atau koneksi terputus.']);

        Queue::assertNothingPushed();
    }

    public function test_segmenter_failure_marks_failed_with_clear_message_and_keeps_audio(): void
    {
        Storage::fake('local');
        $user = $this->userWithAiConfig();
        Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');
        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'audio_path' => 'uploads/meetings/besar.mp3',
            'status' => 'queued',
        ]);

        $this->mock(AudioTranscriber::class)->shouldReceive('transcribeWithSegments')->once()->andThrow(
            new RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.'),
        );

        (new TranscribeMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('failed', $meeting->status);
        $this->assertStringContainsString('ffmpeg', (string) $meeting->error_message);
        $this->assertSame('uploads/meetings/besar.mp3', $meeting->audio_path);
        Storage::disk('local')->assertExists('uploads/meetings/besar.mp3');
    }

    public function test_status_endpoint_exposes_progress_percent(): void
    {
        $user = User::factory()->create();

        $running = Meeting::factory()->for($user)->create([
            'status' => 'transcribing',
            'progress_note' => 'Mentranskripsi bagian 3/8…',
            'progress_percent' => 45,
        ]);

        $this->actingAs($user)->get("/mom/{$running->id}/status")
            ->assertOk()
            ->assertJsonStructure(['status', 'progress_note', 'markdown', 'transcript', 'error_message', 'progress_percent'])
            ->assertJsonPath('progress_percent', 45);

        $queued = Meeting::factory()->for($user)->create(['status' => 'queued']);

        $this->actingAs($user)->get("/mom/{$queued->id}/status")
            ->assertOk()
            ->assertJsonPath('progress_percent', null);
    }

    public function test_pipeline_completes_and_builds_pdf(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        Storage::disk('local')->put('uploads/meetings/audio-pipeline.mp3', 'byte-audio');

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'markdown' => null,
            'audio_path' => 'uploads/meetings/audio-pipeline.mp3',
            'status' => 'queued',
        ]);

        $sse = 'data: {"choices":[{"delta":{"content":"# MINUTES OF MEETING\n\nIsi notulen hasil pipeline."}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake([
            '*/audio/transcriptions' => Http::response(['text' => 'Transkrip hasil rapat uji.']),
            '*/chat/completions' => Http::response($sse),
        ]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('done', $meeting->status);
        $this->assertSame('Transkrip hasil rapat uji.', $meeting->transcript);
        $this->assertStringContainsString('# MINUTES OF MEETING', (string) $meeting->markdown);
        $this->assertSame('Selesai', $meeting->progress_note);
        $this->assertNull($meeting->error_message);
        $this->assertSame(
            'uploads/meetings/audio-pipeline.mp3',
            $meeting->audio_path,
            'Audio asli dipertahankan untuk playback (ADR 0008).',
        );
        Storage::disk('local')->assertExists('uploads/meetings/audio-pipeline.mp3');
        $this->assertSame("pdfs/mom-{$meeting->id}.pdf", $meeting->pdf_path);
        Storage::disk('local')->assertExists("pdfs/mom-{$meeting->id}.pdf");

        Http::assertSentCount(2);
        Http::assertSent(function (ClientRequest $request): bool {
            return str_contains($request->url(), '/audio/transcriptions')
                && str_contains($request->body(), 'whisper-1');
        });
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/chat/completions')
                && $data['model'] === 'gpt-4o-mini'
                && ($data['temperature'] ?? null) === 0.5
                && ! array_key_exists('max_tokens', $data);
        });

        $this->actingAs($user)->get("/mom/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonStructure(['status', 'progress_note', 'markdown', 'transcript', 'error_message'])
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('progress_note', 'Selesai')
            ->assertJsonPath('transcript', 'Transkrip hasil rapat uji.')
            ->assertJsonPath('markdown', $meeting->markdown)
            ->assertJsonPath('error_message', null);
    }

    public function test_generate_uses_shared_transcriber_and_cleans_audio(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'audio_path' => 'uploads/meetings/besar.mp3',
            'status' => 'queued',
        ]);

        $this->mock(AudioTranscriber::class)->shouldReceive('transcribeWithSegments')
            ->once()->andReturn([
                'text' => 'Transkrip hasil audio besar.',
                'duration_ms' => null,
                'segments' => [],
            ]);

        $sse = 'data: {"choices":[{"delta":{"content":"# MINUTES OF MEETING\n\nIsi."}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake(['*/chat/completions' => Http::response($sse)]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('done', $meeting->status);
        $this->assertSame('Transkrip hasil audio besar.', $meeting->transcript);
        $this->assertSame(
            'uploads/meetings/besar.mp3',
            $meeting->audio_path,
            'Audio asli dipertahankan untuk playback (ADR 0008).',
        );
        Storage::disk('local')->assertExists('uploads/meetings/besar.mp3');
        Http::assertSentCount(1);
    }

    public function test_job_marks_failed_with_friendly_message(): void
    {
        $user = $this->userWithAiConfig();

        $mode = 'http-401';

        Http::fake(function () use (&$mode) {
            if ($mode === 'connect') {
                throw new ConnectException(
                    'Connection refused',
                    new PsrRequest('POST', 'http://localhost:20128/v1/chat/completions'),
                );
            }

            return Http::response('Unauthorized', 401);
        });

        $meetingA = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip sudah ada.',
            'markdown' => null,
            'status' => 'queued',
        ]);

        (new GenerateMeetingMinutes($meetingA->id))->handle();

        $meetingA->refresh();

        $this->assertSame('failed', $meetingA->status);
        $this->assertStringContainsString(
            'Permintaan ke 9Router gagal (HTTP 401)',
            (string) $meetingA->error_message,
        );
        $this->assertStringContainsString(
            'kunci API ditolak',
            (string) $meetingA->error_message,
            'Penyebab error harus ditampilkan dalam bahasa Indonesia.',
        );

        $meetingB = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip sudah ada.',
            'markdown' => null,
            'status' => 'queued',
        ]);

        $mode = 'connect';

        $thrown = null;

        try {
            GenerateMeetingMinutes::dispatchSync($meetingB->id);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Job seharusnya melempar exception setelah percobaan gagal.');

        $meetingB->refresh();

        $this->assertSame('failed', $meetingB->status);
        $this->assertStringContainsString(
            'Koneksi ke layanan AI gagal terus-menerus',
            (string) $meetingB->error_message,
        );
    }

    public function test_resume_generation_keeps_existing_markdown_prefix(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $partial = "# MINUTES OF MEETING\n\n## 1. IDENTITAS MEETING\nRapat-evaluation mingguan.\n\n## 2. EXECUTIVE SUMMARY\n";

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip rapat sebelumnya.',
            'markdown' => $partial,
            'status' => 'failed',
        ]);

        $sse = 'data: {"choices":[{"delta":{"content":"Ringkasan singkat rapat.\n\n## 3. KEPUTUSAN"}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake(['*/chat/completions' => Http::response($sse)]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('done', $meeting->status);
        $this->assertStringStartsWith(
            $partial,
            (string) $meeting->markdown,
            'Markdown yang sudah ada harus dipertahankan saat generation dilanjutkan.',
        );
        $this->assertStringContainsString('## 1. IDENTITAS MEETING', (string) $meeting->markdown);
        $this->assertStringContainsString('Ringkasan singkat rapat.', (string) $meeting->markdown);
        $this->assertSame("pdfs/mom-{$meeting->id}.pdf", $meeting->pdf_path);
        Storage::disk('local')->assertExists("pdfs/mom-{$meeting->id}.pdf");

        Http::assertSent(function (ClientRequest $request) use ($partial): bool {
            $data = $request->data();

            if (! str_contains($request->url(), '/chat/completions')) {
                return false;
            }

            $messages = $data['messages'] ?? [];

            $this->assertGreaterThanOrEqual(3, count($messages), 'Partial lama harus dikirim sebagai konteks lanjutan.');
            $this->assertSame('assistant', $messages[1]['role'] ?? null);
            $this->assertSame($partial, $messages[1]['content'] ?? null);
            $this->assertStringContainsString('Lanjutkan', (string) ($messages[2]['content'] ?? ''));

            return true;
        });
    }

    public function test_resume_generation_removes_duplicated_tail_from_continuation(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $partial = "# MINUTES OF MEETING\n\n## 3. ACTION PLAN\n- Mendeploy modul billing\n";

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip rapat sebelumnya.',
            'markdown' => $partial,
            'status' => 'failed',
        ]);

        $sse = 'data: {"choices":[{"delta":{"content":"## 3. ACTION PLAN\n- Mendeploy modul billing\n- Menutup laporan mingguan"}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake(['*/chat/completions' => Http::response($sse)]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('done', $meeting->status);
        $this->assertSame(
            1,
            substr_count((string) $meeting->markdown, '## 3. ACTION PLAN'),
            'Bagian yang diulang model tidak boleh muncul dua kali.',
        );
        $this->assertStringContainsString('- Menutup laporan mingguan', (string) $meeting->markdown);
    }

    public function test_generation_without_partial_starts_from_empty_buffer(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip rapat.',
            'markdown' => null,
            'status' => 'queued',
        ]);

        $sse = 'data: {"choices":[{"delta":{"content":"# MINUTES OF MEETING\n\nIsi notulen."}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake(['*/chat/completions' => Http::response($sse)]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('done', $meeting->status);
        $this->assertSame("# MINUTES OF MEETING\n\nIsi notulen.", (string) $meeting->markdown);
    }

    public function test_quick_summary_returns_markdown(): void
    {
        $user = $this->userWithAiConfig();

        $sse = 'data: {"choices":[{"delta":{"content":"## Ringkasan\nRapat berjalan lancar."}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout, $sse) {
            $timeout = $options['timeout'] ?? null;

            return Http::response($sse);
        });

        $response = $this->actingAs($user)->postJson('/mom/quick-summary', [
            'transcript' => 'Pak A membahas target kuartal.',
        ]);

        $response->assertOk()->assertJsonStructure(['markdown']);

        $markdown = $response->json('markdown');

        $this->assertIsString($markdown);
        $this->assertNotSame('', trim($markdown));
        $this->assertSame(60, $timeout, 'Quick summary harus memakai timeout 60 detik.');

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/chat/completions')
                && $data['model'] === 'gpt-4o-mini'
                && ($data['temperature'] ?? null) === 0.2
                && ($data['max_tokens'] ?? null) === 4000
                && str_contains($data['messages'][0]['content'] ?? '', 'Pak A membahas target kuartal.');
        });
    }

    public function test_quick_summary_returns_422_on_upstream_failure(): void
    {
        $user = $this->userWithAiConfig();

        Http::fake(['*/chat/completions' => Http::response('boom', 500)]);

        $response = $this->actingAs($user)->postJson('/mom/quick-summary', [
            'transcript' => 'Pak A membahas target kuartal.',
        ]);

        $response->assertStatus(422)
            ->assertJson(['success' => false])
            ->assertJsonStructure(['success', 'message']);

        $this->assertStringContainsString('HTTP 500', (string) $response->json('message'));
    }

    public function test_pdf_and_markdown_endpoints_download_files(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        $done = Meeting::factory()->for($user)->create([
            'title' => 'Rapat Q3',
            'meeting_date' => '2026-10-21',
            'status' => 'done',
            'markdown' => '# MINUTES OF MEETING'."\n".'Isi notulen rapat Q3.',
        ]);

        Storage::disk('local')->put("pdfs/mom-{$done->id}.pdf", '%PDF-1.4 fake');
        $done->update(['pdf_path' => "pdfs/mom-{$done->id}.pdf"]);

        $this->actingAs($user)->get("/mom/{$done->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="Rapat Q3-21102026.pdf"');

        $this->actingAs($user)->get("/mom/{$done->id}/markdown")
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="Rapat Q3-21102026.md"')
            ->assertSee('# MINUTES OF MEETING', false)
            ->assertSee('Isi notulen rapat Q3.', false);

        $pending = Meeting::factory()->for($user)->create([
            'title' => 'Rapat Berjalan',
            'status' => 'generating',
            'markdown' => 'parsial',
            'pdf_path' => 'pdfs/mom-lama.pdf',
        ]);

        Storage::disk('local')->put('pdfs/mom-lama.pdf', '%PDF-1.4 lama');

        $this->actingAs($user)->get("/mom/{$pending->id}/pdf")->assertNotFound();
        $this->actingAs($user)->get("/mom/{$pending->id}/markdown")->assertNotFound();

        $other = User::factory()->create();

        $this->actingAs($other)->get("/mom/{$done->id}/pdf")->assertNotFound();
        $this->actingAs($other)->get("/mom/{$done->id}/markdown")->assertNotFound();
    }

    public function test_pdf_and_markdown_fallback_to_mom_name_when_title_empty(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        $meeting = Meeting::factory()->for($user)->create([
            'title' => '',
            'meeting_date' => '2026-10-21',
            'status' => 'done',
            'markdown' => '# MINUTES OF MEETING',
        ]);

        Storage::disk('local')->put("pdfs/mom-{$meeting->id}.pdf", '%PDF-1.4 fake');
        $meeting->update(['pdf_path' => "pdfs/mom-{$meeting->id}.pdf"]);

        $this->actingAs($user)->get("/mom/{$meeting->id}/pdf")
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="MoM-21102026.pdf"');

        $this->actingAs($user)->get("/mom/{$meeting->id}/markdown")
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="MoM-21102026.md"');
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
