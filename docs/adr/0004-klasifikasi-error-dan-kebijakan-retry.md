# ADR 0004 — Klasifikasi error provider dan kebijakan retry

- Status keputusan: Accepted
- Status implementasi: belum dimulai
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `0e79ac4`
- Penyetuju: pemilik repository (sesi Fase 1 lanjutan, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0002](0002-identitas-run-chunk-dan-state.md), [ADR 0003](0003-retry-chunk-gagal-dan-kontrak-resume.md)

## Konteks dan masalah

[HandlesMeetingFailures](../../app/Jobs/Concerns/HandlesMeetingFailures.php) membedakan dua kelompok kegagalan:

| Kelompok | Perilaku sekarang |
|---|---|
| Kegagalan koneksi (`ConnectionException`, `ConnectException`) | Dilempar kembali; queue mencoba ulang sesuai `tries` |
| Error HTTP dari provider (4xx/5xx) | Meeting langsung ditandai `failed`; **tidak pernah** di-retry |

Akibatnya, HTTP 429 (batas permintaan tercapai) dan HTTP 503 (layanan sedang bermasalah) diperlakukan sama dengan HTTP 401 (kunci API ditolak). Padahal tiga hal itu berbeda sifat: 429 biasanya berhasil beberapa saat kemudian, 503 sering bersifat sementara, sedangkan 401 tidak akan pernah berhasil bila key tidak diperbaiki.

GAP-02 menandai ini sebagai P0 dengan tiga syarat: klasifikasi transient vs permanent, retry/backoff terbatas, dan uji biaya serta duplikasi.

Ada dua jalur yang terkena dampak:

1. **Jalur chunk** — satu chunk gagal, seluruh run berhenti, padahal chunk lain mungkin masih bisa dicoba.
2. **Jalur inline dan generasi** — file kecil diproses dalam satu permintaan; HTTP 429 langsung membatalkan pekerjaan tanpa percobaan kedua.

Perlu juga dipertimbangkan bahwa percobaan ulang dapat mengulang pemanggilan STT berbayar. Karena itu retry harus dibatasi dan hanya berlaku pada kegagalan yang benar-benar dapat dipulihkan.

## Scope dan constraint

- Tidak menambah dependency.
- Perilaku chunk yang berhasil tidak boleh berubah (lihat ADR 0002 dan ADR 0003).
- Batas percobaan yang dipakai ADR 0003 (3 percobaan per chunk) tidak boleh dilanggar.
- Pesan error tetap Bahasa Indonesia.
- Tidak mengubah kontrak API.

## Pilihan yang dipertimbangkan

### Pemicu retry

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Retry otomatis oleh queue untuk error transient (dipilih) | Pemulihan otomatis; tidak perlu tindakan pengguna | Ada biaya provider tambahan bila permintaan sebenarnya sempat diproses |
| B. Retry hanya manual (status quo) | Tidak ada biaya tambahan | Satu 429 wastes satu jam kerja pengguna |
| C. Retry otomatis tanpa batas | Paling banyak pemulihan | Biaya tidak terkendali; bisa loop |

### Klasifikasi error

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Berdasarkan status HTTP: transient vs permanent (dipilih) | Mencerminkan perilaku upstream yang sesungguhnya | Perlu pemetaan status yang jelas |
| B. Semua error HTTP diperlakukan sama | Sederhana | 401 yang di-retry hanya membuang waktu |
| C. Berdasarkan pesan error | Tidak perlu status | Rapuh; pesan berubah antar versi |

### Batas percobaan

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Maksimum 3 percobaan per job, backoff 10/30/60 detik (dipilih) | Batas jelas dan lazim | Butuh 3 percobaan untuk skenario yang butuh 2 |
| B. Maksimum 2 percobaan (nilai `tries` sekarang) | Perubahan paling kecil | 429 dengan backoff pendek tetap sering gagal |
| C. 5 percobaan | Lebih toleran | Waktu tunggu total terlalu lama |

## Keputusan

**Klasifikasi.** Error provider diklasifikasi berdasarkan status HTTP:

| Kategori | Status | Perlakuan |
|---|---|---|
| Transient | 408, 425, 429, 500, 502, 503, 504 | Dilempar kembali; queue mencoba ulang |
| Permanent | 400, 401, 403, 404, 405, 413, 422, dan 4xx lain | Meeting/chunk langsung `failed` |
| Koneksi | `ConnectionException`, `ConnectException`, termasuk yang dibungkus | Transient (perilaku sekarang dipertahankan) |
| Tanpa status | Galat internal, berkas hilang, model belum dipilih | Permanent |

