# ADR 0005 — Validasi Base URL provider (pencegahan SSRF)

- Status keputusan: Accepted
- Status implementasi: belum dimulai
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `0e79ac4`
- Penyetuju: pemilik repository (sesi Fase 1 lanjutan, 20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0001](0001-storage-dan-retensi-artefak.md)

## Konteks dan masalah

Base URL provider diisi sendiri oleh pengguna lewat `/settings` dan disimpan di `ai_settings.base_url` serta `ai_settings.stt_base_url`. Nilainya kemudian dipakai server untuk melakukan permintaan HTTP keluar: daftar model, uji koneksi, transkripsi, dan chat.

Saat ini [SettingsRequest](../../app/Http/Requests/SettingsRequest.php) hanya memvalidasi tipe string dan panjang maksimum 500 karakter. Artinya pengguna dapat membuat server melakukan permintaan ke host mana pun yang mereka tulis, termasuk alamat internal jaringan tempat server berada (metadata layanan cloud, database internal, panel administrasi lain) atau ke `localhost`/alamat loopback yang tidak seharusnya dapat dicapai dari luar.

Dampak nyata pada model ini: pengguna yang tidak berhak dapat memakai server sebagai proksi untuk menjangkau layanan internal, dan memperoleh respons layanan tersebut lewat endpoint "Periksa Ulang" atau daftar model. Ini adalah SSRF (Server-Side Request Forgery).

Batasan penting: aplikasi ini **secara sah** memakai router lokal. Preset `9router` memakai `http://localhost:20128/v1`, dan banyak instalasi memakai router kompatibel OpenAI di jaringan internal. Pembatasan yang memblokir semua alamat privat akan merusak kasus pakai utama produk.

## Scope dan constraint

- Preset `9router` (`http://localhost:20128/v1`) dan router internal yang sah harus tetap dapat dipakai.
- Tidak menambah dependency.
- Pesan error dalam Bahasa Indonesia.
- Validasi berlaku pada saat menyimpan pengaturan, bukan hanya saat memakai.
- Tidak mengubah provider yang sudah ada.

## Pilihan yangucht dipertimbangkan

### Kapan divalidasi

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Validasi saat menyimpan pengaturan (dipilih) | Feedback cepat;Pengaturan yang berbahaya tidak pernah tersimpan | Pengaturan lama yang sudah tersimpan tidak ikut dinilai ulang |
| B. Validasi hanya saat memakai | Tidak mengubah data lama | Pesan error muncul jauh dari sumber masalah |
| C. Keduanya | Paling ketat | Lebih banyak titik kegagalan |

### Batasan alamat

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Skema http/https + blokir alamat metadata & loopback non-loopback-router (dipilih) | Menutup target SSRF klasik tanpa merusak router internal | Alamat privat lain tetap dapat dijangkau |
| B. Blokir semua alamat privat kecuali allowlist | Paling ketat | Memerlukan allowlist yang harus dikelola operator |
| C. Blokir semua alamat privat | Paling ketat | Merusak 9router dan router internal |

### vs DNS

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Periksa nama host pada URL (literal IP diperiksa langsung) (dipilih) | Sederhana; tidak menambah round-trip DNS pada setiap request | Host yang resolve ke alamat internal tidak terdeteksi |
| B. Resolusi DNS lalu periksa alamat | Menutup host yang menunjuk ke IP internal | Menambah latensi dan bisa gagal pada DNS intermittent |
| C. Keduanya | Paling ketat | Kompleksitas dan latensi |

## Keputusan

**Skema.** Base URL hanya boleh memakai `http` atau `https`. Skema lain (misalnya `file`, `gopher`, `dict`) ditolak karena tidak pernah dibutuhkan provider OpenAI-compatible dan bisa mengubah HTTP client menjadi pembaca berkas lokal.

**Kredensial dalam URL.** Bentuk `http://user:pass@host` ditolak agar kredensial tidak ikut tersimpan di log dan tidak terkirim ke host yang tidak connaitre.

**Host kosong.** URL tanpa host ditolak.

**Alamat yang diblokir.** Alamat berikut ditolak pada nilai literal IP:

| Alamat | Alasan |
|---|---|
| `169.254.169.254` dan `169.254.0.0/16` | Endpoint metadata layanan cloud |
| `127.0.0.0/8` selain `127.0.0.1` | Loopback tidak sah |
| `0.0.0.0` dan `::` | Alamat "any" |
| `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` | Jaringan privat |
| `fc00::/7` | IPv6 unique-local |

