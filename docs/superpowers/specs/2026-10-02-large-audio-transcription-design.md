# Large Audio Transcription — Design Spec

**Tanggal:** 2026-10-02
**Status:** Disetujui user
**Scope:** Upload audio besar (rapat panjang) → transkripsi tetap berhasil tanpa batas durasi praktis.

## Latar Belakang & Masalah

Saat ini unggah audio lewat "Transkrip File Audio" (atau `Buat MoM` dengan audio) ditolak
validasi Laravel `max:102400` (100 MB) di `StoreMeetingRequest.php:49`, dengan pesan error
bahasa Inggris. Kenaikkan limit saja **tidak menyelesaikan apa pun**: provider STT (Groq via
9Router, endpoint multipart `/audio/transcriptions`) hanya menerima **maks 25 MB per
unggahan**; batas 100 MB hanya lewat parameter `url` (tier berbayar, butuh file publik) — di
luar cakupan solusi ini.

Rapat panjang menghasilkan file besar (wav ±2 GB/jam; mp3 128 kbps ±576 MB/jam). Kebutuhan:
durasi tanpa batas praktis, dibatasi storage (disk live 66 GB kosong) dan waktu proses.

**Penting:** STT dipanggil dari **dua job** — `TranscribeMeetingAudio` (Transkrip File Audio)
dan `GenerateMeetingMinutes:51` (Buat MoM dengan audio, transkrip kosong). Solusi berlaku
untuk keduanya.

## Keputusan User

1. **Durasi:** selama mungkin tanpa batas praktis (Opsi C) → wajib **kompresi + pemotongan (chunking)**.
2. **Nasib file asli:** dihapus otomatis setelah transkrip berhasil (Opsi B) — untuk **semua jalur**.
3. **Pagar upload:** maksimum **1 GB** (Opsi A).

## Arsitektur & Alur

```
Browser (XHR apiUpload, bar 0→20%)
  → nginx/FPM (client_max_body_size 1G, upload_max_filesize 1G, post_max_size 1050M)
  → Laravel validasi (max:1048576 KB, pesan bahasa Indonesia)
  → store file asli (storage/app/private/uploads/meetings) → dispatch job
  → AudioTranscriber::transcribe()  [layanan bersama 2 job]
      ukuran ≤ 24 MB  → NineRouterClient::transcribe() langsung
      ukuran > 24 MB  → AudioSegmenter (ffmpeg) → segmen mp3 16 kHz mono ±10 menit (≈5 MB)
                        → transkripsi per segmen, callback progres per bagian
                        → gabung → string transkrip
  → job menyimpan transkrip (status draft / lanjut generate)
  → sukses: hapus file asli + segmen sementara, audio_path = null
  → gagal : segmen sementara tetap dibersihkan (finally), file asli disimpan
```

## Komponen & Perubahan

### 1. Validasi & pesan (`app/Http/Requests/StoreMeetingRequest.php`)

- `'audio' => ['nullable', 'file', 'max:1048576', 'mimes:mp3,wav,m4a,webm,ogg,flac']`
- Pesan custom (bahasa Indonesia):
  - `audio.max` → `Ukuran file audio melebihi batas maksimum 1 GB.`
  - `audio.mimes` → `Format audio tidak didukung (mp3, wav, m4a, webm, ogg, flac).`
- Berlaku untuk web (`/mom/transcribe`, `/mom/generate`) dan API v1 (request yang sama).

### 2. Segmenter (`app/Services/AudioSegmenter.php`) — baru

- Tanggung jawab tunggal: memecah satu file audio menjadi banyak segmen; tidak tahu soal STT.
- Input path file, output daftar path segmen; menulis ke
  `storage/app/private/tmp/segment-<meetingId>/` (dibuat/dibersihkan oleh pemanggil).
