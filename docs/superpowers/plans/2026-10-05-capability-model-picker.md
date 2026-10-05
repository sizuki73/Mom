# Capability Model Picker (Form Pengaturan AI) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Form Pengaturan AI memakai 6 provider (OpenRouter, 9Router, OpenCode Zen, Groq, Google Gemini, Custom Router) dengan daftar model yang diambil dari provider setelah Base URL/API Key diisi dan difilter per kemampuan slot — chat tanpa model audio, transkripsi hanya model audio.

**Architecture:** Semua logika capability (preset, strategi per provider, keyword filter, endpoint) di server PHP (`ProviderCatalog` + `SettingsController`); endpoint `models`/`models/stt` menerima `base_url`/`api_key` form opsional dengan fallback config tersimpan. JS hanya mengirim parameter, merender hasil (debounce + token anti-race), auto-pilih model pertama, dan menampilkan peringatan `unsupported`.

**Tech Stack:** Laravel 13 (PHP 8.3), MySQL dev / sqlite `:memory:` test, Laravel Http client + `Http::fake`, vanilla JS `public/js/mom.js`, Blade inline styles.

**Spec:** `docs/superpowers/specs/2026-10-05-capability-model-picker-design.md` — plan ini berargumen dari spec; eksekutor membaca keduanya.

## Global Constraints

- Copy UI = bahasa Indonesia; peringatan persis `Provider ini tidak mendukung transkripsi.`
- `public/css/mom.css` frozen — styling hanya inline di Blade; tidak ada npm; verifikasi JS: `node --check public/js/mom.js`.
- Urutan & label provider persis: `openrouter` OpenRouter · `9router` 9Router · `opencode` OpenCode Zen · `groq` Groq · `gemini` Google Gemini · `kustom` Custom Router. Id DB `kustom` tidak berubah; **tanpa migrasi DB baru**.
- Pola keyword (case-insensitive, satu tempat di `ProviderCatalog`): chat-eksklusi `/whisper|transcribe|tts|audio/i`, audio-inklusi `/whisper|transcribe/i`.
- Strategi audio selalu dari `detect(base_url)` yang benar-benar dipanggil; **label error** tetap dari `labelFor()` (provider tersimpan → detect).
- Debounce fetch model 600ms; auto-persist **hanya** untuk fetch yang dipicu aksi user (ganti provider / blur Base URL / blur API Key berisi) — fetch saat modal dibuka hanya tampil.
- Default `AiSetting::forUser()`: chat `openrouter` + base `https://openrouter.ai/api/v1`, transkripsi `groq` + base `https://api.groq.com/openai/v1`.
- Test: `php artisan test` (baseline **119 hijau**), `vendor/bin/pint` sebelum commit tiap task.
- Commit style `feat:`/`fix:` + bahasa Indonesia; jangan commit secret (`docs/credential.md`); jangan force-push.
- Branch kerja: `feature/capability-model-picker` dari `master` (Task 1, Step 1).

## Review Focus

Lima hal paling mungkin menggigit, dengan test yang menguncinya:

1. **Strategi vs label beda sumber** — provider tersimpan `groq` + base custom tetap berlabel Groq sementara strategi mengikuti base (probe `/models/stt`). Dikunci: test lama `SettingsSlotTest::test_connection_error_uses_slot_provider_label` + `test_models_endpoints_use_their_own_slot_credentials` wajib tetap hijau (Task 4, verification step).
2. **Filter chat menghapus combo/model sah** — dikunci: `SettingsSlotTest::test_models_excludes_audio_models_and_keeps_combos` (Task 3) + test lama `test_models_returns_combo_ids_and_keeps_plain_list` tetap hijau.
3. **Param form vs config tersimpan saling independen** (base dari form + key tersimpan) — dikunci: `SettingsSlotTest::test_models_uses_saved_key_when_only_base_url_sent` (Task 3).
4. **Race fetch JS, keep-list saat gagal, auto-persist hanya user-triggered** — tidak ada harness unit JS; dikunci: `node --check` per langkah + checklist E2E Task 8 item 5–7 & 9.
5. **Default baru merambat ke test lama** (label 9Router di 4 file) — dikunci: Task 2 full-suite step dengan daftar file & pesan baru yang diharapkan.

---

### Task 1: ProviderCatalog 6 provider + strategi + pola keyword + whitelist `opencode`

