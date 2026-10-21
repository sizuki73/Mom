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
| GAP-01 | **Selesai** — fallback `retry_after` di [queue.php](../config/queue.php) dinaikkan dari 90 ke **7300** (database, beanstalkd, redis), sesuai job timeout 7200 | Lease queue kini lebih besar dari timeout job; `dev.bat` dan `.env` dev memakai 7300 | [ADR 0007](adr/0007-verifikasi-concurrency.md) |
| GAP-02 | **Selesai** — [HandlesMeetingFailures](../app/Jobs/Concerns/HandlesMeetingFailures.php) kini membedakan error transient (429, 5xx) dari permanent (4xx lain) lewat [ProviderErrorClassifier](../app/Services/ProviderErrorClassifier.php) | Transient di-retry dengan batas 3 percobaan dan backoff 10/30/60 detik; permanent langsung gagal | [ADR 0004](adr/0004-klasifikasi-error-dan-kebijakan-retry.md), [ProviderErrorClassifierTest](../tests/Unit/ProviderErrorClassifierTest.php), [ProviderRetryPolicyTest](../tests/Feature/Meeting/ProviderRetryPolicyTest.php) |
| GAP-03 | **Selesai** — chunk punya identitas persisten, klaim atomik, finalizer idempoten, dan retry per chunk yang gagal (maks 3 percobaan); audio sumber dihapus setelah konversi MP3 berhasil; artefak chunk/staging disweep otomatis | MP3 hasil konversi dihapus setelah 90 hari; transcript/markdown/PDF tetap | [ADR 0009](adr/0009-retensi-audio-90-hari.md), [AudioConversionTest](../tests/Feature/Meeting/AudioConversionTest.php), [PruneChunkArtifactsTest](../tests/Feature/Meeting/PruneChunkArtifactsTest.php), [PruneMeetingAudioTest](../tests/Feature/Meeting/PruneMeetingAudioTest.php) |
| GAP-04 | **Sebagian selesai** - pesan timeout job sudah "2 jam" (sesuai timeout 7200 detik) dan pesan polling menjelaskan bahwa worker masih boleh bekerja | Polling browser dibatasi 10/60 menit, lebih pendek dari timeout job - disengaja agar tab tidak menggantung, dengan pesan yang menjelaskan | [HandlesMeetingFailures](../app/Jobs/Concerns/HandlesMeetingFailures.php), [mom.js](../public/js/mom.js) |
| GAP-05 | **Selesai** — [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php) menggabungkan kelanjutan model dengan Markdown lama lewat [MarkdownMerger](../app/Services/MarkdownMerger.php) | Prefix lama dipertahankan, duplikasi batas sambungan dibersihkan satu kali, dokumen yang ditulis ulang dari awal diganti | Bisa diuji tanpa provider: [MarkdownMergerTest](../tests/Unit/MarkdownMergerTest.php), [MeetingPipelineTest](../tests/Feature/Meeting/MeetingPipelineTest.php) |
| GAP-06 | **Selesai** - helper legacy `listSttModels()`, `testConnection()`, dan probe private `/models/stt` di [NineRouterClient](../app/Services/NineRouterClient.php) sudah dihapus; discovery & tes koneksi kini hanya di controller capability-aware | Tidak ada lagi probe `/models/stt` yang tidak membedakan kapabilitas | [ProviderCatalog](../app/Services/ProviderCatalog.php) |
| GAP-07 | **Selesai** - writer memakai disk eksplisit: [MomPdfGenerator](../app/Services/MomPdfGenerator.php) memakai `Storage::disk("local")`, storage privat tetap `local`, dan tidak ada perubahan ke object storage | Kapasitas dikendalikan retensi MP3 90 hari; audit storage berkala belum ada | [ADR 0001](adr/0001-storage-dan-retensi-artefak.md), [ADR 0009](adr/0009-retensi-audio-90-hari.md) |
| GAP-08 | **Selesai** - [UserFilePurger](../app/Services/UserFilePurger.php) menghapus audio, PDF, dan artefak chunk milik user yang dihapus; cascade database tidak lagi meninggalkan berkas | Berkas dari run yang sudah purged tidak dapat dipulihkan | [UserManagementTest](../tests/Feature/Admin/UserManagementTest.php) |
| GAP-09 | **Sebagian selesai** — [BaseUrlValidator](../app/Services/BaseUrlValidator.php) menolak skema non-http(s), kredensial dalam URL, alamat privat/metadata, dan memeriksa tiap hop redirect | Nama host (bukan IP literal) tidak dipecah ke alamat, jadi host yang dipetakan operator ke alamat privat masih dapat dijangkau | [ADR 0005](adr/0005-validasi-base-url-provider.md), [BaseUrlValidatorTest](../tests/Unit/BaseUrlValidatorTest.php), [BaseUrlGuardTest](../tests/Feature/Settings/BaseUrlGuardTest.php) |
| GAP-10 | **Sebagian selesai** - route API login kini memakai `throttle:6,1` seperti web; `trustProxies(at: "*")` masih menyatu | Trust proxy `*` masih trusting semua header forwarded; verifikasi boundary jaringan di environment produksi | [routes/api.php](../routes/api.php), [ApiAuthTest](../tests/Feature/Api/ApiAuthTest.php) |
| GAP-11 | **Selesai** - [CLAUDE.md](../CLAUDE.md) kini memuat instruksi yang sama dengan [AGENTS.md](../AGENTS.md) | Keduanya harus disinkronkan bila salah satu berubah | - |
| GAP-12 | **Selesai** - ambang inline diturunkan ke **24.000.000 byte** (desimal) agar selalu di bawah limit unggah provider 25 MB; nilai lama 24 MiB = 25.165.824 byte melebihi limit tersebut | Limit provider per vendor tetap dapat berbeda; test mengunci ambang agar tidak naik lagi | [AudioTranscriber](../app/Services/AudioTranscriber.php), [AudioTranscriberTest](../tests/Unit/AudioTranscriberTest.php) |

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
