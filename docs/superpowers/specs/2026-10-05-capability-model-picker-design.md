# Desain: Form Pengaturan AI — Provider Baru + Pengambilan Model Berdasarkan Kemampuan

Tanggal: 2026-10-05
Status: disetujui user (Q&A brainstorming, 5 pertanyaan + 4 bagian design)

## Konteks

Fitur slot provider terpisah (2026-10-03) sudah live: dua blok (Chat/MoM & Transkripsi Audio), masing-masing punya provider + Base URL + API Key + model, daftar model diambil dari config **tersimpan** saat modal dibuka.

Permintaan user: daftar provider diperluas (OpenRouter / 9Router / OpenCode Zen / Groq / Gemini / Custom Router), daftar model **diambil setelah API Key diisi** (bukan hanya config tersimpan), dan daftar model **difilter sesuai kemampuan slot** — chat hanya model chat (tanpa model audio), audio hanya model transkripsi.

Temuan eksplorasi:
- **OpenCode Zen**: base `https://opencode.ai/zen/v1`, daftar model publik `GET /zen/v1/models` (86 model) — hanya `{id, object, created, owned_by}`, **tanpa metadata capability**; sebagian model hanya jalan di endpoint `/responses`/`/messages` (di luar cakupan — app ini hanya bicara chat-completions); tidak ada model audio.
- Daftar chat saat ini ikut memuat model audio (mis. `groq-audio/whisper-large-v3`) → filtering memang perlu.
- Groq `/models` berisi `playai-tts*` (TTS, bukan transkripsi) → pola audio harus `whisper|transcribe`, bukan menyertakan `tts`.

## Keputusan (dari Q&A)

| Topik | Keputusan |
| --- | --- |
| Pemisahan chat/audio | **A — hybrid per provider**: 9Router endpoint `/models/stt`; Groq keyword; OpenRouter/OpenCode/Gemini chat-only; Custom Router probe `/models/stt` → 404 manual |
| Kapan fetch model | **A** — `blur`/`change` Base URL & API Key (debounce 600ms) + saat provider diganti + saat modal dibuka; backend menerima `base_url`/`api_key` dari form (fallback config tersimpan) |
| Provider default | **A** — install baru: Chat `openrouter`, Transkripsi `groq`; dropdown tetap bebas dipilih; data lama tidak diubah |
| Daftar audio kosong | **A + peringatan B** — mode manual + peringatan `Provider ini tidak mendukung transkripsi.`; Simpan tetap aktif |
| Auto-select model | **A** — model tersimpan ada di daftar → dipertahankan; tidak ada/kosong → opsi pertama |
| Arsitektur | **A** — filtering & capability di server (PHP/PHPUnit); JS hanya kirim parameter & render |
| Nama provider | "Custom Router" = rename label `kustom` (id & data DB tetap, tanpa migrasi); 9Router tetap di daftar |
| Urutan dropdown | openrouter → 9router → opencode → groq → gemini → kustom |

## Desain

### 1. Provider Catalog — `app/Services/ProviderCatalog.php`

```php
public const array PROVIDERS = [
    'openrouter' => ['label' => 'OpenRouter',    'base' => 'https://openrouter.ai/api/v1',                        'stt_strategy' => 'none'],
    '9router'    => ['label' => '9Router',       'base' => 'http://localhost:20128/v1',                           'stt_strategy' => 'endpoint'],
    'opencode'   => ['label' => 'OpenCode Zen',  'base' => 'https://opencode.ai/zen/v1',                          'stt_strategy' => 'none'],
    'groq'       => ['label' => 'Groq',          'base' => 'https://api.groq.com/openai/v1',                      'stt_strategy' => 'keyword'],
    'gemini'     => ['label' => 'Google Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai/', 'stt_strategy' => 'none'],
    'kustom'     => ['label' => 'Custom Router', 'base' => '',                                                    'stt_strategy' => 'probe'],
];
```

- Field `stt` (bool) diganti `stt_strategy` (`endpoint|keyword|none|probe`).
- `detect()`: tambah `opencode.ai` (cocok persis, bukan `dev.opencode.ai`) → `opencode`. Lainnya tetap.
- `label('kustom')` → "Custom Router". `all()` kirim `stt_strategy` (bukan `stt`) ke payload `providers`.
- Pola keyword (case-insensitive), satu tempat di server:
  - **Chat — eksklusi**: `whisper|transcribe|tts|audio`
  - **Audio — inklusi** (strategi `keyword`): `whisper|transcribe`
- `AiSetting::forUser()` (install baru): `provider_chat = 'openrouter'`, `provider_stt = 'groq'`, base default OpenRouter/Groq. **Tanpa migrasi** — data lama tetap.

### 2. Backend — `SettingsController`

`GET /settings/models` & `GET /settings/models-stt` menerima **param opsional** `base_url`, `api_key` (dipakai bila ada; selain itu fallback config tersimpan — perilaku modal-buka lama tetap). Validasi: `base_url nullable|string|max:500`, `api_key nullable|string|max:1000`.

