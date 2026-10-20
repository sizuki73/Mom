<?php

namespace App\Http\Requests;

use App\Services\BaseUrlValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SettingsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'base_url' => ['sometimes', 'nullable', 'string', 'max:500', $this->baseUrlRule()],
            'provider_chat' => ['sometimes', 'nullable', 'string', 'in:9router,groq,gemini,openrouter,kustom,opencode'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'stt_base_url' => ['sometimes', 'nullable', 'string', 'max:500', $this->baseUrlRule()],
            'provider_stt' => ['sometimes', 'nullable', 'string', 'in:9router,groq,gemini,openrouter,kustom,opencode'],
            'stt_api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'chat_model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'stt_model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'quality_tier_full' => ['sometimes', 'nullable', 'string', 'max:32'],
            'quality_tier_quick' => ['sometimes', 'nullable', 'string', 'max:32'],
            'rec_lang' => ['sometimes', 'nullable', 'string', 'max:16'],
        ];
    }

    /**
     * Aturan validasi Base URL: hanya http/https, tanpa kredensial, dan
     * tanpa alamat internal yang diblokir. Lihat ADR 0005.
     */
    private function baseUrlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $problem = BaseUrlValidator::problem($value);

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'base_url.max' => 'Base URL terlalu panjang.',
            'stt_base_url.max' => 'Base URL terlalu panjang.',
            'provider_chat.in' => 'Provider tidak dikenal.',
            'provider_stt.in' => 'Provider tidak dikenal.',
            'api_key.max' => 'API key terlalu panjang.',
            'stt_api_key.max' => 'API key terlalu panjang.',
            'chat_model.max' => 'ID model chat terlalu panjang.',
            'stt_model.max' => 'ID model STT terlalu panjang.',
            'quality_tier_full.max' => 'Kualitas AI tidak valid.',
            'quality_tier_quick.max' => 'Kualitas AI tidak valid.',
            'rec_lang.max' => 'Bahasa tidak valid.',
        ];
    }
}
