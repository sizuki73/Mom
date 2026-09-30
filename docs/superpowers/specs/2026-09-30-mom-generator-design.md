# Design Spec — Aplikasi Minutes of Meeting (MoM)

**Tanggal:** 2026-09-30
**Status:** Disetujui user (desain per-bagian sudah di-approve)
**Workspace:** `D:\PROJECTS\MoM`

---

## 1. Ringkasan

Aplikasi web + API mobile untuk menghasilkan **Minutes of Meeting (MoM)** dari **file audio rekaman rapat (mis. mp3)**, dalam format **PDF**, dengan layout dan tampilan **1:1** terhadap `mom-generator.html` yang disediakan.

- **Stack:** Laravel 13 (terbaru, `v13.34`, syarat `PHP ^8.3` — mesin: PHP 8.3.30), **MySQL 8.4 via Laragon** (pengganti MariaDB; driver Laravel identik), queue database.
- **AI:** provider-agnostic melalui **9Router** (OpenAI-compatible). Konfigurasi (Base URL, API Key, **model chat**, **model STT**) diinput pengguna lewat form Pengaturan. **Tidak ada hardcode Claude/provider tertentu.**
- **Auth:** hanya **Login** (tanpa registrasi). Penambahan user/karyawan dilakukan **admin** yang login lewat panel Pengguna (web). Role: `admin`, `user`.
- **Mobile (Flutter):** konsumsi REST API `/api/v1` dengan **Sanctum bearer token**.

### Konteks environment

| Item | Status |
|---|---|
| PHP 8.3.30 + Composer 2.10 (Laragon) | ✓ |
| MySQL 8.4.3 berjalan (Laragon) | ✓ — dipilih user (bukan MariaDB) |
| ffmpeg | ✓ terpasang (tidak wajib dipakai) |
| 9Router | ✓ user punya API key; endpoint chat + STT |
| Token Harbor (tokenharbor.ai) | tersedia tapi endpoint audio/STT tidak didukung — bukan bagian desain |
| Workspace | hanya berisi `mom-generator.html` |

---

## 2. Keputusan Desain (disetujui)

1. **Laravel monolitik**: Blade (layout 1:1) + API Sanctum + DB queue dalam satu codebase. (Ditolak: frontend statis terpisah; Inertia/Vue.)
2. **MySQL via Laragon** (bukan instalasi MariaDB).
3. **Queue database + polling** (bukan sinkron, bukan SSE).
4. **Login saja + role admin/user** (tanpa registrasi publik).
5. **Fitur lengkap seperti HTML** — layout & fitur 1:1: timer rapat, rekam mikrofon (Web Speech), impor dokumen (PDF/Word/Excel/CSV/TXT), analisa cepat, riwayat, share PDF/email/WhatsApp, meeting baru.
6. **PDF server-side (dompdf)** — dipakai web dan API Flutter agar identik.

---

## 3. Arsitektur & Alur Data

```
┌───────────────────────┐        ┌──────────────────────────────────────┐
│ Browser (Blade 1:1)   │        │ Flutter App                          │
│ - session cookie      │        │ - Sanctum bearer token               │
└──────────┬────────────┘        └──────────────┬───────────────────────┘
           │ web routes                        │ /api/v1/*
           ▼                                   ▼
┌──────────────────────────────────────────────────────────────────────┐
│                        LARAVEL 13 (PHP 8.3)                         │
│  Auth (login/roles) │ Settings (9Router) │ Meetings CRUD │ PDF       │
└──────────────┬──────────────────────────────────────┬────────────────┘
               │ dispatch job                         │ poll status
               ▼                                      │
┌──────────────────────────────┐   ┌──────────────────┴────────────────┐
│ DB queue (mysql)             │   │ MySQL 8.4 (Laragon)               │
│ queue:work (1 worker)        │   │ users, ai_settings, meetings,     │
└──────────────┬───────────────┘   │ jobs, failed_jobs, PAT            │
               │                   └───────────────────────────────────┘
               ▼
┌──────────────────────────────────────────────────────────────────────┐
│ Job: GenerateMeetingMinutes                                          │
│  1. STT   → POST {base_url}/v1/audio/transcriptions (model STT)      │
│  2. MoM   → POST {base_url}/v1/chat/completions (model chat,         │
│            stream:true, prompt SOP 17 bagian dari HTML asli)         │
│  3. Simpan markdown + progress_note bertahap (di-poll UI)            │
│  4. PDF   → league/commonmark → dompdf → storage                     │
└──────────────────────────────────────────────────────────────────────┘
```

