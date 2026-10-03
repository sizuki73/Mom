# Provider Split Settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Memisahkan konfigurasi AI menjadi dua slot mandiri (Chat/MoM dan Transkripsi Audio) dengan dropdown provider, Base URL/key terpisah, dan grup Combo 9Router di dropdown model chat.

**Architecture:** Kolom slot baru ditambahkan ke `ai_settings` (additive migration + backfill satu kali lewat `AiSetting::backfillLegacySlots()`), `ProviderCatalog` jadi satu-sumber kebenaran provider/label, `SettingsController` + `NineRouterClient` menyeleksi kredensial per slot, dan modal pengaturan direstrukturisasi jadi dua blok di `app.blade.php` + `mom.js`.

**Tech Stack:** Laravel 13 (PHP 8.4 attributes `#[Fillable]`/`#[Hidden]`), MySQL (Laragon), PHPUnit, Laravel Http client fake, vanilla JS.

**Spec:** `docs/superpowers/specs/2026-10-03-provider-split-settings-design.md` — plan ini berargumen dari spec; eksekutor membaca keduanya.

## Global Constraints

- Seluruh copy UI dalam **bahasa Indonesia**; format pesan error mengikuti spec persis (`Koneksi ke {label} gagal — periksa Base URL & API Key.` dan `Permintaan ke {label} gagal (HTTP {status}): {penyebab}.`).
- `public/css/mom.css` **frozen** — style baru (bila perlu) hanya inline di `app.blade.php`.
- Verifikasi wajib tiap task: `php artisan test`, `vendor/bin/pint --test`, `node --check public/js/mom.js` (untuk task yang menyentuh JS).
- Tanpa dependensi/npm baru; tanpa perubahan route; `data.models` tetap `list<string>` (konsumen API lama aman).
- `api_key` dan `stt_api_key` cast `encrypted` — backfill menyalin **ciphertext via `DB::raw`**, tidak pernah lewat setter Eloquent; key mentah tidak pernah muncul di response (hanya `*_masked`).
- Kolom baru nullable: `stt_base_url` (string 500), `stt_api_key` (text), `provider_chat`/`provider_stt` (varchar 32).
- TDD: test gagal dulu baru implementasi; **commit per task** dengan gaya repo (`feat:`/`test:` + bahasa Indonesia, lihat `git log --oneline`).

## Review Focus

1. **Baris legacy (kolom slot NULL)** — `labelFor()` harus jatuh ke `detect(base_url)` dan backfill harus menghasilkan cipher yang bisa didekripsi. Test: `ProviderCatalogTest::test_label_for_falls_back_to_detect` (Task 1) + `SettingsSlotTest::test_backfill_legacy_slots_copies_ciphertext_and_detects_provider` (Task 2).
2. **`stt_base_url` kosong** — proxy tidak boleh 500, harus `connectionError` seperti chat. Test: `SettingsSlotTest::test_models_stt_with_empty_base_returns_connection_error` (Task 5).
3. **Cross-contamination slot** — request chat tidak boleh memakai kredensial audio atau sebaliknya (host + Bearer berbeda). Test: `SettingsSlotTest::test_models_endpoints_use_their_own_slot_credentials` (Task 5), `test_connection_checks_each_slot_against_its_own_base` (Task 6), `NineRouterClientTest::test_transcribe_uses_stt_slot_credentials` (Task 7).
4. **Payload campuran di `/models`** — item string tanpa `owned_by` + entri combo + non-combo harus terurai benar ke `models`/`combos`. Test: `SettingsSlotTest::test_models_returns_combo_ids_and_keeps_plain_list` (Task 5).
5. **Klasifikasi kegagalan koneksi job** setelah const `CONNECTION_ERROR` dihapus — retry-vs-failed tetap benar untuk label apa pun. Test: `HandlesMeetingFailuresTest::test_connection_message_prefix_matches_any_label` (Task 7) + full suite `MeetingPipelineTest`.

## File Structure

**Create**
- `app/Services/ProviderCatalog.php` — katalog provider, deteksi, label, pesan koneksi.
- `database/migrations/2026_10_03_090000_add_provider_slots_to_ai_settings_table.php`
- `tests/Unit/ProviderCatalogTest.php`
- `tests/Feature/Settings/SettingsSlotTest.php` — test slot baru (fitur web).
- `tests/Unit/HandlesMeetingFailuresTest.php`
- `tests/Feature/Api/ApiSettingsSlotTest.php` — jalur API `/api/v1` untuk slot.

