<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Services\AudioTranscriber;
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

    public int $timeout = 7200;

    public int $tries = 2;

    public int $backoff = 10;

    public function __construct(public int $meetingId)
    {
        $this->onQueue('transcribe');
    }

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

            $transcript = app(AudioTranscriber::class)->transcribe(
                NineRouterClient::forUser($user),
                Storage::disk('local')->path((string) $meeting->audio_path),
                $setting,
                function (int $index, int $total) use ($meeting): void {
                    $meeting->update([
                        'progress_note' => "Mentranskripsi bagian {$index}/{$total}…",
                        'progress_percent' => min(95, 45 + (int) round(50 * $index / $total)),
                    ]);
                },
                function (int $percent) use ($meeting): void {
                    $meeting->update([
                        'progress_note' => 'Memecah audio menjadi beberapa bagian…',
                        'progress_percent' => 30 + (int) round($percent * 0.15),
                    ]);
                },
            );

            $storedPath = (string) $meeting->audio_path;

            $meeting->update([
                'transcript' => $transcript,
                'status' => 'draft',
                'progress_percent' => null,
                'progress_note' => 'Transkripsi selesai ('.mb_strlen($transcript).' karakter)',
            ]);

            if ($storedPath !== '') {
                Storage::disk('local')->delete($storedPath);
                $meeting->update(['audio_path' => null]);
            }
        });
    }
}
