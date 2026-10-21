# 04 — Audio, Transkripsi, dan Operasi Queue

Status: AS-IS dan panduan operasi • Baseline `2677651`, 20 Oktober 2026.

## Masukan dan jalur pemrosesan

[StoreMeetingRequest](../app/Http/Requests/StoreMeetingRequest.php) menerima `mp3`, `wav`, `m4a`, `webm`, `ogg`, `flac`. Batas validasi `max:4194304` KiB setara **4 GiB**; pesan UI menyebut 4 GB. Batas PHP, web server/proxy, ruang disk, dan kemampuan provider tetap dapat lebih kecil.

- `POST /mom/transcribe` atau `/mom/{meeting}/transcribe` menyimpan audio dan dispatch [TranscribeMeetingAudio](../app/Jobs/TranscribeMeetingAudio.php).
- [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php) melakukan STT sendiri jika audio ada dan transcript kosong. Generasi dengan transcript yang sudah ada melewati STT.
- API v1 menyediakan aksi setara pada meeting yang sudah dibuat; lihat [Feature Map](08_FEATURE_MAP.md).

Transkripsi browser menggunakan Web Speech API adalah jalur berbeda; ia tidak mengunggah arsip audio melalui pipeline ini.

## Inline vs segmentasi

Sumber: [AudioTranscriber](../app/Services/AudioTranscriber.php), [AudioSegmenter](../app/Services/AudioSegmenter.php), [MeetingTranscriber](../app/Services/MeetingTranscriber.php), [ChunkPlanner](../app/Services/ChunkPlanner.php).

| Parameter | Nilai source |
|---|---|
| Ambang inline | **24.000.000 byte** (24 MB desimal) — di bawah limit unggah provider 25 MB |
| Syarat segmentasi | Ukuran file lebih besar dari ambang inline |
| Panjang segment | 600 detik |
| Format hasil | MP3, 64 kbps, mono, 16 kHz |
| Penamaan | `seg_%03d.mp3`, mulai 1; file diurutkan menurut nama |
| Lokasi chunk | `chunks/{run_id}/` pada disk `local` |
| Panggilan STT | Satu chunk per job `TranscribeMeetingChunk` |
| Merge | Digabung oleh finalizer berdasarkan `chunk_index` naik |

**Berkas kecil (≤ 24 MB) dikirim apa adanya** — tanpa konversi. Jadi WAV tetap WAV, M4A tetap M4A, dan seterusnya, sesuai format aslinya. **Konversi ke MP3 64 kbps hanya terjadi pada berkas besar** (> 24 MB), yang dipecah menjadi segmen 600 detik.

Bukti empiris (ffmpeg 9.0.1, 20 Oktober 2026): WAV stereo 44,1 kHz 117,76 MiB dipecah menjadi 2 segmen; `ffprobe` pada hasil segmen melaporkan `codec_name=mp3`, `bit_rate=64000`, `sample_rate=16000`, `channels=1`. Berkas kecil 10,09 MiB dikirim ke endpoint STT dengan header RIFF WAV apa adanya.

**Catatan satuan:** ambang inline sengaja memakai satuan desimal (24.000.000 byte) agar selalu di bawah limit unggah provider 25.000.000 byte. Nilai lama 24 * 1024 * 1024 = 25.165.824 byte (24 MiB) justru **melebihi** limit provider, sehingga berkas pada rentang 25.000.001–25.165.824 byte sempat dikirim apa adanya dan ditolak provider dengan HTTP 413. Ambang ini kini dikunci oleh test `AudioTranscriberTest`.

FFmpeg dijalankan dengan `proc_open`; stdout/stderr dialihkan ke file untuk menghindari pipe penuh. FFprobe dipakai untuk menghitung progress encoding. Bila durasi tidak terbaca, progress encoding granular dapat tidak tersedia; itu berbeda dari kegagalan STT.

## Pipeline chunk (Fase 1)

Audio besar tidak lagi diproses serial dalam satu job. Alurnya:

