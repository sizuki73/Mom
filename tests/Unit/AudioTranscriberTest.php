<?php

namespace Tests\Unit;

use App\Exceptions\NineRouterException;
use App\Models\AiSetting;
use App\Models\User;
use App\Services\AudioTranscriber;
use App\Services\NineRouterClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AudioTranscriberTest extends TestCase
{
    use RefreshDatabase;

    public function test_inline_threshold_is_24_mib(): void
    {
        $this->assertSame(24 * 1024 * 1024, AudioTranscriber::INLINE_MAX_BYTES);
    }

    public function test_single_file_is_transcribed_in_one_request(): void
    {
        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Halo dunia'])]);

        $user = $this->userWithSettings();

        $text = (new AudioTranscriber)->transcribe(
            NineRouterClient::forUser($user),
            $this->audioFile(),
            AiSetting::forUser($user),
        );

        $this->assertSame('Halo dunia', $text);

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/audio/transcriptions')
                && str_contains($request->body(), 'whisper-1')
                && str_contains($request->body(), 'language');
        });
    }

    public function test_unauthorized_response_raises_provider_exception(): void
    {
        Http::fake(['*/audio/transcriptions' => Http::response('Unauthorized', 401)]);

        $user = $this->userWithSettings();

        $this->expectException(NineRouterException::class);

        (new AudioTranscriber)->transcribe(
            NineRouterClient::forUser($user),
            $this->audioFile(),
            AiSetting::forUser($user),
        );
    }

    private function audioFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mom_audio_');

        file_put_contents($path, 'byte-audio');

        return $path;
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