**Batas percobaan.** Maksimal **3 percobaan** per job (`tries = 3`) dengan backoff **10, 30, 60 detik**. Backoff ditulis sebagai properti array pada job sehingga worker memilih nilai sesuai nomor percobaan.

**Jalur chunk.** Error transient pada satu chunk melepas klaim chunk (kembali ke `pending`) lalu error dilempar kembali agar queue mencoba ulang **chunk itu saja**. Chunk `succeeded` tidak tersentuh. Error permanen menandai chunk `failed` seperti sekarang.

**Jalur inline dan generasi.** Error transient dilempar kembali sehingga job diulang. Karena transkripsi inline disimpan sebelum generasi, percobaan ulang tidak mengulang panggilan STT yang sudah berhasil.

**Efek samping yang diakui.** Percobaan ulang dapat mengulang panggilan STT bila kegagalan terjadi setelah provider sempat memproses permintaan (misalnya timeout setelah proses). Ini risiko biaya yang tidak dapat dihilangkan sepenuhnya tanpa idempotency key dari provider. Batas 3 percobaan dan backoff yang progressively panjang membatasi paparan. Untuk jalur chunk, chunk `succeeded` tidak pernah diulang sehingga hanya chunk yang benar-benar gagal yang berisiko diduplikasi.

**Interaksi dengan ADR 0003.** Kolom `attempts` pada chunk menghitung seluruh klaim, termasuk klaim akibat retry otomatis. Batas 3 percobaan pada ADR 0003 tetap berlaku sebagai batas total klaim per chunk: setelah `attempts` mencapai 3, retry manual ditolak.

## Kontrak dan invariant

1. Status HTTP transient memicu retry; status HTTP permanent tidak pernah memicu retry.
2. Kegagalan koneksi tetap memicu retry, seperti sebelum ADR ini.
3. Tidak ada job yang melebihi 3 percobaan.
4. Backoff antar percobaan tidak pernah kurang dari 10 detik dan tidak lebih dari 60 detik.
5. Retry otomatis tidak pernah menyentuh chunk `succeeded`.
6. Retry manual tetap dibatasi oleh `attempts` (maksimum 3) sesuai ADR 0003.
7. Error permanen pada chunk tidak membatalkan chunk lain yang sedang berjalan.
8. Pesan error yang tampil ke pengguna tetap Bahasa Indonesia dan tidak memuat secret.
9. Error transient yang akhirnya habis percobaan menghasilkan status `failed` beserta pesan.

## Konsekuensi

- 429 dan 503 tidak lagi membuang pekerjaan pengguna; pemulihan terjadi otomatis.
- 401/403/404 tidak lagi membuang waktu dan biaya.
- Upaya retry dapat menambah biaya provider pada kasus timeout setelah proses.
- Job yang gagal 3 kali memerlukan waktu lebih lama sebelum pesannya terlihat Compared to sebelumnya.

## Rollout, migrasi, dan rollback

- Tidak ada migration. Perubahan pada perilaku job dan penambahan klasifikasi error.
- `tries` naik dari 2 menjadi 3; `backoff` berubah dari scalar menjadi array.
- Rollback: kembalikan `tries` dan `backoff`, serta hapus klasifikasi transient. Tidak ada efek schema.
- Job lama yang sudah ada di antrean akan memakai perilaku baru saat dijalankan.

## Verifikasi dan acceptance criteria

- HTTP 429 pada chunk: chunk kembali `pending`, error dilempar, job diulang; tidak menandai run `failed`.
- HTTP 500 pada chunk: perilaku sama seperti 429.
- HTTP 401 pada chunk: chunk `failed`, run `failed`, tidak ada retry.
- HTTP 429 pada jalur inline: job diulang, bukan langsung `failed`.
- HTTP 401 pada jalur inline: langsung `failed` seperti sekarang.
- Error koneksi: tetap di-retry (regresi dicek).
- Chunk `succeeded` tidak pernah diproses ulang saat chunk lain di-retry.
- `attempts` bertambah pada setiap klaim dan tidak pernah melebihi 3 sebelum retry manual ditolak.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0002 — Identitas run/chunk dan state](0002-identitas-run-chunk-dan-state.md) — identitas dan aturan chunk.
- [ADR 0003 — Retry chunk gagal dan kontrak resume](0003-retry-chunk-gagal-dan-kontrak-resume.md) — retry manual dan batas percobaan.
- [Gap Analysis](../09_GAP_ANALYSIS.md) — GAP-02.
- Tindak lanjut: (a) idempotency key ke provider bila tersedia; (b) metrik biaya provider per chunk; (c) backoff adaptif berbasis `Retry-After`.
