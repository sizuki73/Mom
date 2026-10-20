# ADR 0007 — Verifikasi concurrency memakai MySQL dan dua proses worker

- Status keputusan: Accepted
- Status implementasi: diterapkan (2026-10-20)
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `b8c8a9d`
- Penyetuju: pemilik repository (sesi verifikasi Fase 1, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0002](0002-identitas-run-chunk-dan-state.md), [ADR 0003](0003-retry-chunk-gagal-dan-kontrak-resume.md), [ADR 0004](0004-klasifikasi-error-dan-kebijakan-retry.md)

## Konteks dan masalah

Suite utama aplikasi berjalan di SQLite `:memory:` dengan `QUEUE_CONNECTION=sync`. Dua batasan itu membuat beberapa kelas bug tidak terlihat:

- **Tidak ada locking.** SQLite `:memory:` adalah satu koneksi; tidak ada perilaku `SELECT ... FOR UPDATE`, tidak ada unique constraint yang ditegakkan di bawah contention nyata, tidak ada deadlock.
- **Tidak ada antrean sungguhan.** Job berjalan inline di proses yang sama. Tidak ada competition, tidak ada lease/reservation, tidak ada worker yang bisa mati di tengah jalan.

Akibatnya, beberapa pertanyaan penting tentang pipeline chunk tidak bisa dijawab oleh suite utama:

1. Apakah dua worker bisa memproses chunk yang sama?
2. Apakah dispatch ganda menghasilkan dua panggilan STT (biaya ganda)?
3. Apakah finalizer yang dijalankan dua kali menulis transcript dua kali?
4. Apa yang terjadi pada chunk ketika worker mati setelah provider sempat merespons tetapi sebelum hasil disimpan?
5. Apakah recovery benar-benar memulihkan klaim yang menggantung?

Pertanyaan pertama sampai ketiga dijawab oleh unit test dengan `Http::fake` dan `Queue::fake`, tetapi keduanya memalsukan bagian yang justru sedang diuji: `Http::fake` tidak punya competition, `Queue::fake` tidak punya worker.

## Scope dan constraint

- Verifikasi tidak boleh memakai database dev aplikasi (`mom_app`).
- Tidak boleh meninggalkan proses worker atau mock server berjalan setelah test.
- Testsuite baru harus dilewati pada suite biasa supaya `php artisan test` tetap cepat dan tidak butuh MySQL.
- Tidak menambah dependency Composer.

## Pilihan yang dipertimbangkan

### Cara memverifikasi

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Testsuite terpisah dengan MySQL + proses worker asli (dipilih) | Menguji perilaku sebenarnya termasuk DB engine, queue, dan OS | Butuh MySQL lokal; lebih lambat; harus membersihkan proses |
| B. Assertion statis terhadap kode | Cepat; tanpa infrastruktur | Hanya membuktikan apa yang ditulis programmer, bukan apa yang terjadi |
| C. Hanya test integrasi satu proses dengan MySQL | Lebih dekat ke produksi | Tetap tanpa competition antar worker |

### Isolasi database

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Database khusus `mom_app_concurrency` (dipilih) | Data dev tidak tersentuh; bisa di-`migrate:fresh` setiap kali | Perlu hak membuat database |
| B. Tabel dengan prefix berbeda pada database dev | Tidak perlu hak membuat database | `migrate:fresh` tetap menyentuh database dev |
| C. Database ephemeral per eksekusi | isolation penuh | Terlalu berat; lambat |

### Cara memverifikasi jumlah panggilan STT

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Mock provider HTTP yang incremented penghitung di file (dipilih) | Menghitung permintaan nyata dari dua proses; tidak perlu instrumentasi aplikasi | Perlu mock server lokal |
| B. Menghitung dari `Http::fake` di dalam test | Sederhana | Tidak menghitung antar proses |
| C. Memeriksa tabel `chunk.transcript` saja | Tanpa infrastruktur | Tidak membedakan 1 panggilan dengan 2 panggilan yang menghasilkan teks sama |

## Keputusan

**Testsuite `tests/Concurrency`.** Berisi test yang memakai:

| Komponen | Nilai |
|---|---|
| Database | MySQL `mom_app_concurrency` (dibuat/dibuang tiap eksekusi) |
| Queue | `database` (tabel `jobs` sungguhan) |
| Worker | Dua proses `php artisan queue:work --queue=transcribe` yang dijalankan lewat `proc_open` |
| Provider | Mock HTTP server OpenAI-compatible yang menambah penghitung pada file dan membalas `{"text": "Bagian N"}` |

**Pemicu.** Test dilewati kecuali `MOE_CONCURRENCY=1` disetel. Perintah menjalankan test:

```sh
set MOE_CONCURRENCY=1 && vendor\bin\phpunit --testsuite=Concurrency
```

Testsuite `Concurrency` didaftarkan di [phpunit.xml](../../phpunit.xml) sehingga file-nya ikut tercakup, tetapi setiap test menandai dirinya skipped bila flag tidak ada.

**Skenario yang diuji.**

1. **Dispatch ganda** — tiap chunk didispatch dua kali dan finalizer didispatch dua kali. Hasil yang diharapkan: tepat satu panggilan STT per chunk, satu baris chunk per indeks, transcript tersusun satu kali, status `draft`.
2. **Dua worker** — enam chunk, dua worker aktif. Hasil: enam panggilan STT, `attempts = 1` pada setiap chunk (klaim atomik bekerja).
3. **Worker dibunuh** — mock provider menunda respons, worker dibunuh saat permintaan berjalan, chunk tertinggal `processing` tanpa transcript. Recovery mengembalikan chunk ke `pending` dan menjadwalkannya ulang; hasil: chunk `succeeded`, `attempts = 2`, **dua panggilan STT**. Ini bukti duplikasi biaya yang diakui pada ADR 0004, sekaligus bukti recovery berfungsi.

