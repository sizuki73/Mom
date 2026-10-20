# ADR 0006 — Retensi artefak chunk dan penjadwalan recovery

- Status keputusan: Accepted
- Status implementasi: belum dimulai
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `9979248`
- Penyetuju: pemilik repository (sesi Fase 1 lanjutan, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0001](0001-storage-dan-retensi-artefak.md), [ADR 0002](0002-identitas-run-chunk-dan-state.md), [ADR 0003](0003-retry-chunk-gagal-dan-kontrak-resume.md)

## Konteks dan masalah

Dua hal belum tertutup pada Fase 1.

**Artefak orphan.** Chunk audio disimpan di `chunks/{run_id}/`. Direktori itu dihapus saat run berhasil atau saat run digantikan run baru ([ADR 0003](0003-retry-chunk-gagal-dan-kontrak-resume.md)). Namun ada beberapa jalur yang meninggalkan direktori:
- worker mati keras saat memotong audio (power loss, `kill -9`), sehingga `chunks/{run_id}/` ada tanpa baris chunk di database;
- run gagal permanen lalu pengguna mengunggah audio baru; `supersedeActiveRuns` menghapus direktori run lama, tetapi pemotongan yang sedang berjalan di worker lain bisa menulis ulang berkas;
- job `ChunkPlanner::plan()` gagal di tengah (misalnya disk penuh) sehingga direktori sudah dibuat tetapi baris chunk belum lengkap.

Akibatnya storage privat menumpuk berkas audio yang tidak pernah dibersihkan. Untuk audio 2 jam, satu direktori dapat berukuran ratusan megabyte.

**Recovery manual.** Perintah `mom:recover-transcriptions` mengembalikan chunk yang menggantung ke antrean dan menyelesaikan run yang transkripsinya sudah lengkap. Namun perintah itu harus dijalankan manusia. Kalau worker mati di tengah malam, meeting menggantung sampai ada yang ingat.

## Scope dan constraint

- Tidak menambah dependency.
- Perintah yang sudah ada (`mom:recover-transcriptions`) tidak boleh berubah perilakunya.
- Sweep hanya boleh menghapus artefak yang **tidak mungkin** dibutuhkan lagi.
- Jadwal tidak boleh berjalan di environment yang tidak punya worker aktif; penjadwalan adalah fitur opsional.
- Tidak ada deletion data pengguna (transcript, markdown, PDF, baris database).

## Pilihan yang dipertimbangkan

### Kapan artefak dibersihkan

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Sweep berbasis usia dengan ambang konservatif (dipilih) | Sederhana; tidak bergantung pada event | Butuh waktu agar file benar-benar hilang |
| B. Sweep langsung saat run terminal | Tidak pernah menumpuk | Tidak menutup kasus worker mati |
| C. Sweep berbasis ukuran total | Menjaga kuota storage | Terlalu agresif untuk audio panjang |

### Mekanisme penjadwalan

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Laravel scheduler + `schedule:run` (dipilih) | Native Laravel; mudah dikonfigurasi | Perlu cron satu baris |
| B. Cron sistem yang memanggil artisan secara langsung | Tidak butuh `schedule:run` | Logika jadwal tersebar |
| C. Daemon sendiri | Kontrol penuh | Infrastruktur tambahan |

### Ambang usia

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. 7 hari (dipilih) | Cukup lama untuk recovery manual | Penumpukan sementara |
| B. 24 jam | Cleanup cepat | Berisiko menghapus run yang masih diproses |
| C. 30 hari | Sangat aman | Storage penuh lebih lama |

## Keputusan

**Sweep artefak orphan.** Perintah baru `mom:prune-chunk-artifacts` menghapus direktori di bawah `chunks/` yang:

1. **tidak punya** run dengan `run_id` sama di database (artefak benar-benar orphan), atau
2. run-nya sudah berstatus `succeeded` atau `superseded` (artefak tidak lagi dibutuhkan), atau
3. run-nya berstatus `failed` **dan** lebih tua dari ambang(default **7 hari**, dapat diubah dengan opsi `--older-than-days`), sehingga ada kesempatan retry manual.