**Modify**
- `app/Models/AiSetting.php` — fillable/hidden/casts, `forUser` defaults, `hasValidConfig`, `maskedSttKey`, `backfillLegacySlots`.
- `app/Http/Requests/SettingsRequest.php` — rules/messages field baru.
- `app/Http/Controllers/SettingsController.php` — `update`, `payload`, `models`, `modelsStt`, `test`, `client`, `base`, error label.
- `app/Services/NineRouterClient.php` — dua base URL, token per slot, pesan label-aware.
- `app/Jobs/Concerns/HandlesMeetingFailures.php` — prefix match.
- `resources/views/layouts/app.blade.php` — dua blok pengaturan + baris status ganda.
- `public/js/mom.js` — settingsEls, apply, provider handler, payload, optgroup, dua baris status.
- Fixtures: `tests/Unit/NineRouterClientTest.php`, `tests/Unit/AudioTranscriberTest.php`, `tests/Feature/Settings/SettingsTest.php`, `tests/Feature/Api/ApiSettingsTest.php`, `tests/Feature/Meeting/MeetingPipelineTest.php`, `tests/Feature/Meeting/WebWiringTest.php`, `tests/Feature/Api/ApiMeetingTest.php` (tambah `stt_api_key` sibling).

---

### Task 1: ProviderCatalog

**Files:**
- Create: `app/Services/ProviderCatalog.php`
- Test: `tests/Unit/ProviderCatalogTest.php`

**Interfaces:**
- Consumes: `App\Models\AiSetting` (atribut `provider_chat`, `provider_stt`, `base_url`, `stt_base_url` — kolom dibuat Task 2; test labelFor memakai `AiSetting` dengan update kolom mentah).
- Produces (dipakai Task 2–7):
  - `ProviderCatalog::PROVIDERS: array<string, array{label: string, base: string, stt: bool}>` — 5 entri: `9router`, `groq`, `gemini`, `openrouter`, `kustom` (nilai persis tabel spec §2).
  - `ProviderCatalog::detect(string $baseUrl): string`
  - `ProviderCatalog::label(string $id): string` — id tak dikenal dinormalisasi ke `kustom`.
  - `ProviderCatalog::supportsStt(string $id): bool` — id tak dikenal → `true`.
  - `ProviderCatalog::all(): array<int, array{id: string, label: string, base: string, stt: bool}>`
  - `ProviderCatalog::labelFor(AiSetting $setting, string $slot): string` — `$slot` `'chat'|'stt'`; `provider_*` NULL/'' → `detect(slot base_url)`.
  - `ProviderCatalog::connectionMessage(string $label): string`

- [ ] **Step 1: Tulis test gagal**

```php
// tests/Unit/ProviderCatalogTest.php — 5 test method:
test_detect_maps_known_hosts():          // 'http://localhost:20128/v1'→'9router'; 'http://127.0.0.1:20128'→'9router';
                                          // 'https://api.groq.com/openai/v1'→'groq';
                                          // 'https://generativelanguage.googleapis.com/v1beta/openai/'→'gemini';
                                          // 'https://openrouter.ai/api/v1'→'openrouter';
                                          // 'http://router.local/v1'→'kustom'; ''→'kustom'
test_supports_stt_only_for_audio_capable_providers():  // 9router/groq/kustom true; gemini/openrouter false; 'unknown' true
test_label_and_all_catalog():            // label('gemini')==='Google Gemini'; all() ids urut 5 entri
test_label_for_falls_back_to_detect():   // RefreshDatabase; row provider_chat=null base_url=groq → labelFor(chat)==='Groq';
                                          // provider_stt=null, stt_base_url=localhost → labelFor(stt)==='9Router'
test_connection_message_format():        // connectionMessage('Groq')==='Koneksi ke Groq gagal — periksa Base URL & API Key.'
```

- [ ] **Step 2: Jalankan test — pastikan FAIL**

Run: `php artisan test --filter=ProviderCatalogTest`
Expected: FAIL (class `ProviderCatalog` tidak ada).

- [ ] **Step 3: Implement `app/Services/ProviderCatalog.php`**

Deteksi host dengan `parse_url($baseUrl, PHP_URL_HOST)` lowercase; `null`/'' host → `kustom`. `labelFor`: ambil `provider_*` per slot, bila kosong → `detect()` base slot masing-masing (`base_url` / `stt_base_url`).

- [ ] **Step 4: Jalankan test — pastikan PASS**