- Perintah ffmpeg (satu pass, transcode + split):
  `ffmpeg -y -i <in> -map 0:a -c:a libmp3lame -b:a 64k -ac 1 -ar 16000 -f segment -segment_time 600 -reset_timestamps 1 <tmpdir>/seg_%03d.mp3`
- 16 kHz mono = resolusi yang memang dipakai Whisper (Groq men-downsample ke situ juga);
  64 kbps jauh di atas kebutuhan speech. Hasil 10 menit ≈ 4,8 MB (aman di bawah 25 MB).
- ffmpeg tidak ada di PATH → exception dengan pesan jelas → `error_message` meeting menampilkannya.

### 3. Layanan transkripsi (`app/Services/AudioTranscriber.php`) — baru

- `transcribe(string $filePath, AiSetting $setting, ?Closure $onProgress = null): string`
- Pilih jalur: ≤ 24 MB → langsung; > 24 MB → segmentasi + loop STT per segmen.
- `$onProgress(int $done, int $total)` dipanggil **sebelum** STT segmen berikutnya
  (sehingga UI selalu menunjukkan bagian yang sedang dikerjakan).
- Gabung transkrip: `implode("\n", $parts)` + normalisasi spasi berlebih.
- **Selalu** membersihkan direktori segmen di `finally`; **tidak** menghapus file asli
  (tanggung jawab job setelah sukses — keputusan B).
- Timeout HTTP per panggilan STT tetap 120 detik (sudah ada di `NineRouterClient`) —
  satu segmen 10 menit ≈ beberapa detik di Groq, aman.

### 4. Job `TranscribeMeetingAudio` (`app/Jobs/TranscribeMeetingAudio.php`)

- `$timeout`: 600 → **3600**; `tries=2`, `backoff=10` tetap.
- Memanggil `AudioTranscriber` dengan callback: update meeting
  `status='transcribing'`, `progress_note='Mentranskripsi bagian i/N…'`,
  `progress_percent = 30 + round(65 * i / N)` (maks 95; awal `30` saat mulai).
  Jalur langsung (≤24 MB): `progress_percent` tetap `null` → client memakai crawl
  sebagai penggerak bar (STT file kecil hanya beberapa detik).
- Simpan transkrip → `status='draft'`, `progress_percent=null`,
  note `'Transkripsi selesai (X karakter)'`, **lalu** hapus file asli + `audio_path = null`.

### 5. Job `GenerateMeetingMinutes` (`app/Jobs/GenerateMeetingMinutes.php`)

- `$timeout`: 1800 → **3600**.
- Jalur transkrip-dari-audio (baris 51–57) dialihkan ke `AudioTranscriber` — perilaku
  chunking, progres, dan cleanup identik; `progress_percent` juga diisi (hanya berguna bila
  suatu saat mode generate menampilkan progres; client mode generate tidak memakainya).
- Setelah transkrip sukses: hapus file asli + `audio_path = null` (sebelum lanjut generate).

### 6. Payload status (`MomController` endpoint `/mom/{id}/status`)

- Response meeting memuat `progress_percent` (int|null) dari kolom meeting.
- **Keputusan:** migration baru menambah kolom `progress_percent`
  (`unsignedTinyInteger nullable`) di tabel `meetings`; masuk `fillable` `Meeting`.

### 7. Client (`public/js/mom.js`)

- `handlePollStatus`, mode `transcribe` saja:
  - `st.progress_percent` berupa angka → hentikan crawl, pakai angka itu
    (`tpBar.drive(n)` = stopCrawl + setPct; `drive` ditambahkan ke API `tpBar`).
  - `null` → perilaku sekarang (crawl 30→95 sebagai cadangan).
  - `progress_note` server sudah tampil di dot status (tanpa perubahan).
- Batas polling mode-aware:
  - `POLL_MAX_MS` tetap 10 menit (baseline).
  - `POLL_MAX_LONG_MS = 60 menit` dipakai bila `mode === 'transcribe'` **atau**
    mode `generate` dengan file audio (flag disimpan di `pollRun` saat klik).
  - Pesan timeout tidak lagi memuat durasi hardcode `(>10 menit)` →
    `Proses berlangsung terlalu lama. Periksa worker queue lalu coba lagi.`
