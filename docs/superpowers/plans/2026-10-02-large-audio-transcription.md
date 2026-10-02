# Large Audio Transcription Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Upload audio hingga 1 GB (rapat berjam-jam) tetap berhasil ditranskripsi — ffmpeg memecahnya menjadi segmen ≤10 menit untuk STT (limit 25 MB), progres per bagian mengalir ke bar, dan file asli dihapus otomatis setelah transkrip jadi.

**Architecture:** Dua service baru (`AudioSegmenter` = wrapper ffmpeg, `AudioTranscriber` = pemilih jalur langsung/chunking + cleanup segmen) dipakai bersama oleh dua job (`TranscribeMeetingAudio`, `GenerateMeetingMinutes`). Kolom baru `meetings.progress_percent` (30–95) masuk payload status; client mode transcribe menggerakkan bar dari angka server (crawl jadi cadangan).

**Tech Stack:** Laravel 13, ffmpeg/ffprobe (server & dev), PHPUnit + Http::fake + Mockery, vanilla JS.

**Spec:** `docs/superpowers/specs/2026-10-02-large-audio-transcription-design.md`

## Global Constraints

- Validasi audio: `max:1048576` (KB = 1 GB), pesan `audio.max` = `Ukuran file audio melebihi batas maksimum 1 GB.`, pesan `audio.mimes` = `Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).`
- Threshold chunking: file **> 24 * 1024 * 1024 byte** dipecah; segmen `segment_time 600` detik, mp3 `libmp3lame 64k -ac 1 -ar 16000`.
- Fase progres server: `30 + round(65 * i / N)`, maks 95, `null` di akhir; upload/antre (0–20) tetap di client.
- Timeout: kedua job `$timeout = 3600`; polling client 10 menit (tanpa audio) / 60 menit (`mode === 'transcribe'` atau generate dengan audio).
- File asli dihapus **hanya setelah transkrip sukses**, di **kedua job**; segmen sementara selalu dibersihkan (finally) — termasuk saat gagal.
- `public/css/mom.css` **tidak boleh diubah**; tanpa npm — perilaku JS diverifikasi via browser checklist (pola WebWiringTest); semua copy UI bahasa Indonesia; suite (83 test) tetap hijau; `vendor\bin\pint --test` bersih.
- Test tidak boleh mengalokasikan file 1 GB/101 MB sungguhan → pakai `UploadedFile::fake()->create(name, kilobytes)` (ukuran palsu, file kosong).

## Review Focus

1. **Test lama mengasumsikan audio masih ada setelah transkrip sukses** (`MeetingPipelineTest` bagian `test_transcribe_rejects_oversized_audio` baris 119–151 dan `test_pipeline_completes_and_builds_pdf`) — kalau tidak dibalik, keputusan B tidak aktif tapi test tetap "hijau palsu"/merah. Pin di Task 4 & Task 5 (assert `audio_path` null + `assertMissing`).
2. **Test mengupload 101 MB asli via `ftruncate`** — dengan limit baru file itu lolos validasi sehingga assertion 422 + `Queue::assertNothingPushed` pecah, dan test jadi lambat. Pin di Task 1: ganti dengan `fake()->create(..., 1048577)`.
3. **Gagal di tengah tidak boleh menghapus audio asli** (cleanup finally hanya untuk segmen). Pin di Task 3 (unit: exception STT → tmp kosong, file asli utuh) dan Task 4 (job gagal → `audio_path` masih terisi).
4. **`progress_percent` hanya menggerakkan bar di mode transcribe** — mode generate tidak boleh menampilkan bar; `null` harus jatuh ke crawl. Pin di Task 6 checklist browser (2 skenario) + kode guard `run.mode === 'transcribe'`.
5. **Polling 10 menit lama memutus proses panjang** sebelum selesai. Pin di Task 6: `POLL_MAX_LONG_MS` dipakai untuk transcribe/generate+audio (verifikasi kode + checklist: proses >10 menit tidak berhenti prematur; pesan timeout tanpa durasi hardcode).

---

### Task 1: Validasi 1 GB + pesan Indonesia

**Files:**
- Modify: `app/Http/Requests/StoreMeetingRequest.php:49` + tambah method `messages()`
- Test: `tests/Feature/Meeting/MeetingPipelineTest.php` (metode `test_transcribe_rejects_oversized_audio`, bagian awal baris 73–110)