Run: `php artisan test --filter=ProviderCatalogTest`
Expected: 5 PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/ProviderCatalog.php tests/Unit/ProviderCatalogTest.php
git commit -m "feat: katalog provider dengan deteksi base url dan label error"
```

---

### Task 2: Schema slot + AiSetting + backfill

**Files:**
- Create: `database/migrations/2026_10_03_090000_add_provider_slots_to_ai_settings_table.php`
- Modify: `app/Models/AiSetting.php`
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (baru), fixture di 7 file (lihat Step 3)

**Interfaces:**
- Consumes: `ProviderCatalog::detect()` (Task 1).
- Produces:
  - Kolom `provider_chat`, `provider_stt`, `stt_base_url`, `stt_api_key` di `ai_settings`.
  - `AiSetting` `#[Fillable]` += `provider_chat, provider_stt, stt_base_url, stt_api_key`; `#[Hidden]` += `stt_api_key`; `casts()` += `'stt_api_key' => 'encrypted'`.
  - `AiSetting::forUser()` defaults += `stt_base_url => DEFAULT_BASE_URL, provider_chat => '9router', provider_stt => '9router'`.
  - `AiSetting::hasValidConfig()` mengecek 6 field: `base_url, api_key, chat_model, stt_model, stt_base_url, stt_api_key`.
  - `AiSetting::maskedSttKey(): ?string` (logika sama `maskedKey()`).
  - `AiSetting::backfillLegacySlots(): void` — statis, dipanggil migration; salin `DB::raw('base_url')`/`DB::raw('api_key')` untuk slot audio + `provider_* = ProviderCatalog::detect(base_url)` bila NULL; idempoten (skip baris yang sudah terisi).

- [ ] **Step 1: Tulis test gagal** (`tests/Feature/Settings/SettingsSlotTest.php`, PHPUnit + `RefreshDatabase`)

```php
test_for_user_defaults_fill_both_slots():
    $s = AiSetting::forUser($user);
    assertSame(AiSetting::DEFAULT_BASE_URL, $s->stt_base_url);
    assertSame('9router', $s->provider_chat); assertSame('9router', $s->provider_stt);
    assertFalse($s->hasValidConfig());                      // stt_api_key masih null

test_has_valid_config_requires_stt_api_key():
    isi base_url+api_key+chat_model+stt_model saja → assertFalse;
    tambah stt_api_key → assertTrue

test_masked_stt_key():                                      // stt_api_key 'sk-stt-5678EFGH' → 'sk-…EFGH'; pendek(<5) → null

test_backfill_legacy_slots_copies_ciphertext_and_detects_provider():
    // simulasi baris legacy: buat row via forUser, lalu null-kan kolom slot lewat DB::table
    DB::table('ai_settings')->where('user_id',$u->id)->update([
        'stt_base_url'=>null,'stt_api_key'=>null,'provider_chat'=>null,'provider_stt'=>null]);
    isi api_key='sk-legacy-1234ABCD', chat_model, stt_model via Eloquent;
    AiSetting::backfillLegacySlots();
    $raw = DB::table('ai_settings')->where('user_id',$u->id)->first();
    assertSame($raw->base_url, $raw->stt_base_url);         // kolom mentah identik (cipher-copy)
    assertSame($raw->api_key, $raw->stt_api_key);           // ciphertext sama persis → TIDAK double-encrypt
    assertSame('9router', $raw->provider_chat);             // detect localhost
    assertTrue($f->fresh()->hasValidConfig());              // didekripsi utuh
    // jalankan lagi → idempoten (tanpa error, nilai tak berubah)
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (class/method & kolom belum ada)

Run: `php artisan test --filter=SettingsSlotTest`
Expected: FAIL.

- [ ] **Step 3: Implement migration + model**

Migration: `Schema::table('ai_settings', …)` tambah 4 kolom (nullable sesuai Global Constraints), lalu panggil `AiSetting::backfillLegacySlots()`; `down()` = `dropColumn` ke-4. Model: perbarui attribute `#[Fillable]`, `#[Hidden]`, `casts()`, `forUser`, `hasValidConfig` (loop 6 field), `maskedSttKey`, `backfillLegacySlots`.

- [ ] **Step 4: Sweep fixtures `stt_api_key` (suite lama akan gagal di `hasValidConfig`)**

Tambah `'stt_api_key' => 'sk-test-1234ABCD'` sebagai sibling `'api_key' => 'sk-test-1234ABCD'` pada helper/fixture yang menghasilkan config valid:
`NineRouterClientTest::userWithSettings` (line 183), `MeetingPipelineTest` fixture (line 473), `WebWiringTest` fixture (line 138), `ApiMeetingTest` (line ~221), `ApiSettingsTest` PUT roundtrip (line 33), `SettingsTest::test_has_valid_config_false_until_models_chosen` (update di line 94), `AudioTranscriberTest` (1 occurrence — cek apakah memicu `forUser` client; bila ya, tambahkan).

- [ ] **Step 5: Jalankan suite penuh — pastikan PASS**

