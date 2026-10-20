# 09 — Gap Analysis

Status: temuan source dan backlog; bukan perubahan implementasi • Baseline `2677651`, 20 Oktober 2026.

Dokumen ini menyandingkan [dokumen induk](../MOM_DOKUMEN_PENGEMBANGAN.md) dengan source sekarang. P0 = fondasi/reliabilitas yang perlu diprioritaskan; P1 = tahap berikutnya; P2 = perluasan produk. Penilaian prioritas belum merupakan jadwal atau persetujuan implementasi.

## Rekonsiliasi temuan dokumen induk

| ID induk | Hasil pemeriksaan | Bukti dan dampak | Tindak lanjut |
|---|---|---|---|
| ASIS-01 | **Sebagian selesai** — tabel run/chunk sudah ada; entity chunk(transcript) belum | Manifest `meeting_transcription_runs` + `meeting_transcription_chunks` sudah dipakai; segmentasi dalam unit kerja, timestamp belum | P1: transcript terstruktur per segmen |
| ASIS-02 | **Sebagian selesai** | STT per chunk sudah terpisah job; chunk `succeeded` tidak diulang, tetapi chunk `failed` permanen belum di-retry | P1: retry chunk yang gagal tanpa mengulang chunk sukses |
| ASIS-03 | Masih berlaku | [Meeting schema](03_DATABASE.md): transcript longText tunggal | P0/P1: format segmen dengan kompatibilitas full transcript |
| ASIS-04 | Masih berlaku | [PromptBuilder](../app/Services/PromptBuilder.php) menerima transcript utuh | P1: ukur context/usage lalu batasi unit analisis |
| ASIS-05 | Timeout job mengungguli opsi worker; dev.bat worker belum memilih queue bernama → **sebagian sudah diperbaiki** | `dev.bat` kini pakai `--queue=transcribe,generate` dan `DB_QUEUE_RETRY_AFTER=7300`; precedence timeout worker vs job tetap berlaku, native Windows tidak setara PCNTL Linux | P0: selaraskan worker, queue, lease, PCNTL, dan process manager |
| ASIS-06 | Masih berlaku | [AudioSegmenter](../app/Services/AudioSegmenter.php) segment 600 detik tanpa overlap | P1: desain overlap dan uji deduplikasi sebelum mengaktifkan |
| ASIS-07 | Masih berlaku | Parser mengembalikan teks; tidak ada timestamp/speaker persistence | P1: capability provider dan satuan waktu yang konsisten |
| ASIS-08 | Masih berlaku | Action/decision/risk hanya bagian [prompt](06_MOM_INTELLIGENCE.md) | P1/P2: domain entity dan review setelah sumber dapat ditelusuri |
| ASIS-09 | Masih berlaku | Enam status meeting, belum status/run per tahap | P1: tambah state internal dan mapping kompatibel |
| ASIS-10 | Diperbaiki pada scope dokumentasi ini | README dan AGENTS kini tersedia; CLAUDE masih template Boost; spesifikasi lama adalah artefak sejarah | Gunakan pemilik topik dan bukti source; gap runtime tetap terbuka |
| ASIS-11 | Batas environment audit lama, bukan kegagalan suite lokal sekarang | [Audit baru](audits/INITIAL_AUDIT.md): 160 tes lulus, 990 assertions | Baseline lokal tersedia; CI dan worker recovery masih perlu dibuktikan |
| ASIS-12 | Temuan historis belum diverifikasi ulang | Dokumen induk menyebut `.env` ada dalam ZIP; ignore Git tidak melindungi packaging folder | P0: prosedur artefak tersanitasi dan verifikasi exposure oleh pemilik |

## Gap tambahan dari source saat ini