**Files:**
- Modify: `app/Services/ProviderCatalog.php` (seluruh `PROVIDERS`, `detect`, `label`, `supportsStt`, `all`; tambah konstanta pola + 3 method baru)
- Modify: `app/Http/Requests/SettingsRequest.php:25,28` (tambah `opencode` ke dua aturan `in:`)
- Modify: `app/Http/Controllers/SettingsController.php:280` (phpdoc `payload()` — `stt: bool` → `stt_strategy: string`)
- Test: `tests/Unit/ProviderCatalogTest.php`
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (`test_show_returns_both_slots_and_catalog`, +1 test baru)

**Interfaces:**
- Consumes: — (task pertama)
- Produces (dipakai Task 3/4):
  - `ProviderCatalog::PROVIDERS` — 6 key urut: `openrouter, 9router, opencode, groq, gemini, kustom`, tiap entri `['label' => string, 'base' => string, 'stt_strategy' => 'endpoint'|'keyword'|'none'|'probe']`
  - `ProviderCatalog::sttStrategy(string $id): string` — id tak dikenal → `'probe'`
  - `ProviderCatalog::isAudioOnly(string $id): bool` — cocok `CHAT_EXCLUDE_PATTERN`
  - `ProviderCatalog::isTranscription(string $id): bool` — cocok `AUDIO_INCLUDE_PATTERN`
  - `ProviderCatalog::supportsStt(string $id): bool` — `sttStrategy() !== 'none'`
  - `ProviderCatalog::all(): list<array{id,label,base,stt_strategy}>`

- [ ] **Step 1: Buat branch**

```bash
git checkout -b feature/capability-model-picker
```

- [ ] **Step 2: Tulis test yang gagal**

Di `tests/Unit/ProviderCatalogTest.php`:

1. Perbarui `test_detect_maps_known_hosts` — tambah:
```php
$this->assertSame('opencode', ProviderCatalog::detect('https://opencode.ai/zen/v1'));
$this->assertSame('kustom', ProviderCatalog::detect('https://dev.opencode.ai/docs/zen'));
```
2. Perbarui `test_label_and_all_catalog`:
```php
$this->assertSame('Google Gemini', ProviderCatalog::label('gemini'));
$this->assertSame('Custom Router', ProviderCatalog::label('unknown-id'));
$all = ProviderCatalog::all();
$this->assertSame(['openrouter', '9router', 'opencode', 'groq', 'gemini', 'kustom'], array_column($all, 'id'));
$this->assertSame('OpenRouter', $all[0]['label']);
$this->assertSame('none', $all[0]['stt_strategy']);
$this->assertSame('endpoint', $all[1]['stt_strategy']);
$this->assertSame('probe', $all[5]['stt_strategy']);
```
3. Baru `test_stt_strategy_per_provider`:
```php
$this->assertSame('endpoint', ProviderCatalog::sttStrategy('9router'));
$this->assertSame('keyword', ProviderCatalog::sttStrategy('groq'));
$this->assertSame('none', ProviderCatalog::sttStrategy('openrouter'));
$this->assertSame('none', ProviderCatalog::sttStrategy('opencode'));
$this->assertSame('none', ProviderCatalog::sttStrategy('gemini'));
$this->assertSame('probe', ProviderCatalog::sttStrategy('kustom'));
$this->assertSame('probe', ProviderCatalog::sttStrategy('unknown-id'));
```
4. Baru `test_supports_stt_follows_strategy` — assert `false` untuk `opencode` selain kasus lama tetap (`gemini`, `openrouter` false; `9router/groq/kustom/unknown` true).
5. Baru `test_keyword_patterns`:
```php
$this->assertTrue(ProviderCatalog::isAudioOnly('groq-audio/whisper-large-v3'));
$this->assertTrue(ProviderCatalog::isAudioOnly('playai-tts'));
$this->assertTrue(ProviderCatalog::isAudioOnly('gpt-4o-audio-preview'));
$this->assertFalse(ProviderCatalog::isAudioOnly('openai/gpt-oss-120b'));
$this->assertFalse(ProviderCatalog::isAudioOnly('hermes-mimo'));
$this->assertTrue(ProviderCatalog::isTranscription('whisper-large-v3-turbo'));
$this->assertTrue(ProviderCatalog::isTranscription('openai/gpt-4o-transcribe'));
$this->assertFalse(ProviderCatalog::isTranscription('playai-tts'));
$this->assertFalse(ProviderCatalog::isTranscription('gpt-4o-mini'));
```

Di `tests/Feature/Settings/SettingsSlotTest.php`:

6. Baru `test_update_accepts_opencode_provider` — `postJson('/settings', ['provider_chat' => 'opencode', 'provider_stt' => 'opencode'])->assertOk()` lalu `getJson('/settings')` assert `data.provider_chat = opencode`.
7. Perbarui `test_show_returns_both_slots_and_catalog`: index provider jadi
```php
->assertJsonPath('data.providers.0.id', 'openrouter')
->assertJsonPath('data.providers.0.label', 'OpenRouter')
->assertJsonPath('data.providers.5.id', 'kustom')
```
(`stt_supported` groq tetap `true` — tanpa perubahan.)

