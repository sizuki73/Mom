<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidBaseUrlException;
use App\Http\Requests\SettingsRequest;
use App\Models\AiSetting;
use App\Services\BaseUrlValidator;
use App\Services\ProviderCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class SettingsController extends Controller
{
    /**
     * Pengaturan milik user yang sedang login (dibuat bila belum ada).
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->payload(AiSetting::forUser($request->user())),
        ]);
    }

    /**
     * Simpan pengaturan; api_key kosong/tidak dikirim = key lama dipertahankan,
     * field bernilai null = tidak diubah (kolom NOT NULL aman).
     */
    public function update(SettingsRequest $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());

        $validated = $request->validated();
        $key = $validated['api_key'] ?? null;
        unset($validated['api_key']);
        $sttKey = $validated['stt_api_key'] ?? null;
        unset($validated['stt_api_key']);

        $data = array_filter($validated, fn ($value) => $value !== null);

        if (isset($data['base_url'])) {
            $data['base_url'] = trim($data['base_url']);
        }

        if (isset($data['stt_base_url'])) {
            $data['stt_base_url'] = trim($data['stt_base_url']);
        }

        if (is_string($key) && trim($key) !== '') {
            $problem = $this->keyPasteProblem((string) $setting->api_key, trim($key));

            if ($problem !== null) {
                return response()->json(['message' => $problem], 422);
            }

            $data['api_key'] = trim($key);
        }

        if (is_string($sttKey) && trim($sttKey) !== '') {
            $problem = $this->keyPasteProblem((string) $setting->stt_api_key, trim($sttKey));

            if ($problem !== null) {
                return response()->json(['message' => $problem], 422);
            }

            $data['stt_api_key'] = trim($sttKey);
        }

        $setting->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->payload($setting->refresh()),
        ]);
    }

    /**
     * Deteksi key yang ditempel di belakang 20 digit awal key lama.
     *
     * Kolom input menampilkan prefix key tersimpan; tanpa penisinan field,
     * menempelkan key baru di belakang prefix menghasilkan key rusak yang
     * ditolak provider sebagai 401. Pola ini hampir mustahil terjadi pada
     * key asli karena 20 karakter pertama sama.
     *
     * @return string|null pesan penolakan, null bila key wajar
     */
    private function keyPasteProblem(string $storedKey, string $newKey): ?string
    {
        if ($storedKey === '' || strlen($storedKey) <= AiSetting::PREFIX_LENGTH) {
            return null;
        }

        if ($newKey === $storedKey) {
            return null;
        }

        if (! str_starts_with($newKey, substr($storedKey, 0, AiSetting::PREFIX_LENGTH))) {
            return null;
        }

        return 'API key tampak ditempel di belakang 20 digit awal key lama. '
            .'Kosongkan kolom API key lalu tempel API key lengkap.';
    }

    /**
     * Proxy daftar model chat: GET {base}/models — slot chat.
     * Parameter form opsional base_url/api_key menimpa config tersimpan;
     * id model audio/TTS/transkripsi dibuang dari daftar chat.
     */
    public function models(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());

        $creds = $request->validate(
            [
                'base_url' => ['sometimes', 'nullable', 'string', 'max:500'],
                'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ],
            [
                'base_url.max' => 'Base URL terlalu panjang.',
                'api_key.max' => 'API key terlalu panjang.',
            ],
        );

        $baseParam = $this->nonEmptyParam($creds['base_url'] ?? null);
        $key = $this->nonEmptyParam($creds['api_key'] ?? null) ?? $setting->api_key;

        $label = $baseParam !== null
            ? ProviderCatalog::label(ProviderCatalog::detect($baseParam))
            : ProviderCatalog::labelFor($setting, 'chat');

        try {
            $base = $this->baseFromRaw($baseParam ?? $setting->base_url);
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        if ($base === null) {
            return $this->connectionError($label);
        }

        try {
            $response = $this->clientWithKey($key)->get("{$base}/models");
        } catch (ConnectionException) {
            return $this->connectionError($label);
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        if ($response->failed()) {
            return $this->upstreamError($response->status(), $label);
        }

        $ids = [];
        $combos = [];

        foreach ($this->modelEntries($response) as $entry) {
            if (ProviderCatalog::isAudioOnly($entry['id'])) {
                continue;
            }

            $ids[] = $entry['id'];

            if ($entry['owned_by'] === 'combo') {
                $combos[] = $entry['id'];
            }
        }

        return response()->json([
            'success' => true,
            'data' => ['models' => $ids, 'combos' => $combos],
        ]);
    }

    /**
     * Proxy daftar model STT: slot audio, mengikuti strategi kemampuan provider
     * (dari Base URL yang benar-benar dipanggil). Parameter form opsional
     * base_url/api_key menimpa config tersimpan.
     */
    public function modelsStt(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());

        $creds = $request->validate(
            [
                'base_url' => ['sometimes', 'nullable', 'string', 'max:500'],
                'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            ],
            [
                'base_url.max' => 'Base URL terlalu panjang.',
                'api_key.max' => 'API key terlalu panjang.',
            ],
        );

        $baseParam = $this->nonEmptyParam($creds['base_url'] ?? null);
        $key = $this->nonEmptyParam($creds['api_key'] ?? null) ?? $setting->stt_api_key;

        $label = $baseParam !== null
            ? ProviderCatalog::label(ProviderCatalog::detect($baseParam))
            : ProviderCatalog::labelFor($setting, 'stt');

        try {
            $base = $this->baseFromRaw($baseParam ?? $setting->stt_base_url);
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        if ($base === null) {
            return $this->connectionError($label);
        }

        $strategy = ProviderCatalog::sttStrategy(ProviderCatalog::detect($base));

        if ($strategy === 'none') {
            return response()->json([
                'success' => true,
                'data' => ['models' => [], 'manual' => true, 'unsupported' => true],
            ]);
        }

        if ($strategy === 'static') {
            return response()->json([
                'success' => true,
                'data' => ['models' => ProviderCatalog::sttModels(ProviderCatalog::detect($base)), 'manual' => false],
            ]);
        }

        $path = match ($strategy) {
            'keyword' => "{$base}/models",
            'output_modality' => "{$base}/models?".ProviderCatalog::STT_MODEL_QUERY,
            default => "{$base}/models/stt",
        };

        try {
            $response = $this->clientWithKey($key)->get($path);
        } catch (ConnectionException) {
            return $this->connectionError($label);
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        if ($strategy === 'endpoint' || $strategy === 'probe') {
            if ($response->status() === 404 || $response->status() === 405) {
                return response()->json([
                    'success' => true,
                    'data' => ['models' => [], 'manual' => true],
                ]);
            }
        }

        if ($response->failed()) {
            return $this->upstreamError($response->status(), $label);
        }

        $ids = array_column($this->modelEntries($response), 'id');

        if ($strategy === 'keyword') {
            $ids = array_values(array_filter($ids, fn (string $id) => ProviderCatalog::isTranscription($id)));
        }

        return response()->json([
            'success' => true,
            'data' => ['models' => $ids, 'manual' => false],
        ]);
    }

    /**
     * Tes koneksi per slot: completion 1 token (chat) + endpoint model STT (audio).
     * Gagal HTTP per-check → bool + pesan per slot; error koneksi / base kosong →
     * success:false dengan label provider slot yang gagal.
     */
    public function test(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());

        try {
            $chatBase = $this->base($setting, 'chat');

            if ($chatBase === null) {
                return $this->connectionError(ProviderCatalog::labelFor($setting, 'chat'));
            }

            $sttBase = $this->base($setting, 'stt');

            if ($sttBase === null) {
                return $this->connectionError(ProviderCatalog::labelFor($setting, 'stt'));
            }
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        try {
            [$chat, $chatMessage] = $this->testChat($setting, $chatBase);
        } catch (ConnectionException) {
            return $this->connectionError(ProviderCatalog::labelFor($setting, 'chat'));
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        try {
            [$stt, $sttMessage] = $this->testStt($setting, $sttBase);
        } catch (ConnectionException) {
            return $this->connectionError(ProviderCatalog::labelFor($setting, 'stt'));
        } catch (InvalidBaseUrlException $e) {
            return $this->invalidBaseUrl($e);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'chat' => $chat,
                'stt' => $stt,
                'chat_message' => $chatMessage,
                'stt_message' => $sttMessage,
                'message' => trim("{$chatMessage} {$sttMessage}"),
            ],
        ]);
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function testChat(AiSetting $setting, string $base): array
    {
        if (trim((string) ($setting->chat_model ?? '')) === '') {
            return [false, 'Model chat belum dipilih di Pengaturan AI.'];
        }

        $response = $this->client($setting, 'chat')->post("{$base}/chat/completions", [
            'model' => $setting->chat_model,
            'messages' => [['role' => 'user', 'content' => 'ping']],
            'max_tokens' => 1,
        ]);

        return $response->successful()
            ? [true, 'Chat OK.']
            : [false, "Chat gagal (HTTP {$response->status()})."];
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function testStt(AiSetting $setting, string $base): array
    {
        if (ProviderCatalog::sttStrategy(ProviderCatalog::detect($base)) === 'output_modality') {
            $model = trim((string) ($setting->stt_model ?? ''));

            if ($model === '') {
                return [false, 'Pilih model STT dulu.'];
            }

            $response = $this->client($setting, 'stt')->asMultipart()->post("{$base}/audio/transcriptions", [
                ['name' => 'model', 'contents' => $model],
                ['name' => 'response_format', 'contents' => 'json'],
                ['name' => 'file', 'contents' => $this->silentWav(), 'filename' => 'silence.wav'],
            ]);

            return $response->successful()
                ? [true, 'STT OK.']
                : [false, "STT gagal (HTTP {$response->status()})."];
        }

        if (ProviderCatalog::sttStrategy(ProviderCatalog::detect($base)) === 'static') {
            $response = $this->client($setting, 'stt')->get("{$base}/models");

            return $response->successful()
                ? [true, 'STT OK.']
                : [false, "STT gagal (HTTP {$response->status()})."];
        }

        $response = $this->client($setting, 'stt')->get("{$base}/models/stt");

        if ($response->successful()) {
            return [true, 'STT OK.'];
        }

        if ($response->status() === 404) {
            return [false, 'Endpoint STT tidak tersedia — isi model STT manual.'];
        }

        return [false, "STT gagal (HTTP {$response->status()})."];
    }

    /**
     * WAV senyap (PCM mono 16-bit) untuk ping endpoint transkripsi.
     */
    private function silentWav(int $seconds = 1, int $sampleRate = 16000): string
    {
        $samples = str_repeat("\x00\x00", $sampleRate * $seconds);
        $dataSize = strlen($samples);

        return 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '
            .pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', $sampleRate).pack('V', $sampleRate * 2)
            .pack('v', 2).pack('v', 16)
            .'data'.pack('V', $dataSize).$samples;
    }

    private function client(AiSetting $setting, string $slot): PendingRequest
    {
        return $this->clientWithKey($slot === 'stt' ? $setting->stt_api_key : $setting->api_key);
    }

    private function clientWithKey(?string $key): PendingRequest
    {
        $client = Http::timeout(10)->withOptions(BaseUrlValidator::redirectGuard());

        if ($key !== null && $key !== '') {
            $client = $client->withToken($key);
        }

        return $client;
    }

    /**
     * Trim; null/'' → null (param kosong = tidak dikirim, bukan menimpa).
     */
    private function nonEmptyParam(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * rtrim '/' lalu tambah '/v1' kecuali path sudah berversi; null bila base kosong.
     *
     * @throws InvalidBaseUrlException bila alamat tujuan tidak diizinkan
     */
    private function baseFromRaw(mixed $raw): ?string
    {
        $base = rtrim(trim((string) $raw), '/');

        if ($base === '') {
            return null;
        }

        BaseUrlValidator::assertUsable($base);

        return ProviderCatalog::normalizeBase($base);
    }

    /**
     * Normalisasi base slot (lihat baseFromRaw); null bila base slot kosong.
     */
    private function base(AiSetting $setting, string $slot): ?string
    {
        return $this->baseFromRaw($slot === 'stt' ? $setting->stt_base_url : $setting->base_url);
    }

    /**
     * @return list<array{id: string, owned_by: ?string}>
     */
    private function modelEntries(ClientResponse $response): array
    {
        $payload = $response->json();
        $items = is_array($payload) ? ($payload['data'] ?? $payload['models'] ?? []) : [];

        if (! is_array($items)) {
            return [];
        }

        $entries = [];

        foreach ($items as $item) {
            if (is_string($item)) {
                $entries[] = ['id' => $item, 'owned_by' => null];
            } elseif (is_array($item) && isset($item['id']) && is_string($item['id'])) {
                $entries[] = [
                    'id' => $item['id'],
                    'owned_by' => is_string($item['owned_by'] ?? null) ? $item['owned_by'] : null,
                ];
            }
        }

        return $entries;
    }

    /**
     * @return array{provider_chat: ?string, base_url: ?string, has_key: bool, api_key_masked: ?string, chat_model: ?string, provider_stt: ?string, stt_base_url: ?string, stt_has_key: bool, stt_api_key_masked: ?string, stt_model: ?string, stt_supported: bool, quality_tier_full: ?string, quality_tier_quick: ?string, rec_lang: ?string, providers: array<int, array{id: string, label: string, base: string, stt_strategy: string}>}
     */
    private function payload(AiSetting $setting): array
    {
        return [
            'provider_chat' => $setting->provider_chat,
            'base_url' => $setting->base_url,
            'chat_model' => $setting->chat_model,
            'provider_stt' => $setting->provider_stt,
            'stt_base_url' => $setting->stt_base_url,
            'stt_model' => $setting->stt_model,
            'quality_tier_full' => $setting->quality_tier_full,
            'quality_tier_quick' => $setting->quality_tier_quick,
            'rec_lang' => $setting->rec_lang,
            'has_key' => $setting->api_key !== null && $setting->api_key !== '',
            'api_key_masked' => $setting->maskedKey(),
            'api_key_prefix' => $setting->keyPrefix(),
            'stt_has_key' => $setting->stt_api_key !== null && $setting->stt_api_key !== '',
            'stt_api_key_masked' => $setting->maskedSttKey(),
            'stt_api_key_prefix' => $setting->sttKeyPrefix(),
            'stt_supported' => ProviderCatalog::supportsStt((string) $setting->provider_stt),
            'providers' => ProviderCatalog::all(),
        ];
    }

    private function connectionError(string $label): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => ProviderCatalog::connectionMessage($label),
        ]);
    }

    private function upstreamError(int $status, string $label): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => "Permintaan ke {$label} gagal (HTTP {$status}).",
        ]);
    }

    /**
     * Alamat tujuan ditolak; pesan aman tanpa membocorkan nilai key.
     */
    private function invalidBaseUrl(InvalidBaseUrlException $e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ]);
    }
}
