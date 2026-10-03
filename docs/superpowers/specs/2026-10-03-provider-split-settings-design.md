# Desain: Slot Provider Terpisah — Chat/MoM vs Transkripsi Audio

Tanggal: 2026-10-03
Status: disetujui user (Q&A brainstorming, 4 bagian)

## Konteks

Saat ini `AiSetting` per user hanya punya **satu** `base_url` + **satu** `api_key` (berlaku untuk chat dan STT), plus `chat_model`/`stt_model`. Pengguna kena HTTP 429 dari 9Router dan ingin memakai provider gratis yang berbeda per kebutuhan — contoh: Chat/MoM di Google Gemini (konteks 1 juta token) sambil transkripsi audio di Groq (Whisper gratis 8 jam/hari), masing-masing dengan key sendiri.

Permintaan user: pisahkan Base URL, tambah dropdown provider umum (9Router, OpenRouter, Groq, Gemini, …) yang mengisi Base URL otomatis, user tinggal masukkan key + model, dan **bila memilih 9Router harus ada pilihan combo** (fitur *Combos*9Router: grup model dengan strategi Fallback/Round-Robin/Fusion).

Temuan eksplorasi (9Router lokal `http://localhost:20128/v1`):
- Combo **sudah muncul di `GET /v1/models`** dengan penanda `owned_by: "combo"` + `capabilities.contextWindow`/`maxOutput` — tidak perlu endpoint khusus (`/api/combos` butuh auth dashboard, di luar cakupan).
- `GET /v1/models/stt` mengembalikan 12 model STT dengan `owned_by` = provider upstream (groq/gemini/dg).

## Keputusan (dari Q&A)

| Topik | Keputusan |
| --- | --- |
| Struktur | **A** — dua blok mandiri: Chat/MoM dan Transkripsi Audio, masing-masing punya provider + Base URL + API Key + model sendiri |
| Isi "combo" | Combo9Router = grup model dari9Router (screenshot *Combos*), tampil terkelompok di dropdown Chat |
| Provider | **A** — 9Router, Groq, Google Gemini, OpenRouter, **Kustom/Lainnya**; dropdown STT hanya provider yang mendukung audio |
| Data lama | **A** — duplikat otomatis ke kedua blok + deteksi provider dari Base URL |
| Uji koneksi | **A** — satu tombol "Periksa Ulang", dua baris status (Chat / Audio) |
| Pendekatan | **1** — tambah kolom slot di `AiSettings` (bukan tabel baru) |

## Desain

### 1. Data model & migrasi — `database/migrations/2026_10_03_090000_add_provider_slots_to_ai_settings_table.php`

Kolom baru pada `ai_settings`:

| Kolom | Tipe | Isi |
| --- | --- | --- |
| `provider_chat` | varchar(32) nullable | `9router \| groq \| gemini \| openrouter \| kustom` |
| `provider_stt` | varchar(32) nullable | idem |
| `stt_base_url` | varchar(500) nullable | Base URL slot Audio |
| `stt_api_key` | tipe sama `api_key`, cast `encrypted` | key slot Audio |

Kolom lama dipakai ulang sebagai **slot Chat**: `base_url`, `api_key`, `chat_model`. `stt_model` tetap dipakai slot Audio. Nama lama sengaja tidak diganti (kompatibilitas mundur, tanpa rewrite data).

Backfill (sekali di migration): panggil **`AiSetting::backfillLegacySlots(): void`** (method statis baru — query builder level DB, bisa diuji langsung oleh test):
1. `stt_base_url = base_url`, `stt_api_key = api_key` — disalin dengan `DB::raw('base_url')` / `DB::raw('api_key')` agar **ciphertext tidak di-encrypt ulang**.
2. `provider_chat = provider_stt = ProviderCatalog::detect(base_url)` — deteksi dari Base URL.

### 2. Peta provider — `app/Services/ProviderCatalog.php`