**Interfaces:**
- Produces: aturan `audio.max:1048576` + pesan Indonesia (Task 4/5 bergantung pada perilaku lolos/tolak ini).

- [ ] **Step 1: Tulis test gagal**

Ganti seluruh blok pembuka `test_transcribe_rejects_oversized_audio` (yang membuat file 101 MB asli via `ftruncate` + blok `$exe`, baris 80–109) menjadi:

```php
$this->actingAs($user)
    ->post('/mom/transcribe', [
        'audio' => UploadedFile::fake()->create('rapat.mp3', 1048577),
    ], ['Accept' => 'application/json'])
    ->assertStatus(422)
    ->assertJson(['message' => 'Ukuran file audio melebihi batas maksimum 1 GB.']);

$this->actingAs($user)
    ->post('/mom/transcribe', [
        'audio' => UploadedFile::fake()->create('program.exe', 64),
    ], ['Accept' => 'application/json'])
    ->assertStatus(422)
    ->assertJson(['message' => 'Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).']);

Queue::assertNothingPushed();
$this->assertDatabaseCount('meetings', 0);

Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Halo dunia'])]);
```

(Blok sukses di bawahnya — `Http::fake` sampai `Queue::assertPushed(..., 2)` — dibiarkan utuh.)

Tambah test baru:

```php
public function test_audio_exactly_1gb_is_accepted(): void
{
    Storage::fake('local');
    Queue::fake();

    $user = $this->userWithAiConfig();

    $this->actingAs($user)->post('/mom/transcribe', [
        'audio' => UploadedFile::fake()->create('rapat.mp3', 1048576),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonStructure(['meeting_id']);

    Queue::assertPushed(TranscribeMeetingAudio::class, 1);
}
```

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=MeetingPipelineTest`
Expected: FAIL — 422 terjadi tapi pesan masih bahasa Inggris (`The audio field must not be greater than...`); test baru fail karena `max:102400` menolak 1 GB.

- [ ] **Step 3: Implement `StoreMeetingRequest`**

Di `rules()`: `'audio' => ['nullable', 'file', 'max:1048576', 'mimes:mp3,wav,m4a,webm,ogg,flac']`.
Tambah method:

```php
public function messages(): array
{
    return [
        'audio.max' => 'Ukuran file audio melebihi batas maksimum 1 GB.',
        'audio.mimes' => 'Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).',
    ];
}
```

- [ ] **Step 4: Jalankan test — PASS**

Run: `php artisan test --filter=MeetingPipelineTest`
Expected: semua PASS (termasuk bagian lama yang belum disentuh — perilaku ≤24 MB tidak berubah di task ini).

- [ ] **Step 5: Commit**

```bash
git add app/Http/Requests/StoreMeetingRequest.php tests/Feature/Meeting/MeetingPipelineTest.php
git commit -m "feat: validasi audio 1 GB dengan pesan bahasa Indonesia"
```

---

### Task 2: Kolom `progress_percent` + payload status

**Files:**
- Create: `database/migrations/2026_10_02_150000_add_progress_percent_to_meetings_table.php`
- Modify: `app/Models/Meeting.php:11-29` (atribut `#[Fillable]`)
- Modify: `app/Http/Controllers/MomController.php:112-123` (method `status`)
- Test: `tests/Feature/Meeting/MeetingPipelineTest.php` (test baru)

**Interfaces:**
- Produces: kolom `meetings.progress_percent` (`unsignedTinyInteger nullable`) + field JSON `progress_percent` di `GET /mom/{id}/status` — Task 4/5 menulis kolom, Task 6 membaca field.

- [ ] **Step 1: Tulis test gagal**

```php
public function test_status_endpoint_exposes_progress_percent(): void
{
    $user = User::factory()->create();

    $running = Meeting::factory()->for($user)->create([
        'status' => 'transcribing',
        'progress_note' => 'Mentranskripsi bagian 3/8…',
        'progress_percent' => 45,
    ]);

    $this->actingAs($user)->get("/mom/{$running->id}/status")
        ->assertOk()
        ->assertJsonStructure(['status', 'progress_note', 'markdown', 'transcript', 'error_message', 'progress_percent'])
        ->assertJsonPath('progress_percent', 45);

    $queued = Meeting::factory()->for($user)->create(['status' => 'queued']);

    $this->actingAs($user)->get("/mom/{$queued->id}/status")
        ->assertOk()
        ->assertJsonPath('progress_percent', null);
}
```

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=test_status_endpoint_exposes_progress_percent`
Expected: FAIL — kolom `progress_percent` tidak dikenal (SQL error) / field tidak ada di JSON.

- [ ] **Step 3: Implement migration + model + endpoint**

Migration: `$table->unsignedTinyInteger('progress_percent')->nullable()->after('progress_note');`
`Meeting`: tambah `'progress_percent'` ke atribut `#[Fillable]`.
`MomController::status`: tambah `'progress_percent' => $meeting->progress_percent,` ke array JSON.