- [ ] **Step 3: Jalankan test — pasti FAIL**

```bash
php artisan test --filter=ProviderCatalogTest; php artisan test --filter=SettingsSlotTest
```
Expected: FAIL — `sttStrategy` tidak ada / urutan provider salah / label `Custom Router` ≠ `Kustom / Lainnya` / `opencode` ditolak 422.

- [ ] **Step 4: Implement `ProviderCatalog` + whitelist `SettingsRequest`**

`PROVIDERS` persis seperti blok di Spec §1 (6 entri, `stt_strategy`). Tambah:
```php
public const string CHAT_EXCLUDE_PATTERN = '/whisper|transcribe|tts|audio/i';
public const string AUDIO_INCLUDE_PATTERN = '/whisper|transcribe/i';
public static function sttStrategy(string $id): string;   // PROVIDERS[$id]['stt_strategy'] ?? 'probe'
public static function isAudioOnly(string $id): bool;     // preg_match(CHAT_EXCLUDE_PATTERN, $id)
public static function isTranscription(string $id): bool; // preg_match(AUDIO_INCLUDE_PATTERN, $id)
```
- `supportsStt()` → `sttStrategy($id) !== 'none'`; `all()` kirim `stt_strategy`; `detect()` tambah `opencode.ai` (host persis) → `opencode`; `label('kustom')` → `Custom Router` (lewat `PROVIDERS`).
- `SettingsRequest`: `in:9router,groq,gemini,openrouter,kustom,opencode` (kedua baris, urutan bebas).
- phpdoc `SettingsController::payload()` baris 280: `stt_strategy: string` menggantikan `stt: bool`.

- [ ] **Step 5: Jalankan test — pasti PASS**

```bash
php artisan test --filter="ProviderCatalogTest|SettingsSlotTest"
```
Expected: PASS semua.

- [ ] **Step 6: Full suite — perbaiki asersi payload yang tersisa**

```bash
php artisan test
```
Expected: mungkin gagal di test yang meng-assert key `stt` pada `data.providers` (mis. `tests/Feature/Api/ApiSettingsTest.php`) — ganti assert ke `stt_strategy`. Semua lain wajib hijau.

- [ ] **Step 7: Pint + commit**

```bash
vendor/bin/pint
git add -A && git commit -m "feat: katalog provider enam opsi dengan strategi audio"
```

---

### Task 2: Default `forUser()` OpenRouter/Groq + perbaikan ekspektasi test lama

**Files:**
- Modify: `app/Models/AiSetting.php:52-66` (`forUser`)
- Modify (expectation only): `tests/Feature/Settings/SettingsSlotTest.php:18-26,238`, `tests/Feature/Settings/SettingsTest.php:210-223`, `tests/Feature/Api/ApiSettingsTest.php:79-89`, `tests/Unit/NineRouterClientTest.php:243-249` — plus file lain yang muncul saat full-suite run

**Interfaces:**
- Consumes: `ProviderCatalog::PROVIDERS` (Task 1) untuk base preset.
- Produces: baris default baru; test lain menyesuaikan.

- [ ] **Step 1: Tulis test yang gagal**

Perbarui `SettingsSlotTest::test_for_user_defaults_fill_both_slots`:
```php
$this->assertSame('https://openrouter.ai/api/v1', $setting->base_url);
$this->assertSame('openrouter', $setting->provider_chat);
$this->assertSame('https://api.groq.com/openai/v1', $setting->stt_base_url);
$this->assertSame('groq', $setting->provider_stt);
$this->assertFalse($setting->hasValidConfig());
```

- [ ] **Step 2: Jalankan — pasti FAIL**

```bash
php artisan test --filter=SettingsSlotTest::test_for_user_defaults_fill_both_slots
```

- [ ] **Step 3: Implement default di `AiSetting::forUser()`**

`base_url => ProviderCatalog::PROVIDERS['openrouter']['base']`, `provider_chat => 'openrouter'`, `stt_base_url => ProviderCatalog::PROVIDERS['groq']['base']`, `provider_stt => 'groq'` (sisanya `quality_tier_*`/`rec_lang` tetap). Konstanta `DEFAULT_BASE_URL` dibiarkan (dipakai test lain).

- [ ] **Step 4: Full suite — daftarkan & perbaiki setiap kegagalan**

```bash
php artisan test
```
Kegagalan yang diketahui & cara memperbaikinya:

