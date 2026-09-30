# Minutes of Meeting (MoM) Generator — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun aplikasi Laravel 13 (web layout 1:1 `mom-generator.html` + REST API `/api/v1` untuk Flutter) yang mengubah audio rapat menjadi Minutes of Meeting PDF lewat 9Router (STT + chat, model dipilih pengguna), dengan login-only (admin mengelola user) dan MySQL 8.4 Laragon.

**Architecture:** Laravel monolitik — Blade me-render layout 1:1 dengan semua CSS/JS asli (client-side: timer, Web Speech, impor dokumen, marked.js, html2pdf); AI dipanggil server-side lewat `NineRouterClient` (OpenAI-compatible). Pipeline transkripsi→MoM→PDF berjalan sebagai job queue database, di-polling UI tiap 1,5 detik; markdown tumbuh bertahap. API mobile memakai Sanctum bearer token pada path yang sama (`/api/v1`).

**Tech Stack:** Laravel 13 (laravel/laravel v13.10, framework ^13.17, PHP ^8.3), MySQL 8.4.3 (Laragon, DB `mom_app`), queue database, laravel/sanctum, league/commonmark + league/commonmark-gfm-extension, dompdf/dompdf, PHPUnit 12 (bawaan skeleton, test pakai sqlite `:memory:`), CDN: marked 4.0.10, xlsx 0.18.5, mammoth 1.6.0, pdf.js 3.11.174, html2pdf.js 0.10.1, Google Fonts (Source Serif 4 + IBM Plex).

**Spec:** `docs/superpowers/specs/2026-09-30-mom-generator-design.md`

## Global Constraints

- Laravel **13** (`laravel/framework ^13.17`), PHP **^8.3** (mesin: PHP 8.3.30); jangan turunkan versi.
- Database runtime: **MySQL** Laragon, nama DB **`mom_app`**, user `root`, password kosong; `QUEUE_CONNECTION=database`. Test: sqlite `:memory:` (phpunit.xml bawaan) — migration harus tetap kompatibel sqlite.
- **Tanpa registrasi** di web maupun API; hanya login. Tambah user/koleksi akun **hanya oleh admin**. Role: enum `admin`|`user` default `user`.
- AI **hanya** via 9Router OpenAI-compatible; **tanpa hardcode provider/model** — model chat & STT dari form Pengaturan (default `base_url` = `http://localhost:20128/v1`).
- Base URL dinormalisasi: `rtrim('/'); bila path belum berakhiran `/v1` → tambahkan `/v1`. Endpoint: `/models`, `/models/stt`, `/chat/completions`, `/audio/transcriptions`.
- Layout web **1:1** dengan `mom-generator.html` (CSS & markup dipindah verbatim; dark mode ikut). Aset statis di `public/` (tanpa build Vite/npm).
- Audio: max **100 MB**; ext **mp3, wav, m4a, webm, ogg, flac**.
- Status meeting: enum `draft|queued|transcribing|generating|done|failed` (default `draft`); `queued` > 5 menit → UI menampilkan peringatan worker queue.
- Job: `timeout = 1800` dtk, `tries = 2`, backoff 10 dtk. Quick summary: sinkron, timeout 60 dtk, tier `quality_tier_quick`.
- Tier → opsi chat: `quick` = temperature 0.2 + max_tokens 4000; `default` = 0.4 + 8000; `complex` = 0.5 tanpa max_tokens.
- `ai_settings.api_key` memakai cast **`encrypted`**; **tidak pernah** muncul di response mana pun — hanya `has_key: bool` + mask `sk-…{4 digit terakhir}`.
- Semua response API JSON: `{success, data, message}`; error validasi 422 `{success:false, errors:{field:[...]}}`; login throttle `6,1`; unauthorized API → 401 JSON.
- Detail meeting yang bukan milik user (admin kecualikan) → **404**, bukan 403.
- Prompt MoM = **SOP 17 bagian persis** dari `mom-generator.html` (string di `<script>`), diakhiri `# DATA MEETING` + field + transkrip dalam `"""`.
- Bahasa UI/pesan error: **Bahasa Indonesia** (mengikuti teks asli HTML).

## Review Focus

Lima kondisi yang paling mungkin menggigit pengguna, tidak diuji langsung oleh tugas lain — tiap baris punya test di tugas yang memiliki kodenya:

1. **API key bocor di response** (settings, meetings, admin, error) → test `settings_response_contains_masked_key_only` (Task 5) dan `meeting_detail_payload_excludes_secrets` (Task 12).
2. **IDOR: user melihat meeting user lain** → test `show_returns_404_for_other_users_meeting` (Task 4) dan `status_returns_404_for_foreign_meeting` (Task 12).
3. **Route register masih ada** (web/API) → test `post_register_returns_404` (Task 2) dan `post_api_register_returns_404` (Task 12).
4. **Generate dengan konfigurasi AI belum lengkap** (key/model kosong) → test `generate_rejects_when_ai_config_incomplete` (Task 9): 422 berisi "Pilih model di Pengaturan AI", job **tidak** terdispatch.
5. **9Router tak terjangkau / key salah** → test `job_marks_failed_with_friendly_message` (Task 9): status `failed`, `error_message` = "Koneksi ke 9Router gagal — periksa Base URL & API Key."; dan `transcribe_rejects_oversized_audio` (Task 9): audio >100 MB / ext salah → 422, file tak diproses.

