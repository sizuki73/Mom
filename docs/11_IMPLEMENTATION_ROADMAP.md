# 11 — Roadmap Implementasi

Status: backlog terurut, belum otorisasi implementasi fitur • Disusun 20 Oktober 2026.

Roadmap menerjemahkan [dokumen induk](../MOM_DOKUMEN_PENGEMBANGAN.md) dan [gap terverifikasi](09_GAP_ANALYSIS.md) menjadi delivery kecil. Tidak ada estimasi tanggal/biaya atau pilihan vendor yang dikunci. Setiap fase memerlukan rencana task tersendiri dan persetujuan perubahan yang berdampak pada produk/data.

## Urutan dependency

```text
0. Baseline/operasi
        -> 1. Resumable audio
        -> 2. Transcript structure
        -> 3. Scalable MoM generation
        -> 4. Intelligence entities/review
        -> 5. Cross-meeting memory/integrasi
```

Eksperimen kualitas fase 3 boleh memakai transcript yang ada, tetapi produksi traceability tetap memerlukan identitas sumber yang stabil. Fase 2 playback memerlukan keputusan retensi audio dari fase 1.

## Fase 0 — Engineering baseline

**Status:** baseline test lokal, CI, dan triage keamanan tersedia; kesiapan operasional produksi belum ditutup seluruhnya.

Deliverable kecil:

- [x] Inventarisasi source baseline, route, model, job, service, migration, dan test.
- [x] Jalankan suite lokal dan catat bukti di [Initial Audit](audits/INITIAL_AUDIT.md).
- [x] Pisahkan dokumentasi kondisi aktual, target, dan gap.
- [x] Selaraskan `dev.bat`, konfigurasi contoh, worker named queue, timeout efektif, dan retry_after.
- [ ] Verifikasi environment produksi/worker: versi PHP, extension PCNTL, PATH binary, config cache, supervisor/cron dan restart grace period.
- [x] Tentukan CI yang menjalankan dependency checks, PHPUnit, sintaks JS, serta test database/worker yang diperlukan. — CI Actions berjalan; uji dua worker dan engine database deployment belum.
- [ ] Tetapkan packaging audit tanpa secret/runtime data dan prosedur backup/restore teruji.
- [x] Triage keamanan egress/proxy/API throttle dan konsistensi helper provider. — SSRF Base URL ditangani ([ADR 0005](adr/0005-validasi-base-url-provider.md)); trust proxy dan throttle API login masih terbuka.

**Acceptance:** setup developer dapat diulang; job kedua queue dikonsumsi; tidak ada lease expiry saat job masih valid; bukti test tidak bergantung cache lama; artefak distribusi telah diperiksa.

**Verification:** suite existing, pemeriksaan config aman tanpa membocorkan secret, smoke job pada kedua queue, dan uji deployment/restart pada staging. Native Windows bukan bukti timeout PCNTL production.

**Rollback:** kembalikan konfigurasi/script yang berubah dengan backup; jangan reset database atau queue pengguna untuk menguji setup. Perubahan dokumentasi tidak memerlukan migration.

## Fase 1 — Resumable audio processing (prioritas utama)

**Prerequisite:** fase 0 (sebagian selesai: `dev.bat` dan CI Actions) dan ADR storage/retensi/state/claim identity — [ADR 0001](adr/0001-storage-dan-retensi-artefak.md) dan [ADR 0002](adr/0002-identitas-run-chunk-dan-state.md) sudah Accepted.

**Status: implementasi inti selesai.** Yang sudah ada: migration tabel run/chunk, `ChunkPlanner`, job per chunk dengan klaim atomik, finalizer idempoten, perintah recovery, retry chunk yang gagal ([ADR 0003](adr/0003-retry-chunk-gagal-dan-kontrak-resume.md)) beserta wiring UI/API, kebijakan retry transient/permanent ([ADR 0004](adr/0004-klasifikasi-error-dan-kebijakan-retry.md)), sweep artefak + jadwal recovery ([ADR 0006](adr/0006-retensi-artefak-dan-penjadwalan-recovery.md)), verifikasi concurrency ([ADR 0007](adr/0007-verifikasi-concurrency.md)), dan retain audio + transkrip bersegmen ([ADR 0008](adr/0008-retensi-audio-dan-transkript-timestamp.md)).

