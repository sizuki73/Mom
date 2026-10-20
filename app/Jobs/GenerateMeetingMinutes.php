<?php

namespace App\Jobs;

use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Services\AudioTranscriber;
use App\Services\MarkdownMerger;
use App\Services\MomPdfGenerator;
use App\Services\NineRouterClient;
use App\Services\PromptBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class GenerateMeetingMinutes implements ShouldQueue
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
        $this->onQueue('generate');
    }

    /**
     * Alur: transkripsi (bila audio & transkrip kosong) → chat streaming → PDF → done.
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
            $client = NineRouterClient::forUser($user);

            if ($meeting->audio_path !== null && trim((string) $meeting->transcript) === '') {
                $meeting->update(['status' => 'transcribing', 'error_message' => null]);

                $transcript = app(AudioTranscriber::class)->transcribe(
                    $client,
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
                    'progress_percent' => null,
                    'progress_note' => 'Transkripsi selesai ('.mb_strlen($transcript).' karakter)',
                ]);

                if ($storedPath !== '') {
                    Storage::disk('local')->delete($storedPath);
                    $meeting->update(['audio_path' => null]);
                }
            }

            $this->generate($meeting, $setting, $client);
        });
    }

    /**
     * Chat streaming tier quality_tier_full dengan throttle update DB 1×/detik,
     * lalu render PDF.
     */
    private function generate(Meeting $meeting, AiSetting $setting, NineRouterClient $client): void
    {
        $meeting->update([
            'status' => 'generating',
            'progress_note' => 'Menyusun MoM…',
            'error_message' => null,
        ]);

        $messages = [['role' => 'user', 'content' => PromptBuilder::build($meeting)]];

        $partial = (string) ($meeting->markdown ?? '');

        if (trim($partial) !== '') {
            $messages[] = ['role' => 'assistant', 'content' => $partial];
            $messages[] = ['role' => 'user', 'content' => 'Lanjutkan tepat dari akhir potongan di atas tanpa mengulang.'];
        }

        $continuation = '';
        $lastSaved = null;

        $result = $client->chatStream(
            $messages,
            (string) $setting->chat_model,
            $setting->qualityOptions((string) $setting->quality_tier_full),
            function (string $chunk) use ($meeting, $partial, &$continuation, &$lastSaved): void {
                $continuation .= $chunk;
                $now = Carbon::now();

                if ($lastSaved === null || $now->greaterThanOrEqualTo($lastSaved->copy()->addSecond())) {
                    $meeting->update([
                        'markdown' => MarkdownMerger::merge($partial, $continuation),
                        'progress_note' => 'Menyusun MoM…',
                    ]);

                    $lastSaved = $now;
                }
            },
        );

        $meeting->update([
            'markdown' => MarkdownMerger::merge($partial, $result !== '' ? $result : $continuation),
        ]);

        $meeting->update([
            'pdf_path' => app(MomPdfGenerator::class)->generate($meeting),
            'status' => 'done',
            'progress_note' => 'Selesai',
            'error_message' => null,
        ]);
    }
}