---

## File Structure

```
app/
  Http/Controllers/
    Auth/LoginController.php            — tampilkan login, proses login, logout (session)
    Admin/UserController.php            — CRUD user (admin only)
    MomController.php                   — halaman /mom + endpoint web (generate, status, history, save, show, delete, pdf, md, transcribe, quick-summary)
    SettingsController.php              — GET/POST settings + models proxy + test koneksi (web)
    Api/V1/AuthController.php           — login/logout/me (token)
    Api/V1/SettingsController.php       — settings + models + test (API)
    Api/V1/MeetingController.php        — meetings + status + generate + transcribe + pdf + markdown + quick-summary (API)
  Http/Middleware/EnsureAdmin.php       — alias 'admin' di bootstrap/app.php
  Http/Requests/                        — StoreMeetingRequest, TranscribeRequest, SettingsRequest, StoreUserRequest (validasi 100 MB/ext di sini)
  Jobs/GenerateMeetingMinutes.php       — pipeline penuh: transkrip (opsional) → chat stream → markdown bertahap → PDF
  Jobs/TranscribeMeetingAudio.php       — STT saja → transcript, kembali ke status draft
  Models/User.php                       — HasApiTokens, HasFactory, role, relasi
  Models/AiSetting.php                  — cast api_key 'encrypted', hasValidConfig(), mask()
  Models/Meeting.php                    — fillable/casts, isVisibleTo(User): bool
  Services/NineRouterClient.php         — listModels, listSttModels, testConnection, chatStream, transcribe; static forUser(User)
  Services/PromptBuilder.php            — SOP 17 bagian + DATA MEETING; build(Meeting): string
  Services/MomPdfGenerator.php          — markdown → HTML (GFM) → Blade pdf template → dompdf → path storage
database/migrations/                    — 0001 users+role (edit bawaan), create_ai_settings, create_meetings
database/seeders/AdminUserSeeder.php    — admin@local.test / password (role admin)
resources/views/
  layouts/app.blade.php                 — <head> (font, CDN, mom.css, CSRF meta), topbar, modal settings, modal riwayat, toast, @yield
  auth/login.blade.php                  — kartu login (design system)
  admin/users.blade.php                 — tabel user + form buat/ubah/hapus
  mom/index.blade.php                   — .layout dua panel (form-panel + doc-panel), markup verbatim dari HTML asli
  pdf/mom.blade.php                     — template PDF (gaya .doc-body)
routes/web.php, routes/api.php          — web session; api dalam prefix v1
public/css/mom.css                      — SELURUH <style> dari mom-generator.html (verbatim) + tambahan kecil (.btn-unduh-pdf)
public/js/mom.js                        — seluruh <script> dari mom-generator.html, adaptasi fetch→endpoint Laravel
public/js/vendor/*.js                   — marked, xlsx, mammoth, pdf.js, html2pdf (diunduh lokal; CDN sebagai fallback tidak perlu)
dev.bat                                 — start php artisan serve + queue:work
tests/Feature/…, tests/Unit/…
```

---

### Task 1: Scaffold Laravel 13 + Database + Queue

**Files:**
- Create: seluruh skeleton Laravel 13 di root `D:\PROJECTS\MoM` (dari `_scaffold`, merge `.gitignore`)
- Modify: `.env` (DB `mom_app`, `QUEUE_CONNECTION=database`), `routes/web.php`
- Test: `tests/Feature/ExampleTest.php` (bawaan)

**Interfaces:**
- Produces: project Laravel 13 berjalan; DB `mom_app` ter-migrasi; perintah `php artisan test` hijau.

- [ ] **Step 1: Buat database MySQL**

```powershell
& "D:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe" -u root -e "CREATE DATABASE IF NOT EXISTS mom_app CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

- [ ] **Step 2: Scaffold proyek ke subfolder lalu pindah ke root**

```powershell
composer create-project laravel/laravel _scaffold "13.*" --prefer-dist
# pindahkan isi _scaffold ke root, kecuali .git/.gitignore/README.md; gabungkan baris .gitignore skeleton ke .gitignore yang ada; hapus _scaffold
```

- [ ] **Step 3: Konfigurasi .env**

Set: `DB_CONNECTION=mysql`, `DB_DATABASE=mom_app`, `DB_USERNAME=root`, `DB_PASSWORD=` (kosong), `QUEUE_CONNECTION=database`. Jalankan `php artisan key:generate`.

- [ ] **Step 4: Verifikasi**

Run: `php artisan migrate` then `php artisan test`
Expected: migrasi sukses (jobs/failed_jobs terbuat); suite bawaan PASS.

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "chore: scaffold Laravel 13 with MySQL and database queue"
```

---

### Task 2: Login (tanpa Register) + Role Admin + Seeder

**Files:**
- Modify: `database/migrations/0001_01_01_000000_create_users_table.php` (tambah kolom `role enum('admin','user') default 'user'`), `app/Models/User.php` (HasApiTokens, `role()`), `routes/web.php`, `bootstrap/app.php` (alias middleware `admin`)
- Create: `app/Http/Controllers/Auth/LoginController.php`, `app/Http/Middleware/EnsureAdmin.php`, `app/Http/Requests/LoginRequest.php`, `database/seeders/AdminUserSeeder.php`, `resources/views/auth/login.blade.php`
- Copy: `public/css/mom.css` ← seluruh `<style>` dari `mom-generator.html` (verbatim)
- Test: `tests/Feature/Auth/LoginTest.php`