Urutan delivery:

1. **Selesai** — migration additive tabel run/chunk; model `TranscriptionRun`/`TranscriptionChunk`.
2. **Selesai** — segment planner menulis manifest dan file chunk yang dapat dipakai ulang.
3. **Selesai** — job per chunk dengan atomic claim; chunk sukses tidak pernah diproses ulang.
4. **Selesai** — finalizer idempoten, ordered merge, validasi completeness, satu penulisan `meetings.transcript`.
5. **Selesai** — recovery via `php artisan mom:recover-transcriptions` (klaim basi + finalizer tertinggal).
6. **Selesai** — retry chunk yang gagal tanpa mengulang chunk sukses, dengan batas percobaan keras.
7. **Selesai** — sweep artefak orphan (`mom:prune-chunk-artifacts`) dan penjadwalan recovery otomatis via Laravel scheduler ([ADR 0006](adr/0006-retensi-artefak-dan-penjadwalan-recovery.md)).
8. **Selesai** — wiring UI/API: objek `transcription` pada status, endpoint retry web + API, tombol "Coba Lagi Transkripsi" di UI.

Sisa Fase 1: tidak ada. Kegagalan persist di tengah (penyimpanan chunk/transcript ke database, dan berkas chunk yang hilang) sudah diverifikasi dengan [testsuite Concurrency](audits/INITIAL_AUDIT.md) memakai MySQL sungguhan, dua proses worker nyata, dan trigger MySQL untuk menyimulasikan kegagalan write. Verifikasi tersebut menemukan dan memperbaiki dua bug: progres chunk yang menurunkan status terminal meeting, dan klaim chunk yang tidak dilepas saat persist gagal.

**Acceptance:** chunk sukses tidak diulang pada retry normal; gagal satu chunk mempertahankan hasil lain; worker restart dapat direkonsiliasi; duplicate dispatch tidak menimpa run baru atau menggandakan finalisasi; audio kecil dan transcript manual tetap bekerja.

**Verification:** timeout, 429/transient vs permanent, crash setelah provider response, crash sebelum/selepas persist, duplicate job, duplicate finalizer, upload audio baru saat job lama berjalan, storage gagal, dan DB sementara gagal. Uji dua worker pada engine deployment.

**Rollback:** gunakan rollout terkontrol yang dirancang dalam task. Hentikan dispatch jalur baru dan drain/reconcile pekerjaan aktif sebelum kembali ke jalur lama; pertahankan manifest/hasil untuk recovery. Jangan drop tabel baru berisi hasil pengguna demi rollback kode.

## Fase 2 — Transcript structure dan audio navigation

**Prerequisite:** identitas run/chunk stabil, retensi playback disetujui, serta kemampuan timestamp provider dievaluasi.

Deliverable: schema segmen minimal; parser timestamp/speaker opsional; offset ke waktu global; full transcript projection; UI navigasi bila audio masih ada; pencarian transcript; strategi konsistensi speaker lintas chunk jika diarization dipilih.

**Acceptance:** transcript lama tetap terbaca; waktu memenuhi `0 <= start <= end <= duration`; timestamp tidak tersedia tetap nullable; playback dan sumber mengikuti authorization; speaker tidak digabung hanya karena nomor sama.

**Verification:** provider teks-only, timestamp tidak urut/out-of-range, overlap, audio expired/dihapus, akses owner lain, dan transcript manual tanpa audio.

**Rollback:** tampilan kembali ke teks penuh; metadata segmen tetap disimpan. Jangan memaksa migrasi balik yang menghapus atribusi.

