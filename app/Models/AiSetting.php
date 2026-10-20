<?php

namespace App\Models;

use App\Services\ProviderCatalog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'user_id',
    'base_url',
    'provider_chat',
    'api_key',
    'stt_base_url',
    'provider_stt',
    'stt_api_key',
    'chat_model',
    'stt_model',
    'quality_tier_full',
    'quality_tier_quick',
    'rec_lang',
])]
#[Hidden(['api_key', 'stt_api_key'])]
class AiSetting extends Model
{
    public const string DEFAULT_BASE_URL = 'http://localhost:20128/v1';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'stt_api_key' => 'encrypted',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Ambil pengaturan milik user, buat baris default bila belum ada.
     */
    public static function forUser(User $user): self
    {
        return static::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'base_url' => ProviderCatalog::PROVIDERS['openrouter']['base'],
                'provider_chat' => 'openrouter',
                'stt_base_url' => ProviderCatalog::PROVIDERS['groq']['base'],
                'provider_stt' => 'groq',
                'quality_tier_full' => 'complex',
                'quality_tier_quick' => 'quick',
                'rec_lang' => 'id-ID',
            ]
        );
    }

    /**
     * Kedua slot (chat & audio) lengkap: base, key, dan model masing-masing terisi.
     */
    public function hasValidConfig(): bool
    {
        foreach (['base_url', 'api_key', 'chat_model', 'stt_model', 'stt_base_url', 'stt_api_key'] as $field) {
            if (trim((string) ($this->{$field} ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Bentuk aman untuk ditampilkan: sk-…ABCD (4 karakter terakhir).
     * Key pendek (≤4 karakter) tidak di-mask agar tidak membocorkan utuh.
     */
    public function maskedKey(): ?string
    {
        return self::maskKey($this->api_key);
    }

    /**
     * Bentuk aman API key slot audio, pola sama seperti maskedKey().
     */
    public function maskedSttKey(): ?string
    {
        return self::maskKey($this->stt_api_key);
    }

    /**
     * Empat karakter pertama API key chat, ditampilkan di kolom input.
     *
     * Bukan secret utuh; hanya petunjuk bahwa key sudah tersimpan.
     */
    public function keyPrefix(): ?string
    {
        return self::prefixOf($this->api_key);
    }

    /**
     * Empat karakter pertama API key slot audio, ditampilkan di kolom input.
     */
    public function sttKeyPrefix(): ?string
    {
        return self::prefixOf($this->stt_api_key);
    }

    private static function maskKey(?string $key): ?string
    {
        if ($key === null || strlen($key) < 5) {
            return null;
        }

        return 'sk-…'.substr($key, -4);
    }

    /**
     * Empat karakter pertama key; null bila key belum tersimpan.
     */
    private static function prefixOf(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        return substr($key, 0, 4);
    }

    /**
     * Backfill baris legacy (sebelum kolom slot ada): salin Base URL & key chat
     * ke slot audio lewat DB::raw (ciphertext disalin mentah — tanpa enkripsi ganda)
     * lalu deteksi provider dari Base URL. Idempoten: hanya mengisi kolom yang NULL.
     */
    public static function backfillLegacySlots(): void
    {
        $rows = DB::table('ai_settings')
            ->where(function ($query): void {
                $query->whereNull('stt_base_url')
                    ->orWhereNull('stt_api_key')
                    ->orWhereNull('provider_chat')
                    ->orWhereNull('provider_stt');
            })
            ->get(['id', 'base_url', 'stt_base_url', 'stt_api_key', 'provider_chat', 'provider_stt']);

        foreach ($rows as $row) {
            $detected = ProviderCatalog::detect((string) $row->base_url);
            $update = [];

            if ($row->stt_base_url === null) {
                $update['stt_base_url'] = DB::raw('base_url');
            }

            if ($row->stt_api_key === null) {
                $update['stt_api_key'] = DB::raw('api_key');
            }

            if ($row->provider_chat === null) {
                $update['provider_chat'] = $detected;
            }

            if ($row->provider_stt === null) {
                $update['provider_stt'] = $detected;
            }

            if ($update !== []) {
                DB::table('ai_settings')->where('id', $row->id)->update($update);
            }
        }
    }

    /**
     * Opsi chatStream (temperature + max_tokens) mengikuti tier kualitas:
     * quick = 0.2/4000, default = 0.4/8000, complex = 0.5 tanpa max_tokens.
     *
     * @return array{temperature: float, max_tokens?: int}
     */
    public function qualityOptions(string $tier): array
    {
        return match ($tier) {
            'quick' => ['temperature' => 0.2, 'max_tokens' => 4000],
            'default' => ['temperature' => 0.4, 'max_tokens' => 8000],
            default => ['temperature' => 0.5],
        };
    }
}