**Interfaces:**
- Produces: `POST /login` (email, password) → session; `POST /logout`; middleware alias `admin` (dipakai Task 3); `User::ROLE_ADMIN/ROLE_USER` constants; seeder akun `admin@local.test`/`password`.

- [ ] **Step 1: Tulis test gagal untuk alur auth**

`LoginTest`:
- `guest_is_redirected_to_login` — GET `/` → redirect `/login`
- `user_can_login_with_valid_credentials` — seed admin, POST `/login` valid → redirect `/mom`, authenticated
- `login_fails_with_invalid_password` — POST `/login` salah → kembali ke `/login` + session error `email`
- `user_can_logout` — POST `/logout` → redirect `/login`, guest
- `post_register_returns_404` — POST `/register` → 404
- `non_admin_cannot_access_admin_users_page` — login sebagai user biasa, GET `/admin/users` → 404 (belum ada route; ganti 403 setelah Task 3 — untuk sekarang assert bukan 200)

- [ ] **Step 2: Jalankan test, pastikan gagal**

Run: `php artisan test --filter=LoginTest`
Expected: FAIL (route tidak ada / view tidak ada)

- [ ] **Step 3: Implementasi**

Kolom `role` di migration users + constants di `User`; `LoginRequest` (email required, password required); `LoginController::{showLoginForm, login, logout}` dengan throttle `6,1`; `AdminUserSeeder` dipanggil dari `DatabaseSeeder`; `EnsureAdmin` → `abort_unless($request->user()?->isAdmin(), 404)`; route `GET|POST /login` (guest), `POST /logout` (auth), `GET /` redirect sesuai auth; `login.blade.php` memakai class dari `mom.css` (panel, field, btn-primary, mark) — kartu tengah, palet paper/green/brass.

- [ ] **Step 4: Jalankan test sampai hijau**

Run: `php artisan test --filter=LoginTest` → PASS; `php artisan db:seed` sukses.

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: login-only auth with roles and admin seeder"
```

---

### Task 3: Panel Admin Kelola User

**Files:**
- Create: `app/Http/Controllers/Admin/UserController.php`, `app/Http/Requests/StoreUserRequest.php`, `resources/views/admin/users.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Admin/UserManagementTest.php`

**Interfaces:**
- Consumes: middleware `admin`, seeder dari Task 2.
- Produces: `GET /admin/users` (view), `POST /admin/users` (name, email, password, role), `PATCH /admin/users/{user}` (role **atau** password), `DELETE /admin/users/{user}`.

- [ ] **Step 1: Tulis test gagal**

- `admin_can_create_user` — POST valid → user ada di DB dengan role terpilih
- `admin_cannot_delete_own_account` — DELETE self → 422/403 (pin: 422 dengan pesan "Tidak dapat menghapus akun sendiri")
- `duplicate_email_rejected` — email sama → 422 errors.email
- `user_role_management_allowed_values` — role selain admin/user → 422

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=UserManagementTest` → FAIL

- [ ] **Step 3: Implement**

Route semua di group `middleware('admin')`. `StoreUserRequest` rules: name required, email `required|email|unique:users`, password `required|min:8`, role `required|in:admin,user`. `PATCH` menerima `role` optional + `password` optional|min:8. View: tabel user (nama, email, role, aksi) + form tambah; tombol hapus akun sendiri tidak dirender.

- [ ] **Step 4: Hijau** — `php artisan test --filter=UserManagementTest` → PASS

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: admin user management page"
```

---

### Task 4: Model Meeting + Endpoint Web Riwayat/Detail/Edit/Hapus

**Files:**
- Create: `database/migrations/xxxx_create_meetings_table.php`, `app/Models/Meeting.php`, `app/Http/Controllers/MomController.php` (method: index, history, show, save, destroy), `app/Http/Requests/StoreMeetingRequest.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Meeting/MeetingCrudTest.php`, `database/factories/MeetingFactory.php`

**Interfaces:**
- Consumes: auth session (Task 2).
- Produces:
  - `Meeting::isVisibleTo(User $u): bool` → admin selalu true, selain itu `user_id === $u->id`.
  - `GET /mom` → view `mom.index` (Task 10 mengisi view-nya; sementara view minimal `@extends('layouts.app')` — **buat `resources/views/layouts/app.blade.php` minimal di task ini**: head + CSRF meta + `@yield('content')`, akan diperluas Task 10).
  - `GET /mom/history` → `{success, data:{items:[{id,title,meeting_date,status,created_at}]}}`
  - `GET /mom/{meeting}` → data lengkap field + transcript + markdown + status
  - `POST /mom/{meeting}/save` → update field form (title, meeting_date, location, leader, notetaker, participants, agenda, start_time, end_time, duration, transcript)
  - `DELETE /mom/{meeting}` → `{success:true}`; hapus juga file audio/pdf terkait
  - Semua `{meeting}` dicegat `abort_unless($meeting->isVisibleTo($request->user()), 404)`.

- [ ] **Step 1: Test gagal**

`MeetingCrudTest` (pakai `Meeting::factory()`):
- `history_lists_only_own_meetings` — user A punya 2, user B punya 1 → GET history A hanya milik A
- `admin_history_can_list_all` — admin melihat semua
- `show_returns_404_for_other_users_meeting` — A GET meeting B → 404
- `save_updates_form_fields` — POST save dengan field baru → DB termutakhir
- `delete_removes_meeting` — DELETE → 404 di GET berikutnya; file pdf ikut terhapus (buat file pdf palsu dulu di storage test)

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=MeetingCrudTest` → FAIL