Run: `php artisan test && vendor/bin/pint --test`
Expected: semua PASS, pint bersih.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_10_03_090000_add_provider_slots_to_ai_settings_table.php app/Models/AiSetting.php tests/
git commit -m "feat: kolom slot audio dan provider di ai_settings dengan backfill legacy"
```

---

### Task 3: Validasi + simpan slot Audio

**Files:**
- Modify: `app/Http/Requests/SettingsRequest.php`, `app/Http/Controllers/SettingsController.php` (`update()` line 33–57)
- Test: `tests/Feature/Settings/SettingsSlotTest.php`

**Interfaces:**
- Consumes: kolom slot (Task 2).
- Produces: `POST /settings` menerima `provider_chat, provider_stt, stt_base_url, stt_api_key` dengan aturan: key kosong/tidak dikirim = key lama dipertahankan (per slot), `null` = tidak diubah, `stt_base_url` di-trim.

- [ ] **Step 1: Tulis test gagal**

```php
test_update_saves_audio_slot_fields():
    POST /settings {provider_chat:'gemini', provider_stt:'groq',
        stt_base_url:'  https://api.groq.com/openai/v1  ', stt_api_key:'sk-stt-0001ABCD'} → 200;
    $s fresh: provider_chat==='gemini', provider_stt==='groq',
        stt_base_url==='https://api.groq.com/openai/v1', stt_api_key==='sk-stt-0001ABCD'

test_update_preserves_audio_key_when_empty_or_null():
    simpan stt_api_key dulu; POST {stt_api_key:''} → tetap; POST {stt_api_key:null} → tetap

test_update_rejects_unknown_provider():
    POST {provider_chat:'openai'} → 422, errors.provider_chat.0 === 'Provider tidak dikenal.'

test_audio_base_url_max_500():
    POST {stt_base_url: str_repeat('x',501)} → 422, errors.stt_base_url.0 === 'Base URL terlalu panjang.'
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`php artisan test --filter=SettingsSlotTest`)

- [ ] **Step 3: Implement**

`SettingsRequest::rules()` += `provider_chat`/`provider_stt` => `['sometimes','nullable','string','in:9router,groq,gemini,openrouter,kustom']`, `stt_base_url` => `['sometimes','nullable','string','max:500']`, `stt_api_key` => `['sometimes','nullable','string','max:1000']`; `messages()` += `'provider_chat.in' => 'Provider tidak dikenal.'`, `'provider_stt.in' => …`, `'stt_base_url.max' => 'Base URL terlalu panjang.'`, `'stt_api_key.max' => 'API key terlalu panjang.'`. Controller `update()`: ekstrak `stt_api_key` persis pola `api_key` (line 38–49), trim `stt_base_url` bila isset.

- [ ] **Step 4: Jalankan — pastikan PASS + regresi update lama** (`php artisan test --filter=Settings`)

- [ ] **Step 5: Commit** — `git add -A app tests && git commit -m "feat: simpan slot audio lewat pengaturan dengan validasi provider"`

---

### Task 4: Payload dua slot + katalog provider

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php` (`payload()` line 242–254)
- Test: `tests/Feature/Settings/SettingsSlotTest.php`, perluas struktur di `SettingsTest.php:38-44` & `ApiSettingsTest.php:56-63`

**Interfaces:**
- Consumes: `ProviderCatalog::all()/supportsStt()` (Task 1), `AiSetting::maskedSttKey()` (Task 2).
- Produces: `GET /settings` (dan response `POST /settings`) field baru: `provider_chat, provider_stt, stt_base_url, stt_has_key, stt_api_key_masked, stt_supported, providers[]` — dikonsumsi Task 9 (JS).

- [ ] **Step 1: Tulis test gagal**

```php
test_show_returns_both_slots_and_catalog():
    simpan dua slot (chat gemini + stt groq, key stt 'sk-stt-5678EFGH') → GET /settings
    assertJsonPath provider_chat='gemini', provider_stt='groq', stt_has_key=true,
        stt_api_key_masked='sk-…EFGH', stt_supported=true
    assertJsonPath('providers.0.id','9router'), count providers===5
    assertJsonMissingPath('data.stt_api_key')               // tak bocor key mentah

test_stt_supported_false_when_audio_provider_unsupported():
    provider_stt='gemini' → GET /settings data.stt_supported === false
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`--filter=SettingsSlotTest`)

- [ ] **Step 3: Implement `payload()`** — tambahkan 7 key baru; `stt_supported = ProviderCatalog::supportsStt(provider_stt)`; `providers = ProviderCatalog::all()`; perbarui docblock array shape (line 240).

- [ ] **Step 4: Perluas 2 assertion struktur lama** — `SettingsTest` (line 38–44) dan `ApiSettingsTest` (line 56–63): tambahkan key baru ke `assertJsonStructure`.