**Pembersihan proses.** Perintah `proc_open` wajib memakai bentuk **array** pada Windows; bentuk string membuat `cmd.exe` menjadi proses induk sehingga `proc_terminate` hanya mematikan `cmd.exe` dan meninggalkan `php.exe` yatim. Test memakai array perintah dan `taskkill /F /T` sebagai pengaman.

**Job yang di-reserve worker mati.** Job yang sudah di-reserve tetap berada di tabel `jobs` sampai `retry_after` lapse. Itu perilaku Laravel yang disengaja dan **bukan** pekerjaan tertunda; test menghitung hanya job dengan `reserved_at IS NULL`.

**Perbaikan yang lahir dari verifikasi ini.** Test menemukan bug nyata: `TranscribeMeetingChunk::updateProgress()` dapat menimpa status terminal meeting. Bila finalizer sudah menulis `draft` sementara satu chunk selesai belakangan, progres susulan mengembalikan status ke `transcribing` — meeting menggantung meski transkrip sudah utuh. Perbaikan: pembaruan progres hanya berlaku saat status masih `queued` atau `transcribing`. Regression test: `ChunkedTranscriptionTest::test_late_chunk_progress_does_not_downgrade_finished_meeting` (diverifikasi gagal tanpa perbaikan).

## Kontrak dan invariant

1. Testsuite concurrency tidak boleh mengubah database `mom_app` atau data pengguna lain.
2. Semua proses worker dan mock server harus berhenti saat test selesai, bahkan ketika test dihentikan di tengah jalan.
3. Tidak boleh ada satu pun panggilan STT tambahan akibat dispatch ganda atau worker yang sama memproses chunk sama.
4. `attempts` pada chunk harus naik tepat satu kali per klaim yang berhasil.
5. Chunk yang worker MATIkan harus dapat dipulihkan oleh `mom:recover-transcriptions` dan selesai pada percobaan berikutnya.
6. Test tidak boleh bergantung pada urutan timing antar proses; yang diperiksa adalah invarian akhir.
7. Status terminal meeting tidak boleh diturunkan oleh pembaruan progres yang terlambat.

## Konsekuensi

- Race condition dan perilaku worker mati kini terbukti, bukan diasumsikan.
- Verifikasi memerlukan MySQL lokal; CI tanpa MySQL akan melihat test ini sebagai skipped.
- Suite biasa tetap cepat karena test concurrency dilewati secara default.
- Biaya provider yang terduplikasi setelah worker mati terukur dan terdokumentasi.

## Rollout, migrasi, dan rollback

- Tidak ada migration pada database aplikasi. Database `mom_app_concurrency` dibuat dan dibuang oleh test.
- Rollback: hapus direktori `tests/Concurrency` dan entri testsuite di `phpunit.xml`. Tidak ada efek pada aplikasi.

## Verifikasi dan acceptance criteria

- `php artisan test` tetap hijau tanpa MySQL tambahan (3 test concurrency ter-skip).
- `MOE_CONCURRENCY=1 vendor\bin\phpunit --testsuite=Concurrency` hijau berulang (diverifikasi 4× berturut-turut).
- Tidak ada proses `php.exe` tersisa setelah suite selesai.
- Skenario dispatch ganda menghasilkan tepat satu panggilan STT per chunk.
- Skenario worker mati menunjukkan `attempts` naik ke 2 dan dua panggilan STT.

Hasil aktual: **lulus** — 3 test, 30 assertion, hijau 4× berturut-turut; bug `updateProgress` ditemukan, diperbaiki, dan diregresikan.

## Referensi dan tindak lanjut

- [ADR 0002 — Identitas run/chunk](0002-identitas-run-chunk-dan-state.md) — klaim atomik dan idempotensi.
- [ADR 0003 — Retry chunk gagal](0003-retry-chunk-gagal-dan-kontrak-resume.md) — recovery manual.
- [ADR 0004 — Kebijakan retry](0004-klasifikasi-error-dan-kebijakan-retry.md) — risiko duplikasi biaya.
- [Initial Audit](../audits/INITIAL_AUDIT.md) — bukti eksekusi.
- Tindak lanjut: (a) skenario multi-host dengan filesystem bersama; (b) CI dengan dua worker di engine MySQL; (c) kegagalan storage (disk penuh) saat menyimpan artefak chunk — belum terverifikasi karena sulit disimulasikan lintas platform.

### Verifikasi kegagalan persist (tambahan 2026-10-20)

Testsuite `tests/Concurrency/PersistFailureTest` menambah empat skenario dengan trigger MySQL sebagai simulasi kegagalan write:

| Skenario | Perilaku yang disyaratkan |
|---|---|
| Penyimpanan hasil chunk ke DB gagal | Exception dilempar; chunk bukan `succeeded`; transkrip null; klaim dilepas ke `pending`; meeting bukan `done`/`draft` |
| Pemulihan setelah trigger dilepas | Chunk yang sama berhasil diproses ulang; transkrip tersimpan; meeting `draft` |
| Penyimpanan transcript meeting gagal | Transaksi rollback; transcript tidak tertulis sebagian; run bukan `succeeded`; finalizer diulang menulis utuh sekali |
| Berkas chunk hilang | Chunk `failed` dengan pesan jelas |

**Bug kedua yang ditemukan:** bila penyimpanan hasil chunk ke database gagal, klaim chunk tidak dilepas sehingga chunk tertinggal di `processing` dan setiap retry ditolak klaim atomiknya — run menggantung tanpa batas. Perbaikan: kegagalan persist melepas klaim sebelum exception dilempar.
