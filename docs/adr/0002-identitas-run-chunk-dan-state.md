# ADR 0002 — Identitas run transkripsi, chunk, dan state pipeline

- Status keputusan: Accepted
- Status implementasi: sebagian diterapkan (2026-10-20) — tabel run/chunk, klaim atomik, dan finalizer idempoten sudah ada; retry chunk gagal permanen dan resume antar-run belum.
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `111b07c`
- Penyetuju: pemilik repository (sesi dokumentasi dan Fase 0, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisites: [ADR 0001](0001-storage-dan-retensi-artefak.md)

## Konteks dan masalah

Pipeline saat ini tidak punya unit kerja yang bisa dilanjutkan. [TranscribeMeetingAudio](../../app/Jobs/TranscribeMeetingAudio.php) memanggil [AudioTranscriber](../../app/Services/AudioTranscriber.php) yang:

1. memotong file besar menjadi segmen di direktori `tmp/segment-{uniqid}/`,
2. memanggil STT **serial** untuk tiap segmen, menyimpan hasil di array `$parts` **di memori**,
3. menggabungkan hasil dan mengembalikan satu string,
4. menghapus seluruh direktori segmen pada blok `finally`.

Akibatnya, satu-satunya granularity retry adalah job utuh. Job timeout 7200 detik, `tries = 2`, backoff 10 detik ([TranscribeMeetingAudio](../../app/Jobs/TranscribeMeetingAudio.php):25). Jika worker mati setelah 5 dari 8 segmen berhasil, keenam hasil itu hilang bersama proses, dan attempt kedua mengulang keenam panggilan STT yang sama — biaya provider terduplikasi tanpa hasil.

Hal yang memperburuk kondisi:

- Direktori segmen memakai `uniqid()`, jadi tidak ada cara menemukan segmen milik suatu run setelah worker mati.
- Tidak ada claimed state. Dua worker yang kebetulan menjalankan job yang sama akan menjalankan STT pada segmen yang sama.
- Error HTTP provider (429/5xx) tidak di-retry; [HandlesMeetingFailures](../../app/Jobs/Concerns/HandlesMeetingFailures.php) menandai meeting `failed` secara langsung. Ini memang pilihan sadar, tetapi bersama tidak adanya resume, satu 429 di tengah audio 2 jam membuang seluruh pekerjaan.
- [GenerateMeetingMinutes](../../app/Jobs/GenerateMeetingMinutes.php) melakukan STT sendiri bila audio ada dan transcript kosong, sehingga dua jalur bisa bersinggungan pada meeting yang sama.

Kebutuhan Fase 1: unit kerja persisten per chunk, identitas run yang eksplisit, claim yang atomik, dan pemetaan state ke enum `meetings` yang sudah dipakai web dan API.

## Scope dan constraint

- Enum `meetings.status` (`draft|queued|transcribing|generating|done|failed`) tidak berubah; web dan API sudah memakainya.
- `meetings.transcript` tetap berisi transcript gabungan lengkap.
- Migration additive, deploy-safe, dan tidak mengedit migration yang sudah dijalankan.
- Tidak menambah dependency Composer.
- Dokumen ini menetapkan kontrak dan identitas, bukan implementasi final seluruh Fase 1. Detail UI, endpoint resume, dan scheduler recovery belum diputuskan.
- Rancangan "job per chunk" mengubah model eksekusi; hari ini chunk diproses serial dalam satu worker. Konkurensi worker tetap diatur oleh `--tries` dan lease queue, bukan oleh tabel.

## Pilihan yang dipertimbangkan

### Bentuk penyimpanan manifest

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Tabel `meeting_transcription_runs` + `meeting_transcription_chunks` (dipilih) | Index unik `(run_id, index)` untuk idempotency; status per chunk bisa di-query; transaksi claim bisa atomik; mudah di-backfill/audit | Dua tabel baru dan satu migration; perlu pemetaan status internal ke status lama |
| B. JSON di kolom `meetings` | Tanpa tabel baru | Dua worker menulis JSON pada row yang sama → lost update; tidak bisa di-index; status per chunk sulit dijaga |
| C. Hanya kolom `meetings` yang ada | Paling murah | Tidak ada identitas chunk, tidak ada claim, tidak ada resume |

### Bentuk state

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Enum `meetings` tetap; state detail di tabel run/chunk, dipetakan ke enum lama (dipilih) | UI dan API existing tidak rusak; status internal boleh kaya | Perlu tabel pemetaan yang harus konsisten |
| B. Perluas enum `meetings` | Representasi status eksplisit di satu tempat | Meruntuhkan kompatibilitas: perlu update UI polling, API, test, dan job |

### Granularitas klaim chunk

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Conditional update `pending → processing` dengan `attempt` dan `claimed_at` (dipilih) | Atomik pada MySQL dan SQLite; mudah di-recovery berdasarkan `claimed_at` | Butuh index pada `(status, claimed_at)` |
| B. `SELECT ... FOR UPDATE` dalam transaksi panjang | Konsisten dengan lock baris | Menahan lock selama panggilan STT berjam-jam; tidak cocok di sini |
| C. Redis/lock eksternal | Cepat | Tambah infrastruktur; tidak konsisten dengan DB sebagai source of truth |

## Keputusan

**Run.** Satu run = satu upaya mentranskripsi satu file audio untuk satu meeting. `run_id` adalah UUID v4, dibuat ketika pipeline dimulai, dan dipakai sebagai:

- nilai unik di tabel run,
- nama direktori chunk (`chunks/{run_id}/`) sesuai [ADR 0001](0001-storage-dan-retensi-artefak.md),
- identitas yang dibawa job ke worker.

Audio baru yang diunggah mengganti run sebelumnya: run lama ditandai `superseded` dan tidak boleh menulis transcript ke `meetings.transcript`.

**Chunk.** Chunk adalah unit kerja STT, bukan arsip audio. Identitas chunk adalah pasangan `(run_id, index)` dengan `index` mulai dari 1 dan berurutan. Chunk menyimpan:

| Kolom | Isi | Catatan |
|---|---|---|
| `run_id` | UUID run | FK logis ke tabel run |
| `index` | integer | UNIQUE bersama `run_id` |
| `status` | `pending` / `processing` / `succeeded` / `failed` | Status detail, terpisah dari enum meetings |
| `attempts` | integer | Bertambah setiap claim |
| `claimed_at` | timestamp nullable | Dasar recovery: claim yang terlalu tua dianggap stale |
| `transcript` | text nullable | Hasil STT; sumber kebenaran per chunk |
| `error_message` | text nullable | Kategori error, tanpa secret |
| `path` | string nullable | Path relatif chunk di disk, bila artefak masih ada |
| `started_at` / `finished_at` | timestamp nullable | Durasi |

**State run.** Run memakai status internal sendiri: `pending` → `processing` → `succeeded` / `failed` / `superseded`. Run `succeeded` berarti seluruh chunk `succeeded` dan transcript gabungan sudah ditulis.

**Mapping ke enum `meetings`.** Status lama tetap dipakai sebagai sinyal untuk UI dan API. Pemetaannya:

| Situasi internal | `meetings.status` | `progress_note` (contoh) |
|---|---|---|
| Run dibuat, chunk belum dikerjakan | `transcribing` | "Menyiapkan bagian 1/N…" |
| Chunk sedang diproses | `transcribing` | "Mentranskripsi bagian i/N…" |
| Semua chunk sukses, transcript ditulis | `draft` (identik dengan hasil STT hari ini) | "Transkripsi selesai (X karakter)" |
| Run gagal permanen | `failed` | pesan error aman |
| Run sukses, lalu generasi berjalan | `generating` | "Menyusun MoM…" |
| Generasi selesai | `done` | "Selesai" |

`draft` setelah STT sukses dipertahankan karena itulah perilaku saat ini ([TranscribeMeetingAudio](../../app/Jobs/TranscribeMeetingAudio.php):75) dan pengguna masih boleh mengedit transcript sebelum generasi. Tidak ada status enum baru.

**Penulisan transcript.** Transcript gabungan ditulis **satu kali** oleh finalizer, bukan oleh job per chunk. Job per chunk hanya menulis baris chunk miliknya. Ini mencegah dua worker menimpa `meetings.transcript` dengan hasil parsial. Finalizer menggabungkan berdasarkan `index` naik dan menulis `meetings.transcript` dalam satu operasi.

**Idempotency dan claim.** Job per chunk memakai conditional update `status = 'pending' → 'processing'` dengan `attempts = attempts + 1` dan `claimed_at = now()`. Bila update tidak menyentuh baris, chunk sudah diklaim worker lain atau sudah selesai; job keluar tanpa memanggil STT.

**Retensi dan cleanup.** Run `succeeded` atau `failed` (permanen) menghapus artefak chunk sesuai [ADR 0001](0001-storage-dan-retensi-artefak.md). Run `processing` dengan `claimed_at` lamau tidak boleh dibersihkan otomatis sebelum ada mekanisme recovery; setelah recovery berjalan, chunk yang gagal permanen dibersihkan.

**Tidak ada perubahan pada jalur inline.** Audio di bawah ambang 24 MiB tetap diproses dalam satu request tanpa tabel run/chunk. Tabel hanya dipakai ketika file harus dipecah. Ini menjaga jalur yang paling sering dipakai tetap sederhana dan murah.

## Kontrak dan invariant

1. `run_id` adalah UUID v4, unik, dan tidak pernah berubah.
2. `(run_id, index)` unik. Insert chunk ganda pada run yang sama harus gagal secara database, bukan diam-diam.
3. `index` mulai dari 1 dan tidak boleh bolong dalam satu run. Run dengan chunk `succeeded` dan index bolong dianggap tidak lengkap dan tidak boleh difinalisasi.
4. Hanya job yang berhasil melakukan claim `pending → processing` boleh memanggil STT untuk chunk itu.
5. `meetings.transcript` hanya ditulis oleh finalizer dan hanya satu kali per run sukses. Job chunk tidak boleh menulis kolom itu.
6. Run yang bukan `succeeded` tidak boleh menghasilkan `meetings.status = 'done'`.
7. Job dari run lama (`superseded`) tidak boleh mengubah `meetings.transcript` maupun `meetings.status`.
8. Pesan `error_message` tidak boleh memuat API key, URL bertoken, atau isi transcript mentah.
9. Setiap transisi status melakukan update berdasarkan `id`/`run_id` yang eksplisit; tidak ada update tanpa filter.
10. Transaksi dipakai untuk operasi yang harus atomik (claim, finalisasi). Panggilan HTTP STT tidak pernah terjadi di dalam transaksi.
11. Chunk yang `succeeded` tidak boleh ditimpa; retry hanya berlaku untuk chunk `failed` atau `pending` yang belum berhasil.
12. Tidak ada perubahan pada enum `meetings.status` selama ADR ini berlaku.

## Konsekuensi

- Dua tabel baru dan satu migration. Ukuran dan index harus mengikuti pola tabel domain lain.
- Jalur audio besar menjadi lebih tahan, tetapi menambah kompleksitas implementasi: claim, finalizer, dan recovery.
- Jalur inline (file kecil) tidak tersentuh, sehingga mayoritas pemakaian tetap seperti sekarang.
- Skema tabel final (nama kolom, tipe, index) perlu dieksplorasi pada langkah 1–2 Fase 1 sebelum migration ditulis. ADR ini menetapkan makna dan invariant, bukan `CREATE TABLE` final.
- `progress_note` tetap dipakai untuk memberi umpan balik, tetapi sumber kebenaran kelengkapan adalah tabel run/chunk, bukan catatan progress.

## Rollout, migrasi, dan rollback

- Urutan: (1) migration additive tabel run/chunk; (2) model + repository; (3) segment planner menulis manifest; (4) job per chunk dengan claim; (5) finalizer idempoten; (6) recovery; (7) cleanup; (8) wiring UI/API bila diperlukan.
- Migration tidak mengubah tabel `meetings`. Tidak ada backfill data lama yang dibutuhkan: tabel baru mulai kosong.
- Deploy saat tabel sudah ada tetapi wiring belum aktif: aplikasi lama tetap berjalan penuh karena tidak ada perubahan perilaku.
- Rollback: kembalikan dispatch ke jalur lama. Tabel run/chunk boleh tetap ada; data di dalamnya bukan data pengguna, dan tidak perlu di-drop saat rollback.
- Bila ada run `processing` yang tertinggal saat rollback, artefak chunk dapat dihapus manual; tidak ada data pengguna yang hilang.

## Verifikasi dan acceptance criteria

- Dua worker yang menerima chunk yang sama: tepat satu yang memanggil STT (claim atomik terverifikasi).
- Worker mati setelah sebagian chunk sukses: attempt berikutnya tidak mengulang chunk `succeeded`; `meetings.transcript` berisi gabungan seluruh chunk tepat satu kali.
- Dispatch job chunk dua kali untuk `run_id`/`index` yang sama: tidak ada dua baris chunk, tidak ada dua panggilan STT.
- Audio baru diunggah saat run lama berjalan: run lama menjadi `superseded`, tidak menimpa transcript.
- Run dengan chunk `failed` tidak pernah menghasilkan `meetings.status = 'done'`.
- Chunk `succeeded` tidak pernah ditimpa oleh attempt berikutnya.
- Error 429 pada satu chunk: chunk itu `failed` dengan pesan aman; chunk lain tetap `succeeded`; transcript gabungan hanya ditulis setelah semua chunk sukses.
- Audio kecil (di bawah ambang): tidak ada baris run/chunk yang dibuat, perilaku dan output tidak berubah.
- Path chunk di luar `chunks/{run_id}/` tidak pernah ditulis.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0001 — Storage dan retensi artefak](0001-storage-dan-retensi-artefak.md)
- [Target Architecture](../10_TARGET_ARCHITECTURE.md) — invarian dan urutan fase.
- [Implementation Roadmap](../11_IMPLEMENTATION_ROADMAP.md) — Fase 1 dan acceptance criteria.
- [Audio Transcription](../04_AUDIO_TRANSCRIPTION.md) — pipeline AS-IS dan klasifikasi retry.
- Tindak lanjut: (a) eksplorasi skema tabel final sebelum migration; (b) keputusan concurrency worker dan batas retry/backoff; (c) kontrak endpoint resume/progress lanjutan; (d) keputusan scheduler recovery untuk claim stale.
