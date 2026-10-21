# 01 — Kondisi Aktual

Status: AS-IS • Ditinjau 20 Oktober 2026 • Source baseline `master` / `2677651`.

## Ringkasan

Aplikasi Laravel dengan Blade dan JavaScript biasa. Database menyimpan meeting dan konfigurasi AI per pengguna; dua job memproses transkripsi serta generasi MoM. Antrean database digunakan oleh konfigurasi default, sedangkan PHPUnit memakai antrean sinkron.

| Komponen | Bukti repository / lokal |
|---|---|
| PHP | Constraint `^8.3`; CLI audit 8.3.30 |
| Laravel | Constraint `^13.17`; runtime audit 13.34.0 |
| Database aplikasi | Konfigurasi mendukung MySQL/MariaDB; schema live tidak diperiksa pada audit ini |
| Database test | SQLite `:memory:` sesuai `phpunit.xml` |
| Queue | `database` sebagai fallback konfigurasi; job memilih `transcribe` atau `generate` |
| Audio | FFmpeg/FFprobe; binary lokal audit 9.0.1 |
| PDF | `dompdf/dompdf` dan `league/commonmark` |
| Word | `phpoffice/phpword` (ekspor `.docx`) |
| API auth | Laravel Sanctum; web menggunakan session |
| Frontend aktif | `resources/views/`, `public/js/mom.js`, `public/css/mom.css` |

Sumber dependency: [composer.json](../composer.json), [composer.lock](../composer.lock). Versi runtime audit bukan instruksi menaikkan semua environment ke versi tersebut.

## Fitur tersedia

- Login web/API dan aktivasi akun; admin membuat serta mengelola pengguna.
- CRUD meeting, history, draft, pengisian ulang detail, dan autosave transkrip live.
- Transkrip manual, Web Speech API, import teks dokumen di browser, dan upload audio.
- STT langsung untuk file kecil dan pemrosesan per chunk dengan manifest persisten untuk file besar.
- Audio diunggah bertahap (chunk) ke storage privat, lalu dikonversi ke MP3 lokal lewat `ConvertMeetingAudio` sebelum transkripsi. Audio hasil konversi dipakai ulang saat melanjutkan ke MoM (tanpa unggah ulang).
- Generasi MoM lewat chat streaming; UI mengambil progress/hasil parsial lewat polling.
- Ringkasan cepat sinkron, PDF/Markdown/Word, clipboard, cetak, serta bantuan berbagi WhatsApp/email di browser. Nama berkas unduhan memakai `{Nama Meeting}-{ddmmyyyy}` atau `MoM-{ddmmyyyy}` bila nama kosong.
- Slot Chat/STT terpisah dengan key terenkripsi dan provider/model per user. Kolom API key menampilkan 20 digit awal key yang tersimpan (key yang lebih pendek dari 20 karakter tidak menampilkan prefix agar key utuh tidak bocor); key tidak pernah hilang saat provider diganti. Kolom dikosongkan saat diklik agar paste key baru tersimpan utuh, dan backend menolak key yang ditempel di belakang prefix lama.
- Pencarian model chat dan STT pada modal Pengaturan AI: kolom pencarian muncul saat dropdown model diaktifkan, menyaring daftar dan menampilkan jumlah model yang cocok.
- OpenRouter STT: discovery berbasis output modality dan uji transkripsi mini.
- Audio sumber dikonversi ke MP3 64 kbps mono 16 kHz lewat `ConvertMeetingAudio`; setelah konversi berhasil, berkas sumber otomatis dihapus dan `audio_source_path` dikosongkan. MP3 dipertahankan untuk playback dan pemutar audio di panel dokumen dapat memutar rekaman; segmen transkrip bertimestamp disorot mengikuti posisi playback. MP3 yang lebih tua dari 90 hari dihapus otomatis oleh `mom:prune-meeting-audio` (jadwal 03:30), tanpa menghapus transcript/markdown/PDF.

Rincian route, batas fitur, serta test pemilik: [Feature Map](08_FEATURE_MAP.md).

## Alur yang harus dibedakan