- [ ] **Step 4: Jalankan test + migrate dev**

Run: `php artisan migrate` (DB MySQL dev), lalu `php artisan test --filter=MeetingPipelineTest`
Expected: semua PASS.

- [ ] **Step 5: Commit**

```bash
git add database/migrations app/Models/Meeting.php app/Http/Controllers/MomController.php tests/Feature/Meeting/MeetingPipelineTest.php
git commit -m "feat: kolom progress_percent + payload status meeting"
```

---

### Task 3: `AudioSegmenter` + `AudioTranscriber`

**Files:**
- Create: `app/Services/AudioSegmenter.php`
- Create: `app/Services/AudioTranscriber.php`
- Test: `tests/Unit/AudioTranscriberTest.php`, `tests/Unit/AudioSegmenterTest.php`

**Interfaces:**
- Consumes: `NineRouterClient::transcribe(string $filePath, string $model, string $language): string` (sudah ada), `AiSetting` (`stt_model`, `rec_lang`), disk `local` (root `storage/app/private`).
- Produces (dipakai Task 4/5):
  - `new AudioSegmenter` atau container; `AudioSegmenter::segment(string $inputPath, string $outputDir, int $segmentSeconds = 600): array` → `list<string>` path segmen urut; lempar `RuntimeException` bila ffmpeg tak ada / exit non-zero.
  - `app(AudioTranscriber::class)` → `AudioTranscriber::transcribe(NineRouterClient $client, string $filePath, AiSetting $setting, ?Closure $onProgress = null): string`; `$onProgress(int $i, int $total)` dipanggil **sebelum** STT segmen ke-$i (1-based); segmen sementara di `tmp/segment-*` pada disk `local` **selalu** dibersihkan; file asli tidak disentuh.

- [ ] **Step 1: Tulis test gagal (AudioTranscriber)**

`tests/Unit/AudioTranscriberTest.php` — 4 test:

```php
public function test_small_file_takes_fast_path_without_segmenting(): void
{
    Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'Halo'])]);
    // user + AiSetting lengkap (pola userWithAiConfig), file 1 KB asli di Storage::fake('local')
    $segmenter = $this->mock(AudioSegmenter::class);
    $segmenter->shouldNotReceive('segment');
    $progress = [];
    $out = (new AudioTranscriber(app(AudioSegmenter::class)))
        ->transcribe($client, $path, $setting, function ($i, $t) use (&$progress) { $progress[] = [$i, $t]; });
    $this->assertSame('Halo', $out);
    $this->assertSame([], $progress);
}

public function test_large_file_is_chunked_and_progress_reported(): void
{
    // file asli 25 MB asli (ftruncate satu kali) di Storage::fake
    // segmenter mock: mengembalikan 3 path file kecil yang dibuat di dir segmen yang sama? TIDAK —
    // segmenter menerima $outputDir; mock callback membuat 3 file di $outputDir lalu return path-nya.
    Http::fake(['*/audio/transcriptions' => Http::sequence()
        ->push(['text' => 'Bagian satu.'])->push(['text' => 'Bagian dua.'])->push(['text' => 'Bagian tiga.'])]);
    // assert hasil == "Bagian satu.\nBagian dua.\nBagian tiga."
    // assert $progress == [[1,3],[2,3],[3,3]]
    // assert Storage::disk('local')->allFiles('tmp') == []  (segmen dibersihkan)
}

public function test_stt_failure_cleans_segments_but_keeps_original(): void
{
    // setup sama seperti chunked, Http::fake 401 → NineRouterException
    // expect exception; setelah itu: allFiles('tmp') == [] DAN file asli masih ada
}

public function test_normalization_collapses_extra_blank_lines(): void
{
    // 2 segmen; teks kedua diakhiri "\n\n\n" → hasil trim tanpa ≥3 newline berurutan
}
```