**Alur inti (permintaan utama):** login → upload mp3 di panel kiri → "Buat MoM" → job `queued` → `transcribing` (textarea transkrip terisi via polling) → `generating` (markdown tumbuh di panel kanan) → `done` → tombol Unduh PDF aktif.

**Keamanan key:** `ai_settings.api_key` di-encrypt (`Crypt::encryptString`); tidak pernah masuk response API (hanya `has_key` + mask `sk-…xxxx`). Key hanya dipakai server-side.

---

## 4. Skema Database (MySQL)

```
users
  id, name, email (unique), password, role enum('admin','user') default 'user',
  timestamps

personal_access_tokens              ← Sanctum (bawaan)

ai_settings                         ← konfigurasi 9Router per user
  id, user_id FK unique,
  base_url          varchar(255) default 'http://localhost:20128/v1',
  api_key           text (encrypted),
  chat_model        varchar(255) default '',
  stt_model         varchar(255) default '',
  quality_tier_full  enum('quick','default','complex') default 'complex',
  quality_tier_quick enum('quick','default','complex') default 'quick',
  rec_lang          varchar(16)  default 'id-ID',
  timestamps

meetings                            ← riwayat + pipeline proses
  id, user_id FK,
  title            varchar(255)     ← nama meeting
  meeting_date     date             ← hari/tanggal
  location         varchar(255)     ← lokasi/media
  leader           varchar(255)     ← pemimpin meeting
  notetaker        varchar(255)     ← notulen
  participants     text             ← peserta
  agenda           text
  start_time       varchar(32)      ← timer (hasil formatJam)
  end_time         varchar(32)
  duration         varchar(64)
  audio_path       varchar(255) null
  transcript       longtext null    ← hasil STT / tempelan manual
  markdown         longtext null    ← hasil MoM (tumbuh bertahap)
  pdf_path         varchar(255) null
  status  enum('draft','queued','transcribing','generating','done','failed')
                  default 'draft',
  error_message    text null,
  progress_note    varchar(255) null,
  timestamps
  index(user_id, status)

jobs, failed_jobs                   ← queue database (bawaan Laravel)
```

- **Riwayat = `meetings`**; `user` hanya melihat miliknya, `admin` melihat semua.
- Field form lengkap (termasuk timer & agenda) tersimpan → "Buka" dari riwayat mengisi kembali form, perilaku sama dengan HTML asli.

---

## 5. Pemetaan UI Web (Layout 1:1)

### Struktur

```
resources/views/
├── layouts/app.blade.php      ← <head>, CSS asli, topbar, modal settings, modal riwayat, toast
├── auth/login.blade.php       ← HANYA login (tidak ada register)
├── admin/users.blade.php      ← panel Pengguna (admin only)
└── mom/index.blade.php        ← .layout dua panel (form-panel + doc-panel)
```

### Tetap 100% identik (client-side)

- Seluruh CSS asli (light/dark mode, Source Serif 4 + IBM Plex Sans/Mono, palet paper/green/brass)
- Topbar: `Sekretariat·Rapat` + tombol Meeting Baru / Riwayat / Pengaturan AI
- Panel kiri: nama, tanggal (+ display "Senin, 30 September 2026"), lokasi, pemimpin/notulen, peserta, agenda, **timer Mulai/Selesai Rapat**, **rekam mikrofon (Web Speech API)**, **impor dokumen** (pdf.js/mammoth/xlsx → append ke transkrip, client-side), textarea transkrip + charcount, **Analisa & Ringkas Cepat**, tombol Buat MoM / Hentikan
- Panel kanan: doc-toolbar (status dot, Simpan Riwayat, Salin Markdown, Unduh .md, Cetak/PDF via `window.print()`, Bagikan PDF via html2pdf.js, Email, WhatsApp), doc-body render `marked.js`, empty-state, toast, konfirmasi Meeting Baru

### Perubahan koneksi ke backend