| Test | Perbaikan |
| --- | --- |
| `SettingsSlotTest::test_models_stt_with_empty_base_returns_connection_error` (:238) | ekspektasi → `Koneksi ke Groq gagal — periksa Base URL & API Key.` |
| `SettingsTest::test_connection_error_returns_exact_message` (:214) | tambah `'provider_chat' => '9router'` ke payload `postJson` (test memang bermaksud label 9Router) |
| `ApiSettingsTest` (:79 `models`, :84 `test`, :89 `models/stt`) | ekspektasi → `Koneksi ke OpenRouter gagal …` (models & test-chat) dan `Koneksi ke Groq gagal …` (models/stt) — test memakai default |
| `NineRouterClientTest::connection_refused_maps_to_friendly_message` | tambah `'provider_chat' => '9router'` ke merge default `userWithSettings()` (:243) — test klien 9Router |
| `MeetingPipelineTest`/`ApiMeetingTest`/`WebWiringTest`/`AudioTranscriberTest` (bila gagal) | samakan pola: set provider eksplisit bila test berniat label 9Router, atau sesuaikan pesan ke label default baru bila menguji jalur default |

- [ ] **Step 5: Full suite PASS + pint + commit**

```bash
php artisan test
vendor/bin/pint
git add -A && git commit -m "feat: default provider openrouter untuk chat dan groq untuk transkripsi"
```
Expected: semua hijau.

---

### Task 3: `models()` — parameter form + filter chat tanpa model audio

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php:71-104` (+ helper baru `baseFromRaw`, `clientWithKey`, `nonEmptyParam`; `base()`/`client()` lama men-delegate)
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (+4 test baru)

**Interfaces:**
- Consumes: `ProviderCatalog::isAudioOnly()`, `label()`, `detect()` (Task 1).
- Produces (dipakai Task 4 & JS Task 6): `GET /settings/models?base_url=&api_key=` → `200 {success:true, data:{models: string[], combos: string[]}}`; 422 `{errors.base_url.0: 'Base URL terlalu panjang.'}`; error koneksi/upstream memakai pesan label lama.

- [ ] **Step 1: Tulis test yang gagal**

Tambah di `SettingsSlotTest`:

```php
public function test_models_prefers_request_params_over_saved_config(): void
{
    $user = User::factory()->create();
    AiSetting::forUser($user)->update([
        'base_url' => 'http://saved.local/v1', 'api_key' => 'sk-saved-1111',
    ]);
    Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

    $this->actingAs($user)->getJson('/settings/models?base_url=' . urlencode('http://form.local/v1') . '&api_key=' . urlencode('sk-form-2222'))
        ->assertOk();

    Http::assertSent(fn (Request $r): bool => $r->url() === 'http://form.local/v1/models'
        && $r->hasHeader('Authorization', 'Bearer sk-form-2222'));
}

public function test_models_uses_saved_key_when_only_base_url_sent(): void
{
    $user = User::factory()->create();
    AiSetting::forUser($user)->update([
        'base_url' => 'http://saved.local/v1', 'api_key' => 'sk-saved-1111',
    ]);
    Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

    $this->actingAs($user)->getJson('/settings/models?base_url=' . urlencode('http://form.local/v1'))
        ->assertOk();

    Http::assertSent(fn (Request $r): bool => $r->url() === 'http://form.local/v1/models'
        && $r->hasHeader('Authorization', 'Bearer sk-saved-1111'));
}

public function test_models_excludes_audio_models_and_keeps_combos(): void
{
    $user = User::factory()->create();
    Http::fake(['*' => Http::response(['data' => [
        ['id' => 'openai/gpt-oss-120b', 'owned_by' => 'openai'],
        ['id' => 'groq-audio/whisper-large-v3', 'owned_by' => 'groq'],
        ['id' => 'playai-tts', 'owned_by' => 'groq'],
        ['id' => 'hermes-mimo', 'owned_by' => 'combo'],
        ['id' => 'combo-audio-summarizer', 'owned_by' => 'combo'],
    ]])]);

    $this->actingAs($user)->getJson('/settings/models')
        ->assertOk()
        ->assertJsonPath('data.models', ['openai/gpt-oss-120b', 'hermes-mimo'])
        ->assertJsonPath('data.combos', ['hermes-mimo']);
}

