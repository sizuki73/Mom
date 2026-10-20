# Initial Audit — Baseline Repository MoM

Tanggal dokumentasi/verifikasi: **20 Oktober 2026**.

## Identitas dan scope

| Aspek | Baseline |
|---|---|
| Workspace | Repository MoM, Windows / PowerShell |
| Branch / commit aplikasi | `master` / `2677651` — dukungan ping STT OpenRouter |
| Kondisi awal Git | `MOM_DOKUMEN_PENGEMBANGAN.md` untracked, diperlakukan sebagai dokumen masukan pengguna |
| Dasar arah produk | [MOM_DOKUMEN_PENGEMBANGAN.md](../../MOM_DOKUMEN_PENGEMBANGAN.md) |
| Scope review | Source, migration/model, route, konfigurasi non-secret, test, frontend, dokumentasi |
| Scope perubahan sesi | Dokumentasi; tidak mengubah aplikasi, dependency, schema, atau server live |

Audit ini membedakan hasil baru dari catatan audit ZIP dalam dokumen induk. Pernyataan bahwa PHPUnit tidak dapat dijalankan pada environment audit ZIP tidak berlaku otomatis pada workspace lokal ini.

## Metode

1. Baca dokumen induk lengkap dan cocokkan dengan caller/source, bukan hanya docblock.
2. Inventarisasi route/model/job/service/migration/test, serta default konfigurasi tanpa membaca `.env` atau credential.
3. Periksa source framework `Illuminate\Queue\Worker::timeoutForJob()` dan dukungan signal untuk menguji klaim timeout worker vs job.
4. Jalankan baseline test dan pemeriksaan environment di bawah.
5. Pisahkan temuan terverifikasi, risiko dari source, informasi historis, dan TO-BE.

## Perintah yang benar-benar dijalankan

| Perintah | Hasil pada sesi ini |
|---|---|
| `git status --short` | Dokumen induk untracked pada awal; source aplikasi bersih |
| `git log -1 --format="%h %s"` | `2677651 feat: periksa ulang slot stt openrouter dengan ping transkripsi mini` |
| `php -v` | PHP 8.3.30 CLI Windows |
| `composer -V` | Composer 2.10.2 |
| `composer check-platform-reqs` | Semua requirement yang dilaporkan sukses |
| `php artisan --version` | Laravel Framework 13.34.0 |
| `php -m` | DOM, mbstring, XML/XMLWriter, PDO SQLite/MySQL, dan extension terkait tersedia; PCNTL tidak tercantum |
| `ffmpeg -version` | 9.0.1, exit 0 |
| `ffprobe -version` | 9.0.1, berhasil menampilkan versi |
| `php artisan route:list --except-vendor` | 46 route aplikasi |
| `php artisan test` | **160 tests passed, 990 assertions**, durasi 12.263 ms |
| `node --check public/js/mom.js` | Selesai tanpa error sintaks |

Ringkasan keluaran test:

```json
{"tool":"phpunit","result":"passed","tests":160,"passed":160,"assertions":990,"duration_ms":12263}
```

Tes memakai [phpunit.xml](../../phpunit.xml): SQLite `:memory:`, queue `sync`, mail/cache/session test. Hasil platform Composer dapat mencakup pemenuhan extension melalui polyfill; daftar extension native diperiksa terpisah dengan `php -m`.

## Temuan utama

