<?php

namespace App\Http\Requests;

use App\Models\Meeting;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreMeetingRequest extends FormRequest
{
    /**
     * IDOR guard: a meeting that is not visible to the requester aborts
     * with 404 before any validation runs. Routes without a {meeting}
     * parameter (e.g. POST /mom/generate) only require an authenticated user.
     */
    public function authorize(): bool
    {
        $meeting = $this->route('meeting');

        if ($meeting === null) {
            return $this->user() !== null;
        }

        abort_unless(
            $meeting instanceof Meeting && $this->user() !== null && $meeting->isVisibleTo($this->user()),
            404
        );

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meeting_date' => ['sometimes', 'nullable', 'date'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'leader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notetaker' => ['sometimes', 'nullable', 'string', 'max:255'],
            'participants' => ['sometimes', 'nullable', 'string'],
            'agenda' => ['sometimes', 'nullable', 'string'],
            'start_time' => ['sometimes', 'nullable', 'string', 'max:32'],
            'end_time' => ['sometimes', 'nullable', 'string', 'max:32'],
            'duration' => ['sometimes', 'nullable', 'string', 'max:64'],
            'transcript' => ['sometimes', 'nullable', 'string'],
            'audio' => ['nullable', 'file', 'max:4194304', 'mimes:mp3,wav,m4a,webm,ogg,flac'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'audio.max' => 'Ukuran file audio melebihi batas maksimum 4 GB.',
            'audio.uploaded' => 'Audio gagal diunggah — file terlalu besar (maksimal 4 GB) atau koneksi terputus.',
            'audio.mimes' => 'Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).',
        ];
    }
}