public function test_models_rejects_oversized_base_url_param(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('/settings/models?base_url=' . urlencode(str_repeat('x', 501)))
        ->assertStatus(422)
        ->assertJsonPath('errors.base_url.0', 'Base URL terlalu panjang.');
}
```

- [ ] **Step 2: Jalankan — pasti FAIL**

```bash
php artisan test --filter=SettingsSlotTest
```
Expected: FAIL — 404 (param diabaikan → url tersimpan) /422 tak terdeteksi / model audio masih ada.

- [ ] **Step 3: Implement**

Pendekatan: ekstrak logika murni lama → helper, lalu `models()`:
1. `private function baseFromRaw(mixed $raw): ?string` — badan `base()` lama (rtrim, `''` → null, tambah `/v1`). `base()` lama → `return $this->baseFromRaw($slot === 'stt' ? $setting->stt_base_url : $setting->base_url);`
2. `private function clientWithKey(?string $key): PendingRequest` — badan `client()` lama; `client()` lama → `return $this->clientWithKey($slot === 'stt' ? $setting->stt_api_key : $setting->api_key);`
3. `private function nonEmptyParam(mixed $v): ?string` — trim; `''`/null → null.
4. `models(Request $request)`:
   - `$creds = $request->validate(['base_url' => ['sometimes','nullable','string','max:500'], 'api_key' => ['sometimes','nullable','string','max:1000']]);`
   - `$baseParam = $this->nonEmptyParam($creds['base_url'] ?? null);` → `$base = $this->baseFromRaw($baseParam ?? $setting->base_url);` (null → `connectionError`)
   - `$key = $this->nonEmptyParam($creds['api_key'] ?? null) ?? $setting->api_key;`
   - `$label = $baseParam !== null ? ProviderCatalog::label(ProviderCatalog::detect($baseParam)) : ProviderCatalog::labelFor($setting, 'chat');` — pakai `$label` di tiga `return` error.
   - Setelah `modelEntries()`: `$ids = array_filter(array_column($entries, 'id'), fn ($id) => ! ProviderCatalog::isAudioOnly($id));` lalu `$combos = []` dari `$entries` yang `owned_by === 'combo'` **dan** tidak `isAudioOnly`; `array_values()` keduanya.

- [ ] **Step 4: Jalankan test — pasti PASS**

```bash
php artisan test --filter=SettingsSlotTest
```
Expected: PASS — termasuk test lama `test_models_endpoints_use_their_own_slot_credentials` dan `test_models_returns_combo_ids_and_keeps_plain_list` (fixture tanpa id audio).

- [ ] **Step 5: Pint + commit**

```bash
vendor/bin/pint && php artisan test
git add -A && git commit -m "feat: daftar model chat menerima parameter form dan menyaring model audio"
```

---

### Task 4: `modelsStt()` — empat strategi + flag `unsupported`

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php:109-139`
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (+5 test baru)

**Interfaces:**
- Consumes: `ProviderCatalog::sttStrategy()`, `isTranscription()`, `detect()`, `labelFor()` (Task 1); helper Task 3 (`baseFromRaw`, `clientWithKey`, `nonEmptyParam`).
- Produces: `GET /settings/models/stt?base_url=&api_key=` → tiga bentuk sukses: `{models, manual:false}` (endpoint/keyword), `{models:[], manual:true}` (probe 404/405), `{models:[], manual:true, unsupported:true}` (none); error koneksi/upstream memakai pesan label lama.

- [ ] **Step 1: Tulis test yang gagal**

```php
public function test_models_stt_endpoint_strategy_uses_models_stt(): void
{
    $user = User::factory()->create();
    Http::fake(['*' => Http::response(['data' => [['id' => 'whisper-large-v3']]])]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url=' . urlencode('http://localhost:20128/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', ['whisper-large-v3'])
        ->assertJsonPath('data.manual', false);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'http://localhost:20128/v1/models/stt');
}

public function test_models_stt_keyword_strategy_filters_audio_ids(): void
{
    $user = User::factory()->create();
    Http::fake(['*' => Http::response(['data' => [
        ['id' => 'whisper-large-v3-turbo'],
        ['id' => 'distil-whisper-large-v3-en'],
        ['id' => 'openai/gpt-4o-transcribe'],
        ['id' => 'playai-tts'],
        ['id' => 'gpt-4o-mini'],
    ]])]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url=' . urlencode('https://api.groq.com/openai/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', ['whisper-large-v3-turbo', 'distil-whisper-large-v3-en', 'openai/gpt-4o-transcribe'])
        ->assertJsonPath('data.manual', false);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.groq.com/openai/v1/models');
}

public function test_models_stt_none_strategy_returns_unsupported_without_upstream_call(): void
{
    $user = User::factory()->create();
    Http::fake();

    $this->actingAs($user)->getJson('/settings/models/stt?base_url=' . urlencode('https://openrouter.ai/api/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', [])
        ->assertJsonPath('data.manual', true)
        ->assertJsonPath('data.unsupported', true);

    Http::assertNothingSent();
}

public function test_models_stt_probe_404_returns_manual(): void
{
    $user = User::factory()->create();
    Http::fake(['*' => Http::response('not found', 404)]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url=' . urlencode('http://router.local/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', [])
        ->assertJsonPath('data.manual', true)
        ->assertJsonMissingPath('data.unsupported');
}

public function test_models_stt_probe_405_returns_manual(): void
{
    $user = User::factory()->create();
    Http::fake(['*' => Http::response('method not allowed', 405)]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url=' . urlencode('http://router.local/v1'))
        ->assertOk()
        ->assertJsonPath('data.manual', true);
}
```