1. Dua job sudah memakai queue `transcribe` dan `generate`, tetapi `dev.bat` belum memilih antrean tersebut.
2. Job mempunyai timeout 7200; fallback `retry_after` repository 90. Environment live tidak diperiksa, sehingga nilai runtime belum dibuktikan pada audit ini.
3. Framework mendahulukan timeout job atas opsi worker. Penjelasan ASIS-05 pada induk perlu koreksi; native Windows tidak mempunyai dukungan PCNTL seperti worker Linux.
4. Pipeline audio belum persistent per chunk; serial STT, cleanup temporary pada `finally`, dan penghapusan original setelah transcript tersimpan membatasi recovery/playback.
5. HTTP error provider tidak otomatis mendapat retry hanya karena job mempunyai tries 2.
6. OpenRouter STT sudah diimplementasikan pada katalog/settings dan jalur multipart. Jumlah model/tarif/kemampuan API live tidak diverifikasi ulang di sini.
7. Frontend live speech menghasilkan teks melalui Web Speech API. Import dokumen/browser share bukan API ingestion/integrasi otomatis server.
8. Intelligence masih Markdown hasil prompt; entity, citation, review, dan cross-meeting memory belum ada.
9. Kekurangan dokumentasi awal: README tidak ada dan AGENTS/CLAUDE masih bootstrap generik. AGENTS/README diperbarui pada scope ini; CLAUDE masih perlu sinkronisasi terpisah.

Detail bukti, prioritas, dan ID temuan: [Gap Analysis](../09_GAP_ANALYSIS.md). Inventory fitur/test: [Feature Map](../08_FEATURE_MAP.md).

## Yang tidak dibuktikan oleh audit ini

- Tidak ada inspeksi `.env`, `docs/credential.md`, data meeting pengguna, atau SSH/config live.
- Tidak menjalankan `migrate`, reset database, paket Boost, atau instalasi dependency.
- Tidak menjalankan E2E browser baru, panggilan AI berbayar, load test audio panjang, atau simulasi restart worker produksi.
- Tidak melakukan schema comparison terhadap MySQL/MariaDB live; migration dan SQLite test tidak membuktikan seluruh perilaku engine produksi.
- Ketersediaan binary tidak sama dengan benchmark semua codec/audio. Catatan 80 file `php -l`/FFmpeg smoke dari audit ZIP adalah hasil historis, bukan hasil baru sesi ini.
- Tidak memeriksa isi ZIP audit lama atau memastikan seluruh secret telah dirotasi.
- Tidak menyatakan sistem bebas vulnerability atau memenuhi seluruh acceptance fase 0.

## Cara memperbarui bukti

Saat baseline aplikasi berubah, catat commit, environment, command, hasil, dan test yang tidak dijalankan. Simpan audit lanjutan bertanggal atau revisi dengan riwayat jelas; jangan mengganti angka hasil lama dengan perkiraan. Perubahan dokumentasi saja tidak membutuhkan pengulangan test runtime kecuali ditemukan klaim/perintah yang perlu dibuktikan lagi.

### Revisi 2026-10-20 — setelah perbaikan GAP-05

Suite bertambah karena pekerjaan resume generasi dan perbaikan test flaky:

| Perintah | Hasil |
|---|---|
| `php artisan test` | **171 tests passed, 1019 assertions** (5× berturut-turut hijau) |
| `vendor/bin/pint --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |

Test flaky pada [UserManagementTest](../../tests/Feature/Admin/UserManagementTest.php) diperbaiki: nama acak faker yang mengandung apostrof tidak cocok dengan `Js::from` yang meng-escape `'` menjadi `\u0027`. Angka 160/990 di atas tetap sebagai catatan audit awal pada commit `2677651`.

### Revisi 2026-10-20 — setelah Fase 1 (pipeline chunk)

| Perintah | Hasil |
|---|---|
| `php artisan test` | **185 tests passed, 1074 assertions** |
| `vendor/bin/pint --test --dirty` | passed |
| `php artisan migrate --force` (MySQL lokal) | `2026_10_20_120000_create_meeting_transcription_tables` DONE |
| Uji manual MySQL | unique `(run_id, chunk_index)` ditolak; cascade `meeting_id` menghapus run + chunk |

Menambah 14 test: pipeline chunk (manifest, klaim atomik, tidak mengulang chunk sukses, finalizer idempoten, run superseded pada jalur inline maupun chunked, jalur inline, jalur chunked generate, recovery) dan penyesuaian `AudioTranscriberTest` setelah pemecahan segmentasi dipindah ke `ChunkPlanner`.