- [ ] **Step 5: Jalankan suite — pastikan PASS** (`php artisan test && vendor/bin/pint --test`)

- [ ] **Step 6: Commit** — `git add -A app tests && git commit -m "feat: payload pengaturan mengembalikan dua slot dan katalog provider"`

---

### Task 5: Proxy model per slot + daftar combo

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php` (`models` line 62–85, `modelsStt` line 90–120, `client` line 189, `base` line 203, `connectionError` line 256, `upstreamError` line 264, hapus const line 16)
- Test: `tests/Feature/Settings/SettingsSlotTest.php`

**Interfaces:**
- Consumes: `ProviderCatalog::labelFor()/connectionMessage()` (Task 1), kolom slot (Task 2).
- Produces:
  - `GET /settings/models` → `data.models: list<string>` + **`data.combos: list<string>`** (id dengan `owned_by === 'combo'`).
  - `GET /settings/models/stt` → pakai `stt_base_url` + `stt_api_key`; 404 → `manual:true`; base kosong → `success:false` + `connectionMessage(label)`.
  - Signatur privat baru: `base(AiSetting $s, string $slot): ?string`, `client(AiSetting $s, string $slot): PendingRequest`, `connectionError(string $label): JsonResponse`, `upstreamError(int $status, string $label): JsonResponse`.

- [ ] **Step 1: Tulis test gagal**

```php
test_models_endpoints_use_their_own_slot_credentials():
    chat: base_url='http://chat.local/v1', api_key='sk-chat-AAAA';
    stt : stt_base_url='http://audio.local/v1', stt_api_key='sk-stt-BBBB';
    Http::fake → GET /settings/models assertSent url 'http://chat.local/v1/models' + Bearer sk-chat-AAAA;
                 GET /settings/models/stt assertSent url 'http://audio.local/v1/models/stt' + Bearer sk-stt-BBBB

test_models_returns_combo_ids_and_keeps_plain_list():
    Http::fake body: {'data':[
        {'id':'openai/gpt-oss-120b','owned_by':'openai'},
        {'id':'hermes-mimo','owned_by':'combo'},
        {'id':'tokenharbor','owned_by':'combo'},
        'legacy-string-id']}
    → data.models urut ke-4 id + 'legacy-string-id'; data.combos === ['hermes-mimo','tokenharbor']

test_models_stt_with_empty_base_returns_connection_error():
    stt_base_url='' ; GET /settings/models/stt → 200 + success=false +
        message==='Koneksi ke 9Router gagal — periksa Base URL & API Key.'   // provider_stt default 9router

test_connection_error_uses_slot_provider_label():
    provider_stt='groq' ; Http::fake throw ConnectionException →
        GET /settings/models/stt → message==='Koneksi ke Groq gagal — periksa Base URL & API Key.'
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`--filter=SettingsSlotTest`)

- [ ] **Step 3: Implement**

`models()`: `base($setting,'chat')` + `client($setting,'chat')`; parse payload sekali jadi list entri (item string → `owned_by` null) lalu derive `models` + `combos`. `modelsStt()`: slot `'stt'`, `connectionError(ProviderCatalog::labelFor($setting,'stt'))`. Hapus const `CONNECTION_ERROR`; `connectionError`/`upstreamError` menerima `$label`; pesan upstream `sprintf('Permintaan ke %s gagal (HTTP %d).', $label, $status)`.

- [ ] **Step 4: Jalankan suite penuh — pastikan PASS** (test lama `SettingsTest::test_connection_error_returns_exact_message` & `ApiSettingsTest` tetap hijau via label fallback)

Run: `php artisan test && vendor/bin/pint --test`

- [ ] **Step 5: Commit** — `git add -A app tests && git commit -m "feat: proxy model per slot dengan daftar combo terpisah"`

---

### Task 6: Uji koneksi dua slot

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php` (`test` line 125–149, `testChat` line 154, `testStt` line 174)
- Test: `tests/Feature/Settings/SettingsSlotTest.php`

**Interfaces:**
- Consumes: `base()/client($s, $slot)` + `connectionError($label)` (Task 5).
- Produces: `POST /settings/test` → `data = {chat: bool, stt: bool, chat_message: string, stt_message: string, message: string}` (bool lama dipertahankan; dua pesan baru dikonsumsi Task 9).

- [ ] **Step 1: Tulis test gagal**

```php
test_connection_checks_each_slot_against_its_own_base():
    chat base 'http://chat.local/v1' key sk-chat-AAAA; stt base 'http://audio.local/v1' key sk-stt-BBBB;
    Http::fake: chat.local/chat/completions → 200 {}; audio.local/models/stt → 401
    POST /settings/test → data.chat===true, data.stt===false,
        data.chat_message==='Chat OK.', data.stt_message==='STT gagal (HTTP 401).',
        data.message==='Chat OK. STT gagal (HTTP 401).'
    assertSent: POST chat.local/v1/chat/completions Bearer sk-chat-AAAA (model=chat_model)
                GET  audio.local/v1/models/stt       Bearer sk-stt-BBBB