- [ ] **Step 2: Jalankan — pasti FAIL**

```bash
php artisan test --filter=SettingsSlotTest
```
Expected: FAIL — semua panggilan masih selalu `GET {base}/models/stt`.

- [ ] **Step 3: Implement**

`modelsStt(Request $request)`: validasi + resolve `base`/`key`/`label` sama seperti `models()` (Task 3), label dari `labelFor($setting, 'stt')` bila tanpa param base. Setelah base non-null:

```php
$strategy = ProviderCatalog::sttStrategy(ProviderCatalog::detect($base));

match ($strategy) {
    'none' => return response()->json(['success' => true,
        'data' => ['models' => [], 'manual' => true, 'unsupported' => true]]),
    'keyword' => /* GET {base}/models — 404 dianggap manual? tidak: gagal → upstreamError;
                    sukses → ids = filter modelEntries pakai ProviderCatalog::isTranscription;
                    return {models: ids, manual: false} */,
    default => /* jalur lama: GET {base}/models/stt;
                    404 atau 405 → {models: [], manual: true};
                    gagal lain → upstreamError; sukses → {models: ids, manual: false} */,
};
```
`ConnectionException` → `connectionError($label)` di dua jalur HTTP.

- [ ] **Step 4: Jalankan — PASS + jaga test lama**

```bash
php artisan test --filter=SettingsSlotTest
```
Expected: PASS semua — khususnya `test_models_endpoints_use_their_own_slot_credentials` (base `audio.local` → detect kustom → probe → tetap `GET /models/stt`) dan `test_connection_error_uses_slot_provider_label` (label Groq dari provider tersimpan).

- [ ] **Step 5: Full suite + pint + commit**

```bash
php artisan test && vendor/bin/pint
git add -A && git commit -m "feat: daftar model transkripsi mengikuti strategi kemampuan provider"
```

---

### Task 5: Blade modal — opsi statis 6 provider + elemen peringatan

**Files:**
- Modify: `resources/views/layouts/app.blade.php:101-107` (select chat), `:129-133` (select STT), setelah `:150` (elemen peringatan)
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (`test_settings_modal_contains_slot_fields`)

**Interfaces:**
- Consumes: label & urutan katalog (Task 1); id elemen dipakai Task 6 (`sttUnsupportedWarn`).
- Produces: opsi statis identik di kedua select (fallback bila payload kosong): `openrouter|9router|opencode|groq|gemini|kustom` dengan label `OpenRouter, 9Router, OpenCode Zen, Groq, Google Gemini, Custom Router`; `<p class="hint" id="sttUnsupportedWarn" style="display:none;color:#b45309;">Provider ini tidak mendukung transkripsi.</p>`.

- [ ] **Step 1: Tulis test yang gagal**

Perbarui `test_settings_modal_contains_slot_fields`, tambah:
```php
->assertSee('value="opencode"', false)
->assertSee('Custom Router', false)
->assertSee('id="sttUnsupportedWarn"', false)
```

- [ ] **Step 2: Jalankan — pasti FAIL**

```bash
php artisan test --filter=test_settings_modal_contains_slot_fields
```

- [ ] **Step 3: Edit Blade** — ganti isi kedua `<select>` (baris 101-107 dan 129-133) dengan 6 opsi urutan katalog (label persis Global Constraints); sisipkan elemen peringatan persis setelah `<input type="text" id="sttModelManual" …>` (baris 150), masih di dalam `settings-section` Model Speech-to-Text.

- [ ] **Step 4: PASS + commit**

```bash
php artisan test --filter=SettingsSlotTest
git add -A && git commit -m "feat: opsi provider statis dan peringatan transkripsi di modal"
```

---

### Task 6: mom.js — render tanpa filter, auto-select, fetch debounced per-slot, peringatan

**Files:**
- Modify: `public/js/mom.js` — `renderProviderOptions` (:355-370), `applyServerSettings` (:409-420), `populateModelControls` (:456-489), `loadModelOptions` (:533-560), `onProviderChange` (:523-530), listener (:587-600), `settingsEls` (:312-340)

