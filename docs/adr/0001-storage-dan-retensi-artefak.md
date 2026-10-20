# ADR 0001 — Storage dan retensi artefak audio

- Status keputusan: Accepted
- Status implementasi: sebagian diterapkan (2026-10-20) — lokasi `chunks/{run_id}/` sudah dipakai; audio asli dihapus setelah transkripsi sukses.
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `111b07c`
- Penyetuju: pemilik repository (sesi dokumentasi dan Fase 0, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisites: [ADR 0002](0002-identitas-run-chunk-dan-state.md)

## Konteks dan masalah

Pipeline transkripsi hari ini menyimpan artefak di disk `local` (root `storage/app/private`) dengan tiga lokasi: upload asli `uploads/meetings/`, segmen sementara `tmp/segment-{uniqid}/`, dan PDF `pdfs/mom-{id}.pdf`. Bukti: [AudioTranscriber](../../app/Services/AudioTranscriber.php), [AudioSegmenter](../../app/Services/AudioSegmenter.php), [MomPdfGenerator](../../app/Services/MomPdfGenerator.php), [MomController](../../app/Http/Controllers/MomController.php).

Tiga fakta yang membatasi pilihan storage:

1. FFmpeg dijalankan lewat `proc_open` dengan path input absolut. Segmentasi hanya bisa jalan bila file ada di filesystem lokal worker ([AudioSegmenter](../../app/Services/AudioSegmenter.php):55).
2. Web dan worker saat ini berjalan pada host yang sama. Tidak ada bukti infra multi-host, sehingga asumsi shared filesystem belum harus dipenuhi sekarang, tetapi juga belum boleh dikecualikan.
3. Sebagian writer memakai disk default (`Storage::put` pada [MomPdfGenerator](../../app/Services/MomPdfGenerator.php):38) sementara reader dan cleanup memakai `Storage::disk('local')` eksplisit. Default disk saat ini `local`, sehingga konsisten secara praktis, tetapi tidak terenkapsulasi.

Fase 1 membutuhkan artefak chunk yang bertahan melewati job (retry per chunk, recovery setelah worker mati). Artefak itu harus punya lokasi, nama, dan aturan cleanup yang deterministik, bukan `uniqid()` di `finally`.

Audio asli dihapus segera setelah transcript berhasil disimpan ([TranscribeMeetingAudio](../../app/Jobs/TranscribeMeetingAudio.php):81). Itu adalah kebijakan retensi yang perlu dipertahankan atau diubah secara eksplisit, bukan dibiarkan sebagai efek samping.

## Scope dan constraint

- Migration additive; tidak mengubah enum status `meetings` yang dikonsumsi web dan API.
- `meetings.transcript` tetap berisi transcript gabungan lengkap.
- FFmpeg harus tetap dapat membaca file sumber.
- Tidak menambah dependency Composer baru untuk storage.
- Perubahan ini tidak boleh menambah lokasi data yang belum ter inventorisasi.
- Fase 2 (playback berbasis timestamp) di luar scope; keputusannya tidak diambil di sini.

## Pilihan yang dipertimbangkan

| Pilihan | Kelebihan | Kekurangan/risiko | Bukti atau eksperimen |
|---|---|---|---|
| A. Tetap disk `local` dengan prefix `chunks/` | Nol dependency, path fisik langsung untuk FFmpeg, cleanup memakai API Storage yang sudah dipakai job | Artefak ikut mengisi storage web; tidak cocok multi-host tanpa perubahan | Alur `uploads/meetings` dan `pdfs/` sudah berjalan di disk ini |
| B. Disk terpisah via `config/filesystems.php` | Target volume bisa diubah tanpa menyentuh kode pemanggil | Tambah satu konfigurasi dan satu disk aktif; manfaat baru terasa saat ada kebutuhan volume lain | Pola disk `s3` di config sudah ada tapi belum dipakai |
| C. Object storage (S3) | Skala dan tahan terhadap host mati | FFmpeg tetap butuh unduh ke file lokal; biaya transfer dan dependensi baru; tidak ada kebutuhan hari ini | Dependency S3 tidak terpasang di `composer.json` |
| D. Simpan di database | Transaksi mudah | Ukuran biner besar tidak cocok untuk MySQL/MariaDB; backup jadi berat | Tidak ada driver blob di aplikasi |

### Retensi audio asli

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Tetap hapus setelah transkripsi sukses (dipilih) | Tidak menambah jejak data sensitif; perilaku saat ini tidak berubah; pengguna tidak menyimpan data rapat lebih lama | Tidak tersedia untuk playback/re-transcribe di kemudian hari |
| B. Simpan 7 hari | Membuka jalan playback tanpa mengubah kontrak lama | Butuh cleanup terjadwal yang belum ada; menambah storage dan data sensitif |
| C. Simpan sampai meeting dihapus | Paling fleksibel | Mengubah default privasi; storage tumbuh; user deletion tidak punya cleanup file setara |

## Keputusan

**Storage:** Semua artefak pipeline tetap pada disk `local` (`storage/app/private`). Peta lokasi yang disepakati:

| Artefak | Lokasi | Nama | Lifecycle |
|---|---|---|---|
| Upload asli | `uploads/meetings/` | `store('uploads/meetings')` (tetap) | Dihapus setelah transcript berhasil disimpan |
| Chunk terpotong | `chunks/{run_id}/` | `seg_%03d.mp3`, mulai 1 (tetap format AudioSegmenter) | Bertahan sampai run selesai; dihapus oleh finalizer/cleanup |
| Hasil transkripsi per-chunk | Tabel database, bukan file | — | Mengikuti baris chunk |
| PDF | `pdfs/mom-{id}.pdf` | tetap | Dihapus saat meeting dihapus |

Tidak ada disk atau bucket baru. `FILESYSTEM_DISK` tetap `local`. Penulisan artefak baru **wajib** memakai `Storage::disk('local')` eksplisit, bukan disk default, supaya keputusan ini tidak bergantung pada nilai `FILESYSTEM_DISK` di environment lain.

**Retensi audio asli:** tetap menghapus file upload asli setelah transkripsi sukses, seperti perilaku sekarang. Tidak ada perubahan pada `TranscribeMeetingAudio` dan `GenerateMeetingMinutes` terkait penghapusan ini.

**Konsekuensi yang harus disadari:** playback audio dan re-transcribe dari file yang sama tidak dimungkinkan pada Fase 1. Chunk yang sudah terpotong tidak boleh dianggap pengganti arsip audio: chunk adalah unit kerja STT, bukan arsip.

**Retensi chunk:** chunk dihapus setelah run mencapai status terminal (sukses finalizer atau gagal permanen). Chunk dari run yang menggantung tidak boleh dihapus otomatis sebelum ada mekanisme recovery, agar hasil STT yang sudah dibayar tidak hilang.

> **Amendemen 2026-10-20 (ADR 0003):** artefak chunk **dipertahankan** saat run gagal permanen, bukan dihapus. Chunk yang gagal harus dapat dicoba ulang tanpa memotong ulang audio. Artefak dihapus saat run berhasil, saat run digantikan run baru, atau saat sweep artefak orphan. Audio asli tetap dihapus hanya setelah transkripsi sukses, sesuai keputusan di atas.

## Kontrak dan invariant

1. Semua path artefak disimpan sebagai path relatif terhadap disk, sama seperti `meetings.audio_path` dan `meetings.pdf_path` sekarang.
2. Path chunk selalu berada di bawah `chunks/{run_id}/`; `run_id` adalah UUID versi 4, tanpa karakter khusus.
3. Penulisan chunk memakai `Storage::disk('local')`; pembacaan dan penghapusan memakai disk yang sama.
4. Chunk tidak pernah ditulis ulang oleh run lain: `run_id` yang berbeda berarti direktori berbeda.
5. Penghapusan chunk harus idempoten: menghapus chunk yang sudah hilang tidak boleh menghasilkan error.
6. Penghapusan chunk tidak boleh menghapus upload asli atau PDF; keduanya punya lifecycle terpisah.
7. `filesystems.php` disk `local` tetap `root => storage_path('app/private')` dan `serve => true`. Nilai `serve` tidak boleh dipakai untuk membocorkan chunk; unduhan hanya lewat controller yang memeriksa `Meeting::isVisibleTo()`.
8. Semua titik baca/tulis artefak pipeline memakai `Storage::disk('local')` eksplisit, termasuk titik yang saat ini memakai disk default.

## Konsekuensi

- Tidak ada perubahan infrastruktur, backup, atau deployment. Backup storage `storage/app/private` yang sudah ada tetap berlaku; `chunks/` ikut tercakup dan perlu dikmsub dalam backup.
- `chunks/` menambah pemakaian disk sementara selama transkripsi berjalan. Untuk audio besar, ukuran total chunk sebanding dengan file asli (MP3 64 kbps mono 16 kHz), jadi pemakaian puncak bisa naik. Kapasitas disk production harus diperiksa sebelum Fase 1 diaktifkan.
- `uniqid()` pada direktori segmen (`tmp/segment-...`) tidak lagi dipakai untuk chunk; direktori chunk diturunkan dari `run_id` yang persisten, sehingga dapat ditemukan kembali setelah worker mati.
- Tidak ada object storage, tidak ada CDN, tidak ada biaya transfer baru.

## Rollout, migrasi, dan rollback

- Tidak ada migration khusus untuk keputusan storage ini. Keputusan ini disertai migration tabel run/chunk pada [ADR 0002](0002-identitas-run-chunk-dan-state.md).
- Rollout: aktifkan bersama Fase 1, setelah migration run/chunk tersedia.
- Rollback kode: matikan dispatch job pipeline baru dan kembalikan ke jalur transkripsi inline/serial. Artefak `chunks/` yang tersisa tidak berbahaya dan dapat dihapus manual; tidak ada data pengguna yang hilang karena `chunks/` hanya berisi unit kerja STT.
- Tidak ada langkah rollback schema yang menghapus data pengguna. Tabel run/chunk boleh tetap ada setelah rollback.

## Verifikasi dan acceptance criteria

- Setelah transkripsi sukses, `chunks/{run_id}/` tidak lagi berisi file (kecuali run yang dinyatakan perlu disimpan).
- Setelah job gagal permanen dan tidak ada retry, chunk dapat dihapus tanpa error; penghapusan kedua kali tidak error.
- Path chunk yang hilang tidak menyebabkan exception yang tidak tertangani; job fail dengan pesan aman.
- `Storage::disk('local')` digunakan eksplisit di seluruh titik baca/tulis artefak pipeline (dapat diverifikasi lewat grep `Storage::put(`/`Storage::disk(`).
- Transcription inline (file kecil) tetap memakai jalur single-request tanpa membuat direktori chunk.
- Test: `Storage::fake('local')` dan assert path relatif; test penghapusan idempoten; test cleanup setelah finalizer. Dua worker pada database deployment untuk race cleanup.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan. Tidak ada klaim bahwa acceptance criteria sudah terpenuhi.

## Referensi dan tindak lanjut

- [ADR 0002 — Identitas run/chunk dan state](0002-identitas-run-chunk-dan-state.md)
- [Audio Transcription](../04_AUDIO_TRANSCRIPTION.md) — perilaku AS-IS storage dan queue.
- [Target Architecture](../10_TARGET_ARCHITECTURE.md) — rancangan pipeline resumable.
- [ADR README](README.md) — alur dan status ADR.
- Tindak lanjut: keputusan playback/retensi audio untuk Fase 2 perlu ADR tersendiri sebelum `meetings.audio_path` tidak lagi dihapus otomatis.
