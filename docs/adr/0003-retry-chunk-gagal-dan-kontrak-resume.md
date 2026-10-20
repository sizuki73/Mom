# ADR 0003 — Retry chunk gagal dan kontrak resume

- Status keputusan: Accepted
- Status implementasi: diterapkan (2026-10-20) — service `ChunkRetry`, endpoint web + API, objek `transcription` pada status, dan tombol "Coba Lagi Transkripsi" di UI. Sweep artefak orphan belum ada.
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `fa624c0`
- Penyetuju: pemilik repository (sesi Fase 1, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0001](0001-storage-dan-retensi-artefak.md), [ADR 0002](0002-identitas-run-chunk-dan-state.md)
- Amendemen: amendemen tanggal 2026-10-20 pada [ADR 0001](0001-storage-dan-retensi-artefak.md) tentang retensi artefak chunk saat run gagal permanen.

## Konteks dan masalah

ADR 0002 menetapkan bahwa chunk `succeeded` tidak boleh ditimpa dan retry hanya berlaku untuk chunk `failed` atau `pending`. Namun belum ada mekanisme yang menjalankan retry tersebut, dan dua hal teknis menghalanginya.

Pertama, artefak chunk dihapus saat run mencapai status terminal. [FinalizeMeetingTranscript](../../app/Jobs/FinalizeMeetingTranscript.php) memanggil cleanup direktori `chunks/{run_id}/` baik saat sukses maupun saat gagal permanen. Akibatnya, setelah satu chunk gagal, berkas audio chunk itu tidak ada lagi sehingga chunk tersebut tidak dapat diproses ulang tanpa memotong ulang seluruh audio.

Kedua, tidak ada kontrak yang memberi tahu pengguna maupun klien API bahwa sebagian bagian gagal dan sisanya bisa dicoba lagi. Saat ini kegagalan chunk berakhir sebagai `meetings.status = failed` tanpa informasi berapa bagian yang sudah berhasil.

Risiko biaya perlu dijaga: provider STT berbayar, dan pemrosesan ulang otomatis tanpa batas dapat menguras kuota tanpa sepengetahuan pengguna. Karena itu retry harus terbatas, eksplisit, dan terlihat.

## Scope dan constraint

- Chunk `succeeded` tidak pernah diproses ulang, dan transcript-nya tidak pernah ditimpa.
- Enum `meetings.status` tidak berubah.
- Retry dipicu oleh tindakan eksplisit pengguna atau klien API, bukan otomatis oleh worker.
- Pesan dan error level tetap Bahasa Indonesia.
- Tidak menambah dependency.

## Pilihan yang dipertimbangkan

### Pemicu retry

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Tindakan eksplisit pengguna (tombol "Coba Lagi" / endpoint API) (dipilih) | Biaya terkendali; pengguna tahu apa yang terjadi; dapat diulang sesuai kebutuhan | Butuh tambahan UI dan endpoint |
| B. Otomatis saat worker melihat chunk gagal | Tidak perlu UI; cepat | Biaya STT berulang tanpa batas; sulit dihentikan; bisa loop |
| C. Otomatis dengan batas percobaan per chunk | Lebih mandiri | Tetap berjalan tanpa sepengetahuan pengguna; tetap ada biaya |

### Sumber berkas chunk saat retry

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Pertahankan artefak chunk saat run gagal permanen (dipilih) | Retry tanpa memotong ulang audio; cepat; pemotongan deterministik | Memakai disk lebih lama; perlu sweep artefak run yang ditinggalkan |
| B. Potong ulang audio asli dari sumber | Tidak perlu simpan artefak | Butuh audio asli masih ada; ffmpeg ulang untuk seluruh audio; lebih lambat |
| C. Hapus artefak dan tolak retry | Paling sederhana | Tidak ada retry sama sekali; kontradiksi dengan ADR 0002 |

### Batas percobaan

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Batas keras 3 percobaan per chunk (dipilih) | Biaya terkendali; pesan jelas | Percobaan ke-4 ditolak |
| B. Batas keras 5 percobaan | Lebih toleran | Biaya naik; durasi error memanjang |
| C. Tanpa batas | Paling fleksibel | Risiko biaya tidak terkendali |

## Keputusan

**Retensi artefak chunk.** Artefak `chunks/{run_id}/` **dipertahankan** ketika run gagal permanen, dan dihapus ketika:

1. run berhasil (`succeeded`),
2. run digantikan oleh run baru (audio baru diunggah), atau
3. cleanup artefak orphan dijalankan.

Amendemen pada ADR 0001: semula chunk dihapus saat run terminal apa pun statusnya. Sekarang hanya setelah sukses atau saat digantikan run baru. Audio asli tetap mengikuti ADR 0001, yaitu dihapus setelah transkripsi sukses; audio asli tetap ada saat gagal agar pengguna dapat mengunggah ulang bila chunk tidak bisa dicoba lagi.

**Arti retry.** Retry bersifat eksplisit dan bekerja pada satu run:

1. Chunk berstatus `failed` di-reset ke `pending`; `attempts` tidak direset (kumulatif), `error_message` dan `finished_at` dikosongkan.
2. Chunk `succeeded` tidak tersentuh.
3. Run berstatus `failed` kembali ke `processing`.
4. `meetings.status` kembali ke `transcribing`, `error_message` dikosongkan.
5. Job chunk dijadwalkan ulang **hanya** untuk chunk yang di-reset.