- [ ] **Step 3: Implement migration + model + controller**

Kolom sesuai spec §4 (`title, meeting_date, location, leader, notetaker, participants, agenda, start_time, end_time, duration, audio_path, transcript, markdown, pdf_path, status, error_message, progress_note` + `user_id` FK cascade, index `(user_id,status)`). Factory: faker judul/tanggal meeting. `status` default `draft`.

- [ ] **Step 4: Hijau + commit**

`php artisan test --filter=MeetingCrudTest` → PASS; `git commit -m "feat: meeting model, history, detail, save, delete endpoints"`.

---

### Task 5: Pengaturan AI (9Router) + Proxy Model

**Files:**
- Create: `database/migrations/xxxx_create_ai_settings_table.php`, `app/Models/AiSetting.php`, `app/Http/Controllers/SettingsController.php`, `app/Http/Requests/SettingsRequest.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Settings/SettingsTest.php`

**Interfaces:**
- Produces:
  - `AiSetting::forUser(User $u): self` (lazy-create default), `AiSetting::hasValidConfig(): bool` (base_url, api_key, chat_model, stt_model semuanya non-kosong), `AiSetting::maskedKey(): ?string` → `sk-…ABCD`.
  - Cast `api_key => 'encrypted'`.
  - `GET /settings` → `{success, data:{base_url, chat_model, stt_model, quality_tier_full, quality_tier_quick, rec_lang, has_key, api_key_masked}}`
  - `POST /settings` → simpan; body **tanpa** `api_key`/kosong = key lama dipertahankan.
  - `GET /settings/models` → `{success, data:{models:[string]}}` (proxy `GET {base}/models`)
  - `GET /settings/models/stt` → proxy `GET {base}/models/stt`; endpoint tak ada/404 → `{success:true, data:{models:[], manual:true}}` (fallback input manual)
  - `POST /settings/test` → `{success, data:{chat:bool, stt:bool, message:string}}`
  - Proxy memakai `Http` dengan timeout 10 dtk, header `Authorization: Bearer {key}`; error koneksi → `{success:false, message:"Koneksi ke 9Router gagal — periksa Base URL & API Key."}`.

- [ ] **Step 1: Test gagal**

`SettingsTest` (Http::fake untuk proxy):
- `settings_response_contains_masked_key_only` — simpan key asli `sk-test-1234ABCD`; GET → `api_key_masked` = `sk-…ABCD`, body mentah respons **tidak** memuat string key asli
- `empty_api_key_on_update_preserves_old_key` — POST tanpa api_key → key lama tetap ter-decrypt sama
- `has_valid_config_false_until_models_chosen` — row baru → `hasValidConfig()` false; setelah model diisi → true
- `models_proxy_returns_ids` — fake GET `/models` → daftar id
- `stt_models_endpoint_fallback_to_manual` — fake 404 → `manual:true`

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=SettingsTest` → FAIL

- [ ] **Step 3: Implement** (catatan: `POST /settings` juga menyimpan tier & `rec_lang` — dipakai Task 9/11)

- [ ] **Step 4: Hijau + commit** — PASS; `git commit -m "feat: per-user 9router AI settings with encrypted key"`.

---

### Task 6: NineRouterClient (Chat Stream + STT + Test Koneksi)

**Files:**
- Create: `app/Services/NineRouterClient.php`, `app/Exceptions/NineRouterException.php`
- Test: `tests/Unit/NineRouterClientTest.php`

**Interfaces:**
- Produces (dipakai Task 9, 11, 12):
  - `NineRouterClient::forUser(User $u): self` — throw `NineRouterException("Pilih model di Pengaturan AI")` bila `!hasValidConfig()`
  - `listModels(): array` → `string[]` id
  - `listSttModels(): array` → `string[]`
  - `testConnection(): array{chat:bool, stt:bool, message:string}` — chat: kirim completion `max_tokens:1` (model settings atau model pertama); stt: `GET /models/stt`
  - `chatStream(array $messages, string $model, array $opts, callable $onDelta): string` — POST `/chat/completions` `stream:true`, baca body PSR per baris `data: …`, parse `choices[0].delta.content`, panggil `$onDelta($chunk)`, berhenti di `[DONE]`, return teks penuh. `$opts = ['temperature'=>float, 'max_tokens'=>?int]`
  - `transcribe(string $filePath, string $model, string $language): string` — POST multipart `/audio/transcriptions` (`response_format=json`) → `text`
  - Base URL dinormalisasi sesuai Global Constraints; timeout HTTP 120 dtk (chat/transcribe), 10 dtk (models); `ConnectException` → `NineRouterException("Koneksi ke 9Router gagal — periksa Base URL & API Key.")`; HTTP 4xx/5xx → `NineRouterException("Permintaan ke 9Router gagal (HTTP {code}).")`

- [ ] **Step 1: Test gagal** (`Http::fake`)

- `chat_stream_parses_sse_and_calls_on_delta` — fake body `data: {"choices":[{"delta":{"content":"Halo "}}]}\n\ndata: {"choices":[{"delta":{"content":"Dunia"}}]}\n\ndata: [DONE]\n\n` → return `"Halo Dunia"`, `onDelta` terpanggil 2×
- `transcribe_returns_text_from_json` — fake `{"text":"catatan rapat"}` → `"catatan rapat"`
- `connection_refused_maps_to_friendly_message` — `Http::fake(fn() => throw new ConnectException(...))` → pesan "Koneksi ke 9Router gagal…"
- `base_url_without_v1_gets_normalized` — client dari `http://localhost:20128` → URL request ber-prefix `/v1/models`

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=NineRouterClientTest` → FAIL

- [ ] **Step 3: Implement** — SSE reading via `$response->toPsrResponse()->getBody()->readline()` dalam loop; throw `NineRouterException` (unchecked, RuntimeException subclass).

- [ ] **Step 4: Hijau + commit** — PASS; `git commit -m "feat: 9router client with streaming chat and transcription"`.

---

### Task 7: PromptBuilder (SOP 17 Bagian)

**Files:**
- Create: `app/Services/PromptBuilder.php`
- Test: `tests/Unit/PromptBuilderTest.php`

**Interfaces:**
- Produces: `PromptBuilder::build(Meeting $m): string` — string SOP (disalin **persis** dari `<script>` `mom-generator.html`, dari `Anda berperan sebagai **AI Meeting Analyst` sampai `tanpa basa-basi pembuka atau penutup di luar format.`) + `\n\n---\n\n# DATA MEETING\n\n` + 8 baris field (`Nama Meeting`, `Hari/Tanggal` format Indonesia dari `meeting_date`, `Waktu` gabungan start/end/duration, `Lokasi/Media`, `Pemimpin Meeting`, `Notulen`, `Peserta`, `Agenda`) + `\n\nTranskrip/Catatan Meeting:\n"""\n{transcript}\n"""` + instruksi penutup: susun bagian 1–17, jangan mengarang. Bila `transcript` kosong → literal `(transkrip belum tersedia)`.

