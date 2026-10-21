<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\Meeting;
use App\Services\AudioConverter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Mengonversi audio asli yang diunggah menjadi MP3 64 kbps mono 16 kHz.
 *
 * Setelah konversi berhasil, berkas asli dihapus dan transkripsi dilanjutkan.
 * Transkripsi tidak boleh berjalan sebelum job ini selesai — itu dijamin oleh
 * urutan job, bukan oleh klien.
 */
class ConvertMeetingAudio implements ShouldQueue
{
    use Dispatchable;
    use HandlesMeetingFailures;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;

    public int $tries = 2;

    public int $backoff = 15;

    public function __construct(public int $meetingId)
    {
        $this->onQueue('transcribe');
    }

    public function handle(): void
    {
        $meeting = Meeting::find($this->meetingId);

        if ($meeting === null) {
            return;
        }

        $sourcePath = (string) ($meeting->audio_source_path ?? '');

        if ($sourcePath === '' || ! Storage::disk('local')->exists($sourcePath)) {
            // Tidak ada berkas asli (mis. sudah terkonversi) — lanjut transkripsi.
            $this->continuePipeline($meeting);

            return;
        }

        $meeting->update([
            'status' => 'converting',
            'error_message' => null,
            'progress_note' => 'Mengonversi audio ke MP3…',
            'progress_percent' => 0,
        ]);

        $target = 'uploads/meetings/'.$meeting->id.'.mp3';
        $absoluteTarget = Storage::disk('local')->path($target);

        try {
            app(AudioConverter::class)->convert(
                Storage::disk('local')->path($sourcePath),
                $absoluteTarget,
                function (int $percent) use ($meeting): void {
                    Meeting::query()->whereKey($meeting->id)->update([
                        'progress_note' => 'Mengonversi audio ke MP3… '.$percent.'%',
                        'progress_percent' => (int) round($percent * 0.3),
                    ]);
                },
            );
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException && $e->getMessage() !== ''
                ? $e->getMessage()
                : 'Gagal mengonversi audio ke MP3.';

            Log::error('Konversi audio gagal', [
                'meeting_id' => $meeting->id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            Meeting::query()->whereKey($meeting->id)->update([
                'status' => 'failed',
                'error_message' => $message,
                'progress_percent' => null,
            ]);

            return;
        }

        Meeting::query()->whereKey($meeting->id)->update([
            'audio_path' => $target,
            'audio_source_path' => null,
            'status' => 'queued',
            'progress_note' => 'Audio siap, menunggu transkripsi…',
            'progress_percent' => null,
            'error_message' => null,
        ]);

        if (! Storage::disk('local')->delete($sourcePath)) {
            Log::warning('Gagal menghapus audio sumber setelah konversi', [
                'meeting_id' => $meeting->id,
                'path' => $sourcePath,
            ]);
        }

        $this->continuePipeline($meeting->refresh());
    }

    /**
     * Lanjutkan ke tahap berikutnya: transkripsi saja atau transkripsi + MoM.
     */
    private function continuePipeline(Meeting $meeting): void
    {
        if ($meeting->follow_up === 'generate') {
            GenerateMeetingMinutes::dispatch($meeting->id);

            return;
        }

        TranscribeMeetingAudio::dispatch($meeting->id);
    }
}