1. **Transkripsi saja:** upload (chunk) → `converting` (`ConvertMeetingAudio`) → `queued` → `TranscribeMeetingAudio` → transcript tersimpan → status `draft`. Tidak otomatis memulai generasi MoM.
2. **Generasi:** `GenerateMeetingMinutes` men-transkripsi lebih dahulu hanya jika audio ada dan transcript kosong, lalu chat → PDF → `done`. Untuk audio besar, transkripsi berjalan asinkron lewat chunk dan job generasi dijadwalkan ulang oleh finalizer.
3. **Transkrip live:** Web Speech API menghasilkan teks di browser, lalu disimpan sebagai draft. Jalur ini bukan arsip rekaman audio server.
4. **Ringkasan cepat:** request sinkron, bukan tahap persisten baru pada pipeline queue.

Status database sekarang: `draft`, `converting`, `queued`, `transcribing`, `generating`, `done`, `failed`. Daftar status pada dokumen target belum menjadi kontrak API.

## Batas reliabilitas

- Audio besar sudah diproses per chunk dengan manifest persisten: klaim atomik, retry per chunk, finalizer idempoten, dan sweep artefak orphan. Chunk yang gagal dapat dicoba ulang lewat `POST /mom/{meeting}/retry-transcription` (maks 3 percobaan per chunk). Recovery chunk menggantung, sweep artefak/staging, dan retensi audio 90 hari berjalan otomatis bila cron `schedule:run` diaktifkan.
- MoM masih memakai seluruh transcript dalam satu alur LLM. Markdown parsial dipertahankan saat generation dilanjutkan, tetapi belum menjadi checkpoint generasi yang andal (belum ada versioning, dan kelanjutan model masih bergantung pada perilaku provider).
- `tries=2` bukan jaminan retry HTTP 429/5xx pada jalur inline. Lihat klasifikasi error di [Audio Transcription](04_AUDIO_TRANSCRIPTION.md). — **Diperbarui:** error transient (429, 5xx) kini di-retry dengan batas 3 percobaan dan backoff 10/30/60 detik; error 4xx lain langsung gagal.
- Base URL provider divalidasi saat disimpan dan saat dipakai; alamat privat/metadata ditolak, router lokal diizinkan ([ADR 0005](adr/0005-validasi-base-url-provider.md)).
- `dev.bat` (Windows dev) kini memilih queue bernama `transcribe,generate`; pada produksi gunakan worker terpisah per queue. `retry_after` fallback repository tetap 90 detik.

## Hasil verifikasi terbaru

Audit lokal menjalankan `php artisan test`: **330 lulus, 1533 assertions** (revisi 21 Oktober 2026 setelah retensi audio 90 hari). Platform requirements Composer lolos; `node --check public/js/mom.js` selesai tanpa error; `route:list --except-vendor` menampilkan 56 route.

Bukti lengkap dan batasnya ada di [Initial Audit](audits/INITIAL_AUDIT.md). Hasil ini tidak membuktikan ketahanan restart worker, performa audio panjang, kualitas AI, atau kesehatan server live.

## Konfigurasi repository vs runtime

Audit ini tidak membaca `.env`, credential, database pengguna, atau SSH live. Nilai `DB_QUEUE_RETRY_AFTER=7300` adalah rekomendasi operasi untuk timeout job 7200 detik, bukan klaim nilai live yang baru diperiksa. Catatan deploy sesi sebelumnya tetap bukti historis, bukan pemeriksaan environment saat ini.

`README.md` memberikan cara menjalankan worker yang sesuai source. Gap default/script dan koreksi terhadap dokumen induk tercatat di [Gap Analysis](09_GAP_ANALYSIS.md).

## Yang masih TO-BE

Persistent chunk, transcript bertimestamp, diarization lintas chunk, entity decisions/action items/risks, AI run ledger, approval, semantic search, Ask This Meeting, dan cross-meeting memory. Lihat [Target Architecture](10_TARGET_ARCHITECTURE.md) dan [Roadmap](11_IMPLEMENTATION_ROADMAP.md).
