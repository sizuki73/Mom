<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Services\NineRouterClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class TranscribeMeetingAudio implements ShouldQueue
{
    use Dispatchable;
    use HandlesMeetingFailures;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    public int $tries = 2;

    public int $backoff = 10;

    public function __construct(public int $meetingId) {}

    /**
     * Jalankan STT untuk audio meeting, simpan transkrip, kembali ke status draft.
     */
    public function handle(): void
    {
        $meeting = Meeting::find($this->meetingId);

        if ($meeting === null) {
            return;
        }

        $this->runPipeline($meeting, function (Meeting $meeting): void {
            $user = $meeting->user;
            $setting = AiSetting::forUser($user);

            $meeting->update(['status' => 'transcribing', 'error_message' => null]);

            $transcript = NineRouterClient::forUser($user)->transcribe(
                Storage::disk('local')->path((string) $meeting->audio_path),
                (string) $setting->stt_model,
                (string) ($setting->rec_lang ?: 'id-ID'),
            );

            $meeting->update([
                'transcript' => $transcript,
                'status' => 'draft',
                'progress_note' => 'Transkripsi selesai ('.mb_strlen($transcript).' karakter)',
            ]);
        });
    }
}