test_connection_error_uses_failing_slot_label():
    provider_stt='groq'; Http::fake: chat OK, audio throw ConnectionException →
    POST /settings/test → success=false, message==='Koneksi ke Groq gagal — periksa Base URL & API Key.'
    (semua throw → exception di slot chat dulu → label chat; assertions ApiSettingsTest:79 tetap '9Router')
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`--filter=SettingsSlotTest`)

- [ ] **Step 3: Implement**

`test()`: try/catch `ConnectionException` **terpisah per slot** → `connectionError(labelFor(slot))` mengembalikan `success:false` (label slot yang gagal). `testChat($setting)` tanpa param base → `base($setting,'chat')` + `client($setting,'chat')`; `testStt` → slot `'stt'`. Sukses → `chat_message`/`stt_message` di sisi `message` gabungan (kontrak baru).

- [ ] **Step 4: Jalankan suite — pastikan PASS** (`php artisan test && vendor/bin/pint --test`)

- [ ] **Step 5: Commit** — `git add -A app tests && git commit -m "feat: uji koneksi menguji slot chat dan audio secara terpisah"`

---

### Task 7: NineRouterClient dua slot + pesan label + klasifikasi job

**Files:**
- Modify: `app/Services/NineRouterClient.php`, `app/Jobs/Concerns/HandlesMeetingFailures.php:47-57`
- Test: `tests/Unit/NineRouterClientTest.php`, Create `tests/Unit/HandlesMeetingFailuresTest.php`

**Interfaces:**
- Consumes: `ProviderCatalog::labelFor()/connectionMessage()` (Task 1), kolom slot (Task 2), fixture `stt_*` (Task 2 Step 4).
- Produces: kontrak runtime — `chatStream/listModels/testChat` → slot chat (`base_url`+`api_key`); `transcribe/listSttModels/testStt` → slot audio (`stt_base_url`+`stt_api_key`); pesan `NineRouterException` memakai label slot; `HandlesMeetingFailures::isConnectionFailure` cocok via prefix `Koneksi ke ` + suffix `periksa Base URL & API Key.`.

- [ ] **Step 1: Tulis test gagal**

```php
// NineRouterClientTest — tambah:
test_transcribe_uses_stt_slot_credentials():
    userWithSettings + override stt_base_url='http://audio.local/v1', stt_api_key='sk-stt-9999XYZZ'
    Http::fake(['*' => response ['text'=>'halo']]) → transcribe(path,'whisper-1','id')
    assertSent url 'http://audio.local/v1/audio/transcriptions' + Bearer sk-stt-9999XYZZ
    (chat tetap localhost + Bearer sk-test-1234ABCD → bukti tak tercampur)

test_connection_error_uses_stt_provider_label():
    override provider_stt='groq' → Http::fake throw ConnectException →
    try { (new fixture)->transcribe(...) } catch → message === 'Koneksi ke Groq gagal — periksa Base URL & API Key.'

// tests/Unit/HandlesMeetingFailuresTest.php — anon class pakai trait:
test_connection_message_prefix_matches_any_label():
    isConnectionFailure(new NineRouterException(ProviderCatalog::connectionMessage('Groq'))) === true
    isConnectionFailure(new NineRouterException('Permintaan ke Groq gagal (HTTP 429): …')) === false
    isConnectionFailure(new NineRouterException('x', 0, new ConnectException(...))) === true  // previous chain
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`php artisan test --filter='NineRouterClientTest|HandlesMeetingFailuresTest'`)

- [ ] **Step 3: Implement NineRouterClient**

Ctor: hitung `$baseUrl` (chat, perilaku lama line 27–28) + `$sttBaseUrl` dari `stt_base_url` (kosong → jatuh ke `base_url`); dua properti label (`chatLabel`/`sttLabel` via `labelFor`). `pending(int $timeout, string $slot)`: token `stt_api_key` untuk `'stt'`. `transcribe`/`listSttModels`/`testStt` → `sttBaseUrl` + slot `'stt'`; sisanya slot `'chat'`. `send(string $label, callable)` → `connectionMessage($label)`; `ensureSuccess(ClientResponse $r, string $label)`. Hapus const `CONNECTION_ERROR`.

- [ ] **Step 4: Implement `HandlesMeetingFailures::isConnectionFailure`**

Ganti `$exception->getMessage() === NineRouterClient::CONNECTION_ERROR` dengan `str_starts_with($msg, 'Koneksi ke ') && str_ends_with($msg, 'periksa Base URL & API Key.')`; hapus import yang tak terpakai.

- [ ] **Step 5: Jalankan suite penuh — pastikan PASS**

Run: `php artisan test && vendor/bin/pint --test`
Expected: semua hijau — termasuk `MeetingPipelineTest` (label 9Router dari fixture localhost) dan `NineRouterClientTest::connection_refused_maps_to_friendly_message` (string identik).

- [ ] **Step 6: Commit** — `git add -A app tests && git commit -m "feat: transkripsi memakai slot audio dan pesan error berlabel provider"`

---

### Task 8: Modal pengaturan dua blok (Blade)

**Files:**
- Modify: `resources/views/layouts/app.blade.php` (line 62–142)
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (view smoke)

**Interfaces:**
- Consumes: kontrak payload Task 4 (diisi JS Task 9).
- Produces id-elemen untuk `settingsEls` (Task 9): `providerChatSetting`, `providerSttSetting`, `sttBaseUrlSetting`, `sttApiKeySetting`, `sttApiKeyHint`, `connChatDot`, `connChatText`, `connSttDot`, `connSttText`, `connProviderHint` — id lama dipertahankan: `baseUrlSetting`, `apiKeySetting`, `apiKeyHint`, `chatModelSetting`, `chatModelManual`, `sttModelSetting`, `sttModelManual`, `connDot`, `connText`, `connRecheck`.

- [ ] **Step 1: Tulis test gagal (view smoke)**

```php
test_settings_modal_contains_slot_fields():
    $this->actingAs($user)->get('/')->assertOk()
        ->assertSee('id="providerChatSetting"', false)
        ->assertSee('id="providerSttSetting"', false)
        ->assertSee('id="sttBaseUrlSetting"', false)
        ->assertSee('id="sttApiKeySetting"', false)
        ->assertSee('id="connChatDot"', false)
        ->assertSee('id="connSttDot"', false);