Catatan implementasi mock: `AudioSegmenter` di-mock dengan Mockery; callback `segment` menerima `$outputDir` (parameter kedua) — gunakan `andReturnUsing(fn ($in, $dir) => [...buat file...])`.

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=AudioTranscriberTest`
Expected: FAIL — class `AudioTranscriber` tidak ada.

- [ ] **Step 3: Implement `AudioTranscriber`**

Konstanta `INLINE_MAX_BYTES = 24 * 1024 * 1024`. Algoritma:

```
if (filesize($filePath) <= INLINE_MAX_BYTES) return $client->transcribe($filePath, stt_model, rec_lang);
$rel = 'tmp/segment-'.uniqid();                       // relatif terhadap disk 'local'
$dir = Storage::disk('local')->path($rel);
try {
    $segments = $this->segmenter->segment($filePath, $dir);
    foreach ($segments as $idx => $seg) {
        $onProgress && $onProgress($idx + 1, count($segments));
        $parts[] = $client->transcribe($seg, stt_model, rec_lang);
    }
    return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $parts)));
} finally {
    Storage::disk('local')->deleteDirectory($rel);
}
```

(Constructor: `public function __construct(private AudioSegmenter $segmenter) {}` — container auto-resolve concrete.) `stt_model`/`rec_lang` dari `$setting` persis seperti job sekarang (`rec_lang ?: 'id-ID'`).

- [ ] **Step 4: Jalankan test — PASS**

Run: `php artisan test --filter=AudioTranscriberTest`
Expected: PASS kecuali test normalisasi bila aturan regex berbeda — samakan dengan test.

- [ ] **Step 5: Tulis test AudioSegmenter (integrasi, skip bila tanpa ffmpeg)**

`tests/Unit/AudioSegmenterTest.php`:

```php
public function test_segments_small_wav_into_multiple_files(): void
{
    if (!$this->ffmpegAvailable()) { $this->markTestSkipped('ffmpeg tidak ada di PATH'); }
    // tulis WAV PCM mono 8 kHz, 6,5 detik senyap (header 44 byte + data)
    // $segmenter->segment($wav, $dir, 2);
    // assert count >= 3; tiap file exists, size > 0, nama seg_001.. urut
}

public function test_missing_ffmpeg_throws_clear_error(): void
{
    // segmenter dengan binary path tak valid → RuntimeException berisi 'ffmpeg'
}
```

`AudioSegmenter::segment(string $inputPath, string $outputDir, int $segmentSeconds = 600): array`:
- `is_executable`/`ffmpeg -version` gagal → `RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.')`
- `mkdir($outputDir, 0755, true)` bila belum ada; jalankan perintah di Global Constraints (`-y -i <in> -map 0:a -c:a libmp3lame -b:a 64k -ac 1 -ar 16000 -f segment -segment_time <N> -reset_timestamps 1 <dir>/seg_%03d.mp3`) via `proc_open`/`exec` dengan stderr ditangkap; exit non-zero → `RuntimeException` berisi pesan singkat stderr.
- Return `array_values(glob($outputDir.'/seg_*.mp3'))` (urut); kosong setelah sukses → `RuntimeException('ffmpeg tidak menghasilkan segmen.')`.
- Constructor opsional `public function __construct(private ?string $binary = null) {}` default `'ffmpeg'` (untuk test error).

- [ ] **Step 6: Jalankan semua test baru**

Run: `php artisan test --filter=AudioSegmenterTest; php artisan test --filter=AudioTranscriberTest`
Expected: PASS (test ffmpeg asli PASS di mesin ini yang punya ffmpeg; skip di mesin tanpa ffmpeg).

- [ ] **Step 7: Commit**

```bash
git add app/Services/AudioSegmenter.php app/Services/AudioTranscriber.php tests/Unit/AudioSegmenterTest.php tests/Unit/AudioTranscriberTest.php
git commit -m "feat: segmenter ffmpeg + transcriber chunked bersama"
```

---

### Task 4: Wire `TranscribeMeetingAudio` (progress + hapus audio sukses)

**Files:**
- Modify: `app/Jobs/TranscribeMeetingAudio.php:24,43-61`
- Modify: `app/Jobs/Concerns/HandlesMeetingFailures.php` (catch `RuntimeException`)
- Test: `tests/Feature/Meeting/MeetingPipelineTest.php` (bagian sukses `test_transcribe_rejects_oversized_audio` baris 111–151 + test baru)

