# 02 — Arsitektur Aktual

Status: AS-IS • Baseline source `2677651`, 20 Oktober 2026.

## Peta komponen

```text
Browser (Blade + mom.js)                  API client
        | session + CSRF                      | Sanctum
        v                                     v
routes/web.php                          routes/api.php (/api/v1)
        |                                     |
        +---- MomController <---- API V1 adapters
        |          |
SettingsController |---- Meeting + AiSetting + User ---- Database
        |          |
ProviderCatalog    +---- Database Queue
        |                 |                    |
        |           transcribe queue       generate queue
        |                 |                    |
        |       TranscribeMeetingAudio  GenerateMeetingMinutes
        |                 |                    |
        |                 +-- AudioTranscriber-+
        |                       |              |
        |                 AudioSegmenter   PromptBuilder
        |                    (FFmpeg)          |
        +---------------- NineRouterClient ----+
                                |              |
                            AI providers   MomPdfGenerator
                                               |
                                          Private storage
```

Panah ini menunjukkan dependency/alur, bukan message bus atau pipeline per-chunk yang sudah diimplementasikan.

## Tanggung jawab source

| Komponen | Tanggung jawab |
|---|---|
| [MomController](../app/Http/Controllers/MomController.php) | Web CRUD, dispatch job, polling, ringkasan cepat, dan unduhan |
| [API MeetingController](../app/Http/Controllers/Api/V1/MeetingController.php) | CRUD/aksi API; memakai sebagian method controller web |
| [API Controller](../app/Http/Controllers/Api/V1/Controller.php) | Normalisasi envelope JSON; unduhan tetap respons file |
| [SettingsController](../app/Http/Controllers/SettingsController.php) | Baca/simpan slot AI, discovery model, uji koneksi |
| [StoreMeetingRequest](../app/Http/Requests/StoreMeetingRequest.php) | Validasi input serta guard akses meeting sebelum validasi |
| [Meeting](../app/Models/Meeting.php) | Data meeting dan aturan `isVisibleTo()` |
| [AiSetting](../app/Models/AiSetting.php) | Konfigurasi user, encrypted key, default, quality tier |
| [ProviderCatalog](../app/Services/ProviderCatalog.php) | Preset URL, label, deteksi host, strategi daftar model |
| [NineRouterClient](../app/Services/NineRouterClient.php) | HTTP chat/STT, parsing stream, adapter Gemini, error mapping |
| [AudioTranscriber](../app/Services/AudioTranscriber.php) | Pilih jalur inline/segmen, STT serial, merge teks, cleanup sementara |
| [AudioSegmenter](../app/Services/AudioSegmenter.php) | FFmpeg/FFprobe dan progres encoding |
| [PromptBuilder](../app/Services/PromptBuilder.php) | Format prompt MoM |
| [MomPdfGenerator](../app/Services/MomPdfGenerator.php) | Markdown → HTML → DomPDF → file |

Nama `NineRouterClient` bersifat historis; pemakaiannya mencakup beberapa provider. Jangan membuat integrasi baru dengan menduplikasi business logic hanya untuk mengganti nama vendor.

## Batas proses

- **Request web/API:** validasi, authorization, penyimpanan metadata/audio, dispatch, dan respons ID. Ringkasan cepat serta pemeriksaan provider masih sinkron.
- **Worker:** transkripsi dan generasi panjang. Job mencari meeting berdasarkan ID dan menggunakan setting pemilik meeting.
- **Browser:** perekaman teks live, import dokumen, render Markdown, polling, serta sebagian export/sharing.
- **Database:** state meeting dan queue Laravel. Tidak ada state terpisah untuk tiap segmen STT.
- **Filesystem:** upload, file segmen sementara, dan PDF. Operasi file bukan transaksi atomik bersama database.

## Alur hasil dan status

`GenerateMeetingMinutes` menerima stream SSE dari provider, menulis Markdown parsial sekitar sekali per detik, lalu menghasilkan PDF. Browser tidak menerima SSE provider secara langsung; ia melakukan polling endpoint status.

Status `done` mencakup keberhasilan penyimpanan output dan PDF. Pada transkripsi mandiri, sukses justru kembali ke `draft`, karena pengguna masih dapat mengedit transcript sebelum generasi.

Mapping status/kolom: [Database](03_DATABASE.md). Detail timeout dan kegagalan: [Audio Transcription](04_AUDIO_TRANSCRIPTION.md).

## Antrean dan deployment

Dua job diarahkan melalui constructor `onQueue('transcribe')` atau `onQueue('generate')`. Menjalankan worker hanya pada antrean default tidak cukup dengan konfigurasi default repository. Jalankan dua worker terpisah seperti pada [README](../README.md).

Pemrosesan generasi dengan audio kosong-transcript tetap bisa menjalankan STT di worker `generate`; pemisahan antrean bukan jaminan semua panggilan audio hanya terjadi pada worker `transcribe`.

Antrean database tidak otomatis menyediakan resume per chunk atau perlindungan duplicate dispatch. Penyelesaian job Laravel dan `meeting.status` juga dapat berbeda: exception provider yang ditangani bisa menandai meeting `failed` tanpa masuk `failed_jobs`.

## Storage dan asumsi deployment

[filesystems.php](../config/filesystems.php) menempatkan disk `local` di `storage/app/private`. Sebagian penulisan memakai default disk, sedangkan pembacaan/cleanup memakai `disk('local')`. Gunakan `FILESYSTEM_DISK=local` untuk alur saat ini; mengganti ke S3 memerlukan peninjauan caller dan akses path fisik FFmpeg, bukan hanya mengubah environment.

Direktori `public/` menjadi document root. `storage/` dan `bootstrap/cache/` perlu writable bagi proses aplikasi. Restart worker secara terkontrol setelah perubahan kode karena worker daemon mempertahankan kode di memori.

## Boundary keamanan

Web menggunakan middleware `auth`; API menggunakan `auth:sanctum`; admin memakai middleware tambahan. `Meeting::isVisibleTo()` dan FormRequest merupakan bagian penting authorization, sehingga review akses tidak cukup dengan membaca controller saja.

Provider menerima isi meeting yang dikirim aplikasi. Sanitasi render HTML tidak sama dengan validasi kebenaran keluaran AI atau perlindungan prompt injection. Rincian kontrol dan gap: [Security](07_SECURITY.md).