```php
public const array PROVIDERS = [
    '9router'    => ['label' => '9Router',        'base' => 'http://localhost:20128/v1', 'stt' => true],
    'groq'       => ['label' => 'Groq',           'base' => 'https://api.groq.com/openai/v1', 'stt' => true],
    'gemini'     => ['label' => 'Google Gemini',  'base' => 'https://generativelanguage.googleapis.com/v1beta/openai/', 'stt' => false],
    'openrouter' => ['label' => 'OpenRouter',     'base' => 'https://openrouter.ai/api/v1', 'stt' => false],
    'kustom'     => ['label' => 'Kustom / Lainnya', 'base' => '', 'stt' => true],
];
```

- `detect(string $baseUrl): string` — cocokkan host: `localhost|127.0.0.1|9router` → `9router`, `api.groq.com` → `groq`, `generativelanguage.googleapis.com` → `gemini`, `openrouter.ai` → `openrouter`, selain itu → `kustom`.
- `label(string $id): string`, `supportsStt(string $id): bool`, `all(): array` (untuk katalog API), `labelFor(AiSetting $setting, string $slot): string` (fallback `detect(base_url)` bila `provider_*` NULL), `connectionMessage(string $label): string`.
- Default user baru (`AiSetting::forUser`): kedua slot `provider = '9router'`, `base_url`/`stt_base_url = DEFAULT_BASE_URL`, key null (belum valid sampai diisi — perilaku sama seperti sekarang).

### 3. Backend API — `SettingsController`, `SettingsRequest`, `AiSetting`

Payload `GET /settings` (`payload()` diperluas):

```json
{ "provider_chat":"9router", "base_url":"…", "has_key":true, "api_key_masked":"sk-…xxxx", "chat_model":"…",
  "provider_stt":"groq", "stt_base_url":"…", "stt_has_key":true, "stt_api_key_masked":"sk-…xxxx", "stt_model":"…",
  "stt_supported":true,
  "quality_tier_full":"…", "quality_tier_quick":"…", "rec_lang":"…",
  "providers":[{"id":"9router","label":"9Router","base":"http://localhost:20128/v1","stt":true}, …] }
```

- **`POST /settings`** (`SettingsRequest`): tambah validasi `provider_chat`, `provider_stt` (`in:9router,groq,gemini,openrouter,kustom`), `stt_base_url` (`sometimes|nullable|string|max:500`, pesan `'stt_base_url.max' => 'Base URL terlalu panjang.'`), `stt_api_key` (`sometimes|nullable|string|max:1000`). Aturan lama dipertahankan: **api_key kosong/tidak dikirim = key lama dipertahankan** (berlaku per slot), nilai `null` = tidak diubah.
- `stt_has_key`/`stt_api_key_masked` dihitung dari `stt_api_key` dengan pola sama seperti `has_key`/`maskedKey()` saat ini (`SettingsController::payload()` line 242–252) — `maskedKey()` di `AiSetting` diberi pasangan slot (`maskedSttKey()` atau parameter).
- **`has_valid_config` tidak ditambahkan ke API** — validitas dua blok tetap dihitung klien: `computeHasValidConfig()` (`mom.js:340`) diperluas dari `base_url && has_key && chat_model && stt_model` menjadi `base_url && has_key && chat_model && stt_base_url && stt_has_key && stt_model` (komentar `mom.js:9` ikut disesuaikan).
- **`GET /settings/models`** — proxy `{base_url}/models` dengan `api_key` slot Chat; respons **tambah `data.combos`** (list id dengan `owned_by:"combo"`) selain `data.models` (tetap `list<string>` — konsumen lama aman).
- **`GET /settings/models/stt`** — proxy `{stt_base_url}/models/stt` dengan `stt_api_key` slot Audio (404 → `manual:true`, perilaku lama; `stt_base_url` kosong → `connectionError` slot Audio, tidak 500).
- **`POST /settings/test`** — satu permintaan, hasil dua slot (bool `chat`/`stt` dipertahankan untuk kompatibilitas; pesan per slot ditambahkan):
  ```json
  { "data": { "chat":true, "stt":false,
              "chat_message":"Chat OK.", "stt_message":"STT gagal (HTTP 401).",
              "message":"Chat OK. STT gagal (HTTP 401)." } }
  ```
  uji Chat = `POST {chat}/chat/completions` 1 token; uji Audio = `GET {stt}/models/stt` (404 → "Endpoint STT tidak tersedia — isi model STT manual."). Exception koneksi per slot → `success:false` + `connectionMessage(label slot)` (label slot yang gagal).
