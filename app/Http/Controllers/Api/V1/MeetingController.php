<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\MomController as WebMomController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Requests\StoreMeetingRequest;
use App\Jobs\ConvertMeetingAudio;
use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use App\Models\AiSetting;
use App\Models\Meeting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MeetingController extends Controller
{
    public function __construct(private readonly WebMomController $web) {}

    public function index(Request $request): JsonResponse
    {
        if ($request->boolean('all')) {
            return app(EnsureAdmin::class)->handle(
                $request,
                fn (Request $request): JsonResponse => $this->listing($request),
            );
        }

        return $this->listing($request);
    }

    public function store(StoreMeetingRequest $request): JsonResponse
    {
        $data = Arr::except($request->validated(), 'audio');

        $meeting = new Meeting($data);
        $meeting->user_id = $request->user()->id;

        if ($request->hasFile('audio')) {
            // Audio asli dikonversi ke MP3 lebih dulu oleh job konversi.
            $meeting->status = 'converting';
            $meeting->follow_up = 'transcribe';
            $meeting->audio_source_path = $request->file('audio')->store('uploads/meetings');
            $meeting->progress_note = 'Menunggu konversi audio…';
        }

        $meeting->save();

        if ($meeting->audio_source_path !== null) {
            ConvertMeetingAudio::dispatch($meeting->id);
        } elseif ($request->boolean('auto_transcribe')) {
            TranscribeMeetingAudio::dispatch($meeting->id);
        }

        return $this->ok(['meeting_id' => $meeting->id], 'Meeting berhasil dibuat.');
    }

    public function show(Request $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->show($request, $meeting), 'Detail meeting dimuat.');
    }

    public function update(StoreMeetingRequest $request, Meeting $meeting): JsonResponse
    {
        $this->web->save($request, $meeting);

        return $this->ok($meeting, 'Perubahan meeting berhasil disimpan.');
    }

    public function destroy(Request $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->destroy($request, $meeting), 'Meeting berhasil dihapus.');
    }

    public function generate(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        if (! AiSetting::forUser($meeting->user)->hasValidConfig()) {
            return $this->fail('Pilih model di Pengaturan AI', 422);
        }

        $payload = [
            'status' => 'queued',
            'progress_note' => 'Menunggu antrean…',
            'error_message' => null,
        ];

        // Lanjutkan dokumen lama hanya untuk percobaan gagal; status lain mulai dari kosong.
        if ($meeting->status !== 'failed') {
            $payload['markdown'] = null;
            $payload['pdf_path'] = null;
        }

        // Audio yang belum terkonversi harus lewat job konversi lebih dulu.
        $needsConversion = (string) ($meeting->audio_source_path ?? '') !== '';

        if ($needsConversion) {
            $payload['status'] = 'converting';
            $payload['progress_note'] = 'Menunggu konversi audio…';
            $payload['follow_up'] = 'generate';
        }

        $meeting->update($payload);

        if ($needsConversion) {
            ConvertMeetingAudio::dispatch($meeting->id);
        } else {
            GenerateMeetingMinutes::dispatch($meeting->id);
        }

        return $this->ok(['meeting_id' => $meeting->id], 'Pembuatan MoM dijadwalkan.');
    }

    public function status(Request $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->status($request, $meeting), 'Status meeting dimuat.');
    }

    public function transcribe(StoreMeetingRequest $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->transcribe($request, $meeting), 'Transkripsi dijadwalkan.');
    }

    public function retryTranscription(Request $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->retryTranscription($request, $meeting), 'Transkripsi diulang.');
    }

    public function quickSummary(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($meeting->isVisibleTo($request->user()), 404);

        $transcript = $request->input('transcript') ?? $meeting->transcript;

        if (! is_string($transcript) || trim($transcript) === '') {
            return $this->fail('Transkrip belum tersedia — unggah audio dan transkripsi dulu.', 422);
        }

        $request->merge(['transcript' => $transcript]);

        return $this->envelope($this->web->quickSummary($request), 'Ringkasan cepat selesai.');
    }

    public function pdf(Request $request, Meeting $meeting): BinaryFileResponse
    {
        return $this->web->pdf($request, $meeting);
    }

    public function markdown(Request $request, Meeting $meeting): Response
    {
        return $this->web->markdown($request, $meeting);
    }

    public function audio(Request $request, Meeting $meeting): BinaryFileResponse
    {
        return $this->web->audio($request, $meeting);
    }

    public function segments(Request $request, Meeting $meeting): JsonResponse
    {
        return $this->envelope($this->web->segments($request, $meeting), 'Segmen transkrip dimuat.');
    }

    private function listing(Request $request): JsonResponse
    {
        $user = $request->user();
        $all = $request->boolean('all');

        $meetings = Meeting::query()
            ->when(! $all, fn ($query) => $query->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->get(['id', 'title', 'meeting_date', 'status', 'created_at']);

        return $this->ok(['items' => $meetings], 'Daftar meeting dimuat.');
    }
}
