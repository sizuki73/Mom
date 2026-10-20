<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionRun;
use App\Services\MeetingTranscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class TranscribeMeetingAudio implements ShouldQueue
{
    use Dispatchable;
    use HandlesMeetingFailures;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 7200;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30, 60];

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

            $run = app(MeetingTranscriber::class)->transcribe(
                $meeting,
                $user,
                $setting,
                TranscriptionRun::FOLLOW_UP_NONE,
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

            if ($run !== null) {
                // Audio besar diproses per chunk; transcript disusun finalizer.
                $meeting->update([
                    'progress_note' => "Menyiapkan {$run->total_chunks} bagian audio…",
                ]);

                return;
            }

            // Jalur inline: transcript sudah tersimpan dan audio asli dihapus.
            $meeting->update([
                'status' => 'draft',
                'progress_percent' => null,
            ]);
        });
    }
}