- `AiSetting::hasValidConfig()` tetap mensyaratkan **kedua blok lengkap** (base + key + model per slot) — paritas dengan perilaku lama.
- `base()` (rtrim + tambah `/v1`) dipakai untuk kedua base URL.

### 4. Runtime — `app/Services/NineRouterClient.php`

- `chatStream()` → slot Chat (`base_url`, `api_key`, `chat_model`) — tidak berubah.
- `transcribe()` → slot Audio (`stt_base_url`, `stt_api_key`, `stt_model`) — konstruktor tetap `__construct(AiSetting $setting)` (line 25), metode membaca properti slot dari `$this->setting` masing-masing (tidak ada perubahan signature).
- **Label provider untuk pesan error**: helper `ProviderCatalog::labelFor(AiSetting $setting, string $slot): string` → `provider_*` bila terisi, **fallback `detect(base_url)`** bila NULL (baris hasil migrasi/factory lama tetap aman) + `ProviderCatalog::connectionMessage(string $label): string` = `"Koneksi ke {label} gagal — periksa Base URL & API Key."`. Dua const `CONNECTION_ERROR` (client line 17, controller line 16) **dihapus** dan diganti helper. Dipakai oleh:
  - `NineRouterClient::send()` (line 283) → label sesuai slot request (chat/stt).
  - `NineRouterClient::ensureSuccess()` (line 305) → `"Permintaan ke {label} gagal (HTTP {status}): {penyebab}."` dengan `label` slot sesuai pemakaian (transcribe/listSttModels/testStt → `provider_stt`, chatStream/listModels/testChat → `provider_chat`).
  - `SettingsController::connectionError()` (line 260) + `upstreamError()` (line 268) → label slot yang diuji.
  - **`HandlesMeetingFailures::isConnectionFailure()` (line 49)** membandingkan `=== NineRouterClient::CONNECTION_ERROR` — diubah jadi **prefix+suffix match**: `str_starts_with($msg, 'Koneksi ke ') && str_ends_with($msg, 'periksa Base URL & API Key.')` agar tetap cocok dengan label apa pun.
- Karena **semua fixture test memakai `http://localhost:20128/v1`** → `detect()` = `9router` → label tetap **"9Router"**, maka **assertion pesan lama diperkirakan tetap hijau tanpa perubahan** (diverifikasi saat implementasi; bila ada fixture host lain, assertion-nya disesuaikan).
- Pesan lain (429 → "batas permintaan tercapai…", file hilang) tidak berubah.

### 5. UI — `resources/views/layouts/app.blade.php`, `public/js/mom.js`

Struktur modal (bagian lama dipertahankan di bawah):

```
── Chat / MoM ──────────────────   ── Transkripsi Audio ──────────────
 Provider  [9Router ▾]              Provider  [Groq ▾]
 Base URL  [input]                  Base URL  [input]
 API Key   [input] + hint masked     API Key   [input] + hint masked
 Model Chat [▾ / manual]            Model STT [▾ / manual]
─────────────────────────────────────────────────────────────────────
Kualitas AI — MoM Lengkap · Kualitas AI — Analisa Cepat · Bahasa Rekam
[Periksa Ulang] →  Chat: ✓ OK
                   Audio: ✗ gagal (HTTP 401)
[Selesai]
```