```

- [ ] **Step 2: Jalankan — pastikan FAIL** (`--filter=SettingsSlotTest`)

- [ ] **Step 3: Restrukturisasi modal**

- Baris `conn-row` (line 82–86) tetap sebagai status umum; hint line 87 → tambah `id="connProviderHint"` + teks generik (label provider diisi JS); **tambah dua baris** `conn-row` baru (`connChatDot/Text`, `connSttDot/Text`) `style="display:none;"`.
- Ganti section line 91–112 jadi dua blok:
  - `<div class="settings-section">` **"Chat / MoM"** (heading `<label class="settings-label">` non-for) → `select#providerChatSetting` (opsi awal 5 provider, JS render ulang dari katalog) → `input#baseUrlSetting` (label "Base URL") → `input#apiKeySetting` + `p#apiKeyHint` → `select#chatModelSetting` + `input#chatModelManual`.
  - `<div class="settings-section">` **"Transkripsi Audio"** → `select#providerSttSetting` → `input#sttBaseUrlSetting` → `input#sttApiKeySetting` + `p#sttApiKeyHint` → `select#sttModelSetting` + `input#sttModelManual`.
- Section tier/lang (line 114–138) + tombol `settingsDone` tak berubah.
- Style: bila perlu (optgroup/row tersembunyi) tulis `<style>` inline di file ini — jangan sentuh `mom.css`.

- [ ] **Step 4: Jalankan — pastikan PASS + view cache**

Run: `php artisan test --filter=SettingsSlotTest && php artisan view:cache`
Expected: PASS, tanpa error blade.

- [ ] **Step 5: Commit** — `git add -A resources tests && git commit -m "feat: modal pengaturan dua blok chat dan transkripsi audio"`

---

### Task 9: Wiring JS dua slot + combo + dua baris status

**Files:**
- Modify: `public/js/mom.js` (area line 296–522)
- Test: browser checklist (Step 5) + `node --check`

**Interfaces:**
- Consumes: payload Task 4 (`providers`, `stt_*`, `stt_supported`), `data.combos` Task 5, `chat_message`/`stt_message` Task 6, id elemen Task 8.
- Produces: perilaku UI — pilihan provider mengisi preset Base URL, optgroup Combo di dropdown chat, dua baris status hasil uji, `computeHasValidConfig` dua blok; gagal fetch daftar model slot Chat → pesan muncul di `connChatText`, slot Audio → `connSttText` (blok lain tetap terisi, spec §6).

- [ ] **Step 1: Implement JS** (fungsi/lokasi persis)

