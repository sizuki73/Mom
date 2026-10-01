<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'base_url',
    'api_key',
    'chat_model',
    'stt_model',
    'quality_tier_full',
    'quality_tier_quick',
    'rec_lang',
])]
#[Hidden(['api_key'])]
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
                'base_url' => self::DEFAULT_BASE_URL,
                'quality_tier_full' => 'complex',
                'quality_tier_quick' => 'quick',
                'rec_lang' => 'id-ID',
            ]
        );
    }

    /**
     * Base URL, API key, dan kedua model semuanya terisi.
     */
    public function hasValidConfig(): bool
    {
        foreach (['base_url', 'api_key', 'chat_model', 'stt_model'] as $field) {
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
        $key = $this->api_key;

        if ($key === null || strlen($key) < 5) {
            return null;
        }

        return 'sk-…'.substr($key, -4);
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