1. [ChunkPlanner](../app/Services/ChunkPlanner.php) membuat run (UUID v4) dan baris chunk, lalu memotong audio ke `chunks/{run_id}/`.
2. Tiap chunk didispatch sebagai job [TranscribeMeetingChunk](../app/Jobs/TranscribeMeetingChunk.php) di queue `transcribe`.
3. Job memakai klaim atomik: conditional update `pending → processing` dengan `attempts` dan `claimed_at`. Worker kedua pada chunk yang sama keluar tanpa memanggil STT.
4. Chunk `succeeded` tidak pernah diproses ulang; `attempts` bertambah hanya saat klaim.
5. Saat seluruh chunk selesai, [FinalizeMeetingTranscript](../app/Jobs/FinalizeMeetingTranscript.php) menggabungkan transcript berdasarkan `chunk_index`, menulis `meetings.transcript` **satu kali**, dan menghapus artefak chunk.
6. Bila run memakai `follow_up = generate`, finalizer menjadwalkan ulang [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php) untuk tahap generasi.

Audio kecil tetap memakai jalur inline: satu permintaan STT, tanpa tabel run/chunk.

Recovery: `php artisan mom:recover-transcriptions` mengembalikan chunk yang klaimnya terlalu lama ke status `pending` lalu menjadwalkannya ulang, dan menjalankan finalizer untuk run yang seluruh chunk-nya selesai tetapi belum difinalisasi.

Sweep artefak: `php artisan mom:prune-chunk-artifacts` menghapus direktori di bawah `chunks/` yang tidak punya run, run-nya `succeeded`/`superseded`, atau run-nya `failed` dan sudah lebih tua dari ambang (default 7 hari, ubah dengan `--older-than-days`). Run `pending`/`processing` tidak pernah tersentuh. Opsi `--dry-run` menampilkan rencana tanpa menghapus, `--limit` membatasi jumlah direktori per eksekusi (default 200).

Penjadwalan otomatis (butuh cron `* * * * * php artisan schedule:run`):

| Task | Jadwal |
|---|---|
| `mom:recover-transcriptions` | Setiap 10 menit |
| `mom:prune-chunk-artifacts` | Setiap hari pukul 03:15 |
| `mom:prune-meeting-audio` | Setiap hari pukul 03:30 |

Tanpa cron, ketiga perintah tetap dapat dijalankan manual. Lihat [ADR 0006](adr/0006-retensi-artefak-dan-penjadwalan-recovery.md) dan [ADR 0009](adr/0009-retensi-audio-90-hari.md).

## Retry chunk yang gagal

Saat satu chunk gagal permanen, run dan meeting ditandai `failed`, tetapi chunk yang sudah berhasil tetap menyimpan transkritnya. Artefak audio chunk **dipertahankan** agar bagian yang gagal dapat dicoba lagi tanpa memotong ulang audio.

- Endpoint web: `POST /mom/{meeting}/retry-transcription`.
- Endpoint API: `POST /api/v1/meetings/{meeting}/retry-transcription`.
- Service: [ChunkRetry](../app/Services/ChunkRetry.php).

Perilaku retry:

| Aspek | Nilai |
|---|---|
| Chunk yang di-reset | Hanya berstatus `failed` |
| Chunk `succeeded` | Tidak pernah disentuh; transkrit tidak ditimpa |
| `attempts` | Kumulatif, tidak direset |
| Batas percobaan | 3 kali per chunk ([ChunkRetry::MAX_ATTEMPTS](../app/Services/ChunkRetry.php)) |
| Run | Kembali dari `failed` ke `processing` |
| Meeting | Kembali ke `transcribing`, `error_message` dikosongkan |
| Judul gagal | HTTP 422 dengan pesan Bahasa Indonesia |

Kontrak status (web dan API) menambah objek `transcription`:

```json
"transcription": {
  "run_status": "failed",
  "total_chunks": 8,
  "completed_chunks": 6,
  "failed_chunks": 1,
  "can_retry": true
}
```

`transcription` bernilai `null` bila meeting belum pernah memakai jalur chunk. Keputusannya tercatat di [ADR 0003](adr/0003-retry-chunk-gagal-dan-kontrak-resume.md).

## Penyimpanan dan lifecycle

Dengan `FILESYSTEM_DISK=local`:

