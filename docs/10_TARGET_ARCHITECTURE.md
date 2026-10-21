# 10 — Arsitektur Target

Status: **usulan konseptual, belum diimplementasikan** • Disusun 20 Oktober 2026.

Persetujuan penyusunan dokumentasi tidak menetapkan pilihan storage, schema final, concurrency, model, retensi, atau search engine. Source aktual dipetakan di [Architecture](02_ARCHITECTURE.md).

## Tujuan desain

Memproses meeting panjang tanpa mengulang unit kerja yang sudah sukses; mempertahankan sumber hasil AI; membatasi ukuran input tiap tahap; serta menjaga kompatibilitas aplikasi/API existing. Laravel, Blade/JavaScript, dan provider abstraction existing tetap titik awal.

```text
Upload + validasi + metadata audio
             |
             v
     Run + persistent chunk manifest
             |
     +-------+--------+
     v       v        v
   Chunk 1  Chunk 2  Chunk N   (concurrency dibatasi, bukan diasumsikan paralel penuh)
     |       |        |
     +-------+--------+
             v
   Finalizer: semua hasil tersedia?
             |
             v
   Ordered merge + boundary deduplication
             |
             v
   Transcript segments + full transcript kompatibel
             |
             v
   Ekstraksi per unit topik/ukuran terbatas
             |
             v
   Konsolidasi tervalidasi + MoM/PDF kompatibel
             |
             v
   Review keputusan/action/risk -> search/memory terotorisasi
```

## Batas tanggung jawab yang diusulkan

| Unit | Tanggung jawab | Bukan tanggung jawab |
|---|---|---|
| Audio analyzer/segment planner | Durasi/metadata, batas dan urutan chunk | Memanggil LLM final |
| Manifest repository | Persist identitas, path, status, versi, dan checkpoint | Menyimpan credential |
| Chunk transcription job | Memproses satu unit yang eligible, simpan hasil/error | Mengulang chunk sukses atau menulis MoM final |
| Finalizer | Memeriksa completeness run dan menggabungkan urutan | Menganggap job callback tunggal sebagai bukti semua selesai |
| Transcript assembler | Offset/timestamp, overlap, transcript legacy | Mengarang timestamp/speaker yang tidak tersedia |
| Intelligence extractor | Output per unit terbatas dan schema validation | Memutuskan approval manusia |
| Consolidator/renderer | Deduplikasi, konflik, sumber, Markdown/PDF | Menimpa hasil review tanpa versi |
| Recovery/retention worker | Rekonsiliasi unit macet dan cleanup eligible | Menghapus data yang masih dibutuhkan run aktif |

Nama class/job/schema final belum ditetapkan. Perubahan harus meninjau service existing agar tidak membuat lapisan paralel dengan business logic duplikat.

## Kandidat domain

| Entity kandidat | Data minimum yang perlu didesain |
|---|---|
| `meeting_audio_chunks` | Meeting/run, nomor chunk, batas waktu, path/hash input, status, attempt, transcript, error aman |
| `transcript_segments` | Versi transcript, sumber chunk, teks, waktu nullable, speaker nullable |
| `meeting_speakers` | Identitas lokal meeting dan mapping lintas chunk jika ada bukti |
| `meeting_ai_runs` | Jenis stage, input version/hash, provider/model, status, waktu, usage bila tersedia |
| `meeting_topics`, `meeting_decisions` | Isi, sumber, versi/run, review state |
| `meeting_action_items` | Tindakan, PIC/tenggat nullable, status, sumber, perubahan manusia |
| `meeting_risks`, `meeting_questions` | Isi, metadata terstruktur, sumber, review state |
| `meeting_artifacts` | Jenis/path/version/retensi bila output bertambah |

Jangan membuat seluruh tabel sekaligus. Tentukan apakah run identity fase pertama cukup minimal atau memerlukan entity run sejak awal. `meetings.transcript` dan `meetings.markdown` tetap compatibility projection sampai caller lama dimigrasikan secara aman.

## Invariant reliabilitas

1. Identitas run memisahkan input audio/transcript lama dan baru. Job lama tidak boleh menimpa hasil run baru.
2. Identitas chunk unik dalam run; duplicate dispatch tidak menghasilkan hasil ganda atau finalisasi ganda.
3. Claim pekerjaan harus atomik. Worker yang lease-nya kedaluwarsa tidak boleh menulis hasil melewati pemilik claim baru tanpa pemeriksaan versi/token.
4. Hasil sukses dipersist sebelum cleanup dan sebelum dianggap complete oleh finalizer.
5. Finalizer hanya bekerja untuk kumpulan chunk yang lengkap dari versi run yang sama; urutan berdasarkan waktu/index, bukan urutan selesai.
6. Retry transient dibatasi, memakai backoff dan klasifikasi error. Permanent error ditampilkan untuk tindakan pengguna.
7. Tidak ada janji exactly-once panggilan provider hanya karena database mempunyai unique key; crash setelah provider sukses sebelum commit masih dapat menimbulkan biaya ulang.
8. Recovery menemukan run/chunk terhenti tanpa mereset unit sukses; cleanup memeriksa status dan retensi.

