<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStorageException;
use App\Exceptions\NineRouterException;
use App\Http\Requests\StoreMeetingRequest;
use App\Jobs\ConvertMeetingAudio;
use App\Jobs\GenerateMeetingMinutes;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\TranscriptSegment;
use App\Services\ChunkedUploadStore;
use App\Services\ChunkRetry;
use App\Services\NineRouterClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Style\ListItem;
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
     * Generate MoM untuk meeting yang sudah ada (mis. setelah transkripsi selesai).
     * Menggunakan audio_path yang sudah ada, tidak butuh upload ulang.
     */
    public function generateFromExisting(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        $user = $request->user();

        if (! AiSetting::forUser($user)->hasValidConfig()) {
            return response()->json(['message' => 'Pilih model di Pengaturan AI'], 422);
        }

        if ($meeting->status === 'generating' || $meeting->status === 'done') {
            return response()->json(['message' => 'Proses MoM sudah berjalan atau selesai.'], 422);
        }

        // Update field dari form (kecuali audio)
        $data = Arr::except($request->validated(), 'audio');
        $meeting->fill($data);

        // Jika sudah ada audio_path, langsung queue generate; jika hanya audio_source_path, queue convert dulu.
        if ($meeting->audio_path) {
            $meeting->status = 'queued';
            $meeting->follow_up = 'generate';
            $meeting->progress_note = 'Menunggu antrean…';
            $meeting->save();

            GenerateMeetingMinutes::dispatch($meeting->id);
        } elseif ($meeting->audio_source_path) {
            $meeting->status = 'converting';
            $meeting->follow_up = 'generate';
            $meeting->progress_note = 'Menunggu konversi audio…';
            $meeting->save();

            ConvertMeetingAudio::dispatch($meeting->id);
        } else {
            return response()->json(['message' => 'Tidak ada audio untuk diproses.'], 422);
        }

        return response()->json(['meeting_id' => $meeting->id]);
    }

    /**
     * Unduh MoM sebagai MS Word (.docx).
     */
    public function downloadDocx(Request $request, Meeting $meeting): BinaryFileResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);
        abort_unless($meeting->markdown, 404, 'MoM belum dibuat.');

        $filename = $this->downloadName($meeting, 'docx');
        $path = storage_path('app/private/pdfs/mom-'.$meeting->id.'-'.Str::random(8).'.docx');

        // Ensure directory exists
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0755, true);
        }

        // Use simple plain-text DOCX generation (most reliable)
        try {
            $this->buildDocxFromMarkdown((string) $meeting->markdown, $path);
            $this->assertValidDocx($path);

            return response()->download($path, $filename)->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            Log::error('DOCX generation failed', [
                'meeting_id' => $meeting->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw new RuntimeException('Gagal membuat file Word: '.$e->getMessage());
        }
    }

    /**
     * Bangun DOCX dari markdown MoM.
     *
     * PhpWord menulis teks lewat writeRaw() secara default (output escaping mati),
     * sehingga karakter seperti <, >, dan & merusak word/document.xml. Escaping
     * diaktifkan dan semua teks dinormalisasi sebelum ditulis.
     */
    private function buildDocxFromMarkdown(string $markdown, string $path): void
    {
        Settings::setOutputEscapingEnabled(true);

        $docx = new PhpWord;
        $docx->setDefaultFontName('Calibri');
        $docx->setDefaultFontSize(11);
        $section = $docx->addSection();

        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $count = count($lines);
        $index = 0;

        while ($index < $count) {
            $trimmed = trim($lines[$index]);

            if ($trimmed === '') {
                $index++;

                continue;
            }

            // Tabel markdown (header + baris pemisah).
            if (str_starts_with($trimmed, '|') && $index + 1 < $count && $this->isTableSeparator($lines[$index + 1])) {
                $index = $this->addMarkdownTable($section, $lines, $index);

                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.*)$/', $trimmed, $matches)) {
                $text = $this->normalizeDocxText($matches[2]);
                if ($text !== '') {
                    $size = match (strlen($matches[1])) {
                        1 => 16,
                        2 => 14,
                        3 => 12,
                        default => 11,
                    };
                    $section->addText($text, ['bold' => true, 'size' => $size]);
                }
                $index++;

                continue;
            }

            if (preg_match('/^([-*_])\1{2,}$/', $trimmed)) {
                $section->addTextBreak();
                $index++;

                continue;
            }

            if (preg_match('/^[-*+]\s+(.*)$/', $trimmed, $matches)) {
                $text = $this->normalizeDocxText($matches[1]);
                if ($text !== '') {
                    $section->addListItem($text);
                }
                $index++;

                continue;
            }

            if (preg_match('/^\d+[.)]\s+(.*)$/', $trimmed, $matches)) {
                $text = $this->normalizeDocxText($matches[1]);
                if ($text !== '') {
                    $section->addListItem($text, 0, null, ['listType' => ListItem::TYPE_NUMBER]);
                }
                $index++;

                continue;
            }

            $text = $this->normalizeDocxText(ltrim($trimmed, '> '));
            if ($text !== '') {
                $section->addText($text);
            }
            $index++;
        }

        $writer = IOFactory::createWriter($docx, 'Word2007');
        $writer->save($path);

        if (! is_file($path) || filesize($path) === 0) {
            throw new RuntimeException('File DOCX kosong setelah ditulis.');
        }
    }

    /**
     * Tambahkan tabel markdown mulai baris $start; kembalikan indeks baris berikutnya.
     *
     * @param  array<int, string>  $lines
     */
    private function addMarkdownTable(object $section, array $lines, int $start): int
    {
        $rows = [];
        $index = $start;
        $count = count($lines);

        while ($index < $count && str_starts_with(trim($lines[$index]), '|')) {
            if (! $this->isTableSeparator($lines[$index])) {
                $rows[] = $this->splitTableRow($lines[$index]);
            }
            $index++;
        }

        if ($rows === []) {
            return $index;
        }

        $columnCount = max(array_map('count', $rows));
        if ($columnCount < 1) {
            return $index;
        }

        $table = $section->addTable([
            'borderSize' => 6,
            'borderColor' => '999999',
            'cellMargin' => 80,
        ]);

        $cellWidth = max(1200, intdiv(9000, $columnCount));

        foreach ($rows as $rowIndex => $cells) {
            $table->addRow();
            $cells = array_pad($cells, $columnCount, '');

            foreach ($cells as $cell) {
                $cellObject = $table->addCell($cellWidth);
                $text = $this->normalizeDocxText($cell);

                foreach (explode("\n", $text) as $paragraph) {
                    $paragraph = trim($paragraph);
                    if ($paragraph === '') {
                        continue;
                    }
                    $cellObject->addText(
                        $paragraph,
                        $rowIndex === 0 ? ['bold' => true] : []
                    );
                }
            }
        }

        $section->addTextBreak();

        return $index;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function isTableSeparator(string $line): bool
    {
        $trimmed = trim($line);

        if ($trimmed === '' || ! str_contains($trimmed, '-')) {
            return false;
        }

        return (bool) preg_match('/^\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?$/', $trimmed);
    }

    /**
     * @return array<int, string>
     */
    private function splitTableRow(string $line): array
    {
        $trimmed = trim($line);
        $trimmed = trim($trimmed, '|');

        $cells = preg_split('/(?<!\\\\)\|/', $trimmed) ?: [];

        return array_map(
            static fn (string $cell): string => str_replace('\\|', '|', trim($cell)),
            $cells
        );
    }

    /**
     * Normalisasi teks agar aman ditulis ke XML Word.
     */
    private function normalizeDocxText(string $text): string
    {
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/<\/?(p|div|li|ul|ol|tr|td|th|table|thead|tbody|h[1-6])\b[^>]*>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);

        $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/', '$1', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]*)`/', '$1', $text) ?? $text;
        $text = preg_replace('/(\*\*|__)(.*?)\1/s', '$2', $text) ?? $text;
        $text = preg_replace('/(\*|_)(?!\s)(.*?)(?<!\s)\1/s', '$2', $text) ?? $text;

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Pastikan seluruh bagian XML di dalam DOCX valid sebelum dikirim ke pengguna.
     */
    private function assertValidDocx(string $path): void
    {
        $zip = new \ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException('File Word tidak dapat dibuka sebagai arsip ZIP.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (! preg_match('/\.(xml|rels)$/i', $name)) {
                    continue;
                }

                $xml = $zip->getFromIndex($index);
                if ($xml === false) {
                    throw new RuntimeException("Bagian {$name} tidak dapat dibaca.");
                }

                libxml_clear_errors();

                $document = new \DOMDocument;
                $loaded = $document->loadXML($xml, LIBXML_NONET);
                $errors = libxml_get_errors();

                if (! $loaded || $errors !== []) {
                    $message = isset($errors[0]) ? trim($errors[0]->message) : 'XML tidak valid';
                    throw new RuntimeException("Bagian {$name} tidak valid: {$message}");
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $zip->close();
        }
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
     *
     * Bila ada audio, berkas先去 konversi ke MP3 lebih dulu; pipeline MoM
     * baru berjalan setelah konversi selesai. Lihat ADR 0007.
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

        if ($request->hasFile('audio')) {
            $meeting->status = 'converting';
            $meeting->follow_up = 'generate';
            $meeting->audio_source_path = $request->file('audio')->store('uploads/meetings');
            $meeting->progress_note = 'Menunggu konversi audio…';
            $meeting->save();

            ConvertMeetingAudio::dispatch($meeting->id);

            return response()->json(['meeting_id' => $meeting->id]);
        }

        $meeting->status = 'queued';
        $meeting->follow_up = 'generate';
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
     * Terima satu bagian berkas audio (chunked upload).
     *
     * Bagian digabung append ke berkas staging; jumlah byte yang sudah diterima
     * dikembalikan agar browser dapat menghitung progres. Lihat ADR 0007.
     */
    public function uploadAudioChunk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'max:64'],
            'chunk' => ['required', 'file'],
        ]);

        $uploadId = (string) $data['upload_id'];
        $chunk = $request->file('chunk');

        try {
            $received = app(ChunkedUploadStore::class)->appendChunk(
                (int) $request->user()->id,
                $uploadId,
                $chunk->getRealPath(),
            );
        } catch (InsufficientStorageException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Kuota penyimpanan server habis. Hapus audio lama atau tingkatkan kuota, lalu unggah ulang.',
            ], 507);
        }

        return response()->json([
            'success' => true,
            'data' => ['upload_id' => $uploadId, 'bytes_received' => $received],
        ]);
    }

    /**
     * Selesaikan unggahan bertahap: gabungkan bagian, buat meeting, jalankan
     * konversi MP3 lalu transkripsi. Lihat ADR 0007.
     */
    public function completeAudioUpload(StoreMeetingRequest $request): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'max:64'],
            'filename' => ['sometimes', 'nullable', 'string', 'max:255'],
            'follow_up' => ['sometimes', 'nullable', 'in:transcribe,generate'],
        ]);

        $store = app(ChunkedUploadStore::class);
        $uploadId = (string) $data['upload_id'];
        $userId = (int) $request->user()->id;

        $extension = strtolower(pathinfo((string) ($data['filename'] ?? ''), PATHINFO_EXTENSION));

        if (! in_array($extension, ['mp3', 'wav', 'm4a', 'webm', 'ogg', 'flac'], true)) {
            $extension = 'mp3';
        }

        $finalPath = $store->finalize($userId, $uploadId, $extension);

        $meeting = new Meeting;
        $meeting->user_id = $request->user()->id;
        $meeting->audio_source_path = $finalPath;
        $meeting->status = 'converting';
        $meeting->follow_up = (string) ($data['follow_up'] ?? 'transcribe');
        $meeting->progress_note = 'Menunggu konversi audio…';

        $validated = Arr::except(
            $request->safe()->only(array_keys($request->safe()->all())),
            ['upload_id', 'filename', 'follow_up', 'audio'],
        );

        $meeting->fill($validated);
        $meeting->save();

        ConvertMeetingAudio::dispatch($meeting->id);

        return response()->json(['meeting_id' => $meeting->id]);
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
            $meeting->status = 'converting';
            $meeting->follow_up = 'transcribe';
            $meeting->audio_source_path = $file->store('uploads/meetings');
            $meeting->progress_note = 'Menunggu konversi audio…';
            $meeting->save();
        } else {
            $oldAudioPath = (string) ($meeting->audio_source_path ?? '');
            $oldConvertedPath = (string) ($meeting->audio_path ?? '');

            $meeting->audio_source_path = $file->store('uploads/meetings');
            $meeting->audio_path = null;
            $meeting->status = 'converting';
            $meeting->progress_note = 'Menunggu konversi audio…';
            $meeting->progress_percent = null;
            $meeting->save();

            if ($oldAudioPath !== '') {
                Storage::disk('local')->delete($oldAudioPath);
            }

            if ($oldConvertedPath !== '') {
                Storage::disk('local')->delete($oldConvertedPath);
            }
        }

        ConvertMeetingAudio::dispatch($meeting->id);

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
     * Nama berkas unduhan: {Nama Meeting}-{Tgl Meeting}.{ext}.
     * Bila nama meeting kosong: MoM-{Tgl Meeting}.{ext}.
     */
    private function downloadName(Meeting $meeting, string $extension): string
    {
        $title = preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/u', ' ', (string) $meeting->title) ?? '';
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');

        $date = $meeting->meeting_date?->format('dmY')
            ?? $meeting->created_at?->format('dmY')
            ?? now()->format('dmY');

        $base = $title !== '' ? "{$title}-{$date}" : "MoM-{$date}";

        return "{$base}.{$extension}";
    }
}