- [ ] **Step 1: Test gagal**

- `contains_all_17_section_headings` — assert string memuat `## 1. IDENTITAS MEETING` … `## 17. AI FOLLOW-UP CHECK` (loop 17 penanda)
- `contains_meeting_fields` — title & leader & tanggal terformat (`Senin, 30 September 2026` utk date 2026-09-30) muncul
- `transcript_wrapped_in_triple_quotes` — transcript unik `XYZZY-123` muncul di antara `"""`

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=PromptBuilderTest` → FAIL

- [ ] **Step 3: Implement** — tempel SOP dari file HTML asli (baca `mom-generator.html` saat implementasi; jangan mengetik ulang dari ingatan).

- [ ] **Step 4: Hijau + commit** — PASS; `git commit -m "feat: prompt builder with corporate MoM SOP"`.

---

### Task 8: MomPdfGenerator (Markdown → PDF)

**Files:**
- Create: `app/Services/MomPdfGenerator.php`, `resources/views/pdf/mom.blade.php`
- Modify: `composer.json` (via command)
- Test: `tests/Unit/MomPdfGeneratorTest.php`

**Interfaces:**
- Consumes: markdown hasil Task 7/9.
- Produces: `MomPdfGenerator::generate(Meeting $m): string` — path relatif storage (`pdfs/mom-{id}.pdf`); markdown → HTML via `CommonMarkConverter` + extension `TableExtension, AutolinkExtension, StrikethroughExtension, TaskListExtension` (GFM) → render `pdf.mom` (inline CSS meniru `.doc-body`: h1 border-bottom 2px `#1F4B3F`, tabel border `#DAD5C6` + header bg `#E7EEE9`, blockquote border-left `#A9873F`, font `'Source Serif 4', Georgia, serif` utk heading & `'IBM Plex Sans', sans-serif` utk body, A4, margin 28pt) → dompdf (`isRemoteEnabled` false — font remote hanya memberi fallback bila tak termuat) → `Storage::put`.

- [ ] **Step 1: Test gagal**

