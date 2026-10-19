# Desain: Transkripsi Audio via OpenRouter (`POST /audio/transcriptions`)

Tanggal: 2026-10-06
Status: disetujui user (brainstorming: 1 pertanyaan klarifikasi, 2 kalibrasi model, pilihan pendekatan B → 2)

## Konteks

User ingin memakai **OpenRouter untuk Chat dan STT sekaligus** (satu API key). Gejala yang dilaporkan:

- **A.** Periksa Ulang selalu merah: `Chat OK. Endpoint STT tidak tersedia — isi model STT manual.`
- **B.** Transkripsi file pernah gagal terus (sebelumnya bisa dengan provider 9Router).

Temuan eksplorasi & fakta terverifikasi (2026-10-06):

- **OpenRouter MEMILIKI endpoint STT resmi** `POST /api/v1/audio/transcriptions` (rilis Mei 2026; docs "OpenAI-style multipart works unchanged"):
  - Body JSON `{model, input_audio:{data(base64), format}, language?, response_format?}` **atau** multipart gaya OpenAI (`file` + `model`), batas multipart **25 MB**.
  - Timeout upstream **60 detik pemrosesan** (bukan batas durasi audio) → audio panjang wajib bersegmen.
  - Discover model: `GET /models?output_modalities=transcription`.
- **Bukti langsung (dijalankan hari ini, key user):**
  - `POST https://openrouter.ai/api/v1/audio/transcriptions` multipart (persis bentuk `NineRouterClient::transcribe`) + key `sk-or-v1…` user3 + `openai/whisper-large-v3-turbo` → **HTTP 200** `{"text":"","usage":{"seconds":1,"cost":0.00000333}}` (teks kosong karena wav senyap).
  - `GET /models?output_modalities=transcription` → 200, **26 model STT** (`openai/whisper-large-v3-turbo`, `openai/gpt-4o-transcribe`, `google/gemini-3.5-transcribe`, `google/chirp-3`, `elevenlabs/scribe-v2`, `deepgram/nova-3`, `qwen/qwen3-asr-1.7b`, …).
  - Endpoint publik: bearer **invalid/tanpa key tetap 200** → probe daftar saja tidak memvalidasi key.
  - Ping wav senyap 1 dtk diterima **semua** model yang diuji (chirp-3, gpt-4o-transcribe, gemini-3.5-transcribe, scribe-v2 → HTTP 200) → kriteria sukses cek bisa tegas 2xx.
- **Reproduksi B (jalur lama user)**: `NineRouterClient::forUser(user3)->transcribe('/tmp/smoke.wav', 'groq/whisper-large-v3', 'id-ID')` dengan config live user3 saat ini **SUKSES** ("Terima kasih.") → jalur transkripsi tidak rusak; kegagalan B berasal dari percobaan config sebelumnya (Gemini 429 / 9Router 404 pada 2026-10-05).
- **Akar A (desain lama)**: `ProviderCatalog` menandai `openrouter => stt_strategy 'none'`; `modelsStt()` mengembalikan `manual:true, unsupported:true`; `testStt()` mem-probe `GET {base}/models/stt` (endpoint khas 9Router) → OpenRouter 404 → pesan merah permanen.
- **Config live user3 saat ini**: chat = OpenRouter (`sk-or-v1…`, model `deepseek/deepseek-v4.1-flash-1017`) ✓; slot STT **masih sisa 9Router** (base `https://rp762mr.abc-tunnel.us/v1`, key `sk-e732…` 35 char, model `groq/whisper-large-v3`) — bukan openrouter.ai.
- **Klien transkripsi tidak perlu diubah**: `NineRouterClient::transcribe()` multipart + `response_format=json` + parse `text`, bahasa sudah dinormalisasi ISO 639-1 (`id-ID → id`); `AudioTranscriber` memecah audio >24 MB (di bawah batas 25 MB) dan sudah terbukti jalan.

## Keputusan (dari Q&A)

