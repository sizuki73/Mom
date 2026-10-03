<?php

namespace App\Http\Controllers;

use App\Http\Requests\SettingsRequest;
use App\Models\AiSetting;
use App\Services\ProviderCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class SettingsController extends Controller
{
    public const string CONNECTION_ERROR = 'Koneksi ke 9Router gagal — periksa Base URL & API Key.';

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
            $data['api_key'] = trim($key);
        }

        if (is_string($sttKey) && trim($sttKey) !== '') {
            $data['stt_api_key'] = trim($sttKey);
        }

        $setting->update($data);

        return response()->json([
            'success' => true,
            'data' => $this->payload($setting->refresh()),
        ]);
    }

    /**
     * Proxy daftar model chat: GET {base}/models.
     */
    public function models(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());
        $base = $this->base($setting);

        if ($base === null) {
            return $this->connectionError();
        }

        try {
            $response = $this->client($setting)->get("{$base}/models");
        } catch (ConnectionException) {
            return $this->connectionError();
        }

        if ($response->failed()) {
            return $this->upstreamError($response->status());
        }

        return response()->json([
            'success' => true,
            'data' => ['models' => $this->modelIds($response)],
        ]);
    }

    /**
     * Proxy daftar model STT: 404 = endpoint tak tersedia → input manual.
     */
    public function modelsStt(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());
        $base = $this->base($setting);

        if ($base === null) {
            return $this->connectionError();
        }

        try {
            $response = $this->client($setting)->get("{$base}/models/stt");
        } catch (ConnectionException) {
            return $this->connectionError();
        }

        if ($response->status() === 404) {
            return response()->json([
                'success' => true,
                'data' => ['models' => [], 'manual' => true],
            ]);
        }

        if ($response->failed()) {
            return $this->upstreamError($response->status());
        }

        return response()->json([
            'success' => true,
            'data' => ['models' => $this->modelIds($response), 'manual' => false],
        ]);
    }

    /**
     * Tes koneksi: completion 1 token (chat) + endpoint model STT.
     */
    public function test(Request $request): JsonResponse
    {
        $setting = AiSetting::forUser($request->user());
        $base = $this->base($setting);

        if ($base === null) {
            return $this->connectionError();
        }

        try {
            [$chat, $chatMessage] = $this->testChat($setting, $base);
            [$stt, $sttMessage] = $this->testStt($setting, $base);
        } catch (ConnectionException) {
            return $this->connectionError();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'chat' => $chat,
                'stt' => $stt,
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

        $response = $this->client($setting)->post("{$base}/chat/completions", [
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
        $response = $this->client($setting)->get("{$base}/models/stt");

        if ($response->successful()) {
            return [true, 'STT OK.'];
        }

        if ($response->status() === 404) {
            return [false, 'Endpoint STT tidak tersedia — isi model STT manual.'];
        }

        return [false, "STT gagal (HTTP {$response->status()})."];
    }

    private function client(AiSetting $setting): PendingRequest
    {
        $client = Http::timeout(10);

        if ($setting->api_key !== null && $setting->api_key !== '') {
            $client = $client->withToken($setting->api_key);
        }

        return $client;
    }

    /**
     * rtrim '/' lalu pastikan diakhiri '/v1'; null bila base_url kosong.
     */
    private function base(AiSetting $setting): ?string
    {
        $base = rtrim(trim((string) $setting->base_url), '/');

        if ($base === '') {
            return null;
        }

        return str_ends_with($base, '/v1') ? $base : "{$base}/v1";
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

    /**
     * @return array{provider_chat: ?string, base_url: ?string, has_key: bool, api_key_masked: ?string, chat_model: ?string, provider_stt: ?string, stt_base_url: ?string, stt_has_key: bool, stt_api_key_masked: ?string, stt_model: ?string, stt_supported: bool, quality_tier_full: ?string, quality_tier_quick: ?string, rec_lang: ?string, providers: array<int, array{id: string, label: string, base: string, stt: bool}>}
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
            'stt_has_key' => $setting->stt_api_key !== null && $setting->stt_api_key !== '',
            'stt_api_key_masked' => $setting->maskedSttKey(),
            'stt_supported' => ProviderCatalog::supportsStt((string) $setting->provider_stt),
            'providers' => ProviderCatalog::all(),
        ];
    }

    private function connectionError(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => self::CONNECTION_ERROR,
        ]);
    }

    private function upstreamError(int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => "Permintaan ke 9Router gagal (HTTP {$status}).",
        ]);
    }
}
