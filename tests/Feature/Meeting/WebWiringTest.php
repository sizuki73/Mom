<?php

namespace Tests\Feature\Meeting;

use App\Jobs\ConvertMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kontrak endpoint yang dipakai `public/js/mom.js` (Task 11 wiring):
 * generate multipart, transcribe audio, quick-summary JSON, dan bentuk
 * payload polling status. Perilaku JS diverifikasi manual di Step 4.
 */
class WebWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_endpoint_returns_meeting_id_for_form_post(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->userWithAiConfig();

        $response = $this->actingAs($user)->post('/mom/generate', [
            'title' => 'Rapat Wiring',
            'meeting_date' => '2026-10-07',
            'location' => 'Zoom',
            'leader' => 'Andi',
            'notetaker' => 'Sari',
            'participants' => 'Andi, Sari, Budi',
            'agenda' => 'Agenda wiring Task 11',
            'start_time' => '09.00',
            'end_time' => '10.00',
            'duration' => '1 jam',
            'transcript' => 'Transkrip yang ditempel dari form.',
            'audio' => UploadedFile::fake()->create('rapat.mp3', 512),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['meeting_id']);

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        $this->assertSame($user->id, $meeting->user_id);
        $this->assertSame('Rapat Wiring', $meeting->title);
        // Pipeline baru: status converting setelah upload audio.
        $this->assertSame('converting', $meeting->status);
        $this->assertNotNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_source_path);

        Queue::assertPushed(
            ConvertMeetingAudio::class,
            fn (ConvertMeetingAudio $job): bool => $job->meetingId === $meeting->id,
        );
    }

    public function test_transcribe_endpoint_creates_draft_with_audio(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/mom/transcribe', [
            'audio' => UploadedFile::fake()->create('rapat.mp3', 256, 'audio/mpeg'),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['meeting_id']);

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        // Pipeline baru: status converting setelah upload audio.
        $this->assertSame('converting', $meeting->status);
        $this->assertNotNull($meeting->audio_source_path);
        Storage::disk('local')->assertExists($meeting->audio_source_path);

        Queue::assertPushed(
            ConvertMeetingAudio::class,
            fn (ConvertMeetingAudio $job): bool => $job->meetingId === $meeting->id,
        );
    }

    public function test_draft_endpoint_creates_draft_meeting_without_dispatching_jobs(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/mom/draft', [
            'title' => 'Rekam Live',
            'meeting_date' => '2026-10-07',
            'transcript' => 'Kalimat pertama hasil rekaman.',
        ]);

        $response->assertOk()->assertJsonStructure(['meeting_id']);

        $meeting = Meeting::findOrFail($response->json('meeting_id'));

        $this->assertSame($user->id, $meeting->user_id);
        $this->assertSame('draft', $meeting->status);
        $this->assertSame('Rekam Live', $meeting->title);
        $this->assertSame('Kalimat pertama hasil rekaman.', $meeting->transcript);

        Queue::assertNothingPushed();
    }

    public function test_draft_endpoint_requires_authentication(): void
    {
        $this->postJson('/mom/draft', ['transcript' => 'Halo'])
            ->assertUnauthorized();
    }

    public function test_meeting_save_endpoint_accepts_transcript_only_json(): void
    {
        $user = User::factory()->create();

        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'draft',
            'title' => 'Draf lama',
            'transcript' => null,
        ]);

        $this->actingAs($user)
            ->postJson("/mom/{$meeting->id}/save", ['transcript' => 'Hasil rekaman lanjutan.'])
            ->assertOk();

        $meeting->refresh();

        $this->assertSame('Hasil rekaman lanjutan.', $meeting->transcript);
        $this->assertSame('Draf lama', $meeting->title, 'Field lain tidak boleh ikut terhapus.');
    }

    public function test_quick_summary_endpoint_accepts_transcript_json(): void
    {
        $user = $this->userWithAiConfig();

        $sse = 'data: {"choices":[{"delta":{"content":"## Ringkasan\nHasil analisa cepat."}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        Http::fake(['*/chat/completions' => Http::response($sse)]);

        $response = $this->actingAs($user)->postJson('/mom/quick-summary', [
            'transcript' => 'Transkrip rapat untuk analisa cepat.',
        ]);

        $response->assertOk()->assertJsonStructure(['markdown']);

        $markdown = $response->json('markdown');

        $this->assertIsString($markdown);
        $this->assertStringContainsString('Ringkasan', $markdown);

        Http::assertSentCount(1);
    }

    public function test_status_endpoint_returns_polling_shape(): void
    {
        $user = User::factory()->create();

        $meeting = Meeting::factory()->for($user)->create([
            'status' => 'generating',
            'progress_note' => 'Menyusun MoM…',
            'markdown' => '## Ringkasan parsial',
            'transcript' => 'Isi transkrip rapat.',
            'error_message' => null,
        ]);

        $this->actingAs($user)
            ->getJson("/mom/{$meeting->id}/status")
            ->assertOk()
            ->assertJsonStructure([
                'status', 'progress_note', 'markdown', 'transcript', 'error_message',
            ])
            ->assertJsonPath('status', 'generating')
            ->assertJsonPath('markdown', '## Ringkasan parsial');
    }

    private function userWithAiConfig(): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ]);

        return $user;
    }
}
