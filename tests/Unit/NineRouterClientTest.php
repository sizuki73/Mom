<?php

namespace Tests\Unit;

use App\Exceptions\NineRouterException;
use App\Models\AiSetting;
use App\Models\User;
use App\Services\NineRouterClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NineRouterClientTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function chat_stream_parses_sse_and_calls_on_delta(): void
    {
        $user = $this->userWithSettings();

        $body = 'data: {"choices":[{"delta":{"content":"Halo "}}]}'."\n\n"
            .'data: {"choices":[{"delta":{"content":"Dunia"}}]}'."\n\n"
            .'data: [DONE]'."\n\n";

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout, $body) {
            $timeout = $options['timeout'] ?? null;

            return Http::response($body);
        });

        $chunks = [];

        $text = NineRouterClient::forUser($user)->chatStream(
            [['role' => 'user', 'content' => 'Ringkas rapat ini']],
            'gpt-4o-mini',
            ['temperature' => 0.2, 'max_tokens' => 256],
            function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
        );

        $this->assertSame('Halo Dunia', $text);
        $this->assertSame(['Halo ', 'Dunia'], $chunks);
        $this->assertSame(120, $timeout);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'http://localhost:20128/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-test-1234ABCD')
                && ($data['stream'] ?? null) === true
                && ($data['model'] ?? null) === 'gpt-4o-mini'
                && ($data['temperature'] ?? null) === 0.2
                && ($data['max_tokens'] ?? null) === 256;
        });
    }

    #[Test]
    public function transcribe_returns_text_from_json(): void
    {
        $user = $this->userWithSettings();

        $path = tempnam(sys_get_temp_dir(), 'mom-audio-');
        file_put_contents($path, 'fake-audio-bytes');

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout) {
            $timeout = $options['timeout'] ?? null;

            return Http::response(['text' => 'catatan rapat']);
        });

        try {
            $text = NineRouterClient::forUser($user)->transcribe($path, 'whisper-1', 'id');
        } finally {
            @unlink($path);
        }

        $this->assertSame('catatan rapat', $text);
        $this->assertSame(120, $timeout);

        Http::assertSent(function (Request $request): bool {
            $body = $request->body();

            return $request->method() === 'POST'
                && $request->url() === 'http://localhost:20128/v1/audio/transcriptions'
                && $request->hasHeader('Authorization', 'Bearer sk-test-1234ABCD')
                && str_contains($body, 'response_format')
                && str_contains($body, 'whisper-1')
                && str_contains($body, 'id');
        });
    }

    #[Test]
    public function transcribe_normalizes_region_language_code(): void
    {
        $user = $this->userWithSettings();

        $path = tempnam(sys_get_temp_dir(), 'mom-audio-');
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response(['text' => 'halo']));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'whisper-1', 'id-ID');
        } finally {
            @unlink($path);
        }

        Http::assertSent(function (Request $request): bool {
            $body = $request->body();

            return $request->method() === 'POST'
                && $request->url() === 'http://localhost:20128/v1/audio/transcriptions'
                && str_contains($body, 'name="language"')
                && str_contains($body, 'id')
                && ! str_contains($body, 'id-ID');
        });
    }

    #[Test]
    public function connection_refused_maps_to_friendly_message(): void
    {
        $user = $this->userWithSettings();

        Http::fake(fn () => throw new ConnectException(
            'cURL error 7: Connection refused',
            new PsrRequest('GET', 'http://localhost:20128/v1/models'),
        ));

        try {
            NineRouterClient::forUser($user)->listModels();
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertSame(
                'Koneksi ke 9Router gagal — periksa Base URL & API Key.',
                $e->getMessage(),
            );
        }
    }

    #[Test]
    public function base_url_without_v1_gets_normalized(): void
    {
        $user = $this->userWithSettings(['base_url' => 'http://localhost:20128']);

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout) {
            $timeout = $options['timeout'] ?? null;

            return Http::response(['data' => [['id' => 'gpt-4o-mini']]]);
        });

        $models = NineRouterClient::forUser($user)->listModels();

        $this->assertSame(['gpt-4o-mini'], $models);
        $this->assertSame(10, $timeout);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'http://localhost:20128/v1/models'
                && $request->hasHeader('Authorization', 'Bearer sk-test-1234ABCD');
        });
    }

    #[Test]
    public function transcribe_uses_stt_slot_credentials(): void
    {
        $user = $this->userWithSettings([
            'stt_base_url' => 'http://audio.local/v1',
            'stt_api_key' => 'sk-stt-9999XYZZ',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'mom-audio-');
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response(['text' => 'halo']));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'whisper-1', 'id');
        } finally {
            @unlink($path);
        }

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://audio.local/v1/audio/transcriptions'
            && $request->hasHeader('Authorization', 'Bearer sk-stt-9999XYZZ'));

        NineRouterClient::forUser($user)->listModels();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://localhost:20128/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-test-1234ABCD'));
    }

    #[Test]
    public function connection_error_uses_stt_provider_label(): void
    {
        $user = $this->userWithSettings([
            'provider_stt' => 'groq',
            'stt_base_url' => 'http://audio.local/v1',
            'stt_api_key' => 'sk-stt-9999XYZZ',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'mom-audio-');
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => throw new ConnectException(
            'cURL error 7: Connection refused',
            new PsrRequest('POST', 'http://audio.local/v1/audio/transcriptions'),
        ));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'whisper-1', 'id');
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertSame(
                'Koneksi ke Groq gagal — periksa Base URL & API Key.',
                $e->getMessage(),
            );
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function transcribe_gemini_uses_interactions_endpoint(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        $timeout = null;

        Http::fake(function ($request, $options) use (&$timeout) {
            $timeout = $options['timeout'] ?? null;

            return Http::response(['steps' => [['content' => [['type' => 'text', 'text' => 'catatan rapat']]]]]);
        });

        try {
            $text = NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
        } finally {
            @unlink($path);
        }

        $this->assertSame('catatan rapat', $text);
        $this->assertSame(1800, $timeout);

        Http::assertSent(function (Request $request): bool {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
                && $request->hasHeader('x-goog-api-key', 'AIzaSyTestKey123')
                && ! $request->hasHeader('Authorization')
                && ($data['model'] ?? null) === 'gemini-3.5-transcribe'
                && ($data['input'][0]['type'] ?? null) === 'audio'
                && ($data['input'][0]['mime_type'] ?? null) === 'audio/mpeg'
                && ! isset($data['generation_config']);
        });
    }

    #[Test]
    public function transcribe_gemini_parses_steps_content_text(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response([
            'steps' => [['content' => [['type' => 'text', 'text' => 'Halo dunia']]]],
        ]));

        try {
            $text = NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
        } finally {
            @unlink($path);
        }

        $this->assertSame('Halo dunia', $text);
    }

    #[Test]
    public function transcribe_gemini_throws_on_incomplete_status(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response([
            'status' => 'incomplete',
            'steps' => [['content' => [['type' => 'text', 'text' => 'pot']]]],
        ]));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertSame('Transkripsi Gemini tidak lengkap (status: incomplete) — coba lagi.', $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function transcribe_gemini_throws_on_empty_text(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response(['steps' => []]));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertSame('Transkripsi berhasil tetapi teks kosong — coba upload ulang.', $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function transcribe_gemini_connection_error_message(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => throw new ConnectException(
            'cURL error 7: Connection refused',
            new PsrRequest('POST', 'https://generativelanguage.googleapis.com/v1beta/interactions'),
        ));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertSame(
                'Koneksi ke Google Gemini gagal — periksa Base URL & API Key.',
                $e->getMessage(),
            );
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function transcribe_gemini_http_error_message(): void
    {
        $user = $this->geminiUser();

        $path = sys_get_temp_dir().'/gemini-audio.mp3';
        file_put_contents($path, 'fake-audio-bytes');

        Http::fake(fn () => Http::response(['error' => ['message' => 'API key not valid']], 401));

        try {
            NineRouterClient::forUser($user)->transcribe($path, 'gemini-3.5-transcribe', 'id');
            $this->fail('NineRouterException tidak dilempar.');
        } catch (NineRouterException $e) {
            $this->assertStringStartsWith('Permintaan ke Google Gemini gagal (HTTP 401):', $e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function base_url_version_segment_not_appended(): void
    {
        $user = $this->userWithSettings([
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
            'provider_chat' => 'gemini',
        ]);

        Http::fake(fn () => Http::response(['data' => [['id' => 'gemini-2.5-flash']]]));

        $models = NineRouterClient::forUser($user)->listModels();

        $this->assertSame(['gemini-2.5-flash'], $models);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/models');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function geminiUser(): User
    {
        return $this->userWithSettings([
            'provider_stt' => 'gemini',
            'stt_base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
            'stt_api_key' => 'AIzaSyTestKey123',
            'stt_model' => 'gemini-3.5-transcribe',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function userWithSettings(array $overrides = []): User
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update(array_merge([
            'base_url' => 'http://localhost:20128/v1',
            'provider_chat' => '9router',
            'stt_base_url' => 'http://localhost:20128/v1',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'gpt-4o-mini',
            'stt_model' => 'whisper-1',
        ], $overrides));

        return $user;
    }
}