- `generates_pdf_with_percent_header` — `generate()` menghasilkan file yang dibaca mulai dengan `%PDF`, size > 2 KB
- `renders_tables_from_gfm_markdown` — markdown tabel input → tidak exception (output PDF mengandung teks `Keputusan` bila dompdf mengekstrak teks — assert minimal: file terbentuk & tidak kosong)

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=MomPdfGeneratorTest` → FAIL

- [ ] **Step 3: Implement** — `composer require league/commonmark league/commonmark-gfm-extension dompdf/dompdf`

- [ ] **Step 4: Hijau + commit** — PASS; `git commit -m "feat: server-side PDF generation from MoM markdown"`.

---

### Task 9: Pipeline Job (Transkripsi → Chat → PDF) + Endpoint Generate/Status/Transcribe/Quick

**Files:**
- Create: `app/Jobs/GenerateMeetingMinutes.php`, `app/Jobs/TranscribeMeetingAudio.php`, `app/Http/Controllers/` method tambahan di `MomController` (generate, status, transcribe, quickSummary)
- Modify: `routes/web.php`, `app/Http/Requests/StoreMeetingRequest.php` (validasi audio: `nullable|file|max:102400|mimes:mp3,wav,m4a,webm,ogg,flac`)
- Test: `tests/Feature/Meeting/MeetingPipelineTest.php`

**Interfaces:**
- Consumes: `NineRouterClient` (Task 6), `PromptBuilder` (7), `MomPdfGenerator` (8), `AiSetting::hasValidConfig()` (5), `Meeting` (4).
- Produces:
  - `POST /mom/generate` (multipart: field form + `audio?`) → pre-flight `hasValidConfig()` gagal → **422** `{message:"Pilih model di Pengaturan AI"}` (job tidak di-dispatch); valid → buat meeting, simpan audio bila ada, status `queued`, dispatch `GenerateMeetingMinutes`, balas `{meeting_id}`.
  - `GET /mom/{meeting}/status` → `{status, progress_note, markdown, transcript, error_message}`
  - `POST /mom/transcribe` (audio saja, tanpa id) → buat meeting draft + audio, dispatch `TranscribeMeetingAudio`, `{meeting_id}`; `POST /mom/{meeting}/transcribe` (audio) → ganti audio + dispatch ulang.
  - `POST /mom/quick-summary` body `{transcript}` → sinkron `chatStream` prompt ringkas 3 bagian (tier `quality_tier_quick`) → `{markdown}`.
  - `GET /mom/{meeting}/pdf` → `response()->file(...)` + `Content-Disposition: attachment; filename="MoM-{title}.pdf"` (404 bila `pdf_path` belum ada); `GET /mom/{meeting}/markdown` → download `.md` berisi `markdown`.
  - Job `GenerateMeetingMinutes(int $meetingId)`: `timeout=1800, tries=2, backoff=10`. Alur: audio && transcript kosong → status `transcribing`, STT → simpan transcript; status `generating` → messages = `[user: PromptBuilder::build]` + (bila `markdown` parsial dari percobaan gagal: `+ [assistant: partial, user: "Lanjutkan tepat dari akhir potongan di atas tanpa mengulang."])` → `chatStream` dengan tier `quality_tier_full`; `$onDelta` akumulasi + **update DB maksimal 1×/detik** → `progress_note="Menyusun MoM…"`. Selesai → `MomPdfGenerator::generate` → `pdf_path`, status `done`, `progress_note="Selesai"`. `ConnectException` → rethrow (retry); `NineRouterException` lain → status `failed` + `error_message`; `failed()` callback → status `failed` + pesan `"Proses gagal total — coba lagi."`
  - Job `TranscribeMeetingAudio(int $meetingId)`: status `transcribing` → simpan transcript → status kembali `draft`, `progress_note="Transkripsi selesai (N karakter)"`.

- [ ] **Step 1: Test gagal** (`Http::fake` untuk 9router + `Queue::fake` / run sync)

- `generate_creates_meeting_and_dispatches_job` — POST generate valid → `{meeting_id}`, status `queued`
- `generate_rejects_when_ai_config_incomplete` — settings tanpa model → 422, message "Pilih model di Pengaturan AI", `Queue::assertNothingPushed()`
- `transcribe_rejects_oversized_audio` — file >100 MB (stream sintetis) → 422; ext `.exe` → 422
- `pipeline_completes_and_builds_pdf` — Http::fake transcribe + SSE chat → run job handle → status `done`, `transcript` terisi, `markdown` memuat `# MINUTES OF MEETING`? (SOP meminta judul itu — fake mengembalikan `# MINUTES OF MEETING\n...`), file `pdfs/mom-{id}.pdf` ada, `pdf_path` terisi
- `job_marks_failed_with_friendly_message` — fake `ConnectException`? (ini rethrow → retry → `failed()`) **pin dua test**: (a) HTTP 401 fake → status `failed` + `error_message` memuat "Permintaan ke 9Router gagal (HTTP 401)"; (b) `Http::fake` lempar `ConnectException` → job `tries=2` → setelah gagal semua, `failed()` → status `failed` + memuat "Proses gagal total"
- `quick_summary_returns_markdown` — fake SSE → `{markdown}` non-kosong
- `pdf_and_markdown_endpoints_download_files` — meeting `done` + file pdf buatan → GET pdf ber-`Content-Type: application/pdf`; GET markdown ber-`Content-Disposition` + body memuat markdown meeting; meeting belum `done` → 404

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=MeetingPipelineTest` → FAIL

- [ ] **Step 3: Implement** — update `markdown` bertahap pakai `Carbon::now()` guard (simpan bila >1 dtk sejak simpan terakhir, atau chunk ke-akhir).

- [ ] **Step 4: Hijau + commit** — PASS; `git commit -m "feat: async transcribe/generate/pdf pipeline with status polling"`.

---

### Task 10: UI Statik 1:1 (Blade + Aset + mom.js Inti)

**Files:**
- Create: `resources/views/mom/index.blade.php` (markup verbatim `.layout` dua panel + tombol tambahan `#downloadPdfBtn` "Unduh PDF" di doc-toolbar), `public/js/mom.js` (adaptasi bagian non-AI dari `<script>` asli: timer, tanggal, charcount, toast, notice, settings modal UI, history modal render, recorder Web Speech, impor dokumen, reset Meeting Baru, renderMarkdown via marked, copy/print/email/whatsapp/html2pdf share)
- Modify: `resources/views/layouts/app.blade.php` (topbar, modal settings & riwayat, toast — verbatim; tambah identitas dari `@auth`), `resources/views/mom/index.blade.php` memuat CDN/vendor scripts
- Download: `public/js/vendor/` — marked.min.js, xlsx.full.min.js, mammoth.browser.min.js, pdf.min.js (+pdf.worker), html2pdf.bundle.min.js
- Test: `tests/Feature/Meeting/MomPageTest.php`

