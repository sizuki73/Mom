# Desain: Transkripsi Audio via Google Gemini (gemini-3.5-transcribe)

Tanggal: 2026-10-05
Status: disetujui user (Q&A brainstorming, 3 pertanyaan + 4 bagian design)

## Konteks

User punya akses ke model Google Gemini dan ingin memakainya untuk transkripsi audio di aplikasi. Saat ini slot STT provider `gemini` memakai `stt_strategy => 'none'` (tampil sebagai "tidak mendukung transkripsi", daftar model kosong + peringatan amber).

Temuan eksplorasi & fakta terverifikasi:
- **Gemini Plus (konsumen) ≠ API key** — dibutuhkan API key Google AI Studio (user sudah punya, jawaban A; input sendiri ke form dev untuk E2E, jawaban A).
- Google punya model dedicated **`gemini-3.5-transcribe`** via **Interactions API** (`POST /v1beta/interactions`): auto-detect bahasa 85+, diarization, word timestamps, custom vocabulary, smart mode.
- OpenAI-compat layer (`/v1beta/openai/`) **tidak punya** endpoint `/audio/transcriptions` → jalur multipart lama tidak bisa dipakai untuk Gemini.
- Interactions API menerima audio **base64 inline** pada `input[].data` (diverifikasi empiris di PR Vercel AI SDK #19723) → **tanpa leg Files API**.
- Bug tercatat: mengirim `generation_config.transcription_config` (diarization/smart mode) sering menghasilkan response `status: "incomplete"`/terpotong → **kirim tanpa config** (user pilih A: transkrip polos, auto-detect bahasa).
- **Bug normalisasi base URL (existing)**: `NineRouterClient` memaksa suffix `/v1` → preset Gemini `.../v1beta/openai/` menjadi `.../v1beta/openai/v1/…`. Terverifikasi: `POST …/openai/chat/completions` → HTTP 400 (path valid), `…/openai/v1/…` dan path `?key=` → 404; docs Google = base `…/v1beta/openai/` tanpa `/v1` tambahan → chat Gemini kemungkinan rusak. Provider lain sudah mengandung `/v1` sehingga aturan baru tidak mempengaruhi mereka.
- Auth Interactions API: header **`x-goog-api-key`** (bukan `Authorization: Bearer`).
- Perkiraan kecepatan: ~36 detik untuk audio 4 menit (~6,7× realtime) → timeout 1800 dtk memberi ~3× headroom untuk audio ~1 jam.

## Keputusan (dari Q&A)

| Topik | Keputusan |
| --- | --- |
| API key | **A** — user sudah punya API key AI Studio; input sendiri ke form dev saat E2E (key tidak lewat chat) |
| Isi transkrip | **A** — transkrip polos, auto-detect bahasa; **tanpa** `transcription_config` (hindari bug "incomplete"); diarization/smart mode di luar cakupan |
| Pendekatan | **A** — adapter dalam `NineRouterClient` (metode private `transcribeGemini()`), error contract identik, `AudioTranscriber`/job/UI tidak berubah |
| Timeout | Revisi user: HTTP transkripsi Gemini **1800 dtk**; job `TranscribeMeetingAudio::$timeout` **7200 dtk** (aman jalur bersegmen); non-Gemini tetap 120 dtk |

## Desain

### 1. Alur transkripsi

```
Upload audio → TranscribeMeetingAudio → AudioTranscriber
  ├─ ≤24 MB → NineRouterClient::transcribe()
  └─ >24 MB → dipecah 600 dtk → transcribe() per segmen (progress tetap jalan)
                    │
                    ├─ detect(sttBaseUrl) ≠ gemini → POST {base}/audio/transcriptions (multipart, lama)
                    └─ detect(sttBaseUrl) = gemini → transcribeGemini():
                         file → base64 → POST {interactionsUrl}
                         parse steps[].content[].text → return string
```

- URL Interactions diturunkan dari STT base: `.../v1beta/openai` → strip trailing `/openai` → `.../v1beta` + `/interactions`.
- Request:
  ```
  POST {interactionsUrl}
  Headers: x-goog-api-key: {stt_api_key}, Content-Type: application/json
  Body: { "model": "gemini-3.5-transcribe",
          "input": [{ "type": "audio", "data": "<base64>", "mime_type": "audio/mp3" }] }
  ```
  **Tanpa** `generation_config` apa pun.
- `mime_type` dari ekstensi file (`mp3|wav|m4a|webm|ogg|flac` → `audio/…`).
- Batas payload: segmen ≤24 MB → base64 ≈ 32 MB body; transkripsi berjalan di queue worker (CLI), bukan request web → aman di bawah `post_max_size` 4100M.
- `AudioTranscriber`, job (kecuali timeout), controller, form, blade, JS — **tidak berubah**.

### 2. ProviderCatalog & settings

- `'gemini' => [..., 'stt_strategy' => 'static']` + konstanta daftar statis `stt_models` = `['gemini-3.5-transcribe']`.
- `supportsStt('gemini')` → `true` → payload `stt_supported` true → amber warning hilang dari dropdown Gemini.
- **Fix normalisasi base URL** di `NineRouterClient` konstruktor & `SettingsController::baseFromRaw()`: **jangan tambah `/v1` bila path sudah mengandung segmen versi** (`v1`, `v1beta`, `v1alpha`).
- `SettingsController::modelsStt()` — branch baru strategi `static`:
  `{models: ['gemini-3.5-transcribe'], manual: false}` **tanpa panggilan upstream** (`Http::assertNothingSent`).
- `SettingsController::testStt()` (Periksa Ulang slot STT): strategi `static` → `GET {base}/models` (compat) — 2xx → "STT OK.", gagal → `Permintaan ke {label} gagal (HTTP …).` (mencegah pesan menyesatkan "Endpoint STT tidak tersedia" dari `GET /models/stt` 404).
- Field payload `stt_supported` sudah ada — tidak ditambah, hanya nilainya berubah.
- `AiSetting::forUser()`, default provider, migrasi — **tidak berubah**.

### 3. Error handling

- Parsing defensif `steps[*].content[*].text` (gabung bila >1):
  - `status` hadir dan ≠ `completed` → `NineRouterException` `"Transkripsi Gemini tidak lengkap (status: …) — coba lagi."` (job retry menangani).
  - 2xx tapi teks kosong → exception `"Transkripsi berhasil tetapi teks kosong — coba upload ulang."`
- Kontrak pesan lama dipertahankan lewat wrapper `send()` + `ensureSuccess()` yang sudah ada:
  - gagal koneksi/timeout → `Koneksi ke Google Gemini gagal — periksa Base URL & API Key.`
  - HTTP 401/403/429 → `Permintaan ke Google Gemini gagal (HTTP …).`
  - detail error body → log `storage/logs`.
- Timeout: `Http::timeout(1800)` khusus jalur Gemini; jalur lain tetap 120 (`CHAT_TIMEOUT`).

### 4. Edge cases

1. STT base kosong → fallback ke base chat (perilaku lama) → detect tetap jalan bila base chat Gemini.
2. API key kosong/ salah → 401/403 → `Koneksi ke Google Gemini gagal…` / `Permintaan ke … (HTTP 401).` → job retry.
3. Audio >24 MB → tetap bersegmen; tiap segmen satu panggilan Interactions.
4. Google `status: incomplete` (regresi bug config) → exception + retry 2× → gagal → `failed()` existing.
5. Response non-JSON / struktur hilang → exception "teks kosong" (guard `?->`).
6. Provider chat gemini dengan base versi (`/v1beta`) → normalisasi baru mempertahankannya → `models()`/chat pakai path docs-correct.
7. Data lama provider gemini (stt_strategy lama `none` tidak tersimpan di DB — hanya katalog) → otomatis ikut `static`.

## Testing (TDD)

- **Unit/Feature — `Http::fake`, tanpa key nyata:**
  1. `test_transcribe_gemini_uses_interactions_endpoint` — request ke `…/v1beta/interactions`, header `x-goog-api-key`, `model=gemini-3.5-transcribe`, `input[0].type=audio`, **tanpa** `generation_config`.
  2. `test_transcribe_gemini_parses_steps_content_text` — fake 200 → return teks.
  3. `test_transcribe_gemini_throws_on_incomplete_status` — pesan "tidak lengkap".
  4. `test_transcribe_gemini_throws_on_empty_text` — pesan "teks kosong".
  5. `test_transcribe_gemini_connection_error_message` — `Http::failed()` → `Koneksi ke Google Gemini gagal…`.
  6. `test_gemini_stt_models_static_no_upstream_call` — `{models:['gemini-3.5-transcribe'],manual:false}` + `assertNothingSent`.
  7. `test_stt_unsupported_flag_uses_openrouter` — ganti contoh test lama (gemini tidak lagi unsupported).
  8. `test_base_url_keeps_version_segment` — `…/v1beta/openai/` tanpa `/v1` tambahan; `…/api/v1` dipertahankan.
  9. Boundary 4 GB & `UPLOAD_ERR_INI_SIZE` — sudah ada (fix `fc9383c`).
- **Regresi**: seluruh suite (baseline 133) hijau + `vendor/bin/pint` + `node --check public/js/mom.js`.
- **E2E manual** (user input key sendiri di `localhost:8000` → Pengaturan AI, provider STT = Google Gemini):
  1. Periksa Ulang slot STT → pesan sukses.
  2. Upload audio → transkrip muncul.
  3. Generate → MoM → PDF.
  4. Chat jalan (bukti fix normalisasi base URL).

## Risks / Tradeoffs

- Interactions API Google relatif baru (2026) — kontrak response (`steps[].content[].text`) dijaga defensif; bila berubah → exception + retry, gagal terlihat jelas.
- Tanpa `transcription_config`: tidak ada label pembicara/smart mode (disengaja, sesuai pilihan user; workaround bug belum diketahui).
- Tanpa leg Files API: base64 inline membesar body ~33% — diterima (worker CLI, segmen ≤24 MB).
- Strategi `static` tidak mendeteksi model baru Google secara otomatis — diterima (satu model dedicated, update manual bila ada).
- Timeout 1800 dtk memblokir worker bila Google menggantung — diterima (batas atas, bukan durasi normal).

## Success Criteria

1. Slot STT provider Gemini menampilkan model `gemini-3.5-transcribe` tanpa peringatan amber.
2. Upload audio dengan STT Gemini → transkrip polos (auto-detect bahasa) muncul; >24 MB tetap bersegmen jalan.
3. Semua pesan error tetap pola `Koneksi ke … gagal — periksa Base URL & API Key.` / `Permintaan ke … gagal (HTTP …).`
4. Base URL `…/v1beta/openai/` tidak lagi disuffiks `/v1` (chat Gemini list model & chat jalan).
5. Tanpa panggilan upstream di `modelsStt()` (static); suite penuh + pint + JS check hijau; checklist E2E lulus.