| Topik | Keputusan |
| --- | --- |
| Pendekatan | **2** — dukung OpenRouter via endpoint STT resmi; **Periksa Ulang = ping transkripsi mini nyata** (wav senyap 1 dtk) agar key/model tervalidasi penuh (konsisten dengan `testChat` yang juga ping nyata) |
| Jalur chat-completions `input_audio` | **Ditolak** — endpoint STT dedikasi sudah ada, lebih ringan/murah; tidak diperlukan |
| Perubahan klien transkripsi | **Tidak ada** — `NineRouterClient::transcribe()`, `AudioTranscriber`, job, form, blade, `mom.js` tetap |
| Ganti strategy lama | `openrouter.stt_strategy`: `'none'` → `'output_modality'` (nama baru); `supportsStt('openrouter')` otomatis `true` |

## Desain

### 1. ProviderCatalog

- `PROVIDERS['openrouter']` → `stt_strategy => 'output_modality'` (label/base tidak berubah).
- Konstanta baru untuk query modality, dipakai `modelsStt` & `testStt`:
  `public const string STT_MODEL_QUERY = 'output_modalities=transcription';`
- `supportsStt('openrouter')` → `true` (aturan generik: strategy ≠ `'none'`) → payload `stt_supported` true → peringatan amber `sttUnsupportedWarn` hilang otomatis.
- `sttModels('openrouter')` tetap `[]` (tidak relevan; daftar diambil dinamis).

### 2. `SettingsController::modelsStt()` — cabang baru `output_modality`

- URL: `GET {base}/models?output_modalities=transcription` (header Bearer via `clientWithKey($setting->stt_api_key)` yang sudah ada).
- Sukses → `{models: [id…], manual: false}` — **tanpa filter keyword** (model seperti `google/chirp-3`, `deepgram/nova-3` tidak mengandung kata "whisper/transcribe"); urutan mengikuti API.
- `ConnectionException` → `connectionError($label)` (pola lama); non-2xx → `upstreamError($status, $label)` (pola lama).
- Branch `none`/`static`/`keyword`/`endpoint`/`probe` tidak berubah. Karena strategy tidak lagi `'none'`, flag `unsupported` tidak pernah terkirim untuk openrouter.
- Base wajib `openrouter.ai` agar strategy aktif (ditentukan `detect($base)`, perilaku lama) — preset provider di UI sudah mengisi `https://openrouter.ai/api/v1`, normalisasi `normalizeBase()` mempertahankannya.
- Penunjuk implementasi (`SettingsController.php`): sisipkan cabang `output_modality` setelah cabang `static` (baris ~177) dan ubah baris 179 menjadi `match` agar `/models/stt` tidak dipakai untuk openrouter — `'keyword' => "{$base}/models"`, `'output_modality' => "{$base}/models?".ProviderCatalog::STT_MODEL_QUERY`, `default => "{$base}/models/stt"`. Filter keyword (baris 202) tetap hanya `keyword`; blok 404/405 hanya `endpoint|probe`.

### 3. `SettingsController::testStt()` — cabang baru `output_modality` (ping nyata)

1. `stt_model` kosong → `[false, 'Pilih model STT dulu.']` **tanpa** panggilan HTTP.
2. Bangun wav senyap **1 detik, 16 kHz, mono, 16-bit PCM (±32 KB)** via `pack()` (helper private, mis. `silentWav()`).
3. `POST {base}/audio/transcriptions` multipart (Bearer `stt_api_key`): `file` (`silence.wav`), `model` = `stt_model`, `response_format=json`. Tanpa `language` (hindari salah deteksi pada senyap).
4. `2xx` → `[true, 'STT OK.']`; non-2xx → `[false, "STT gagal (HTTP {status})."]`; `ConnectionException` → `connectionError($label)`.
- Timeout memakai `clientWithKey()` yang ada (10 dtk) — cukup untuk audio 1 detik.
- Penunjuk implementasi: cabang `output_modality` ditaruh **sebelum** blok `GET {$base}/models/stt` (baris ~290) agar tidak 404; struktur return mengikuti `array{0: bool, 1: string}` seperti `testChat`/`testStt` yang ada.

### 4. Alur pemakaian (tanpa perubahan kode frontend)

```
Pengaturan AI → slot STT: provider OpenRouter (preset base https://openrouter.ai/api/v1)
  → /settings/models/stt → GET /models?output_modalities=transcription → dropdown 26 model
  → pilih model (mis. openai/whisper-large-v3-turbo) → Simpan (stt_model)
  → Periksa Ulang → testChat (ping chat) + testStt (ping transkripsi mini) → "Chat OK. STT OK."
  → Upload audio → TranscribeMeetingAudio → NineRouterClient::transcribe (multipart) → teks
```