**Interfaces:**
- Consumes: `layouts.app` (Task 4), `mom.css` (Task 2), auth (Task 2).
- Produces: `GET /mom` (auth) menampilkan seluruh layout 1:1 dalam kondisi **belum terhubung backend AI** — `generateBtn` disabled + notice "Fitur AI belum dikonfigurasi…" sesuai perilaku asli saat `sample` null. `mom.js` siap di-task selanjutnya; semua interaksi non-AI (timer, rekam, impor dokumen, charcount, reset, print, copy, share html2pdf) berfungsi mandiri.

- [ ] **Step 1: Test gagal**

`MomPageTest`:
- `mom_page_contains_layout_landmarks` — GET `/mom` → 200, HTML memuat `class="layout"`, `id="generateBtn"`, `id="docBody"`, `id="settingsOverlay"`, `id="historyOverlay"`, `class="topbar"`, `id="transkrip"`
- `mom_page_requires_auth` — guest GET `/mom` → redirect `/login`

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=MomPageTest` → FAIL

- [ ] **Step 3: Implement port statik**

Salin markup dari `mom-generator.html` → Blade (`{{ }}`/`@auth` hanya untuk identitas user & CSRF meta; sisanya verbatim). Ekstrak `<style>` → `public/css/mom.css` **sudah ada** (Task 2 — verifikasi identik). Ekstrak `<script>` → `public/js/mom.js`, dengan: hapus bagian `claude.use`/`sample` (ganti dengan flag `let backendReady=false;`), pertahankan lainnya; `fetch` ber-label TODO-WIRING agar Task 11 tinggal mengisi.

- [ ] **Step 4: Hijau + verifikasi visual manual**

Run: `php artisan test --filter=MomPageTest` → PASS. Buka `/mom` di browser (agent-browser/webapp-testing) → bandingkan dengan `mom-generator.html`: topbar, dua panel, modal, dark mode OK.

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: static 1:1 UI port of mom-generator.html"
```

---

### Task 11: Wiring JS ke Backend (Generate, Poll, Settings, Riwayat, Transkrip Audio, Quick)

**Files:**
- Modify: `public/js/mom.js` (ganti TODO-WIRING dengan fetch sesungguhnya), `resources/views/mom/index.blade.php` (tombol "Transkrip File Audio" di box recorder, `#downloadPdfBtn`)
- Test: `tests/Feature/Meeting/WebWiringTest.php` (endpoint-level; perilaku JS diverifikasi manual di Step 4)

**Interfaces:**
- Consumes: semua endpoint Tasks 4, 5, 9; `layouts.app` CSRF meta `csrf-token`.
- Produces perilaku:
  - `init()`: `GET /settings` → isi modal; `GET /settings/models` & `/settings/models/stt` saat modal dibuka (fallback input manual bila `manual:true`); `POST /settings/test` → dot `ok/bad` + `#connText`; `GET /mom/history` saat modal riwayat dibuka.
  - **Buat MoM**: FormData POST `/mom/generate` → `{meeting_id}` → interval 1500 ms `GET /mom/{id}/status`: `transcribing`→ statusText dari `progress_note` + isi `#transkrip`; `generating` → `renderMarkdown(markdown)` bertahap; `done` → dot done + aktifkan `#downloadPdfBtn` (arahkan `GET /mom/{id}/pdf`); `failed` → notice-error `error_message`; `queued` > 5 menit → notice warn worker. Tombol Hentikan → `clearInterval` + statusText "Dihentikan".
  - **Transkrip File Audio**: pilih file → tombol → FormData POST `/mom/transcribe` → `meeting_id` → polling sama sampai `draft` + transcript terisi.
  - **Simpan ke Riwayat**: `POST /mom/{id}/save` (bila belum ada id → toast "Belum ada meeting aktif…"). **Riwayat**: Buka → `GET /mom/{id}` isi form + markdown; Hapus → `DELETE`. **Meeting Baru**: reset + `currentMeetingId=null`.
  - **Analisa Cepat**: `POST /mom/quick-summary` `{transcript}` → render ke `#quickOutput`.

- [ ] **Step 1: Test gagal** (endpoint kontrak yang dipakai JS)

- `generate_endpoint_returns_meeting_id_for_form_post` — POST multipart field form → `{meeting_id}`
- `transcribe_endpoint_creates_draft_with_audio` — POST audio → `{meeting_id}`, audio_path terisi
- `quick_summary_endpoint_accepts_transcript_json` — `{transcript}` → `{markdown}`
- `status_endpoint_returns_polling_shape` — response memuat 5 key: `status, progress_note, markdown, transcript, error_message`

- [ ] **Step 2: Jalankan, pastikan gagal** → FAIL

- [ ] **Step 3: Implement wiring** — semua fetch pakai header `X-CSRF-TOKEN` dari meta; error non-2xx → `setNotice` merah (peta error: 422 → pesan dari response, 401 → redirect `/login`).

