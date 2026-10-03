<?php

namespace App\Services;

use App\Exceptions\NineRouterException;
use App\Models\AiSetting;
use App\Models\User;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Http;

class NineRouterClient
{
    private const int CHAT_TIMEOUT = 120;

    private const int MODEL_TIMEOUT = 10;

    private string $baseUrl;

    private string $sttBaseUrl;

    private string $chatLabel;

    private string $sttLabel;

    private function __construct(private readonly AiSetting $setting)
    {
        $base = rtrim(trim((string) $setting->base_url), '/');
        $this->baseUrl = str_ends_with($base, '/v1') ? $base : "{$base}/v1";

        $sttRaw = trim((string) ($setting->stt_base_url ?? ''));
        $sttBase = rtrim($sttRaw === '' ? $base : $sttRaw, '/');
        $this->sttBaseUrl = str_ends_with($sttBase, '/v1') ? $sttBase : "{$sttBase}/v1";

        $this->chatLabel = ProviderCatalog::labelFor($setting, 'chat');
        $this->sttLabel = ProviderCatalog::labelFor($setting, 'stt');
    }

    /**
     * Ambil client untuk user; butuh base_url, api_key, chat_model, stt_model terisi.
     *
     * @throws NineRouterException bila konfigurasi belum lengkap
     */
    public static function forUser(User $user): self
    {
        $setting = AiSetting::forUser($user);

        if (! $setting->hasValidConfig()) {
            throw new NineRouterException('Pilih model di Pengaturan AI');
        }

        return new self($setting);
    }

    /**
     * Daftar model chat: GET {base}/models.
     *
     * @return list<string>
     */
    public function listModels(): array
    {
        $response = $this->send($this->chatLabel, fn (): ClientResponse => $this->pending(self::MODEL_TIMEOUT, 'chat')->get("{$this->baseUrl}/models"));

        $this->ensureSuccess($response, $this->chatLabel);

        return $this->modelIds($response);
    }

    /**
     * Daftar model STT: GET {base}/models/stt; 404 → [] (endpoint tidak tersedia, isi manual).
     *
     * @return list<string>
     */
    public function listSttModels(): array
    {
        $response = $this->send($this->sttLabel, fn (): ClientResponse => $this->pending(self::MODEL_TIMEOUT, 'stt')->get("{$this->sttBaseUrl}/models/stt"));

        if ($response->status() === 404) {
            return [];
        }

        $this->ensureSuccess($response, $this->sttLabel);

        return $this->modelIds($response);
    }

    /**
     * Tes koneksi: completion 1 token (chat) + endpoint model STT (stt).
     * Gagal HTTP per-check dikembalikan sebagai bool + pesan; error koneksi tetap melempar.
     *
     * @return array{chat: bool, stt: bool, message: string}
     */
    public function testConnection(): array
    {
        [$chat, $chatMessage] = $this->testChat();
        [$stt, $sttMessage] = $this->testStt();

        return [
            'chat' => $chat,
            'stt' => $stt,
            'message' => trim("{$chatMessage} {$sttMessage}"),
        ];
    }