### Revisi 2026-10-20 — setelah retry chunk & wiring resume

| Perintah | Hasil |
|---|---|
| `php artisan test` | **197 tests passed, 1120 assertions** |
| `vendor/bin/pint --test --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |
| Uji manual browser (agent-browser, server lokal) | Tombol "Coba Lagi Transkripsi" tampil dengan judul "1 dari 3 bagian gagal dan masih bisa dicoba ulang"; klik → POST berhasil → notice "Mengulang 1 bagian yang gagal" → status server `transcribing`, `failed_chunks` 0, `can_retry` false |

Menambah 12 test (`TranscriptionRetryTest`): retry hanya me-reset chunk `failed`, chunk `succeeded` utuh, `attempts` kumulatif, batas 3 percobaan, penolakan tanpa run gagal, penolakan milik user lain, endpoint API setara web, objek `transcription` pada status, artefak bertahan saat gagal dan terhapus setelah sukses, artefak run lama terhapus saat superseded.

### Revisi 2026-10-20 — GAP-02 (retry policy) & GAP-09 (SSRF), sinkronisasi CLAUDE.md

| Perintah | Hasil |
|---|---|
| `php artisan test` | **260 tests passed, 1257 assertions** |
| `vendor/bin/pint --test --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |

Perubahan: `NineRouterException` membawa status HTTP; `ProviderErrorClassifier` memisahkan transient (429/5xx) dari permanent; job memakai `tries = 3` dengan backoff 10/30/60 detik. `BaseUrlValidator` menolak skema non-http(s), kredensial dalam URL, alamat privat/metadata, dan memeriksa tiap hop redirect; diterapkan pada `SettingsRequest`, `NineRouterClient`, dan `SettingsController`. `CLAUDE.md` disinkronkan dengan `AGENTS.md` (bukan lagi template Laravel Boost).

Test baru: `ProviderErrorClassifierTest` (12), `ProviderRetryPolicyTest` (4), `BaseUrlValidatorTest` (28), `BaseUrlGuardTest` (9), plus 2 test pada `ChunkedTranscriptionTest` untuk transient vs permanent pada chunk.

Verifikasi manual (server lokal, mock provider di `127.0.0.1:20999` yang selalu membalas HTTP 429):

- Simpan Base URL `http://169.254.169.254/latest`, `http://192.168.1.10/v1`, `file:///etc/passwd`, dan `http://user:pass@example.com/v1` → semuanya ditolak HTTP 422 dengan pesan Bahasa Indonesia; `http://localhost:20128/v1` diterima.
- Probe `GET /settings/models?base_url=http://169.254.169.254/latest` → `success:false` dengan pesan "Alamat tujuan tidak diizinkan."
- Job `TranscribeMeetingAudio` terhadap mock 429 → dicoba ulang 3 kali dengan backoff 10/30/60 detik; status meeting tetap `transcribing` selama percobaan dan baru `failed` setelah percobaan habis, dengan pesan "Layanan AI sedang bermasalah atau membatasi permintaan — beberapa percobaan sudah dicoba, coba lagi beberapa saat lagi." `failed_jobs` mencatat exception asli (HTTP 429).

### Revisi 2026-10-20 — sweep artefak & jadwal recovery (Fase 1 tuntas)

| Perintah | Hasil |
|---|---|
| `php artisan test` | **271 tests passed, 1282 assertions** |
| `vendor/bin/pint --test --dirty` | passed |
| `php artisan schedule:list` | `mom:recover-transcriptions` (setiap 10 menit), `mom:prune-chunk-artifacts` (03:15 harian) |
| Uji manual sweep | 2 direktori orphan + 1 run `succeeded` dihapus; 1 run `processing` dipertahankan; eksekusi kedua idempoten (0 dihapus) |