1. `settingsEls` (line 312) += `providerChat, providerStt, sttBaseUrl, sttApiKey, sttApiKeyHint, connChatDot, connChatText, connSttDot, connSttText, connProviderHint`.
2. `computeHasValidConfig(data)` (line 339): `base_url && has_key && chat_model && stt_base_url && stt_has_key && stt_model`; update komentar line 9.
3. `applyServerSettings(data)` (line 344): isi `sttBaseUrl.value`, `sttApiKey.value=''` + hint (pola `apiKeyHint` line 349–355), render opsi provider (Chat: semua `data.providers`; Audio: filter `stt:true` + sisipkan `provider_stt` saat ini bertanda `(tidak mendukung audio)` bila tak didukung), set `connProviderHint.textContent` = label `provider_chat` dari katalog, peringatan merah `stt_supported===false`.
4. Handler baru `onProviderChange(slot)`: Base URL input = `providers.find(id).base` (kustom → biarkan nilai sekarang), lalu `persistSettings()`; pasang listener `change` pada kedua select provider + input `sttBaseUrl/sttApiKey` (pola line 488–495).
5. `persistSettings()` (line 412) payload += `provider_chat, provider_stt, stt_base_url: trim||null`; `stt_api_key` hanya bila terisi.
6. `populateModelControls(...)` (line 390) += param opsional `combos` (default `[]`): bila `combos.length`, bangun `<optgroup label="Combo">` duluan lalu `<optgroup label="Model lainnya">` untuk sisanya; `current` tetap di-set; STT tanpa combos.
7. `loadModelOptions()` (line 437): teruskan `chat.data.combos` ke pemanggilan chat; gagal fetch chat → tulis pesan ke `connChatText`, gagal fetch STT → ke `connSttText` — blok lain tetap terisi (spec §6).
8. Handler `connRecheck` (line 498): setelah response — tampilkan baris per slot: `connChat*` dari `data.chat`/`data.chat_message`, `connStt*` dari `data.stt`/`data.stt_message` (dot `ok`/`bad`); `connDot/connText` tetap agregat. Sembunyikan lagi saat `openSettings()` (line 464).

- [ ] **Step 2: Cek sintaks JS**

Run: `node --check public/js/mom.js`
Expected: tanpa output (exit 0).

- [ ] **Step 3: Regresi backend**

Run: `php artisan test && vendor/bin/pint --test`

- [ ] **Step 4: Commit** — `git add public/js/mom.js && git commit -m "feat: dropdown provider, grup combo, dan status uji per slot di pengaturan"`

---

### Task 10: Regresi penuh + browser E2E

**Files:** tak ada perubahan kode (bila menemukan bug → perbaiki di task terkait).

- [ ] **Step 1: Suite penuh**

Run: `php artisan test && vendor/bin/pint --test && node --check public/js/mom.js`
Expected: semua hijau (94+ test lama + test baru).

- [ ] **Step 2: Browser checklist (dev, login `admin@local.test`/`password`)**

1. Buka Pengaturan AI → dua blok tampil, Base URL default `http://localhost:20128/v1` di kedua blok, provider keduanya `9Router`.
2. Ganti provider Chat → `Groq` → Base URL berubah ke `https://api.groq.com/openai/v1`; provider Audio tetap (daftar Audio hanya 9Router/Groq/Kustom).
3. Isi key Groq (atau pakai key tersimpan) → Simpan (Selesai) → muat ulang → nilai kembali (server = sumber kebenaran).
4. Buka dropdown Model Chat saat tersambung 9Router → ada `<optgroup label="Combo">` berisi entri combo, lalu "Model lainnya".
5. Periksa Ulang → dua baris status muncul: `Chat: ✓/✗ …`, `Audio: ✓/✗ …` + dot agregat.
6. Siapkan Audio slot = Groq key + Chat slot = 9Router → unggah audio kecil → transkripsi sukses (bukti slot terpisah jalan); periksa `storage/logs/laravel.log` tanpa error baru.
7. Navigasi halaman lain & kembali (modal/overlay tetap berfungsi).

- [ ] **Step 3: Commit sisa (bila ada perbaikan)** — `git add -A && git commit -m "test: verifikasi akhir pengaturan slot provider"`

---

## Deploy (Task 11 — hanya setelah persetujuan user, butuh VPN kantor)

1. `git push origin master` (atau instruksi user).
2. Upload file berubah ke live (pscp) + `php artisan migrate` (additive: 4 kolom + backfill sekali) + `php artisan config:cache && route:cache && view:cache`.
3. Verifikasi live: `GET /settings` dua slot, Periksa Ulang dua baris, satu alur transkripsi kecil; `storage/logs/laravel.log` bersih.
4. Rollback: `migrate:rollback` (drop 4 kolom) — data Chat tak tersentuh.
