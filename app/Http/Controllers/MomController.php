<?php

namespace App\Http\Controllers;

use App\Exceptions\NineRouterException;
use App\Http\Requests\StoreMeetingRequest;
use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\TranscriptSegment;
use App\Services\ChunkRetry;
use App\Services\NineRouterClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MomController extends Controller
{
    /**
     * Timeout (detik) khusus ringkasan cepat — plan menetapkan 60, bukan 120.
     */
    private const int QUICK_SUMMARY_TIMEOUT = 60;

    /**
     * Halaman utama MoM (riwayat/detail diisi Task 10).
     */
    public function index(): View
    {
        return view('mom.index');
    }

    /**
     * Riwayat meeting: user biasa hanya miliknya, admin melihat semua.
     */
    public function history(Request $request): JsonResponse
    {
        $user = $request->user();

        $meetings = Meeting::query()
            ->when(! $user->isAdmin(), fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('created_at', 'desc')
            ->get(['id', 'title', 'meeting_date', 'status', 'created_at']);

        return response()->json([
            'success' => true,
            'data' => ['items' => $meetings],
        ]);
    }

    /**
     * Detail lengkap satu meeting untuk mengisi kembali form.
     *
     * Objek `transcription` ditambahkan agar UI dapat menawarkan aksi
     * "Coba Lagi" untuk bagian yang gagal ditranskripsi. Lihat ADR 0003.
     */
    public function show(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        return response()->json([
            'success' => true,
            'data' => array_merge($meeting->toArray(), [
                'transcription' => $this->transcriptionProgress($meeting),
            ]),
        ]);
    }

    /**
     * Simpan perubahan field form (Simpan ke Riwayat).
     */
    public function save(StoreMeetingRequest $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        $meeting->update(Arr::except($request->validated(), 'audio'));

        return response()->json(['success' => true]);
    }

    /**
     * Buat meeting draft tanpa dispatch job — dipakai simpan transkrip live
     * selama perekaman berjalan (POST /mom/draft).
     */
    public function draft(StoreMeetingRequest $request): JsonResponse
    {
        $data = $request->validated();
        unset($data['audio']);

        $meeting = new Meeting($data);
        $meeting->user_id = $request->user()->id;
        $meeting->status = 'draft';

        $meeting->save();

        return response()->json(['meeting_id' => $meeting->id]);
    }

    /**
     * Buat meeting baru dari form (+audio opsional) dan jalankan pipeline MoM.
     * Pre-flight konfigurasi AI gagal → 422 tanpa dispatch job.
     */
    public function generate(StoreMeetingRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! AiSetting::forUser($user)->hasValidConfig()) {
            return response()->json(['message' => 'Pilih model di Pengaturan AI'], 422);
        }

        $data = $request->validated();
        unset($data['audio']);

        $meeting = new Meeting($data);
        $meeting->user_id = $user->id;
        $meeting->status = 'queued';

        if ($request->hasFile('audio')) {
            $meeting->audio_path = $request->file('audio')->store('uploads/meetings');
        }

        $meeting->save();

        GenerateMeetingMinutes::dispatch($meeting->id);

        return response()->json(['meeting_id' => $meeting->id]);
    }

    /**
     * Status pipeline untuk polling: {status, progress_note, markdown, transcript, error_message}.
     *
     * Objek `transcription` memberi tahu clients apakah sebagian bagian gagal
     * dan masih bisa dicoba lagi. Lihat ADR 0003.
     */
    public function status(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        return response()->json([
            'status' => $meeting->status,
            'progress_note' => $meeting->progress_note,
            'progress_percent' => $meeting->progress_percent,
            'markdown' => $meeting->markdown,
            'transcript' => $meeting->transcript,
            'error_message' => $meeting->error_message,
            'transcription' => $this->transcriptionProgress($meeting),
        ]);
    }

    /**
     * Ringkasan progres chunk untuk meeting yang memakai jalur chunk.
     *
     * @return array<string, mixed>|null
     */
    private function transcriptionProgress(Meeting $meeting): ?array
    {
        $run = TranscriptionRun::query()
            ->where('meeting_id', $meeting->id)
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            return null;
        }

        $failedChunks = TranscriptionChunk::query()
            ->where('run_id', $run->run_id)
            ->where('status', TranscriptionChunk::STATUS_FAILED)
            ->get(['chunk_index', 'attempts']);

        $completed = TranscriptionChunk::query()
            ->where('run_id', $run->run_id)
            ->where('status', TranscriptionChunk::STATUS_SUCCEEDED)
            ->count();

        $retryable = $failedChunks->filter(
            fn (TranscriptionChunk $chunk): bool => $chunk->attempts < ChunkRetry::MAX_ATTEMPTS,
        )->count();

        return [
            'run_status' => $run->status,
            'total_chunks' => (int) $run->total_chunks,
            'completed_chunks' => $completed,
            'failed_chunks' => $failedChunks->count(),
            'can_retry' => $run->status === TranscriptionRun::STATUS_FAILED && $retryable > 0,
        ];
    }

    /**
     * Transkripsi audio saja: tanpa {meeting} membuat meeting draft baru,
     * dengan {meeting} mengganti audio lama. Keduanya dispatch job STT.
     */
    public function transcribe(StoreMeetingRequest $request, ?Meeting $meeting = null): JsonResponse
    {
        if (! $request->hasFile('audio')) {
            return response()->json(['message' => 'File audio wajib diunggah.'], 422);
        }

        $file = $request->file('audio');

        if ($meeting === null) {
            $meeting = new Meeting;
            $meeting->user_id = $request->user()->id;
            $meeting->audio_path = $file->store('uploads/meetings');
            $meeting->save();
        } else {
            $oldAudioPath = $meeting->audio_path;
            $meeting->audio_path = $file->store('uploads/meetings');
            $meeting->save();

            if ($oldAudioPath !== null && $oldAudioPath !== '') {
                Storage::disk('local')->delete($oldAudioPath);
            }
        }

        TranscribeMeetingAudio::dispatch($meeting->id);

        return response()->json(['meeting_id' => $meeting->id]);
    }

    /**
     * Coba lagi bagian-bagian audio yang gagal ditranskripsi.
     *
     * Chunk yang sudah berhasil tidak diulang. Lihat ADR 0003.
     */
    public function retryTranscription(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        try {
            $result = app(ChunkRetry::class)->retry($meeting);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'run_id' => $result['run']->run_id,
                'retried_chunks' => $result['retried'],
            ],
        ]);
    }

    /**
     * Ringkas cepat transkrip (sinkron, tier quality_tier_quick, timeout 60 dtk) → {markdown}.
     * Kegagalan upstream dikembalikan sebagai 422 dalam envelope, bukan 500.
     */
    public function quickSummary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transcript' => ['required', 'string'],
        ]);

        $user = $request->user();
        $setting = AiSetting::forUser($user);

        if (! $setting->hasValidConfig()) {
            return response()->json(['message' => 'Pilih model di Pengaturan AI'], 422);
        }

        try {
            $markdown = NineRouterClient::forUser($user)->chatStream(
                [['role' => 'user', 'content' => $this->quickPrompt($data['transcript'])]],
                (string) $setting->chat_model,
                $setting->qualityOptions((string) $setting->quality_tier_quick),
                static fn (): null => null,
                self::QUICK_SUMMARY_TIMEOUT,
            );
        } catch (NineRouterException|ConnectionException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json(['markdown' => $markdown]);
    }

    /**
     * Putar audio asli meeting (streaming inline, 404 bila tidak tersedia).
     *
     * Audio asli dipertahankan setelah transkripsi sukses agar transkrip dapat
     * diikuti secara audio. Lihat ADR 0008.
     */
    public function audio(Request $request, Meeting $meeting): BinaryFileResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);
        abort_unless(
            $meeting->audio_path !== null
                && $meeting->audio_path !== ''
                && Storage::disk('local')->exists($meeting->audio_path),
            404,
        );

        return response()->file(Storage::disk('local')->path($meeting->audio_path), [
            'Content-Type' => $this->audioMime((string) $meeting->audio_path),
            'Content-Disposition' => 'inline; filename="'.$this->downloadName($meeting, 'audio').'"',
        ]);
    }

    /**
     * Segmen transkrip bertimestamp (404 bila transkrip tidak bersegmen).
     */
    public function segments(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        $segments = TranscriptSegment::query()
            ->where('meeting_id', $meeting->id)
            ->orderBy('seq')
            ->get(['seq', 'start_ms', 'end_ms', 'text', 'speaker']);

        if ($segments->isEmpty()) {
            abort(404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'segments' => $segments,
                'audio_url' => $meeting->audio_path !== null && $meeting->audio_path !== ''
                    ? route('mom.meeting.audio', $meeting)
                    : null,
            ],
        ]);
    }

    /**
     * MIME audio berdasarkan ekstensi berkas.
     */
    private function audioMime(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a', 'mp4' => 'audio/mp4',
            'webm' => 'audio/webm',
            'ogg' => 'audio/ogg',
            'flac' => 'audio/flac',
            default => 'application/octet-stream',
        };
    }

    /**
     * Unduh PDF MoM (404 bila meeting belum done / file belum ada).
     */
    public function pdf(Request $request, Meeting $meeting): BinaryFileResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);
        abort_unless(
            $meeting->status === 'done'
                && $meeting->pdf_path !== null
                && $meeting->pdf_path !== ''
                && Storage::disk('local')->exists($meeting->pdf_path),
            404,
        );

        return response()->file(Storage::disk('local')->path($meeting->pdf_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->downloadName($meeting, 'pdf').'"',
        ]);
    }

    /**
     * Unduh markdown MoM sebagai berkas .md (404 bila meeting belum done).
     */
    public function markdown(Request $request, Meeting $meeting): Response
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);
        abort_unless(
            $meeting->status === 'done' && $meeting->markdown !== null && $meeting->markdown !== '',
            404,
        );

        return response($meeting->markdown, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->downloadName($meeting, 'md').'"',
        ]);
    }

    /**
     * Hapus meeting beserta file audio dan PDF-nya.
     */
    public function destroy(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        Storage::disk('local')->delete(
            array_filter([$meeting->audio_path, $meeting->pdf_path])
        );

        $meeting->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Prompt ringkas cepat: tepat 3 bagian (Ringkasan, Keputusan, Tindak Lanjut).
     */
    private function quickPrompt(string $transcript): string
    {
        return 'Anda adalah asisten rapat. Ringkas transkrip berikut ke dalam format Markdown '
            .'dengan tepat tiga bagian: "## Ringkasan", "## Keputusan Penting", dan "## Tindak Lanjut". '
            .'Singkat, padat, profesional, tanpa basa-basi di luar ketiga bagian tersebut. '
            .'Balas hanya dengan Markdown.'
            ."\n\nTranskrip:\n\"\"\"\n{$transcript}\n\"\"\"";
    }

    /**
     * Nama berkas unduhan: MoM-{title}.{ext} (karakter kontrol/kutip dibuang).
     */
    private function downloadName(Meeting $meeting, string $extension): string
    {
        $title = preg_replace('/[\x00-\x1F"]+/', '', (string) $meeting->title) ?? '';

        return "MoM-{$title}.{$extension}";
    }
}