**Pengecualian router sah.** `127.0.0.1` dan `localhost` **diizinkan**, karena itulah bentuk router lokal yang dipakai preset `9router` dan instalasi sejenis. Alamat privat lain (10/8, 172.16/12, 192.168/16) **tetap ditolak**: preset bawaan memakai loopback, dan router pada jaringan internal dapat dijangkau lewat nama host yang dipetakan ke loopback atau lewat proxy yang sudah dikonfigurasi operator. Ini keputusan sadar: aplikasi mengutamakan mencegah SSRFmetadata-ikonik, bukan memblokir seluruh akses jaringan internal.

Konsekuensinya perlu dicatat: pengguna tetap dapat menulis `http://10.0.0.5/v1`? Tidak — alamat itu ditolak. Yang dapat adalah menulis nama host yang_operator_ telah petakan ke alamat privat (misalnya `router.internal`). Karena itu daftar nama host yang dipetakan operator di luar aplikasi. Batas ini disadari dan dicatat; solução yang lebih ketat (allowlist operator) memerlukan konfigurasi tambahan dan berada di luar cakupan saat ini.

**Nama host (bukan IP literal).** Nama host tidak diperiksa terhadap daftar alamat di atas. Alasannya: resolusi DNS di dalam proses server tidak stabil, bisa gagal, dan menambah latensi pada setiap request. Pemeriksaan nama host di masa depan dapat ditambahkan sebagai allowlist operator.

**Validasi ganda.** Aturan yang sama berlaku di dua tempat:

1. `SettingsRequest` menolak penyimpanan Base URL yang tidak valid, dengan pesan Bahasa Indonesia.
2. `ProviderCatalog::normalizeBase()` memeriksa ulang sebelum request, sehingga data lama yang tersimpan sebelum aturan ini tidak dapat dipakai untuk menjangkau alamat yang diblokir.

**Redireksi.** Permintaan provider memakai `withoutRedirecting()` sehingga server tidak mengikuti redirect ke alamat yang sebelumnya diblokir lewat jalur lain. Respons 3xx diperlakukan sebagai kegagalan HTTP.

## Kontrak dan invariant

1. Base URL yang disimpan harus memakai skema `http` atau `https`.
2. Base URL tidak boleh memuat kredensial (`user:pass@`).
3. Base URL harus memuat host.
4. Host berupa IP literal yang masuk daftar blokir ditolak, kecuali `127.0.0.1`.
5. `localhost` diizinkan sebagai alias loopback yang sah.
6. Pesan penolakan berbahasa Indonesia dan tidak memuat nilai key.
7. Aturan yang sama berlaku saat menyimpan dan saat memakai.
8. Redirect tidak diikuti.
9. Preset provider bawaan semuanya lolos validasi.
10. Validasi tidak mengubah nilai Base URL; normalisasi versi tetap milik `normalizeBase()`.

## Konsekuensi

- Metadata endpoint cloud dan loopback non-router tidak lagi dapat dijangkau lewat pengaturan pengguna.
- Router lokal (`localhost`/preset 9router) tetap berfungsi.
- Pengaturan lama dengan alamat yang diblokir akan gagal saat dipakai dengan pesan jelas, bukan diam-diam.
- Tidak ada allowlist operator; jaringan privat berbasis nama host tetap dapat dijangkau bila operator memetakannya.

## Rollout, migrasi, dan rollback

- Tidak ada migration. Validasi baru berlaku pada penyimpanan dan pemakaian berikutnya.
- Pengaturan lama yang sudah ada tidak diubah; nilainya tetap di database sampai pengguna menyimpan ulang atau memakai.
- Rollback: hapus aturan pada `SettingsRequest` dan `normalizeBase()`. Tidak ada efek schema.

## Verifikasi dan acceptance criteria

- `https://api.groq.com/openai/v1` diterima.
- `http://localhost:20128/v1` diterima (preset 9router).
- `http://127.0.0.1:20128/v1` diterima.
- `http://169.254.169.254/latest` ditolak saat menyimpan.
- `http://10.0.0.5/v1` ditolak saat menyimpan.
- `http://192.168.1.10/v1` ditolak saat menyimpan.
- `file:///etc/passwd` ditolak saat menyimpan.
- `http://user:pass@example.com/v1` ditolak saat menyimpan.
- `http://example.com` tanpa host ditolak.
- Pengaturan yang sudah tersimpan dengan alamat terblokir gagal saat dipakai, bukan saat disimpan.
- Semua preset provider bawaan lolos validasi.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0001 — Storage dan retensi artefak](0001-storage-dan-retensi-artefak.md) — lokasi data.
- [Security](../07_SECURITY.md) — kontrol akses dan temuan GAP-09.
- [Gap Analysis](../09_GAP_ANALYSIS.md) — GAP-09.
- Tindak lanjut: (a) allowlist operator untuk router internal berbasis nama host; (b) allowlist URL per pengguna yang dikelola admin; (c) pembatasan redirect berbasis host.
