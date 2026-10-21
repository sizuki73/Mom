# Architecture Decision Records (ADR)

Status: panduan pencatatan keputusan; dua keputusan Fase 1 sudah diterima (lihat indeks).

ADR menyimpan **alasan keputusan**, bukan menduplikasi implementasi AS-IS atau menggantikan rencana task. Persetujuan roadmap/dokumentasi tidak otomatis berarti seluruh pilihan teknis di dalamnya telah diterima.

## Kapan membuat ADR

Buat ADR ketika keputusan mengubah kontrak API/status, schema/domain, storage/retensi, queue/idempotency, provider abstraction, batas akses, atau infrastruktur pencarian/CI secara signifikan. Perubahan kecil yang jelas dalam pola existing cukup didokumentasikan pada task dan dokumen topiknya.

## Alur kerja

1. Salin [TEMPLATE.md](TEMPLATE.md) ke `NNNN-judul-singkat.md` dengan nomor berikutnya.
2. Mulai status **Proposed**; isi masalah, bukti source, constraint, opsi dan trade-off.
3. Cantumkan pertanyaan yang belum selesai serta pihak yang perlu menyetujui. Jangan mengarang nama approver atau tanggal keputusan.
4. Setelah keputusan eksplisit, ubah ke **Accepted** dan catat siapa/tanggal/referensi persetujuannya.
5. Implementasikan lewat rencana task; tandai status implementasi terpisah. ADR Accepted belum berarti kode sudah shipped.
6. Jika berubah, buat ADR baru yang **Supersedes** ADR lama; simpan alasan historisnya.

Status keputusan: `Proposed`, `Accepted`, `Rejected`, `Superseded`. Status implementasi terpisah: belum dimulai, sebagian, diterapkan, diverifikasi.

## Indeks

| No | Judul | Status keputusan | Status implementasi | Tanggal |
|---|---|---|---|---|
| 0001 | [Storage dan retensi artefak audio](0001-storage-dan-retensi-artefak.md) | Accepted | sebagian | 2026-10-20 |
| 0002 | [Identitas run transkripsi, chunk, dan state pipeline](0002-identitas-run-chunk-dan-state.md) | Accepted | sebagian | 2026-10-20 |
| 0003 | [Retry chunk gagal dan kontrak resume](0003-retry-chunk-gagal-dan-kontrak-resume.md) | Accepted | diterapkan | 2026-10-20 |
| 0004 | [Klasifikasi error provider dan kebijakan retry](0004-klasifikasi-error-dan-kebijakan-retry.md) | Accepted | diterapkan | 2026-10-20 |
| 0005 | [Validasi Base URL provider (pencegahan SSRF)](0005-validasi-base-url-provider.md) | Accepted | diterapkan | 2026-10-20 |
| 0006 | [Retensi artefak chunk dan penjadwalan recovery](0006-retensi-artefak-dan-penjadwalan-recovery.md) | Accepted | diterapkan | 2026-10-20 |
| 0007 | [Verifikasi concurrency memakai MySQL dan dua proses worker](0007-verifikasi-concurrency.md) | Accepted | diterapkan | 2026-10-20 |
| 0008 | [Retensi audio asli dan transkript bertimestamp](0008-retensi-audio-dan-transkript-timestamp.md) | Accepted | diterapkan | 2026-10-20 |
| 0009 | [Retensi audio MP3 hasil konversi selama 90 hari](0009-retensi-audio-90-hari.md) | Accepted | diterapkan | 2026-10-21 |

Keduanya disetujui pemilik repository pada 20 Oktober 2026, sebelum implementasi Fase 1 dimulai. Isi keputusan dan alasannya ada di masing-masing file; ringkasan di sini bukan pengganti.

## Agenda keputusan yang disarankan

| Topik | Fase | Status | Input minimum sebelum diputuskan |
|---|---|---|---|
| Storage/retensi original dan chunk | 1 | Accepted — [ADR 0001](0001-storage-dan-retensi-artefak.md) | — |
| Run/chunk identity dan status kompatibel | 1 | Accepted — [ADR 0002](0002-identitas-run-chunk-dan-state.md) | — |
| Retry chunk gagal dan kontrak resume | 1 | Accepted — [ADR 0003](0003-retry-chunk-gagal-dan-kontrak-resume.md) | — |
| Klasifikasi error provider dan kebijakan retry | 0–1 | Accepted — [ADR 0004](0004-klasifikasi-error-dan-kebijakan-retry.md) | — |
| Validasi Base URL provider (SSRF) | 0 | Accepted — [ADR 0005](0005-validasi-base-url-provider.md) | — |
| Sweep artefak orphan dan scheduler recovery | 1 | Accepted — [ADR 0006](0006-retensi-artefak-dan-penjadwalan-recovery.md) | — |
| Queue/concurrency dan error policy | 0–1 | Belum diputuskan | PCNTL/process manager, lease, provider quota, biaya duplicate request |
| Timestamp/diarization/overlap | 2 | Belum diputuskan | Provider capability dan corpus uji berizin |
| Structured extraction + review | 3–4 | Belum diputuskan | Schema/versioning, source attribution, edit manusia, format bisnis |
| Retrieval dan authorization | 5 | Belum diputuskan | Scope tenant/owner/admin, retensi, kualitas search, volume data |
| CI dan database/worker verification | 0 | Sebagian (CI Actions sudah ada) | Platform target dan failure matrix |

Lihat [Target Architecture](../10_TARGET_ARCHITECTURE.md) dan [Roadmap](../11_IMPLEMENTATION_ROADMAP.md). Agenda ini bukan pilihan teknologi yang sudah disetujui.
