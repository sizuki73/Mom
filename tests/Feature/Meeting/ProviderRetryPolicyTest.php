<?php

namespace Tests\Feature\Meeting;

use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProviderRetryPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_transient_http_error_is_retried_by_queue(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip sudah ada.',
            'markdown' => null,
            'status' => 'queued',
        ]);

        Http::fake(['*/chat/completions' => Http::response('boom', 503)]);

        $thrown = null;

        try {
            (new GenerateMeetingMinutes($meeting->id))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Error transient harus dilempar agar queue mencoba ulang.');
        $this->assertStringContainsString('HTTP 503', $thrown->getMessage());

        $meeting->refresh();

        $this->assertNotSame(
            'failed',
            $meeting->status,
            'Status tidak boleh langsung failed untuk error transient.',
        );
    }

    public function test_permanent_http_error_fails_meeting_without_retry(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => 'Transkrip sudah ada.',
            'markdown' => null,
            'status' => 'queued',
        ]);

        Http::fake(['*/chat/completions' => Http::response('Unauthorized', 401)]);

        (new GenerateMeetingMinutes($meeting->id))->handle();

        $meeting->refresh();

        $this->assertSame('failed', $meeting->status);
        $this->assertStringContainsString('HTTP 401', (string) $meeting->error_message);
    }

    public function test_rate_limited_stt_is_retried_not_failed(): void
    {
        Storage::fake('local');

        $user = $this->userWithAiConfig();

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'audio_path' => 'uploads/meetings/kecil.mp3',
            'status' => 'queued',
        ]);

        Storage::disk('local')->put('uploads/meetings/kecil.mp3', 'byte-audio');

        Http::fake(['*/audio/transcriptions' => Http::response('slow down', 429)]);

        $thrown = null;

        try {
            (new TranscribeMeetingAudio($meeting->id))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'HTTP 429 harus memicu retry, bukan gagal permanen.');
        $this->assertStringContainsString('HTTP 429', $thrown->getMessage());

        $meeting->refresh();

        $this->assertSame('transcribing', $meeting->status);
    }

    public function test_jobs_use_bounded_attempts_and_growing_backoff(): void
    {
        $transcribe = new TranscribeMeetingAudio(1);
        $generate = new GenerateMeetingMinutes(1);

        $this->assertSame(3, $transcribe->tries);
        $this->assertSame([10, 30, 60], $transcribe->backoff);
        $this->assertSame(3, $generate->tries);
        $this->assertSame([10, 30, 60], $generate->backoff);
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