**Interfaces:**
- Consumes: `AudioTranscriber::transcribe(client, path, setting, onProgress)` (Task 3), kolom `progress_percent` (Task 2).
- Produces: perilaku `audio_path = null` + file terhapus setelah draft (Task 5 mengikuti pola sama); penanganan `RuntimeException` di trait `HandlesMeetingFailures` (Task 5 memakai trait yang sama).

- [ ] **Step 1: Tulis test gagal**

Di `MeetingPipelineTest`, bagian sukses `test_transcribe_rejects_oversized_audio` — ganti assertion pasca-`handle()` (baris 119–137) menjadi:

```php
$storedPath = $meeting->audio_path;

(new TranscribeMeetingAudio($meeting->id))->handle();

$meeting->refresh();

$this->assertSame('draft', $meeting->status);
$this->assertSame('Halo dunia', $meeting->transcript);
$this->assertSame('Transkripsi selesai (10 karakter)', $meeting->progress_note);
$this->assertNull($meeting->progress_percent);
$this->assertNull($meeting->audio_path, 'File asli harus dihapus setelah transkrip sukses.');
Storage::disk('local')->assertMissing($storedPath);

$oldAudioPath = $meeting->audio_path; // null

$this->actingAs($user)->post("/mom/{$meeting->id}/transcribe", [...])->assertOk()...;

$meeting->refresh();
$this->assertNotNull($meeting->audio_path);
$this->assertNotSame($oldAudioPath, $meeting->audio_path);
Storage::disk('local')->assertExists($meeting->audio_path);
```

(Tambahan: `Http::fake(['*/audio/transcriptions' => ...])` dipertahankan dari blok lama.)

Test kedua — gagal segmenter/ffmpeg memberi pesan jelas, audio asli utuh, tanpa retry:

```php
public function test_segmenter_failure_marks_failed_with_clear_message_and_keeps_audio(): void
{
    Storage::fake('local');
    $user = $this->userWithAiConfig();
    Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');
    $meeting = Meeting::factory()->for($user)->create([
        'transcript' => null, 'audio_path' => 'uploads/meetings/besar.mp3', 'status' => 'queued',
    ]);

    $this->mock(AudioTranscriber::class)->shouldReceive('transcribe')->once()->andThrow(
        new \RuntimeException('ffmpeg tidak ditemukan di server — pasang ffmpeg agar audio besar dapat diproses.'),
    );

    (new TranscribeMeetingAudio($meeting->id))->handle();

    $meeting->refresh();

    $this->assertSame('failed', $meeting->status);
    $this->assertStringContainsString('ffmpeg', (string) $meeting->error_message);
    $this->assertSame('uploads/meetings/besar.mp3', $meeting->audio_path);
    Storage::disk('local')->assertExists('uploads/meetings/besar.mp3');
}
```

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=test_transcribe_rejects_oversized_audio`
Expected: FAIL — `audio_path` masih berisi path setelah `handle()`.

- [ ] **Step 3: Implement job**

- `$timeout = 600` → `3600`.
- Di `runPipeline` callback: `$transcript = app(AudioTranscriber::class)->transcribe($client, Storage::disk('local')->path((string) $meeting->audio_path), $setting, function (int $i, int $total) use ($meeting): void { $meeting->update(['progress_note' => 'Mentranskripsi bagian '.$i.'/'.$total.'…', 'progress_percent' => min(95, 30 + (int) round(65 * $i / $total))]); });` (client dibuat `NineRouterClient::forUser($user)` seperti sekarang).
- Simpan keberhasilan dalam dua langkah: `$stored = $meeting->audio_path;` → update `['transcript', 'status' => 'draft', 'progress_percent' => null, 'progress_note' => ...]` → `Storage::disk('local')->delete($stored)` → `$meeting->update(['audio_path' => null])`.
- Cleanup saat gagal tidak ditulis di job (sudah di `finally` Task 3); audio asli tak disentuh bila exception → otomatis terpelihara.
- **Trait `app/Jobs/Concerns/HandlesMeetingFailures.php`:** tambah catch setelah `NineRouterException`:

```php
} catch (\RuntimeException $e) {
    $meeting->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
}
```

(Tanpa rethrow → tidak retry; kegagalan deterministik seperti "ffmpeg tidak ada" tidak akan berubah dengan retry. Exception koneksi tetap rethrow di catch pertama; `GuzzleConnectException`/`Illuminate ConnectionException` bukan subclass `RuntimeException`.)

- [ ] **Step 4: Jalankan test — PASS**

Run: `php artisan test --filter=MeetingPipelineTest`
Expected: PASS (bagian generate lama `test_pipeline_completes_and_builds_pdf` masih memakai jalur lama → belum terpengaruh).

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/TranscribeMeetingAudio.php tests/Feature/Meeting/MeetingPipelineTest.php
git commit -m "feat: job transkrip memakai transcriber chunked dan hapus audio sukses"
```