| Asli (`claude.use(...)`) | Menjadi (Laravel) |
|---|---|
| `claude.use('sample')` | `POST /mom/generate` → create meeting + dispatch job |
| Streaming `onText` | Polling `GET /mom/{id}/status` tiap 1,5 dtk → `markdown` bertambah bertahap |
| `claude.use('db')` riwayat | `GET /mom/history`, `POST /mom/{id}/save`, `DELETE /mom/{id}` — meeting **otomatis tersimpan** saat "Buat MoM"; tombol **Simpan ke Riwayat** dipertahankan 1:1 dan berfungsi menyimpan perubahan form/meeting yang sedang terbuka (jika belum ada meeting aktif → tidak berbuat apa-apa + toast info) |
| `claude.use('user')` | Session login (`auth`), identitas di modal settings |
| Settings di localStorage | Form settings → `POST /settings` (base URL, key, model chat/STT, tier, bahasa) |
| Tombol "Putar & Rekam Otomatis" | **"Transkrip File Audio"** (di dalam box recorder, layout tak berubah) → upload → job STT saja → hasil masuk textarea transkrip |
| — | **Pengaturan AI** extended: Base URL, API Key, dropdown Model Chat (`GET {base}/v1/models`), dropdown Model STT (`GET {base}/v1/models/stt`), Tes Koneksi |

### Halaman baru (mengikuti design system yang sama)

- **Login** — kartu tengah, palet paper/green/brass. (Tanpa Register.)
- **Pengguna (admin)** — tabel user: buat akun (nama, email, password, role), ubah role, reset password, hapus.

---

## 6. Pipeline Proses

### 6.1 Generate MoM (tombol "Buat MoM")

1. Client `POST /mom/generate` (field form + opsi audio) → meeting `status=queued`, dispatch job → `{meeting_id}` → polling dimulai.
2. Job `GenerateMeetingMinutes` (`tries: 2`, backoff 10 dtk, timeout 30 menit):
   - **`transcribing`** — jika ada `audio_path`: `POST {base}/v1/audio/transcriptions` (model STT dari settings, `language` sesuai `rec_lang`, `response_format=json`) → simpan `transcript` → `progress_note = "Transkripsi selesai (N karakter)"`.
   - **`generating`** — prompt = **SOP 17 bagian persis dari `mom-generator.html`** + `# DATA MEETING` + transkrip → `POST {base}/v1/chat/completions` (`stream: true`, model chat dari settings, temperature/`max_tokens` mengikuti `quality_tier_full`) → tiap chunk: update `markdown` + `progress_note = "Menyusun MoM…"`.
   - **PDF** — `markdown` → HTML (league/commonmark + GFM tables) → template internal dengan CSS `.doc-body` yang sama (hijau `#1F4B3F`, heading Source Serif, tabel `#DAD5C6`) → dompdf A4 → `pdf_path`.
   - `status=done`. Gagal → `status=failed` + `error_message` → notice merah di UI + tombol coba lagi.

### 6.2 Polling

`GET /mom/{id}/status` → `{status, progress_note, markdown, transcript, error_message}`. Selama `queued/transcribing/generating` → render markdown bertahap (terasa seperti streaming); `done` → dot hijau.

### 6.3 Transkrip saja

Tombol "Transkrip File Audio" → upload → job hanya langkah STT → textarea terisi.

### 6.4 Analisa & Ringkas Cepat

Request sinkron ke `/v1/chat/completions` dengan `quality_tier_quick`, timeout 60 dtk, hasil dirender di `quick-output`.

### 6.5 PDF

Satu layanan `MomPdfGenerator` dipakai: tombol web "Unduh PDF" + endpoint API `GET /meetings/{id}/pdf`.

### 6.6 Batasan & validasi audio

Max **100 MB**; ext: `mp3, wav, m4a, webm, ogg, flac`; divalidasi server (MIME + extension). Disimpan di `storage/app/uploads/meetings/`.

### 6.7 Deteksi worker mati

UI: status `queued` > 5 menit → peringatan "Proses tertunda — worker queue belum berjalan (`php artisan queue:work`)".

---

## 7. API untuk Flutter (`/api/v1`, Sanctum)