Test baru: `PruneChunkArtifactsTest` (11) — orphan, run `succeeded`/`superseded`, run `failed` sebelum/sesudah ambang usia, run `pending`/`processing` yang tidak boleh tersentuh, `--dry-run`, idempotensi, `--limit`, dan file di luar `chunks/` yang tidak terpengaruh.

### Revisi 2026-10-20 — retensi audio, transkrip bersegmen, dan pencarian model

| Perintah | Hasil |
|---|---|
| `php artisan test` | **292 tests passed, 1352 assertions** (+7 concurrency ter-skip) |
| `vendor/bin/pint --test --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |
| Uji manual browser (agent-browser) | Kolom "Cari Model" menyaring 9→2 model untuk "gemini"; "Enter" memilih model yang cocok (bukan model tersimpan); pesan "Tidak ada model yang cocok"; daftar penuh kembali saat pencarian dikosongkan; model tersimpan di server (`google/gemini-2.5-pro`) |

Perubahan: `meetings.audio_path` tidak lagi dihapus setelah transkripsi sukses (audio asli dipertahankan untuk playback, ADR 0008); tabel `meeting_transcript_segments` menyimpan segmen beserta `start_ms`/`end_ms`; endpoint `GET /mom/{meeting}/audio` dan `GET /mom/{meeting}/segments` (web + API); pemutar audio di panel dokumen; kolom "Cari Model" untuk chat dan STT; kolom API key menampilkan 20 digit awal dan tidak pernah tertimpa saat provider diganti.

### Revisi 2026-10-20 — prefix 20 digit, sorotan segmen, dan penutupan gap

| Perintah | Hasil |
|---|---|
| `php artisan test` | **298 tests passed, 1385 assertions** (+7 concurrency ter-skip) |
| `vendor/bin/pint --test --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |
| Uji manual browser (agent-browser) | Prefix key tampil tepat 20 karakter (`sk-or-v1-1234567890a`, panjang 20) dan tetap utuh setelah provider diganti; playback berjalan (`paused: false`, `currentTime` maju, `duration` 3 detik, tanpa error); 3 segmen ter-render, klik segmen melompat ke 1.00 detik, seek ke 2.4 detik menyorot segmen ketiga |

Perubahan: prefix API key dinaikkan dari 4 ke 20 karakter **hanya bila key lebih panjang dari 20 karakter** — key yang lebih pendek tidak menampilkan prefix agar key utuh tidak bocor (test keamanan lama tetap hijau). Ditambah sorotan segmen transkrip yang mengikuti posisi playback, `UserFilePurger` untuk penghapusan user, throttle `6,1` pada login API, fallback `retry_after` 7300 detik, penghapusan helper legacy `/models/stt`, dan disk eksplisit di seluruh writer storage.

### Revisi 2026-10-20 — searchable dropdown & perbaikan fidelity transcript

| Perintah | Hasil |
|---|---|
| `php artisan test` | **300 tests passed, 1395 assertions** (+7 concurrency ter-skip) |
| `vendor/bin/pint --test --dirty` | passed |
| `node --check public/js/mom.js` | exit 0 |
| Uji manual browser (agent-browser) | Dropdown model membuka panel pencarian otomatis dengan fokus di kolom pencarian; filter "gemini" → 1 dari 9 cocok; Escape dan klik di luar menutup panel; Enter memilih model yang cocok (`qwen/qwen3.8-max-prime`) dan tersimpan di server; picker STT berfungsi identik |

**Bug fidelity yang ditemukan dan diperbaiki:** `meetings.transcript` ditulis dari dua sumber berbeda — teks provider apa adanya (hasil merge chunk) di satu jalur, dan gabungan ulang teks segmen di jalur lain. Keduanya berbeda (spasi hilang), sehingga isi transcript bergantung pada jalur yang dipakai. Perbaikan: `TranscriptSegmentWriter` hanya menulis segmen; `meetings.transcript` selalu ditulis dari teks provider. Regression test: `TranscriptSegmentTest::test_transcript_keeps_provider_text_not_segment_merge`.