Uji invariant memakai dua worker dan database deployment, selain unit/feature test. Jangan mengandalkan `QUEUE_CONNECTION=sync` sebagai bukti race-free.

## State yang perlu difinalisasi

Dokumen induk mengusulkan tahap `uploaded`, `analyzing_audio`, `chunking`, `transcribing`, `transcription_partial`, `transcription_completed`, `analyzing`, `generating_mom`, `rendering`, `completed`, `failed`, `cancelled`.

Nilai-nilai tersebut **belum menggantikan enum meeting sekarang**. Pisahkan state meeting, run, dan chunk. Tentukan transition guards, terminal state, progress, retry/resume/cancel authorization, serta mapping ke API/UI legacy dalam ADR sebelum migration.

Konsep kandidat chunk: pending → processing → succeeded / retryable failure / terminal failure. Nama literal, attempt policy, lease, serta cara cancel masih keputusan desain. Polling timeout browser tidak boleh dipakai sebagai sinyal cancel worker.

## Transcript dan konsolidasi

- Pilih satu satuan waktu persisten (detik atau milidetik) dan dokumentasikan konversinya.
- Waktu dari provider lokal-chunk harus di-offset ke waktu global dan divalidasi terhadap durasi input.
- Jika provider hanya menghasilkan teks, simpan timestamp tidak diketahui; batas chunk bukan timestamp setiap kata/kalimat.
- Rentang overlap memerlukan aturan deduplikasi yang tidak membuang kalimat berulang yang memang diucapkan.
- Speaker ID per chunk belum tentu orang yang sama pada chunk lain; alignment memerlukan bukti atau review.
- Ekstraksi terstruktur harus mempunyai sumber yang valid serta schema version. Konsolidasi mempertahankan konflik dan edit manusia.

## Observability dan batas biaya

Usulkan pencatatan meeting/run/chunk ID, stage, status, attempt, durasi, provider/model, error category, serta usage yang benar-benar dikembalikan provider. Hindari transcript/raw payload dalam telemetry default. Concurrency dan retry budget perlu disesuaikan dengan quota serta kapasitas CPU/RAM/disk.

## Keputusan terbuka dan gate ADR

| Topik | Yang perlu diputuskan sebelum delivery | Status |
|---|---|---|
| Storage | Local/NAS/object storage, akses FFmpeg, shared visibility antar worker | Accepted — [ADR 0001](adr/0001-storage-dan-retensi-artefak.md): disk `local`, prefix `chunks/{run_id}/` |
| Retensi | Audio asli, chunk, transcript, output, backup; dampak playback dan recovery | Accepted sebagian — [ADR 0001](adr/0001-storage-dan-retensi-artefak.md): audio asli dihapus setelah konversi; [ADR 0009](adr/0009-retensi-audio-90-hari.md): MP3 playback dihapus setelah 90 hari; retensi backup belum diputuskan |
| Run/chunk identity dan state | Identitas run, klaim chunk, pemetaan state ke enum `meetings` | Accepted — [ADR 0002](adr/0002-identitas-run-chunk-dan-state.md) |
| Queue/concurrency | Batas per user/provider, locking/lease, retry_after, restart grace period | Belum diputuskan |
| Overlap | Besar overlap dan algoritme merge berdasarkan corpus representatif | Belum diputuskan |
| STT baseline | Model, bahasa, akurasi, timestamp/diarization, limit payload aktual | Belum diputuskan |
| Data/access | Status kompatibel, ownership/admin, kebutuhan tenant di masa depan | Sebagian — kompatibilitas status-cover di ADR 0002; tenant belum diputuskan |
| Intelligence review | Sumber, review/approval, rerun vs edit manusia | Belum diputuskan |
| Retrieval | SQL/full-text/vector/hybrid setelah evaluasi kebutuhan dan otorisasi | Belum diputuskan |
| CI | Platform test, engine database, worker recovery dan artefak hasil | Sebagian — workflow Actions untuk test dan sintaks JS sudah ada; uji worker belum |

Gunakan [panduan ADR](adr/README.md). Milestone, acceptance criteria, dan fallback per fase: [Roadmap](11_IMPLEMENTATION_ROADMAP.md).