- Upload 0→20% tidak berubah (`apiUpload` sudah menangani file raksasa).

### 8. Infrastruktur (deploy live)

- `sudo apt-get install -y ffmpeg` di server.
- nginx vhost `mom.patasindo.com.conf`: `client_max_body_size 1G`.
- FPM pool: `upload_max_filesize = 1G`, `post_max_size = 1050M`, `max_execution_time = 900`.
- Cron queue tidak berubah.
- **Risiko:** edge openresty (103.67.79.98) punya limit body sendiri di luar kendali kita —
  uji dengan unggahan besar setelah deploy; bila edge menolak (413), user perlu menaikkan
  `client_max_body_size` di config edge.

## Error Handling

| Kasus | Perilaku |
|---|---|
| File > 1 GB | Ditolak validasi, pesan Indonesia di notice merah |
| Format tak didukung | Ditolak validasi, pesan Indonesia |
| ffmpeg tidak ada | Job gagal → `error_message` jelas, audio asli tersimpan |
| Segmen gagal STT | Retry job (tries=2, backoff 10s) → bila tetap gagal: `failed` + `error_message` |
| Gagal di tengah | Segmen sementara dibersihkan (finally); audio asli tidak dihapus |
| Sukses (kedua job) | Audio asli + segmen dihapus; `audio_path = null` |
| Polling UI | Berhenti otomatis: 10 menit (tanpa audio) / 60 menit (transkrip atau generate+audio) |

## Testing

PHPUnit — mock `AudioTranscriber`/`NineRouterClient` + fake segmenter, mengikuti pola
`MeetingPipelineTest`; 1 test integrasi ffmpeg asli otomatis skip bila ffmpeg tak ada:

1. Upload fake 1048576 KB diterima; 1048577 KB ditolak dengan pesan Indonesia (`audio.max`).
2. Pesan `mimes` berbahasa Indonesia.
3. Jalur ≤ 24 MB (`TranscribeMeetingAudio`): transkrip tersimpan, **file asli terhapus**,
   `audio_path` null, `progress_percent` null.
4. Jalur > 24 MB (fake segmenter → N file): transkrip = gabungan semua segmen;
   `progress_percent` naik dari 30 ke maks 95 per bagian; file asli + direktori segmen terhapus.
5. Jalur gagal: direktori segmen terhapus, file asli **masih ada**, status `failed` +
   `error_message`.
6. `GenerateMeetingMinutes` dengan audio: chunking terpanggil, file asli terhapus setelah
   transkrip, lanjut generate normal.
7. Response `/mom/{id}/status` memuat `progress_percent`.
8. Integrasi ffmpeg asli (opsional): potong wav sintesis kecil → >1 segmen; skip bila
   `ffmpeg` tidak ada.

Checklist browser (manual, tanpa test runner JS):

1. Unggah audio besar → bar 0→20 selama unggah, 20 saat antre, lalu **mengikuti
   `progress_percent` server** (bukan crawl), dot menampilkan "Mentranskripsi bagian i/N…".
2. Selesai → bar 100%, transkrip terisi, file audio terhapus (verifikasi via storage).
3. Mode `Buat MoM` tidak menampilkan bar (regresi).
4. Hentikan di tengah proses → bar reset (regresi perilaku lama).

## Di Luar Cakupan (YAGNI)

- Resumable upload (bila putus, unggah ulang).
- Kompresi di browser sebelum upload.
- Overlap antar-segmen + dedup teks (risiko kata terpotong tepat di batas 10 menit dianggap
  dapat diterima untuk keperluan notulen).
- UI pemutar audio tersimpan (audio memang dihapus).
- Retry manual dari UI untuk meeting `failed`.