| Panggilan | Perilaku |
| --- | --- |
| `models` (chat, semua provider) | GET `{base}/models` → **buang** id cocok eksklusi chat → 9router tetap grup `combos` seperti sekarang |
| `models-stt` strategi `endpoint` | GET `{base}/models/stt` (perilaku sekarang) |
| `models-stt` strategi `keyword` | GET `{base}/models` → **saring** id cocok inklusi audio |
| `models-stt` strategi `none` | tanpa panggilan upstream → `{models: [], manual: true, unsupported: true}` |
| `models-stt` strategi `probe` | GET `{base}/models/stt`; 404/405 → `{models: [], manual: true}` (perilaku manual sekarang) |

- Response lama dipertahankan (`data.models`, `data.manual`, `data.combos`) + tambah `data.unsupported`.
- `SettingsRequest`: whitelist `provider_chat|provider_stt` + `opencode`.
- `test()`/Periksa Ulang, pesan error (`Koneksi ke … gagal — periksa Base URL & API Key.`, `Permintaan ke … gagal (HTTP …)`), `PUT /settings`: **tidak berubah**.

### 3. UI — modal di `app.blade.php` + `public/js/mom.js`

- Dropdown provider kedua blok: tampilkan **semua 6** (hapus filter `stt` di JS), urutan katalog.
- Fetch model (debounce 600ms, guard token per-slot agar respons basi dibuang): modal dibuka (config tersimpan) · `blur`/`change` `base_url` atau `api_key` (kirim param form) · provider diganti (setelah preset terisi). Gagal → pesan error per slot, daftar lama tidak dikosongkan.
- Setelah daftar terisi: model tersimpan ada di daftar → tetap; tidak ada → **pilih opsi pertama**.
- Daftar audio kosong:
  - `manual: true` (probe 404) → mode manual + hint `isi manual`, **tanpa** peringatan.
  - `unsupported: true` → mode manual + **peringatan amber** `Provider ini tidak mendukung transkripsi.` — Simpan tetap aktif.
- Tidak berubah: Periksa Ulang + dua baris status, grup `Combo`/`Model lainnya`, preset fill, copy Indonesia, inline styles (mom.css frozen).

### 4. Edge cases

1. Race: debounce + token per-slot; respons setelah ketikan/provider baru → dibuang.
2. API Key kosong → fetch tetap jalan (endpoint publik), 401 → error per slot, daftar tidak dikosongkan.
3. Model tersimpan tidak ada di daftar provider baru → auto-pilih pertama.
4. `unsupported` + model manual diisi → Simpan boleh; gagal saat dipakai = error upstream normal.
5. Data lama (provider lama/null/base kosong) → `detect()`/`labelFor()` fallback tetap; `opencode` valid setelah whitelist.
6. Fetch gagal / modal ditutup di tengah fetch → abaikan, tanpa ubah state.
7. `stt_base_url` kosong → `NineRouterClient` tetap fallback ke base chat (perilaku lama).

## Testing (TDD)

- **Unit `ProviderCatalogTest`**: 6 provider + urutan, label baru, `stt_strategy`, `detect('opencode.ai')`, pola keyword.
- **Feature**: param form dipakai vs config tersimpan; validasi max; chat list tanpa model audio; `models-stt` 4 strategi (`endpoint`/`keyword`/`none`→`unsupported:true`/`probe` 404→`manual:true`); whitelist `+opencode`; default `forUser()` openrouter/groq. Test lama pakai field `stt` → disesuaikan.
- **Regresi**: full suite (baseline 119) + pint + `node --check public/js/mom.js`.
- **E2E browser checklist**: 6 provider kedua dropdown; blur API key → daftar terisi + auto-pilih pertama; STT OpenRouter → peringatan amber + mode manual; Periksa Ulang dua baris; Simpan+reload persist; grup Combo 9router.

## Risks / Tradeoffs

- Model Zen ber-protocol `/responses` atau `/messages` tetap tampil di daftar chat tapi gagal saat dipakai (app hanya chat-completions) — di luar cakupan, diterima.
- Keyword filter bisa salah klasifikasi model baru (mis. id aneh tanpa `whisper`/`transcribe`) — diterima, lebih sederhana dari allowlist statis (ditolak) dan cukup untuk 6 provider.

## Success Criteria

1. Dropdown kedua blok berisi 6 provider sesuai urutan katalog; label "Custom Router"/"OpenCode Zen" tampil.
2. Daftar model terfetch setelah API Key diisi (tanpa save) dan tetap saat modal dibuka dari config tersimpan.
3. Daftar chat tidak memuat model audio; daftar audio hanya `whisper|transcribe` (Groq) / endpoint9Router.
4. OpenRouter/OpenCode/Gemini di slot STT → mode manual + peringatan amber, Simpan tetap aktif.
5. Model auto-select sesuai aturan A; suite penuh + pint + JS check hijau; checklist E2E lulus.