## Fase 3 — Scalable MoM generation

**Prerequisite:** baseline ukuran transcript/token/latency serta identitas sumber; schema extraction/versioning disepakati.

Deliverable: unit analisis dengan batas input; extraction schema; validasi output; checkpoint tahap; konsolidasi dengan sumber; renderer ke format bisnis PromptBuilder; kebijakan retry/fallback; perbaikan resume partial yang benar-benar mempertahankan hasil.

**Acceptance:** transcript panjang tidak harus masuk satu request mentah; unit gagal dapat diulang terpisah; item penting punya sumber bila tersedia; format Markdown/PDF lama tetap dapat dikonsumsi; rerun tidak menghapus hasil sah tanpa aturan versi.

**Verification:** context limit, output JSON invalid/truncated, konflik/duplikasi antar unit, sumber palsu, prefix continuation, hallucination pada corpus berizin, serta benchmark biaya/latency. Ambang kualitas harus disepakati setelah pengukuran, bukan dikarang dalam roadmap.

**Rollback:** kembalikan route dispatch ke generator lama untuk input yang sesuai batas; simpan run/extraction baru. Evaluasi input panjang yang tidak aman untuk fallback alih-alih memaksakan request besar.

## Fase 4 — Intelligence entities dan review

**Prerequisite:** extraction tervalidasi, sumber stabil, serta keputusan produk tentang review/approval dan ownership.

Deliverable: action items terlebih dahulu, lalu keputusan/risiko/topik/isu sesuai prioritas; UI koreksi dan status review; version/audit perubahan; template output; pencarian per meeting. Ask This Meeting hanya setelah retrieval dan authorization siap.

**Acceptance:** data dapat diverifikasi/dikoreksi; AI output tidak otomatis menjadi keputusan resmi; PIC/deadline tidak diketahui ditangani eksplisit; edit manusia bertahan terhadap rerun; user hanya memperoleh data yang berhak diaksesnya.

**Verification:** role/owner, perubahan transcript/sumber, duplicate extraction, review state, edit vs rerun, perubahan deadline, dan citation yang tidak lagi tersedia.

**Rollback:** nonaktifkan entry point entity/review baru sambil mempertahankan data dan dokumen lama; jangan menghapus rekam review.

## Fase 5 — Cross-meeting memory dan integrasi

**Prerequisite:** otorisasi retrieval, versi sumber, kualitas per-meeting, serta kebijakan retensi/penghapusan konsisten.

Deliverable potensial: pencarian lintas meeting, tindak lanjut belum selesai, relasi keputusan, persiapan rapat, dashboard, kemudian integrasi kalender/project/chat/conferencing sesuai kebutuhan. Pilihan SQL/full-text/vector/hybrid melalui evaluasi dan ADR.

**Acceptance:** retrieval tidak membocorkan meeting di luar izin; citation jelas; perubahan/hapus data tercermin pada index; integrasi memiliki retry/idempotency, audit aman, dan pencabutan akses.

**Verification:** izin berubah setelah indexing, user deletion, revoked credential, pagination/filter tenant bila ditambahkan, duplicate webhook, provider outage, dan replay event.

**Rollback:** matikan konektor/index query baru, hentikan dispatch terkait, pertahankan data asli; rekonsiliasi event yang tertunda sebelum mengaktifkan kembali.

## Definition of Done setiap task

- Scope/acceptance terpenuhi dan kompatibilitas caller ditinjau.
- Test relevan dijalankan dengan hasil aktual; kegagalan/skipped/yang belum diuji disebutkan.
- Perubahan database additive/deployment-safe dan rollback terdokumentasi bila relevan.
- Authorization, idempotency, retensi, serta sanitasi error/log sesuai dampak task.
- Diff dan dokumentasi pemilik topik diperbarui.
- Laporan menyebut file, bukti, risiko, dan sisa pekerjaan; commit/push/deploy hanya atas instruksi yang berlaku.