Perintah **tidak** menghapus artefak run berstatus `pending` atau `processing`, dan tidak pernah menghapus berkas di luar direktori `chunks/`. Perintah mendukung `--dry-run` untuk melihat rencana tanpa menghapus.

**Batas jumlah.** Perintah memproses maksimal `--limit` direktori per eksekusi (default 200) supaya eksekusi yang panjang tidak membebani worker. Eksekusi berikutnya melanjutkan sisanya.

**Penjadwalan recovery.** Jadwal Laravel didaftarkan di `routes/console.php`:

| Task | Jadwal | Perintah |
|---|---|---|
| Recovery chunk menggantung | Setiap 10 menit | `mom:recover-transcriptions` |
| Sweep artefak orphan | Setiap hari pukul 03:15 | `mom:prune-chunk-artifacts` |

Jadwal dijalankan oleh `php artisan schedule:run` (cron satu baris per menit) atau `php artisan schedule:work`. Bila cron tidak diaktifkan, seluruh fitur tetap berfungsi manual.

**Idempotensi dan keamanan.** Sweep aman dijalankan berulang: direktori yang tidak ada diabaikan. Perintah hanya menyentuh path di bawah `chunks/` pada disk `local`, dan menolak nama direktori yang mengandung pemisah path (`..`, `/`, `\`) untuk mencegah keluar dari direktori target.

## Kontrak dan invariant

1. Sweep tidak pernah menghapus artefak run berstatus `pending` atau `processing`.
2. Sweep hanya menghapus direktori di bawah `chunks/` pada disk `local`.
3. Sweep dapat dijalankan berulang tanpa efek samping (idempoten).
4. Sweep tidak menghapus baris database, transcript, markdown, atau PDF.
5. Recovery terjadwal memakai perintah yang sama dengan recovery manual; perilakunya identik.
6. Tanpa cron, fitur tetap berfungsi manual; tidak ada ketergantungan pada jadwal untuk correctness.
7. Jadwal tidak menjalankan dua instance bersamaan untuk perintah yang sama (Laravel memakai mutex bawaan untuk task terjadwal).
8. Pesan keluaran perintah berbahasa Indonesia.

## Konsekuensi

- Storage privat tidak lagi menumpuk berkas transkripsi yang tidak terpakai.
- Recovery menjadi otomatis; meeting tidak menggantung semalaman.
- menambah satu baris cron pada deployment; tanpa itu, cleanup manual tetap dibutuhkan.
- Artefak run gagal tetap ada sampai 7 hari; itu ruang yang cukup untuk retry manual.

## Rollout, migrasi, dan rollback

- Tidak ada migration. Perintah baru dan penjadwalan baru.
- Rollback: hapus entri jadwal di `routes/console.php`; perintah tetap bisa dipakai manual.
- Tidak ada efek schema.

## Verifikasi dan acceptance criteria

- Direktori tanpa run di database terhapus.
- Direktori run `succeeded` dan `superseded` terhapus.
- Direktori run `failed` yang masih muda tetap ada; yang lebih tua dari ambang terhapus.
- Direktori run `pending`/`processing` tidak pernah terhapus.
- `--dry-run` tidak menghapus apa pun tetapi melaporkan rencana.
- Perintah idempoten: dijalankan dua kali tidak error.
- Nama direktori dengan `..` ditolak.
- Jadwal terdaftar dan dapat dilihat dengan `php artisan schedule:list`.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0001 — Storage dan retensi artefak](0001-storage-dan-retensi-artefak.md) — lokasi artefak.
- [ADR 0003 — Retry chunk gagal](0003-retry-chunk-gagal-dan-kontrak-resume.md) — perlakuan artefak saat gagal.
- [Gap Analysis](../09_GAP_ANALYSIS.md) — GAP-03 dan GAP-08.
- Tindak lanjut: (a) alarm bila run menggantung lebih dari N jam; (b) laporan pemakaian storage chunk; (c) retensi berbeda untuk run yang belum selesai.