**Batas percobaan.** Maksimal **3** percobaan STT per chunk (kolom `attempts`). Chunk yang sudah mencapai batas tidak lagi di-reset; retry menolak dengan pesan yang menyebutkan bagian mana yang sudah habis percobaan. Chunk yang masih di bawah batas boleh dicoba lagi bersama.

**Trigger.** Dua pemicu yang setara:

- Web: `POST /mom/{meeting}/retry-transcription`.
- API: `POST /api/v1/meetings/{meeting}/retry-transcription`.

Keduanya menjalankan aksi yang sama di service `ChunkRetry`; controller web adalah sumber tunggal, adapter API memanggilnya. Kedua route memeriksa `Meeting::isVisibleTo()`.

**Kontrak status.** Endpoint status (web dan API) menambah objek `transcription` agar UI dan klien dapat membedakan "gagal total" dari "gagal sebagian":

```json
"transcription": {
  "run_status": "failed",
  "total_chunks": 8,
  "completed_chunks": 6,
  "failed_chunks": 1,
  "can_retry": true
}
```

`transcription` bernilai `null` bila meeting belum pernah memakai jalur chunk. `can_retry` bernilai `true` bila ada run `failed` dengan chunk `failed` yang masih di bawah batas percobaan.

**Tidak ada retry lintas run.** Retry selalu pada run yang sama. Audio baru selalu membuat run baru dan men-*supersede* run lama beserta artefaknya.

## Kontrak dan invariant

1. Chunk `succeeded` tidak pernah di-reset, tidak pernah diproses ulang, dan transcript-nya tidak pernah ditimpa.
2. `attempts` bersifat kumulatif dan tidak pernah dikurangi; batas 3 percobaan berlaku seumur hidup chunk.
3. Retry hanya berlaku pada chunk berstatus `failed`. Chunk `pending` atau `processing` tidak disentuh.
4. Retry memindahkan run dari `failed` ke `processing`; run `succeeded` dan `superseded` tidak dapat di-retry.
5. `meetings.transcript` tetap hanya ditulis oleh finalizer, dan hanya setelah seluruh chunk `succeeded`.
6. Retry pada meeting tanpa run `failed` ditolak dengan HTTP 422 dan pesan Bahasa Indonesia.
7. Retry pada chunk yang sudah 3 kali gagal ditolak dengan HTTP 422; pesan menyebutkan jumlah bagian yang masih dapat dicoba.
8. Artefak chunk run yang gagal tetap ada sampai sukses, superseded, atau sweep.
9. Job chunk yang berjalan untuk run `superseded` berhenti tanpa menulis apa pun.
10. Tidak ada pengiriman otomatis oleh worker; hanya route HTTP yang memicu retry.

## Konsekuensi

- Pengguna dapat melanjutkan pekerjaan yang sudah dibayar tanpa mengulang bagian yang sukses.
- Biaya STT terkendali oleh batas percobaan keras dan pemicu eksplisit.
- Disk sementara lebih lama terpakai karena artefak chunk gagal tidak langsung dihapus. Sweep artefak orphan menjadi kebutuhan operasional, bukan opsional.
- Kontrak status berubah additive; klien lama yang mengabaikan kunci `transcription` tetap berfungsi.

## Rollout, migrasi, dan rollback

- Tidak ada migration baru. Kolom `attempts` sudah ada; perubahan hanya pada perilaku job dan penambahan route.
- Route baru bersifat additive; aplikasi lama tetap berfungsi tanpa memanggilnya.
- Rollback: kembalikan route dan service; run yang sedang gagal tetap dapat dicoba ulang secara manual (jalankan job chunk untuk chunk `failed` dengan `attempts` di bawah batas).
- Tidak ada langkah rollback schema.

## Verifikasi dan acceptance criteria

- Retry me-reset hanya chunk `failed`; chunk `succeeded` tetap `succeeded` dengan transcript utuh.
- `attempts` bertambah pada percobaan berikutnya dan tidak pernah berkurang.
- Chunk pada percobaan ketiga yang gagal tidak lagi di-reset pada retry berikutnya; permintaan ditolak dengan 422.
- Setelah retry, run kembali `processing` dan meeting kembali `transcribing` dengan `error_message` kosong.
- `meetings.transcript` tetap `null` sampai seluruh chunk `succeeded`.
- Retry pada meeting tanpa run `failed` ditolak 422.
- Artefak chunk tetap ada setelah kegagalan dan dihapus setelah sukses.
- Endpoint status mengembalikan objek `transcription` yang konsisten dengan isi tabel.
- Route web dan API menghasilkan efek yang sama.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0001 — Storage dan retensi artefak](0001-storage-dan-retensi-artefak.md) — amendemen retensi chunk.
- [ADR 0002 — Identitas run/chunk dan state](0002-identitas-run-chunk-dan-state.md) — identitas dan aturan chunk.
- [Target Architecture](../10_TARGET_ARCHITECTURE.md) — invarian pipeline.
- [Implementation Roadmap](../11_IMPLEMENTATION_ROADMAP.md) — Fase 1 langkah 6 dan 8.
- Tindak lanjut: (a) sweep artefak chunk orphan; (b) penjadwalan recovery otomatis; (c) batas concurrency per provider.