| ID | Temuan terukur | Prioritas / arah penanganan |
|---|---|---|
| GAP-01 | [queue.php](../config/queue.php) fallback `retry_after=90`, job timeout 7200 | P0: default/example/runtime harus konsisten; rekomendasi lease baseline 7300, verifikasi runtime terpisah |
| GAP-02 | **Selesai** — [HandlesMeetingFailures](../app/Jobs/Concerns/HandlesMeetingFailures.php) kini membedakan error transient (429, 5xx) dari permanent (4xx lain) lewat [ProviderErrorClassifier](../app/Services/ProviderErrorClassifier.php) | Transient di-retry dengan batas 3 percobaan dan backoff 10/30/60 detik; permanent langsung gagal | [ADR 0004](adr/0004-klasifikasi-error-dan-kebijakan-retry.md), [ProviderErrorClassifierTest](../tests/Unit/ProviderErrorClassifierTest.php), [ProviderRetryPolicyTest](../tests/Feature/Meeting/ProviderRetryPolicyTest.php) |
| GAP-03 | **Sebagian selesai** — chunk punya identitas persisten, klaim atomik, finalizer idempoten, dan retry per chunk yang gagal (maks 3 percobaan); audio asli dihapus hanya setelah transkripsi sukses | Chunk gagal permanen tidak bisa di-retry tanpa audio asli; artefak chunk yang gagal belum disweep otomatis | P1: sweep artefak orphan + kebijakan retensi audio untuk playback |
| GAP-04 | UI polling 10/60 menit, job timeout dua jam, pesan final timeout masih “1 jam” | P1: selaraskan UX, status, dan observability; berhenti polling bukan cancel |
| GAP-05 | **Selesai** — [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php) menggabungkan kelanjutan model dengan Markdown lama lewat [MarkdownMerger](../app/Services/MarkdownMerger.php) | Prefix lama dipertahankan, duplikasi batas sambungan dibersihkan satu kali, dokumen yang ditulis ulang dari awal diganti | Bisa diuji tanpa provider: [MarkdownMergerTest](../tests/Unit/MarkdownMergerTest.php), [MeetingPipelineTest](../tests/Feature/Meeting/MeetingPipelineTest.php) |
| GAP-06 | Settings controller capability-aware, helper lama client masih probe `/models/stt`; Groq test juga memakai probe tersebut | P1: konsolidasi discovery/test per kapabilitas dengan kontrak dan caller yang jelas |
| GAP-07 | Default disk dipakai sebagian writer, `local` dipakai reader/cleanup | P1: audit path fisik sebelum memilih NAS/object storage |
| GAP-08 | User deletion cascade database tanpa cleanup file yang setara | P1: inventory orphan, kebijakan retensi, dan penghapusan teruji |
| GAP-09 | **Sebagian selesai** — [BaseUrlValidator](../app/Services/BaseUrlValidator.php) menolak skema non-http(s), kredensial dalam URL, alamat privat/metadata, dan memeriksa tiap hop redirect | Nama host (bukan IP literal) tidak dipecah ke alamat, jadi host yang dipetakan operator ke alamat privat masih dapat dijangkau | [ADR 0005](adr/0005-validasi-base-url-provider.md), [BaseUrlValidatorTest](../tests/Unit/BaseUrlValidatorTest.php), [BaseUrlGuardTest](../tests/Feature/Settings/BaseUrlGuardTest.php) |
| GAP-10 | [bootstrap](../bootstrap/app.php) percaya semua proxy; route API login tidak memasang throttle eksplisit seperti web | P1: verifikasi boundary jaringan dan kebijakan auth rate limit |
| GAP-11 | [CLAUDE.md](../CLAUDE.md) masih template Boost terpisah | P1 dokumentasi: selaraskan dengan AGENTS bila pemilik mengizinkan perubahan file itu; belum diubah dalam scope ini |
| GAP-12 | Ambang inline 24 MiB = 25.165.824 byte; klaim “aman di bawah 25 MB” bergantung satuan vendor | P1: uji batas byte dan overhead multipart; jangan mengunci asumsi MB/MiB |

Tidak semua temuan tambahan adalah bug yang sudah direproduksi. GAP-09/10 memerlukan pengujian/analisis terarah sebelum menetapkan solusi. GAP-05 sudah diperbaiki dan diuji; GAP-02 dan GAP-09 sudah ditangani (lihat tabel di atas).

Catatan rekam: satu test flaky pada [UserManagementTest](../tests/Feature/Admin/UserManagementTest.php) ditemukan saat suite penuh dijalankan beberapa kali. Penyebabnya nama acak faker yang mengandung apostrof, sementara view meng-escape `'` menjadi `\u0027` lewat `Js::from`, sehingga `assertSee(..., false)` tidak cocok. Test kini memakai nama tetap; ini bukan produk bug, hanya test yang rapuh.

## Koreksi narasi agar tidak menyesatkan

- **OpenRouter STT tersedia dalam aplikasi.** Spec yang masih menandainya unsupported adalah sejarah; katalog sekarang `output_modality`.
- **Transcribe tidak otomatis generate.** Dua entry point dapat berurutan dari UI, tetapi job mandiri mengembalikan `draft`.
- **Recording tidak sama dengan arsip audio.** Web Speech API menghasilkan teks; playback recording tidak boleh dijanjikan.
- **“STT OK” bukan evaluasi kualitas.** Untuk OpenRouter ia membuktikan ping 2xx, bukan akurasi atau kapasitas audio panjang.
- **Status target bukan schema aktual.** `completed`, `cancelled`, dan stage lain pada induk masih kandidat.
- **Suite hijau bukan bukti queue production.** PHPUnit memakai SQLite dan `QUEUE_CONNECTION=sync`; concurrency/restart perlu tes worker/database yang sesuai.

## Yang sudah teratasi sebelum baseline ini

Pemisahan queue `transcribe`/`generate` dan dukungan settings OpenRouter STT telah berada dalam source. Jangan memasukkan implementasi kedua fitur itu sebagai backlog baru. Yang masih tertinggal adalah script/default operasi dan keterbatasan recovery yang disebut di atas.

## Urutan tindak lanjut

1. Fase 0: buktikan environment/CI dan operasi queue; rapikan distribusi artefak, instruksi dev, serta metadata runtime. **Sebagian selesai** — `dev.bat` memakai queue bernama dan CI Actions berjalan.
2. Putuskan storage/retensi/idempotency melalui [ADR](adr/README.md). **Selesai untuk Fase 1** — [ADR 0001](adr/0001-storage-dan-retensi-artefak.md) dan [ADR 0002](adr/0002-identitas-run-chunk-dan-state.md) sudah Accepted. Concurrency worker, error policy, dan retensi audio untuk playback Fase 2 masih terbuka.
3. Fase 1: persistent chunk, retry per chunk, finalizer, serta recovery test.
4. Fase berikutnya: timestamp, analisis AI terbatas, entity intelligence, lalu retrieval.

Acceptance criteria dan rollback per fase ada di [Roadmap](11_IMPLEMENTATION_ROADMAP.md). Dokumen ini tidak memberi izin memperbaiki aplikasi atau konfigurasi live di luar task yang disetujui.