### Autentikasi (tanpa register)

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/auth/login` | `{email, password}` → `{token, user}` |
| POST | `/auth/logout` | revoke token |
| GET | `/auth/me` | profil + role |

### Pengaturan AI

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/settings` | base_url, tier, lang, `has_key`, masked key, chat_model, stt_model |
| PUT | `/settings` | simpan (`api_key` optional — kosong = tidak diganti) |
| GET | `/settings/models` | proxy aman `GET {base}/v1/models` → daftar model chat |
| GET | `/settings/models/stt` | proxy aman `GET {base}/v1/models/stt` → daftar model STT; **fallback:** bila endpoint tak tersedia di deploment 9Router, UI menyediakan input teks manual untuk ID model STT |
| POST | `/settings/test` | tes koneksi (1-token chat + head transcriptions) |

### Meetings

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/meetings` | riwayat (user: miliknya; admin: `?all=1`), paginated |
| POST | `/meetings` | multipart: field form + `audio` (optional) + `auto_transcribe` |
| GET | `/meetings/{id}` | detail lengkap (form terisi kembali) |
| POST | `/meetings/{id}/generate` | dispatch job (draft / coba ulang; lanjut dari markdown parsial bila ada) |
| GET | `/meetings/{id}/status` | polling status |
| POST | `/meetings/{id}/transcribe` | upload/ulang audio → job STT saja |
| PUT | `/meetings/{id}` | edit form + simpan manual |
| DELETE | `/meetings/{id}` | hapus (admin semua) |
| GET | `/meetings/{id}/pdf` | stream PDF |
| GET | `/meetings/{id}/markdown` | unduh `.md` |
| POST | `/meetings/{id}/quick-summary` | analisa ringkas cepat |

### Konvensi

- Guard `auth:sanctum` → 401 JSON.
- Validasi FormRequest → 422 `{errors: {field: [...]}}`.
- Rate limit `throttle:6,1` pada login.
- Response konsisten: `{success, data, message}`.
- **Tidak ada endpoint register di API maupun web.**

### Alur Flutter (implementasi nanti, di luar scope spec ini)

login → GET settings (isi base_url/key/model) → POST meetings (multipart audio) → poll status 2 dtk → tampilkan markdown → GET pdf → share.

---

## 8. Error Handling

| Skenario | Penanganan |
|---|---|
| 9Router tak terjangkau / key salah | `failed` + pesan jelas ("Koneksi ke 9Router gagal — periksa Base URL & API Key") → notice merah + coba lagi |
| Model chat/STT belum dipilih | Tolak sebelum dispatch: "Pilih model di Pengaturan AI" (pre-flight `has_valid_config`) |
| Audio > 100 MB / format salah | 422, file tidak diproses |
| Stream terputus | job retry 2×; markdown parsial tersimpan, generate ulang melanjut |
| Job gagal total | `failed_jobs` tercatat, meeting `failed`, bisa hapus/ulang |
| Session/token habis | web → redirect login; API → 401 |
| Worker queue mati | peringatan UI setelah `queued` > 5 menit |

---

## 9. Testing (Pest/PHPUnit, Laravel 13)

- **Feature:** login/logout; tanpa auth → redirect/401; role admin vs user pada riwayat (isolation); CRUD meeting; validasi upload audio; polling status; download pdf/markdown; settings CRUD; **key tidak pernah bocor di response**; tidak ada route register.
- **Unit:** prompt builder (SOP + data meeting); markdown → HTML → dompdf smoke test (PDF terbentuk & tidak kosong); encrypt/decrypt `api_key`; transisi status pipeline.
- **Deterministik:** `Http::fake` untuk 9Router (transkripsi & chat completion dipalsukan; stream disimulasikan).
- Jalankan: `php artisan test`.

---

## 10. Operasional Lokal

- `.env`: `DB_CONNECTION=mysql` (Laragon, database `mom_app`), `QUEUE_CONNECTION=database`, `APP_URL=http://127.0.0.1:8000`.
- Menjalankan: `php artisan serve` + `php artisan queue:work` (script `.bat` penyedia keduanya).
- Seeder: akun admin `admin@local.test` / `password` (role admin).
- Migrasi: `php artisan migrate --seed`.

## 11. Out of Scope

- Aplikasi Flutter (spec API ini adalah kontraknya; pembuatan app mobile terpisah).
- Deployment produksi, HTTPS, email verification.
- Penggantian/penambahan provider AI selain lewat form 9Router.
- Instalasi MariaDB (dibatalkan — pakai MySQL Laragon).
