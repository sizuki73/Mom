# Architecture Decision Records (ADR)

Status: panduan pencatatan keputusan; belum ada ADR bernomor yang diterima pada baseline dokumentasi ini.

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

Belum ada keputusan bernomor. Setelah dibuat, isi indeks dengan nomor, judul, status keputusan, status implementasi, tanggal, dan link file.

## Agenda keputusan yang disarankan

| Topik | Fase | Input minimum sebelum diputuskan |
|---|---|---|
| Storage/retensi original dan chunk | 1 | Kapasitas disk, recovery, kebutuhan playback, backup, akses worker |
| Run/chunk identity dan status kompatibel | 1 | Caller status/UI/API, concurrent upload, retry/claim/finalizer |
| Queue/concurrency dan error policy | 0–1 | PCNTL/process manager, lease, provider quota, biaya duplicate request |
| Timestamp/diarization/overlap | 2 | Provider capability dan corpus uji berizin |
| Structured extraction + review | 3–4 | Schema/versioning, source attribution, edit manusia, format bisnis |
| Retrieval dan authorization | 5 | Scope tenant/owner/admin, retensi, kualitas search, volume data |
| CI dan database/worker verification | 0 | Platform target dan failure matrix |

Lihat [Target Architecture](../10_TARGET_ARCHITECTURE.md) dan [Roadmap](../11_IMPLEMENTATION_ROADMAP.md). Agenda ini bukan pilihan teknologi yang sudah disetujui.