| Artefak | Lokasi relatif disk local | Lifecycle aktual |
|---|---|---|
| Upload asli | `uploads/meetings/` | Disimpan saat upload; dihapus otomatis setelah konversi MP3 berhasil |
| Audio MP3 | `uploads/meetings/{id}.mp3` | Hasil konversi 64 kbps mono 16 kHz; dipakai untuk STT/playback; dihapus otomatis setelah 90 hari |
| Chunk terpotong | `chunks/{run_id}/` | Dibuat untuk file besar; dihapus finalizer setelah run terminal |
| Transcript | `meetings.transcript` | Ditulis satu kali oleh finalizer (jalur chunk) atau langsung (jalur inline) |
| PDF | `pdfs/mom-{id}.pdf` | Dibuat saat generasi; dihapus saat meeting dihapus melalui controller |

Root local adalah `storage/app/private`. Pada exception biasa, cleanup segment tetap berjalan; hard kill/power loss dapat meninggalkan temporary files.

Upload pengganti menghapus path audio lama. Penghapusan user memakai cascade database; belum ada cleanup file yang setara dengan `MomController::destroy()`. Retensi audio MP3 90 hari (`mom:prune-meeting-audio`, 03:30) dan sweep staging/chunk (`mom:prune-chunk-artifacts`, 03:15) sudah terjadwal; inventory orphan menyeluruh belum ada.

## Perintah pemeliharaan

| Perintah | Fungsi |
|---|---|
| `mom:recover-transcriptions` | Kembalikan chunk menggantung ke antrean dan finalisasi run yang lengkap (setiap 10 menit) |
| `mom:prune-chunk-artifacts` | Hapus artefak chunk terminal/orphan dan staging unggahan >24 jam (03:15) |
| `mom:prune-meeting-audio` | Hapus MP3 hasil konversi yang lebih tua dari 90 hari; transcript/markdown/PDF tetap (03:30) |

Semua mendukung `--dry-run` bila tersedia; lihat `php artisan schedule:list`.

## Queue dan timeout

| Lapisan | Nilai source / perilaku |
|---|---|
| Job transkripsi | Queue `transcribe`, timeout 7200 detik, tries 2, backoff 10 detik |
| Job generasi | Queue `generate`, timeout 7200 detik, tries 2, backoff 10 detik |
| Client STT multipart biasa | 120 detik per request |
| Client STT Gemini | 1800 detik per request |
| Uji provider/settings | 10 detik per request |
| Database queue retry_after | `DB_QUEUE_RETRY_AFTER`, fallback source **7300 detik** (database, beanstalkd, redis) |
| UI polling | Batas umum 10 menit; audio 60 menit; berhenti polling bukan pembatalan job |

Laravel `Worker::timeoutForJob()` mendahulukan timeout pada job, lalu memakai opsi worker sebagai fallback. Jadi `--timeout=1800` tidak otomatis membatasi job ber-timeout 7200 menjadi 1800. Enforcement timeout berbasis signal bergantung PCNTL; native Windows tidak boleh dianggap setara worker Linux.

`retry_after` adalah lease/reservation queue, bukan timeout HTTP atau jeda retry. Ia harus lebih besar dari waktu eksekusi maksimum efektif dengan margin agar job yang masih berjalan tidak diambil worker lain. Untuk timeout job 7200, fallback konfigurasi adalah **7300 detik** (lihat [queue.php](../config/queue.php)); `dev.bat` dan `.env` development memakai nilai yang sama. Nilai runtime produksi tetap perlu diverifikasi terpisah.

Jalankan dua proses terpisah:

```sh
php artisan queue:work database --queue=transcribe --tries=2 --timeout=7200
php artisan queue:work database --queue=generate --tries=2 --timeout=7200
```

`dev.bat` (Windows dev) kini menjalankan worker dengan `--queue=transcribe,generate` dan `DB_QUEUE_RETRY_AFTER=7300`. Gunakan perintah worker terpisah pada produksi sampai skrip diselaraskan penuh. Jika terdapat job lain di antrean `default`, sediakan worker terpisah atau konfigurasi konsumsi yang sesuai. Environment web dan worker harus memakai database/config yang sama.