- Provider Chat: semua provider. Provider Audio: hanya `stt:true` (9router, groq, kustom); bila data lama menyimpan `gemini`/`openrouter` di slot Audio, opsi tetap ditampilkan bertanda `(tidak mendukung audio)` + peringatan merah.
- Ganti provider → input Base URL diisi preset (user boleh edit sesudahnya); ganti provider tidak mengosongkan key/model yang sudah terisi.
- Dropdown **Model Chat** memakai `<optgroup>`: **"Combo"** (entri `owned_by === 'combo'`, diurutkan awal) lalu **"Model lainnya"**. Dropdown **Model STT** tetap flat + fallback input manual bila 404.
- Hint key per slot: `API key tersimpan: sk-…xxxx — biarkan kolom kosong untuk mempertahankannya.`
- Satu tombol **Periksa Ulang** → dua baris status (dot + teks Chat, dot + teks Audio) dari `data.chat`/`data.stt`.
- Judul/header yang menyebut "9Router" memakai `label(provider_chat)` dari katalog server.
- Anchor JS: `settingsEls` (`mom.js:312`, tambah elemen slot Audio), `fillSettingsModal` (`:343`, isi dua blok dari payload baru), `computeHasValidConfig` (`:340`, validasi dua blok), save payload (`:411`), hint key (`:349` dipakai ulang per slot).
- Style baru (`optgroup`, baris status) ditulis **inline** — `public/css/mom.css` tetap frozen.

### 6. Error handling

- Semua pesan koneksi/upstream menyebut provider + slot yang bersangkutan (bukan hardcode 9Router).
- `stt_supported:false` → peringatan di modal + pesan jelas saat uji Audio.
- Kegagalan fetch daftar model per slot → pesan gagal slot tersebut saja (tidak memblokir blok lain).

## Testing / Verifikasi

1. **Feature `SettingsTest`** — `show` memuat dua slot + `providers` katalog; `update` menyimpan field baru, key kosong per slot dipertahankan (assert key lama tetap sama via `fresh()`), `models` memakai kredensial Chat & `models/stt` memakai kredensial Audio (`Http::fake` berbeda host/header); `test` mengembalikan `chat` + `stt`. **Perluas 2 assertion struktur JSON lama** (`SettingsTest:41`, `ApiSettingsTest:60`) agar field baru ikut terassert.
2. **Unit `ProviderCatalogTest`** — `detect()` untuk 5 kasus host (localhost, 127.0.0.1, api.groq.com, generativelanguage…, host aneh → kustom) + `supportsStt()` + `label()` + `labelFor()` fallback (provider NULL → detect(base)).
3. **Unit/Feature `NineRouterClientTest`** — `transcribe()` memakai `stt_base_url` + `stt_api_key` (assert URL target & header `Authorization`), `chatStream()` tetap memakai `base_url` + `api_key`.
4. **Assertion pesan error lama** (`SettingsTest:218`, `ApiSettingsTest:74/79/84`, `MeetingPipelineTest:333`, `ApiMeetingTest:228`, `NineRouterClientTest:145`): dengan fallback `labelFor()` dan fixture `localhost:20128` → label "9Router", **diharapkan tetap hijau tanpa diubah** — jalankan suite dan konfirmasi; bila ada yang gagal, perbaiki assertion-nya (bukan kodenya).
5. **Backfill** — uji logika deteksi provider pada migration lewat `ProviderCatalog::detect()` (migration memanggil fungsi yang sama, jadi teruji lewat unit test).
6. **Browser checklist** (dev): ganti provider → Base URL terisi preset; simpan; dropdown Chat memuat `optgroup` Combo dari9Router; Periksa Ulang → dua baris status; alur transkripsi dengan Audio slot memakai Groq sambil Chat memakai9Router.
7. Regresi: `php artisan test` penuh + `vendor/bin/pint --test` + `node --check public/js/mom.js`.

## Di luar cakupan

- Auto-retry backoff untuk 429 (permintaan terpisah sebelumnya, belum disetujui).
- Perubahan tier kualitas, bahasa rekam, atau alur transcribe/generate di luar pemakaian slot.
- Perubahan `public/css/mom.css`.
- Endpoint `/api/combos`9Router (auth dashboard) — combo dibaca dari `/v1/models`.

## Deploy (bila diterapkan ke live)

1. Upload file PHP/JS/Blade yang berubah.
2. `php artisan migrate` (additive: tambah 4 kolom + backfill satu kali).
3. `php artisan config:cache && route:cache && view:cache`.
4. Verifikasi: `GET /settings` memuat dua slot, uji "Periksa Ulang" dua baris, satu alur transkripsi kecil.
Rollback: `migrate:rollback` meng-drop kolom baru; data Chat tidak tersentuh.