Catatan operasional (tindakan user, bukan kode): pastikan **key slot STT = key OpenRouter** (`sk-or-v1…`), base = openrouter.ai, dan model dipilih dari dropdown (slug lama `groq/whisper-large-v3` tidak ada di daftar OpenRouter).

### 5. Error & batas yang diakui

- Key salah/kosong → ping gagal `STT gagal (HTTP 401).` (tidak lagi positif-palsu seperti probe daftar).
- Model bukan STT / slug salah → `STT gagal (HTTP 4xx).`
- Batas OpenRouter: multipart 25 MB (segmen kita 24 MB ✓ aman), timeout upstream 60 dtk pemrosesan → segmen 600 dtk biasanya aman (whisper ±5–40 dtk); model lambat bisa timeout → pesan error pola lama + `tries=2`/`backoff=10` yang sudah ada. Optimasi panjang segmen **di luar cakupan**.
- Ping cek berbiaya ±$0.000003–0.00027 per klik tergantung model (chirp-3 termahal) — diterima.

## Testing (TDD)

- **Unit `ProviderCatalogTest`** (update + tambah):
  1. `openrouter` strategy = `'output_modality'`, `supportsStt('openrouter')` = true.
  2. Sesuaikan assertion lama: `test_stt_strategy_per_provider` (baris 65, `sttStrategy('openrouter') === 'none'` → `'output_modality'`) dan `test_all_exposes_*` (baris 97, `$all[0]['stt_strategy'] === 'none'` → `'output_modality'`; posisi/probe lainnya tetap).
- **Feature `SettingsSlotTest`** (`Http::fake`):
  3. `models_stt_openrouter_lists_transcription_models` — fake `GET *models?output_modalities=transcription` 200 `{data:[{id:...}]}` → `data.models` berisi id, `manual=false`, `unsupported` absen.
  4. `test_stt_openrouter_requires_model` — `stt_model` null → `stt=false`, pesan `Pilih model STT dulu.`, `Http::assertNothingSent()`.
  5. `test_stt_openrouter_pings_transcription` — fake `POST *audio/transcriptions` 200 → `stt=true`, `STT OK.`; assert request memuat Bearer key + multipart (`model`, `file`) ke URL `…/audio/transcriptions`.
  6. `test_stt_openrouter_ping_failure_returns_status` — fake 400 → `stt=false`, `STT gagal (HTTP 400).`
- **Regresi**: suite penuh (baseline 154) hijau + `vendor/bin/pint`.
- **E2E dev/manual** (user ganti slot STT ke OpenRouter dengan key sendiri):
  1. Dropdown model STT Terisi (≥26 model), tanpa warning amber.
  2. Periksa Ulang → `Chat OK. STT OK.`
  3. Upload audio kecil → Transkrip File Audio → transkrip muncul; Periksa Ulang 2× tidak mengubah hasil.
  4. Buat MoM → PDF.

## Risks / Tradeoffs

- Ping cek nyata menambah 1 panggilan berbayar per klik Periksa Ulang (diterima; konsisten pola `testChat`).
- Timeout 60 dtk pemrosesan upstream: segmen 10 menit berisiko hanya pada model lambat; mitigasi (segmen lebih pendek khusus openrouter) sengaja ditunda sampai ada bukti kebutuhan.
- `detect(base)` menentukan strategy: base proxy/custom tetap jalur `probe` (perilaku lama) — di luar cakupan.
- Daftar 26 model bisa berubah kapan pun (dinamis, tidak ada hardcode) — aman.

## Success Criteria

1. Slot STT provider OpenRouter: dropdown model STT terisi dari `?output_modalities=transcription`, tanpa peringatan "tidak tersedia".
2. Periksa Ulang: `STT OK.` saat key+model valid; `STT gagal (HTTP 401).` saat key salah; `Pilih model STT dulu.` saat model kosong.
3. Transkripsi file via OpenRouter berhasil end-to-end (upload → transkrip) memakai klien multipart yang tidak diubah.
4. Pesan error tetap pola lama; `supportsStt` true; suite penuh + pint hijau.