- [ ] **Step 4: Hijau + uji manual end-to-end**

Run: `php artisan test --filter=WebWiringTest` → PASS. Checklist manual (browser + `php artisan queue:work` jalan): login → isi settings (base url, key, pilih model) → Tes Koneksi dot hijau → isi form → upload mp3 → Buat MoM → status transcribing→generating → markdown tumbuh → done → Unduh PDF valid → Riwayat → Buka → Meeting Baru. Transkrip File Audio tanpa generate juga teruji.

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: wire web UI to generate/poll/settings/history endpoints"
```

---

### Task 12: REST API `/api/v1` (Sanctum) untuk Flutter

**Files:**
- Modify: `composer.json` (`php artisan install:api`), `routes/api.php`, `bootstrap/app.php` (prefix `v1` — pin: daftarkan routes api dengan prefix `api` bawaan + grup `Route::prefix('v1')` di dalam `routes/api.php`)
- Create: `app/Http/Controllers/Api/V1/{AuthController,SettingsController,MeetingController}.php`, `app/Http/Middleware/EnsureAdmin.php` (dipakai ulang untuk admin-only ops)
- Test: `tests/Feature/Api/ApiAuthTest.php`, `tests/Feature/Api/ApiSettingsTest.php`, `tests/Feature/Api/ApiMeetingTest.php`

**Interfaces:**
- Consumes: model/service dari Tasks 4–9 (kontrak identik dengan web).
- Produces (semua `auth:sanctum` kecuali login; wrapper `{success, data, message}`):
  - `POST /api/v1/auth/login` `{email,password}` → `{token, user:{id,name,email,role}}`; `POST /api/v1/auth/logout`; `GET /api/v1/auth/me`
  - `GET|PUT /api/v1/settings`, `GET /api/v1/settings/models`, `GET /api/v1/settings/models/stt`, `POST /api/v1/settings/test` (delegate ke logika sama dengan web)
  - `GET /api/v1/meetings?all=1` (admin), `POST /api/v1/meetings` (multipart + `auto_transcribe` bool → dispatch transcribe job bila true), `GET|PUT|DELETE /api/v1/meetings/{id}`
  - `POST /api/v1/meetings/{id}/generate`, `GET /api/v1/meetings/{id}/status`, `POST /api/v1/meetings/{id}/transcribe`, `POST /api/v1/meetings/{id}/quick-summary`, `GET /api/v1/meetings/{id}/pdf` (`response()->file` + `Content-Disposition`), `GET /api/v1/meetings/{id}/markdown` (download `.md`)
  - Semua `{id}` non-visible → 404; admin bypass.

- [ ] **Step 1: Test gagal**

`ApiAuthTest`: `login_returns_bearer_token`; `login_wrong_password_returns_401_json`; `me_requires_token` (tanpa token → 401); `post_api_register_returns_404`.
`ApiSettingsTest`: `settings_update_and_get_roundtrip`; `settings_response_contains_masked_key_only`.
`ApiMeetingTest`: `index_isolated_per_user_and_admin_all`; `status_returns_404_for_foreign_meeting`; `create_with_audio_then_generate_flow` (Queue::fake); `pdf_endpoint_returns_pdf_content_type`; `meeting_detail_payload_excludes_secrets` (serialize seluruh response detail → string tak memuat api_key/base_url user).

- [ ] **Step 2: Jalankan, pastikan gagal** — `php artisan test --filter=Api` → FAIL

- [ ] **Step 3: Implement** — helper response di base controller `Api\V1\Controller::ok($data, $message)` / `fail($message, $code)`.

- [ ] **Step 4: Hijau + curl smoke**

`php artisan test --filter=Api` → PASS. Curl login → token → GET meetings → POST generate (Queue::fake cukup untuk smoke lokal bila worker jalan pakai audio asli — opsional).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: sanctum API v1 for mobile app"
```

---

### Task 13: Operasional + Verifikasi Akhir

**Files:**
- Create: `dev.bat` (start `php artisan serve` + `php artisan queue:work` di dua window), `database/seeders/` pastikan `DatabaseSeeder` memanggil `AdminUserSeeder`
- Modify: `.env.example` (cetak konvensi DB mom_app + queue database)

**Interfaces:**
- Produces: satu perintah menjalankan aplikasi + worker; suite test penuh hijau.

- [ ] **Step 1: Tulis `dev.bat`**

```bat
@echo off
start "MoM - Server" cmd /k php artisan serve
start "MoM - Queue Worker" cmd /k php artisan queue:work --tries=2 --timeout=1800
```

- [ ] **Step 2: Jalankan seluruh suite**

Run: `php artisan test`
Expected: semua PASS (termasuk seluruh test Review Focus).

- [ ] **Step 3: Smoke checklist end-to-end** (browser, worker jalan)

1. Login `admin@local.test` → tambah 1 user biasa → login user itu → hanya lihat riwayatnya.
2. Pengaturan AI: isi base URL 9Router + key + pilih model chat/STT → Tes Koneksi hijau.
3. Upload mp3 → Buat MoM → progres → PDF terunduh valid.
4. URL `POST /register` & `POST /api/v1/auth/register` → 404.
5. GET `/settings` via DevTools → tidak memuat key asli.

- [ ] **Step 4: Final commit**

```bash
git add -A
git commit -m "chore: dev runner, env example, full test suite green"
```