## Apa yang di-retry?

[HandlesMeetingFailures](../app/Jobs/Concerns/HandlesMeetingFailures.php) membedakan:

| Kegagalan | Hasil saat ini |
|---|---|
| ConnectionException/Guzzle ConnectException, termasuk wrapper yang dikenali | Dilempar kembali; queue dapat mencoba ulang sesuai tries/backoff |
| Error HTTP transient (408, 425, 429, 500, 502, 503, 504) | Dilempar kembali; queue mencoba ulang dengan backoff 10/30/60 detik |
| Error HTTP permanent (400, 401, 403, 404, 413, 422, 4xx lain) | Meeting ditandai `failed`; tidak di-retry |
| RuntimeException tanpa status HTTP | Meeting ditandai `failed` |
| Exception tak tertangani / upaya habis | Callback `failed()` memperbarui meeting |

Klasifikasi status ada di [ProviderErrorClassifier](../app/Services/ProviderErrorClassifier.php); keputusannya di [ADR 0004](adr/0004-klasifikasi-error-dan-kebijakan-retry.md).

Pada jalur chunk, kegagalan transient melepas klaim chunk (kembali ke `pending`) lalu error dilempar agar queue mencoba ulang **chunk itu saja**. Chunk `succeeded` tidak pernah diproses ulang. Kegagalan *persist* (database tidak dapat menyimpan hasil chunk) juga melepas klaim sebelum error dilempar, sehingga chunk tidak menggantung di status `processing` dan tetap dapat dicoba ulang. Error permanen menandai chunk `failed`; chunk lain yang sedang berjalan tetap boleh selesai.

Batas percobaan per job adalah 3, dengan backoff 10, 30, dan 60 detik. Pada jalur chunk, kolom `attempts` menghitung klaim (otomatis maupun manual) dan dibatasi 3 sesuai [ADR 0003](adr/0003-retry-chunk-gagal-dan-kontrak-resume.md).

## Troubleshooting

1. **Lama menunggu antrean:** cek queue job (`transcribe`/`generate`), worker aktif, config cache, dan koneksi database yang sama. Worker default saja bisa melewatkan job bernama.
2. **Proses tampak terulang:** periksa reservation `retry_after`, timeout job efektif, duplicate dispatch, dan supervisor/process manager. Jangan memulai banyak worker tanpa memeriksa lease.
3. **Audio besar gagal sebelum job:** cek upload PHP/web server, MIME, ruang disk, dan writable private storage.
4. **Segmentasi gagal:** pastikan FFmpeg/FFprobe tersedia di PATH milik worker, `proc_open` diperbolehkan, serta codec tersedia.
5. **HTTP 401/429/5xx:** periksa slot/provider/model dan kategori error; jangan menganggap tries job sudah menangani rate limit.
6. **UI berhenti tetapi job masih aktif:** cek status persisted dan worker; tidak ada route cancel saat ini. Mengulangi klik dapat menambah pekerjaan. Saat pemantauan browser berhenti (10/60 menit), pesan peringatan menjelaskan bahwa worker masih dapat menyelesaikan proses di server.
7. **Chunk menggantung di `processing`:** jalankan `php artisan mom:recover-transcriptions` untuk mengembalikan klaim lama ke `pending` dan menjadwalkannya ulang.

Tes terkait: [AudioSegmenterTest](../tests/Unit/AudioSegmenterTest.php), [AudioTranscriberTest](../tests/Unit/AudioTranscriberTest.php), [JobQueueRoutingTest](../tests/Unit/JobQueueRoutingTest.php), [HandlesMeetingFailuresTest](../tests/Unit/HandlesMeetingFailuresTest.php), [MeetingPipelineTest](../tests/Feature/Meeting/MeetingPipelineTest.php), [ChunkedTranscriptionTest](../tests/Feature/Meeting/ChunkedTranscriptionTest.php).

Rancangan pengganti yang resumable: [Target Architecture](10_TARGET_ARCHITECTURE.md). Perubahan konfigurasi/script yang masih diperlukan: [Gap Analysis](09_GAP_ANALYSIS.md).
