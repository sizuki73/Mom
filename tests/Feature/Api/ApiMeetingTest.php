<?php

namespace Tests\Feature\Api;

use App\Jobs\ConvertMeetingAudio;
use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\User;
use App\Services\AudioConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiMeetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_isolated_per_user_and_admin_all(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $mine = Meeting::factory()->count(2)->for($userA)->create();
        Meeting::factory()->for($userB)->create();
        Meeting::factory()->for($admin)->create();

        Sanctum::actingAs($userA);

        $this->getJson('/api/v1/meetings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => ['items' => [['id', 'title', 'meeting_date', 'status', 'created_at']]],
            ]);

        $ids = collect($this->getJson('/api/v1/meetings')->json('data.items'))->pluck('id');

        $this->assertSame(
            $mine->pluck('id')->sort()->values()->all(),
            $ids->sort()->values()->all(),
        );

        $this->getJson('/api/v1/meetings?all=1')->assertNotFound();

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/meetings')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        $this->getJson('/api/v1/meetings?all=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(4, 'data.items');
    }

    public function test_status_returns_404_for_foreign_meeting(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $meeting = Meeting::factory()->for($owner)->create([
            'status' => 'done',
            'progress_note' => 'Selesai',
            'transcript' => 'Transkrip uji.',
            'markdown' => '# MINUTES OF MEETING',
        ]);

        $originalTitle = $meeting->title;

        $foreign = User::factory()->create();
        Sanctum::actingAs($foreign);

        $this->getJson("/api/v1/meetings/{$meeting->id}/status")->assertNotFound();
        $this->putJson("/api/v1/meetings/{$meeting->id}", ['title' => 'Diambil Alih'])->assertNotFound();
        $this->deleteJson("/api/v1/meetings/{$meeting->id}")->assertNotFound();
        $this->postJson("/api/v1/meetings/{$meeting->id}/generate")->assertNotFound();
        $this->postJson("/api/v1/meetings/{$meeting->id}/quick-summary", [])->assertNotFound();
        $this->postJson("/api/v1/meetings/{$meeting->id}/transcribe")->assertNotFound();

        $this->assertDatabaseHas('meetings', ['id' => $meeting->id, 'title' => $originalTitle]);

        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/meetings/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.progress_note', 'Selesai')
            ->assertJsonPath('data.transcript', 'Transkrip uji.')
            ->assertJsonPath('data.markdown', '# MINUTES OF MEETING')
            ->assertJsonStructure([
                'success',
                'message',
                'data' => ['status', 'progress_note', 'markdown', 'transcript', 'error_message'],
            ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/meetings/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonPath('data.status', 'done');

        $this->getJson('/api/v1/meetings/999999/status')->assertNotFound();
    }

    public function test_create_with_audio_then_generate_flow(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        Sanctum::actingAs($user);

        $response = $this->post('/api/v1/meetings', [
            'title' => 'Rapat Koordinasi Q3',
            'meeting_date' => '2026-10-05',
            'location' => 'Ruang Rapat 1',
            'agenda' => 'Evaluasi kinerja',
            'audio' => UploadedFile::fake()->create('rapat.mp3', 64),
            'auto_transcribe' => 'true',
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'data' => ['meeting_id'], 'message']);

        $meeting = Meeting::findOrFail($response->json('data.meeting_id'));

        $this->assertSame($user->id, $meeting->user_id);
        $this->assertSame('Rapat Koordinasi Q3', $meeting->title);
        $this->assertSame('2026-10-05', $meeting->meeting_date->toDateString());
        // Pipeline baru: audio dikonversi dulu.
        $this->assertSame('converting', $meeting->status);
        $this->assertNotNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_source_path);

        Queue::assertPushed(
            ConvertMeetingAudio::class,
            fn (ConvertMeetingAudio $job): bool => $job->meetingId === $meeting->id,
        );

        // Panggil generate endpoint - karena audio belum terkonversi, status converting.
        $this->post("/api/v1/meetings/{$meeting->id}/generate", [], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.meeting_id', $meeting->id);

        // Generate endpoint mengatur status converting karena audio_source_path masih ada.
        $this->assertSame('converting', $meeting->fresh()->status);

        // Mock AudioConverter agar konversi berhasil tanpa ffmpeg nyata.
        $this->mock(AudioConverter::class)
            ->shouldReceive('convert')
            ->once()
            ->andReturnUsing(function (string $in, string $out, ?callable $onProgress = null) use ($meeting) {
                if ($onProgress !== null) {
                    $onProgress(50);
                    $onProgress(100);
                }
                Storage::disk('local')->put('uploads/meetings/'.$meeting->id.'.mp3', 'MP3-converted');

                return $out;
            });

        // Job konversi sudah di-dispatch, job generate akan di-dispatch setelah konversi selesai.
        // Karena Queue::fake() mencegah eksekusi job, jalankan manual untuk memverifikasi rantai.
        (new ConvertMeetingAudio($meeting->id))->handle();

        $meeting->refresh();

        // Setelah konversi: status queued, GenerateMeetingMinutes di-dispatch.
        $this->assertSame('queued', $meeting->status);

        Queue::assertPushed(
            GenerateMeetingMinutes::class,
            fn (GenerateMeetingMinutes $job): bool => $job->meetingId === $meeting->id,
        );
        // TranscribeMeetingAudio TIDAK di-dispatch karena generate endpoint mengubah follow_up ke 'generate'.
    }

    public function test_generate_on_done_meeting_clears_previous_document(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'done',
            'progress_note' => 'Selesai',
            'markdown' => '# MINUTES OF MEETING (versi lama)',
            'pdf_path' => 'pdfs/mom-lama.pdf',
            'error_message' => null,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/v1/meetings/{$meeting->id}/generate")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.meeting_id', $meeting->id);

        $fresh = $meeting->fresh();

        $this->assertSame('queued', $fresh->status);
        $this->assertNull($fresh->markdown);
        $this->assertNull($fresh->pdf_path);
        $this->assertNull($fresh->error_message);

        Queue::assertPushed(
            GenerateMeetingMinutes::class,
            fn (GenerateMeetingMinutes $job): bool => $job->meetingId === $meeting->id,
        );
    }

    public function test_generate_on_failed_meeting_keeps_partial_markdown_for_continuation(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'failed',
            'progress_note' => 'Gagal',
            'markdown' => '# MINUTES OF MEETING (parsial)',
            'pdf_path' => null,
            'error_message' => 'Permintaan ke 9Router gagal (HTTP 500).',
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/v1/meetings/{$meeting->id}/generate")->assertOk();

        $fresh = $meeting->fresh();

        $this->assertSame('queued', $fresh->status);
        $this->assertSame('# MINUTES OF MEETING (parsial)', $fresh->markdown);
        $this->assertNull($fresh->error_message);

        Queue::assertPushed(GenerateMeetingMinutes::class, 1);
    }

    public function test_generate_pre_flights_meeting_owner_ai_config(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        AiSetting::forUser($owner);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        AiSetting::forUser($admin)->update([
            'api_key' => 'sk-admin-1234ABCD',
            'stt_api_key' => 'sk-admin-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $meeting = Meeting::factory()->for($owner)->create([
            'status' => 'done',
            'markdown' => '# MINUTES OF MEETING',
            'pdf_path' => 'pdfs/mom-antre.pdf',
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/meetings/{$meeting->id}/generate")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Pilih model di Pengaturan AI');

        Queue::assertNothingPushed();

        $fresh = $meeting->fresh();

        $this->assertSame('done', $fresh->status);
        $this->assertSame('# MINUTES OF MEETING', $fresh->markdown);
    }

    public function test_quick_summary_upstream_failure_stays_in_envelope(): void
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'done',
            'transcript' => 'Transkrip uji.',
        ]);

        Http::fake(['*/chat/completions' => Http::response('boom', 500)]);

        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/meetings/{$meeting->id}/quick-summary");

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null);

        $this->assertStringContainsString('HTTP 500', (string) $response->json('message'));
    }

    public function test_pdf_endpoint_returns_pdf_content_type(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();

        $meeting = Meeting::factory()->for($user)->create([
            'title' => 'Rapat Q3',
            'meeting_date' => '2026-10-21',
            'status' => 'done',
            'markdown' => '# MINUTES OF MEETING'."\n".'Isi notulen rapat Q3.',
        ]);

        Storage::disk('local')->put("pdfs/mom-{$meeting->id}.pdf", '%PDF-1.4 fake');
        $meeting->update(['pdf_path' => "pdfs/mom-{$meeting->id}.pdf"]);

        Sanctum::actingAs($user);

        $this->get("/api/v1/meetings/{$meeting->id}/pdf")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="Rapat Q3-21102026.pdf"');

        $this->get("/api/v1/meetings/{$meeting->id}/markdown")
            ->assertOk()
            ->assertHeader('content-type', 'text/markdown; charset=UTF-8')
            ->assertHeader('content-disposition', 'attachment; filename="Rapat Q3-21102026.md"')
            ->assertSee('# MINUTES OF MEETING', false);

        Sanctum::actingAs(User::factory()->create());

        $this->get("/api/v1/meetings/{$meeting->id}/pdf")->assertNotFound();
        $this->get("/api/v1/meetings/{$meeting->id}/markdown")->assertNotFound();
    }

    public function test_meeting_detail_payload_excludes_secrets(): void
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'base_url' => 'http://rahasia.internal/v1',
            'api_key' => 'sk-rahasia-9F8E7D6C',
        ]);

        $meeting = Meeting::factory()->for($user)->create([
            'title' => 'Rapat Rahasia',
            'transcript' => 'Transkrip rapat internal.',
            'markdown' => '# MINUTES OF MEETING',
        ]);

        Sanctum::actingAs($user);

        $detail = $this->getJson("/api/v1/meetings/{$meeting->id}");

        $detail->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $meeting->id)
            ->assertJsonPath('data.title', 'Rapat Rahasia')
            ->assertJsonPath('data.transcript', 'Transkrip rapat internal.');

        $detailContent = $detail->getContent();

        $this->assertStringNotContainsString('sk-rahasia-9F8E7D6C', $detailContent);
        $this->assertStringNotContainsString('http://rahasia.internal/v1', $detailContent);
        $this->assertStringNotContainsString('"api_key"', $detailContent);
        $this->assertStringNotContainsString('"base_url"', $detailContent);

        $settings = $this->getJson('/api/v1/settings');

        $settings->assertOk()
            ->assertJsonPath('data.has_key', true)
            ->assertJsonPath('data.api_key_masked', 'sk-…7D6C')
            ->assertJsonMissingPath('data.api_key');

        $settingsContent = $settings->getContent();

        $this->assertStringNotContainsString('sk-rahasia-9F8E7D6C', $settingsContent);
        $this->assertStringNotContainsString('"api_key"', $settingsContent);
    }
}