---

### Task 5: Wire `GenerateMeetingMinutes` (transcriber + hapus audio sukses)

**Files:**
- Modify: `app/Jobs/GenerateMeetingMinutes.php:27,49-66`
- Test: `tests/Feature/Meeting/MeetingPipelineTest.php` (`test_pipeline_completes_and_builds_pdf` + test baru)

**Interfaces:**
- Consumes: `AudioTranscriber` (Task 3), kolom `progress_percent` (Task 2).
- Produces: perilaku generate+audio identik dengan Task 4.

- [ ] **Step 1: Tulis test gagal**

(a) Di `test_pipeline_completes_and_builds_pdf`: sebelum `handle()`, catat `$audioPath = $meeting->audio_path;`. Sesudahnya tambah:

```php
$this->assertNull($meeting->audio_path, 'File asli harus dihapus setelah transkrip (generate).');
Storage::disk('local')->assertMissing($audioPath);
```

(b) Test baru — job generate memakai transcriber bersama + tetap membersihkan audio walau transkrip dari chunking:

```php
public function test_generate_uses_shared_transcriber_and_cleans_audio(): void
{
    Storage::fake('local');
    Storage::disk('local')->put('uploads/meetings/besar.mp3', 'byte-audio');
    $meeting = Meeting::factory()->for($user)->create([
        'transcript' => null, 'audio_path' => 'uploads/meetings/besar.mp3', 'status' => 'queued',
    ]);
    $this->mock(AudioTranscriber::class)->shouldReceive('transcribe')
        ->once()->andReturn('Transkrip hasil audio besar.');
    Http::fake(['*/chat/completions' => Http::response($sse)]);
    (new GenerateMeetingMinutes($meeting->id))->handle();
    $meeting->refresh();
    $this->assertSame('done', $meeting->status);
    $this->assertSame('Transkrip hasil audio besar.', $meeting->transcript);
    $this->assertNull($meeting->audio_path);
    Storage::disk('local')->assertMissing('uploads/meetings/besar.mp3');
    Http::assertSentCount(1); // hanya chat, STT di-handle transcriber yang dimock
}
```

(`$sse` = pola data SSE yang sama dengan test pipeline; `$user` = `userWithAiConfig()`.)

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=MeetingPipelineTest`
Expected: FAIL — audio masih ada setelah `handle()` / transcriber tidak terpakai.

- [ ] **Step 3: Implement job**

- `$timeout = 1800` → `3600`.
- Blok transkrip (baris 51–64) diganti: `$transcript = app(AudioTranscriber::class)->transcribe($client, Storage::disk('local')->path((string) $meeting->audio_path), $setting, $onProgress)` dengan callback identik Task 4 (note + `min(95, 30 + round(65 * $i / $total))`).
- Setelah transkrip sukses (sebelum `$this->generate(...)`): `Storage::disk('local')->delete($path)` + `$meeting->update(['audio_path' => null])`; note `'Transkripsi selesai (X karakter)'` dipertahankan, `progress_percent` tidak di-set (biarkan callback terakhir / null-kan bersama update transkrip).

- [ ] **Step 4: Jalankan test — PASS**

Run: `php artisan test`
Expected: **seluruh suite PASS** (83 + test baru).

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/GenerateMeetingMinutes.php tests/Feature/Meeting/MeetingPipelineTest.php
git commit -m "feat: job generate memakai transcriber chunked dan hapus audio sukses"
```

---

### Task 6: Client — bar digerakkan server + polling mode-aware

**Files:**
- Modify: `public/js/mom.js` (`tpBar` ~baris 575–635, `handlePollStatus` cabang `transcribing`, `startPolling`, `generate`, `pollTick`, konstanta atas)

**Interfaces:**
- Consumes: field `progress_percent` di payload status (Task 2).
- Produces: perilaku UI untuk checklist browser.

- [ ] **Step 1: Baseline checklist (bukti "belum")**