**Interfaces:**
- Consumes: response `data.unsupported` (Task 4), katalog `stt_strategy` (Task 1, tidak dipakai JS — JS hanya merender), id `sttUnsupportedWarn` (Task 5).
- Produces: perilaku UI final (lihat langkah).

- [ ] **Step 1: `settingsEls` + render tanpa filter + peringatan**

1. Tambah entri `sttUnsupportedWarn: document.getElementById('sttUnsupportedWarn'),` ke `settingsEls`.
2. `renderProviderOptions(selectEl, providers, currentId)` — hapus parameter keempat `sttOnly`, hapus `.filter(...)`, dan hapus penambahan opsi `'(tidak mendukung audio)'`; sisanya (isi ulang option + `selectEl.value = currentId`) tetap. Kedua call site (:409-410) tanpa argumen keempat.
3. Hapus blok `if (data.stt_supported === false) { setSlotStatus('stt', ...) }` (:418-420) — peringatan kini digerakkan fetch (langkah 3).

- [ ] **Step 2: Auto-select di `populateModelControls`**

- Hapus baris `if (current && list.indexOf(current) === -1) list.unshift(current);` (:464).
- Ganti `if (current) selectEl.value = current;` (:486) dengan:
```js
selectEl.value = (current && list.indexOf(current) !== -1) ? current : list[0];
```
(Relatif terhadap `list` setelah pembagian combo — `list[0]` = entri pertama daftar.)

- [ ] **Step 3: Fetch per-slot dengan debounce + token + auto-persist**

Tambah blok baru (menggantikan badan `loadModelOptions`):

```js
const modelFetchState = { chat: { timer: null, token: 0 }, stt: { timer: null, token: 0 } };

function scheduleModelLoad(slot, autoPersist) { /* clearTimeout; setTimeout(() => fetchSlotModels(slot, autoPersist), 600) */ }

async function fetchSlotModels(slot, autoPersist) {
  const isStt = slot === 'stt';
  const state = modelFetchState[slot];
  const token = ++state.token;
  const baseEl = isStt ? settingsEls.sttBaseUrl : settingsEls.baseUrl;
  const keyEl = isStt ? settingsEls.sttApiKey : settingsEls.apiKey;
  const query = new URLSearchParams();
  if (baseEl.value.trim()) query.set('base_url', baseEl.value.trim());
  if (keyEl.value.trim()) query.set('api_key', keyEl.value.trim());
  const path = (isStt ? '/settings/models/stt' : '/settings/models') + (query.toString() ? '?' + query : '');
  try {
    const json = await apiFetch(path, { silent: true });
    if (token !== state.token) return;               // respons basi → buang
    const data = json.data || {};
    if (isStt) settingsEls.sttUnsupportedWarn.style.display = data.unsupported ? 'block' : 'none';
    populateModelControls(
      isStt ? settingsEls.sttModel : settingsEls.chatModel,
      isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual,
      data.models, (serverSettings || {})[isStt ? 'stt_model' : 'chat_model'],
      isStt ? !!data.manual : false, data.combos,
    );
    if (autoPersist) {
      const saved = (serverSettings || {})[isStt ? 'stt_model' : 'chat_model'];
      const shown = currentModelValue(isStt ? settingsEls.sttModel : settingsEls.chatModel,
                                      isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual);
      if (shown && shown !== saved) persistSettings().catch(() => {});   // auto-persist hanya aksi user
    }
  } catch (e) {
    if (token !== state.token) return;
    const sel = isStt ? settingsEls.sttModel : settingsEls.chatModel;
    const man = isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual;
    if (!sel.options.length && man.style.display === 'none') {          // daftar belum pernah ada → buka input manual
      populateModelControls(sel, man, null, (serverSettings || {})[isStt ? 'stt_model' : 'chat_model'], true);
    }                                                                   // daftar lama TIDAK dikosongkan
    setSlotStatus(slot, false, e.message || ('Gagal memuat daftar model ' + (isStt ? 'transkripsi.' : 'chat.')));
  }
}

async function loadModelOptions() {
  await Promise.all([fetchSlotModels('chat', false), fetchSlotModels('stt', false)]);
}
```
(`loadModelOptions` dipertahankan sebagai pembungkus tanpa param — dipanggil `openSettings` :576, fetch tersimpan, `autoPersist:false`.)

- [ ] **Step 4: Listener trigger**