Perubahan UI: pencarian model dipindah dari kotak pencarian terpisah di atas dropdown menjadi panel pencarian yang muncul **saat dropdown aktif** (tombol pemicu + panel berisi kolom pencarian dan daftar opsi). Elemen `<select>` asli tetap ada sebagai sumber nilai supaya seluruh pemanggil lama tidak berubah.

### Revisi 2026-10-20 — perbaikan "Periksa Ulang" gagal 401

**Gejala:** setelah provider OpenRouter dan key diisi, "Periksa Ulang" selalu melaporkan `Chat gagal (HTTP 401)` dan `STT gagal (HTTP 401)` untuk kedua slot.

**Penyebab pertama (operator):** skrip pembersihan data uji pada sesi sebelumnya menulis ulang `api_key` milik akun admin lokal dengan nilai placeholder, sehingga key asli tidak tersimpan lagi. Endpoint `/models` OpenRouter bersifat publik sehingga daftar model tetap muncul, sementara `/chat/completions` dan `/audio/transcriptions` menolak key tersebut dengan 401. Konfirmasi: OpenRouter membalas HTTP 401 untuk `/chat/completions` tanpa key valid.

**Penyebab kedua (bug produk):** kolom API key menampilkan 20 digit awal key tersimpan. Menempelkan key baru **tanpa select-all** menghasilkan `prefix + key_baru` yang tersimpan dan ditolak provider sebagai 401. Diperbaiki dengan dua lapis:

1. Kolom dikosongkan saat diklik (`prepareKeyFieldForInput`), sehingga paste selalu utuh — pola yang sama dengan password manager.
2. Backend menolak key yang berawalan 20 digit awal key lama dengan pesan Bahasa Indonesia ("API key tampak ditempel di belakang 20 digit awal key lama"), sehingga kunci rusak tidak pernah tersimpan.

Verifikasi: test `test_connection_test_sends_the_full_stored_key` membuktikan server mengirim header `Authorization: Bearer <key utuh>`; uji manual browser membuktikan field kosong saat diklik lalu paste tersimpan utuh (`sk-or-v1-NEWKEY-abcd…stuv`), dan paste di belakang prefix ditolak HTTP 422.

### Revisi 2026-10-20 — verifikasi konversi audio & perbaikan ambang inline

**Pertanyaan:** apakah berkas WAV/format lain dikonversi ke MP3 64 kbps?

**Jawaban terverifikasi: hanya berkas besar (> 24 MB).** Berkas ≤ 24 MB dikirim apa adanya (WAV tetap WAV).

| Bukti | Hasil |
|---|---|
| WAV stereo 44,1 kHz 117,76 MiB → `AudioSegmenter::segment()` | 2 segmen: `seg_001.mp3` (4,59 MiB) + `seg_002.mp3` (0,76 MiB) |
| `ffprobe` atas kedua segmen | `codec_name=mp3`, `bit_rate=64000`, `sample_rate=16000`, `channels=1` |
| WAV 10,09 MiB (jalur inline) → body multipart ke `/audio/transcriptions` | Berisi magic `RIFF` (WAV asli), tanpa magic MP3 — tidak dikonversi |
| Perintah ffmpeg di [AudioSegmenter](../../app/Services/AudioSegmenter.php) | `-c:a libmp3lame -b:a 64k -ac 1 -ar 16000` |

**Bug ditemukan & diperbaiki:** ambang inline lama `24 * 1024 * 1024` = **25.165.824 byte** (24 MiB) justru **melebihi** limit unggah provider 25.000.000 byte. Berkas pada rentang 25.000.001–25.165.824 byte (≈ 162 KiB) dikirim apa adanya lalu ditolak provider dengan HTTP 413. Ambang diturunkan menjadi **24.000.000 byte** (desimal) dan dikunci test `AudioTranscriberTest::test_inline_threshold_is_below_provider_limit`.

