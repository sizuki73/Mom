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
    /** Panjang prefix API key yang ditampilkan di kolom input. */
    public const int PREFIX_LENGTH = 20;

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
     * Prefix API key chat yang ditampilkan di kolom input.
     *
     * Hanya 20 karakter pertama, dan hanya bila key lebih panjang dari 20
     * karakter. Key yang lebih pendek tidak menampilkan prefix sama sekali,
     * sebab 20 karakter itu sudah merupakan seluruh key.
     */
    public function keyPrefix(): ?string
    {
        return self::prefixOf($this->api_key);
    }

    /**
     * Prefix API key slot audio yang ditampilkan di kolom input.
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
     * Prefix key yang ditampilkan: 20 karakter pertama.
     *
     * Key yang lebih pendek dari 20 karakter tidak diberi prefix, karena
     * prefix sebesar itu sama dengan membocorkan seluruh key. Key pendek
     * ditampilkan lewat bentuk masked (`sk-…ABCD`) seperti sebelumnya.
     */
    private static function prefixOf(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        if (strlen($key) <= self::PREFIX_LENGTH) {
            return null;
        }

        return substr($key, 0, self::PREFIX_LENGTH);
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