- `onProviderChange(slot)` (:523): setelah `persistSettings();` → `scheduleModelLoad(slot, true);`
- `settingsEls.baseUrl` `'change'` (:587): tambah `scheduleModelLoad('chat', true);`
- `settingsEls.sttBaseUrl` `'change'` (:590): tambah `scheduleModelLoad('stt', true);`
- `settingsEls.apiKey` `'change'` (:595): di dalam `if (…trim())` tambah `scheduleModelLoad('chat', true);`
- `settingsEls.sttApiKey` `'change'` (:598): idem untuk `('stt', true)`.

Catatan perilaku: `persistSettings()` (sudah ada di handler `change`) men-clear kolom key setelah simpan; timer 600ms membaca form **saat fetch berjalan** — key sudah tersimpan → param `api_key` kosong → server memakai key tersimpan (sama hasilnya).

- [ ] **Step 5: Verifikasi statis**

```bash
node --check public/js/mom.js
rg -n "sttOnly|tidak mendukung audio|stt_supported" public/js/mom.js
```
Expected: `node --check` OK; rg tidak menemukan sisa `sttOnly`/`stt_supported`/`(tidak mendukung audio)`.

- [ ] **Step 6: Commit**

```bash
git add public/js/mom.js && git commit -m "feat: ambil daftar model sesuai kemampuan provider dengan auto pilih"
```

---

### Task 7: Regresi penuh

**Files:** tidak ada (verifikasi); bila Pint menambah file → ikut commit.

- [ ] **Step 1: Suite penuh**

```bash
php artisan test
```
Expected: **semua hijau** (baseline 119 + test baru ± 15).

- [ ] **Step 2: Pint + JS**

```bash
vendor/bin/pint --test
node --check public/js/mom.js
```
Expected: `No warnings/errors` dan OK. Bila Pint minta perbaikan: `vendor/bin/pint` lalu ulangi Step 1.

- [ ] **Step 3: Commit bila ada perbaikan**

```bash
git add -A && git commit -m "fix: hasil pemeriksaan regresi penuh"   # hanya bila ada perubahan
```

---

### Task 8: E2E browser checklist (manual, dev `admin@local.test` / `password`)

**Files:** tanpa kode; artefak opsional `storage/app/model-picker-e2e.png`.

- [ ] **Checklist** (agent-browser, buka `http://mom.test/mom` → tombol Pengaturan):

1. Dropdown Chat **dan** Transkripsi masing-masing berisi 6 opsi urut: OpenRouter, 9Router, OpenCode Zen, Groq, Google Gemini, Custom Router.
2. Chat: pilih **OpenCode Zen** → Base URL preset `https://opencode.ai/zen/v1` → isi API Key dummy → **blur** → daftar model terisi (100+ id Zen), **opsi pertama terpilih otomatis**, dan setelah reload model tersimpan = opsi pertama (auto-persist bekerja).
3. STT: pilih **OpenRouter** → blur key → select berubah jadi **input manual** + peringatan amber `Provider ini tidak mendukung transkripsi.` tampil; tombol **Periksa Ulang** tetap aktif; **Simpan/Tutup** tidak diblokir.
4. STT: pilih **Groq** (key dev valid) → daftar hanya berisi id cocok `whisper|transcribe`.
5. Chat: pilih **9Router** (base tunnel dev) → optgroup **Combo** tetap muncul di atas "Model lainnya".
6. Auto-select tidak menimpa model sah: buka ulang modal dengan model tersimpan yang **ada** di daftar → tetap terpilih (bukan opsi pertama).
7. Race: ketik cepat 2–3 karakter di kolom API Key lalu blur → hanya satu daftar akhir yang tampil, tidak ada error konsol, status slot menampilkan pesan error per slot bila key salah (daftar lama tidak hilang).
8. **Periksa Ulang** → dua baris status Chat/STT muncul dengan pesan per slot.
9. Konsol browser bersih (0 error) setelah seluruh alur; `node --check public/js/mom.js` ulang.

- [ ] **Laporkan hasil checklist ke user** (lolos/gagal per butir + screenshot bila gagal).

---

## Self-Review (wajib dijalankan penulis plan)

- **Spec coverage:** §1 catalog → T1; §1 default → T2; §2 param + filter chat → T3; §2 4 strategi + `unsupported` + whitelist → T1/T4; §2 test()/pesan error tak berubah → test lama dijaga hijau (T3/T4/T7); §3 dropdown 6 + trigger fetch + auto-select + peringatan → T5/T6; §4 edge 1–7 → T1 (detect), T3 (key kosong via param fallback), T6 (race/keep-list/auto-persist), T2 (data lama), T8 (E2E).
- **Review Focus:** 5 baris, tiap baris punya test/lock di task terkait.
- **Proporsi:** badan kode hanya di blok test & signature; algoritma hanya disebut di Task 4 `match` (keputusan strategi).