### Revisi 2026-10-20 — verifikasi concurrency (MySQL + dua worker)

Testsuite baru `tests/Concurrency` (dilewati kecuali `MOE_CONCURRENCY=1`) memakai MySQL sungguhan (`mom_app_concurrency`), queue `database`, mock provider OpenAI-compatible yang mencatat jumlah panggilan STT, dan dua proses `queue:work` nyata.

| Skenario | Hasil |
|---|---|
| Dispatch ganda (2× per chunk + 2× finalizer) | 3 chunk → tepat 3 panggilan STT, 3 baris chunk, transcript tersusun satu kali, status `draft` |
| Dua worker, 6 chunk | 6 panggilan STT, tiap chunk `attempts = 1` (klaim atomik) |
| Worker dibunuh saat request berjalan | Chunk tertinggal `processing` tanpa transcript; `mom:recover-transcriptions` mengembalikannya ke `pending` lalu menjadwalkan ulang → chunk `succeeded`, `attempts = 2`, **panggilan STT = 2** (biaya provider terduplikasi, risiko yang diakui ADR 0004) |

**Bug nyata yang ditemukan dan diperbaiki:** `TranscribeMeetingChunk::updateProgress()` dapat menimpa status terminal meeting. Bila finalizer sudah menulis `draft` sementara satu chunk lain selesai belakangan, progres susulan mengembalikan status ke `transcribing` — meeting menggantung meski transkrip sudah utuh. Perbaikan: pembaruan progres hanya berlaku saat status masih `queued`/`transcribing`. Regression test ada di `ChunkedTranscriptionTest::test_late_chunk_progress_does_not_downgrade_finished_meeting` (diverifikasi gagal tanpa perbaikan).

Catatan operasional: di Windows, `proc_open` dengan perintah string berjalan lewat `cmd.exe`, sehingga `proc_terminate` mematikan cmd.exe dan meninggalkan `php.exe` yatim. Test memakai bentuk array perintah plus `taskkill /T`. Selain itu, job yang di-reserve worker yang mati tetap ada di tabel `jobs` sampai `retry_after` lapse; itu perilaku Laravel yang disengaja dan bukan pekerjaan tertunda.

### Revisi 2026-10-20 — verifikasi kegagalan persist

Testsuite `tests/Concurrency/PersistFailureTest` (4 test) memakai trigger MySQL untuk menyimulasikan kegagalan write secara deterministik.

| Skenario | Hasil |
|---|---|
| Penyimpanan hasil chunk ke DB gagal | Exception dilempar (agar queue mengulang), chunk **tidak** berstatus `succeeded`, transkrip null, klaim dilepas kembali ke `pending`, meeting tidak menjadi `done`/`draft` |
| Pemulihan setelah kegagalan diperbaiki | Chunk yang sama diproses ulang → `succeeded`, transkrip tersimpan, meeting `draft`, transcript sama dengan transkrip chunk |
| Penyimpanan transcript meeting gagal | Transaksi rollback → transcript **tidak** tertulis sebagian, run tidak `succeeded`; finalizer diulang → transcript tertulis utuh sekali |
| Berkas chunk hilang | Chunk `failed` dengan pesan "Berkas bagian audio tidak ditemukan" |

**Bug nyata yang ditemukan dan diperbaiki:** bila penyimpanan hasil chunk ke database gagal, klaim chunk tidak dilepas. Chunk tertinggal di status `processing`, sehingga setiap retry job berikutnya ditolak oleh klaim atomik (hanya `pending` yang boleh diklaim) dan pekerjaannya tidak pernah berjalan — run menggantung tanpa batas. Perbaikan: kegagalan persist melepas klaim (`processing` → `pending`) sebelum exception dilempar, sehingga job dapat dicoba ulang.