    /**
     * Streaming chat: POST {base}/chat/completions (stream:true), parse SSE per baris,
     * panggil $onDelta per potongan konten, berhenti di [DONE].
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array{temperature?: float, max_tokens?: int|null}  $opts
     * @param  callable(string): mixed  $onDelta
     */
    public function chatStream(array $messages, string $model, array $opts, callable $onDelta, ?int $timeoutSeconds = null): string
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
        ];

        if (isset($opts['temperature'])) {
            $payload['temperature'] = (float) $opts['temperature'];
        }

        if (isset($opts['max_tokens'])) {
            $payload['max_tokens'] = (int) $opts['max_tokens'];
        }

        $response = $this->send($this->chatLabel, fn (): ClientResponse => $this->pending($timeoutSeconds ?? self::CHAT_TIMEOUT, 'chat')
            ->withOptions(['stream' => true])
            ->post("{$this->baseUrl}/chat/completions", $payload));

        $this->ensureSuccess($response, $this->chatLabel);

        return $this->consumeSse($response, $onDelta);
    }

    /**
     * Transkripsi audio: POST multipart {base}/audio/transcriptions (response_format=json).
     * Bahasa dinormalisasi ke ISO 639-1 (id-ID → id) karena upstream menolak kode region.
     */
    public function transcribe(string $filePath, string $model, string $language): string
    {
        if (! is_readable($filePath)) {
            throw new NineRouterException('File audio tidak ditemukan atau tidak terbaca di server — upload ulang file audio.');
        }

        $contents = file_get_contents($filePath);

        $response = $this->send($this->sttLabel, fn (): ClientResponse => $this->pending(self::CHAT_TIMEOUT, 'stt')
            ->attach('file', $contents, basename($filePath))
            ->post("{$this->sttBaseUrl}/audio/transcriptions", [
                'model' => $model,
                'language' => strtolower(explode('-', $language)[0]),
                'response_format' => 'json',
            ]));

        $this->ensureSuccess($response, $this->sttLabel);

        $text = $response->json('text');

        return is_string($text) ? $text : '';
    }

    /**
     * Baca body PSR per baris, kumpulkan event `data:` sampai blank line, proses, stop di [DONE].
     */
    private function consumeSse(ClientResponse $response, callable $onDelta): string
    {
        $stream = $response->toPsrResponse()->getBody();
        $text = '';
        $buffer = [];
        $done = false;

        $flush = function () use (&$buffer, &$text, &$done, $onDelta): void {
            if ($buffer === []) {
                return;
            }

            $payload = implode("\n", $buffer);
            $buffer = [];

            if (trim($payload) === '[DONE]') {
                $done = true;

                return;
            }

            $event = json_decode($payload, true);

            if (! is_array($event)) {
                return;
            }

            $chunk = $event['choices'][0]['delta']['content'] ?? null;

            if (is_string($chunk) && $chunk !== '') {
                $text .= $chunk;
                $onDelta($chunk);
            }
        };

        while (($line = Utils::readLine($stream)) !== '') {
            $line = rtrim($line, "\r\n");

            if ($line === '') {
                $flush();

                if ($done) {
                    break;
                }

                continue;
            }

            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $buffer[] = trim(substr($line, 5));
        }

        $flush();

        return $text;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function testChat(): array
    {
        $model = trim((string) ($this->setting->chat_model ?? ''));

        if ($model === '') {
            $model = $this->listModels()[0] ?? '';
        }

        if ($model === '') {
            return [false, 'Model chat belum dipilih di Pengaturan AI.'];
        }

        $response = $this->send($this->chatLabel, fn (): ClientResponse => $this->pending(self::CHAT_TIMEOUT, 'chat')->post("{$this->baseUrl}/chat/completions", [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => 'ping']],
            'max_tokens' => 1,
        ]));

        if ($response->failed()) {
            return [false, "Chat gagal (HTTP {$response->status()})."];
        }

        return [true, 'Chat OK.'];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function testStt(): array
    {
        $response = $this->send($this->sttLabel, fn (): ClientResponse => $this->pending(self::MODEL_TIMEOUT, 'stt')->get("{$this->sttBaseUrl}/models/stt"));

        if ($response->successful()) {
            return [true, 'STT OK.'];
        }

        if ($response->status() === 404) {
            return [false, 'Endpoint STT tidak tersedia — isi model STT manual.'];
        }

        return [false, "STT gagal (HTTP {$response->status()})."];
    }

    private function pending(int $timeout, string $slot): PendingRequest
    {
        $key = $slot === 'stt'
            ? (string) ($this->setting->stt_api_key ?? '')
            : (string) $this->setting->api_key;

        return Http::timeout($timeout)->withToken($key);
    }

    /**
     * Jalankan request; ConnectException (Guzzle / Illuminate) → pesan ramah berlabel slot.
     *
     * @param  callable(): ClientResponse  $callback
     *
     * @throws NineRouterException
     */
    private function send(string $label, callable $callback): ClientResponse
    {
        try {
            return $callback();
        } catch (GuzzleConnectException|ConnectionException $e) {
            throw new NineRouterException(ProviderCatalog::connectionMessage($label), 0, $e);
        }
    }

    /**
     * @throws NineRouterException bila HTTP 4xx/5xx (pesan penyebab dalam bahasa Indonesia)
     */
    private function ensureSuccess(ClientResponse $response, string $label): void
    {
        if ($response->failed()) {
            $status = $response->status();

            $cause = match (true) {
                $status === 400, $status === 422 => 'permintaan ditolak — format atau isi data tidak valid',
                $status === 401, $status === 403 => 'kunci API ditolak — periksa API Key di Pengaturan AI',
                $status === 404 => 'model atau layanan tidak ditemukan — periksa pengaturan model AI',
                $status === 413 => 'file terlalu besar untuk dikirim ke layanan AI',
                $status === 429 => 'batas permintaan tercapai — coba lagi beberapa saat lagi',
                $status >= 500 => 'layanan AI sedang bermasalah — coba lagi nanti',
                default => 'layanan AI menolak permintaan',
            };

            throw new NineRouterException("Permintaan ke {$label} gagal (HTTP {$status}): {$cause}.");
        }
    }

    /**
     * @return list<string>
     */
    private function modelIds(ClientResponse $response): array
    {
        $payload = $response->json();
        $items = is_array($payload) ? ($payload['data'] ?? $payload['models'] ?? []) : [];

        if (! is_array($items)) {
            return [];
        }

        $ids = [];

        foreach ($items as $item) {
            if (is_string($item)) {
                $ids[] = $item;
            } elseif (is_array($item) && isset($item['id']) && is_string($item['id'])) {
                $ids[] = $item['id'];
            }
        }

        return array_values($ids);
    }
}