Buka `/mom` (dev), konsol:
- `typeof tpBar.drive` → `"undefined"` (belum ada)
- `POLL_MAX_LONG_MS` → `undefined`

- [ ] **Step 2: Implement**

1. `tpBar` — tambah method `drive(n)` ke objek yang direturn: `drive: function (n) { stopCrawl(); setPct(n); }` (stopCrawl ada closure; expose di return: `{ show, setPct, startCrawl, drive, hide, reset }`).
2. Konstanta atas: `const POLL_MAX_LONG_MS = 60 * 60 * 1000;`
3. `startPolling(id, mode, sentTranscript, hasAudio = false)` → `pollRun = { id, mode, sentTranscript, hasAudio, startedAt, ... }`.
   - `generate()`: hitung `const hasAudio = !!(recEls.audioFile && recEls.audioFile.files && recEls.audioFile.files[0]);` sebelum `startPolling(...)` → `startPolling(meetingId, 'generate', submittedTranscript, hasAudio)`.
   - handler transcribe → `startPolling(id, 'transcribe', null, true)`.
4. `pollTick`: `const maxMs = (run.mode === 'transcribe' || run.hasAudio) ? POLL_MAX_LONG_MS : POLL_MAX_MS;` (pakai `maxMs`); pesan timeout → `'Proses berlangsung terlalu lama. Periksa worker queue lalu coba lagi.'` (hapus `(&gt;10 menit)`).
5. `handlePollStatus` cabang `transcribing` (mode transcribe saja):

```js
if (run.mode === 'transcribe') {
  if (typeof st.progress_percent === 'number') { tpBar.drive(st.progress_percent); }
  else { tpBar.startCrawl(); }
}
```

(Cabang `queued`/`draft`-tanpa-transkrip tetap `tpBar.setPct(TP.QUEUE)` — `progress_percent` null di status itu.)

- [ ] **Step 3: Verifikasi sintaks**

Run: `node --check public/js/mom.js` → Expected: OK.

- [ ] **Step 4: Checklist E2E chunked (browser dev)**

Prasyarat: `php artisan serve` + `queue:work` + ffmpeg lokal; buat file besar:
`ffmpeg -i "C:\Users\rbasu\AppData\Local\Temp\opencode\live_smoke.wav" -af apad -t 720 "C:\Users\rbasu\AppData\Local\Temp\opencode\rapat_besar.wav"` (±12 menit, >24 MB → ≥2 segmen).

1. Upload → bar 0→20 saat unggah, 20 saat antre.
2. Saat transkripsi: nilai bar **bukan** kenaikan +1 (crawl) melainkan lompatan server (mis. 20→63→95 untuk N=2) dan dot menampilkan `Mentranskripsi bagian i/N…`.
3. Selesai: `#transcribePct` "100%", `tp-done`, `#transkrip` terisi; cek `progress_percent` meeting kembali `null`.
4. Hentikan di tengah → bar reset (regresi).

- [ ] **Step 5: Checklist regresi (browser dev)**

1. File kecil (wav ±7 detik) → jalur langsung: bar tetap memakai crawl 30→95 (progress_percent null) → 100%.
2. Klik *Buat MoM* (tanpa audio) → `#transcribeProgress` tidak pernah muncul; polling pakai `POLL_MAX_MS` 10 menit (verifikasi `pollRun.hasAudio === false` di konsol saat generate berjalan).
3. Generate **dengan** audio besar → `pollRun.hasAudio === true` (cap 60 menit) dan bar tetap tersembunyi.
4. Pesan timeout baru tidak memuat "10 menit" (uji kode/inspeksi string).

- [ ] **Step 6: Suite + pint**

Run: `php artisan test` → PASS semua; `vendor\bin\pint --test` → bersih.

- [ ] **Step 7: Commit**

```bash
git add public/js/mom.js
git commit -m "feat: bar transkrip digerakkan progres server + polling mode-aware"
```

---

## Catatan deploy (di luar task)

Saat diterapkan ke live: pasang ffmpeg (`sudo apt-get install -y ffmpeg`), `client_max_body_size 1G` di nginx vhost + `upload_max_filesize=1G` / `post_max_size=1050M` / `max_execution_time=900` di FPM pool, upload kode + `php artisan migrate` + `config:clear`, lalu **uji unggahan >110 MB** — bila ditolak edge openresty (413), `client_max_body_size` di config edge ikut dinaikkan (perlu akses user ke edge).
