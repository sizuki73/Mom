# Transkripsi Audio Gemini (gemini-3.5-transcribe) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menambahkan provider Google Gemini sebagai slot transkripsi audio via Interactions API (`gemini-3.5-transcribe`), termasuk fix normalisasi base URL berversi.

**Architecture:** Adapter berupa cabang `transcribeGemini()` dalam `NineRouterClient` (approach A disetujui) — base64 inline ke `POST {base}/interactions`, parse `steps[].content[].text`; error contract memakai wrapper `send()`/`ensureSuccess()` yang sudah ada. Strategi STT baru `static` di `ProviderCatalog` + branch di `SettingsController` (`modelsStt`, `testStt`), tanpa panggilan upstream untuk daftar model. `AudioTranscriber`, form, blade, JS tidak berubah.

**Tech Stack:** Laravel 13 / PHP 8.3, Laravel Http client (`Http::fake` untuk test), PHPUnit, SQLite `:memory:`.

**Spec:** `docs/superpowers/specs/2026-10-05-gemini-stt-design.md`

## Global Constraints

- `vendor/bin/pint` wajib lolos **sebelum setiap commit**.
- Commit style: `feat:`/`fix:`/`docs:` + deskripsi **bahasa Indonesia**; tanpa force-push; jangan commit `docs/credential.md`.
- Test suite `php artisan test` harus hijau (baseline **133 test** sebelum plan ini; tiap task menambah test).
- `public/css/mom.css` frozen — **tidak ada perubahan CSS/blade/JS** di plan ini (tidak perlu `node --check`).
- Semua pesan error/user-facing **bahasa Indonesia**; kontrak persis: `Koneksi ke {label} gagal — periksa Base URL & API Key.` dan `Permintaan ke {label} gagal (HTTP {status}): {cause}.`
- Tanpa `generation_config` apa pun pada request Gemini; tanpa leg Files API; tanpa perubahan `AudioTranscriber`/job kecuali nilai `$timeout`.
- Deploy ke live / push ke origin **hanya dengan approval user** (di luar plan ini).

## Review Focus

1. **Respon Google tanpa struktur `steps`/`content`** → teks kosong tanpa error → transcript kosong mengalir ke generator. *Test: `transcribe_gemini_throws_on_empty_text` (Task 3).*
2. **Auth Interactions API** — memakai `Authorization: Bearer` (dipakai jalur lama) pasti 401; wajib `x-goog-api-key`. *Test: `transcribe_gemini_uses_interactions_endpoint` (Task 3) assert header + assert `Authorization` tidak dikirim.*
3. **Nilai `status` saat sukses** — bila Google mengirim status selain `completed`, cabang guard akan gagal padahal sukses. *Test: `transcribe_gemini_throws_on_incomplete_status` (Task 3) mematikan cabang; diverifikasi ulang di E2E dengan key nyata (Task 4).*
4. **Normalisasi baru merusak provider existing** (base tanpa segmen versi harus tetap diakhiri `/v1`; base OpenRouter/Groq sudah `.../v1` tidak boleh dobel). *Test: existing `base_url_without_v1_gets_normalized` + new `base_url_version_segment_not_appended` (Task 3) dan `test_models_base_url_version_segment_kept` (Task 2).*
5. **Strategi `static` tanpa branch** → `modelsStt` menganggap `/models/stt` → error upstream di modal. *Test: `test_models_stt_static_strategy_returns_models_without_upstream_call` + `test_connection_check_static_strategy_uses_models_endpoint` (Task 2).*

---

### Task 1: Katalog — strategi `static`, daftar model statis, helper normalisasi

**Files:**
- Modify: `app/Services/ProviderCatalog.php:27-34` (entry gemini), tambah method baru
- Test: `tests/Unit/ProviderCatalogTest.php`, `tests/Feature/Settings/SettingsSlotTest.php:191-201`

**Interfaces:**
- Produces (dipakai Task 2 & 3):
  - `ProviderCatalog::PROVIDERS['gemini']` kini punya `'stt_strategy' => 'static'` dan `'stt_models' => ['gemini-3.5-transcribe']`
  - `public static function sttModels(string $id): array` → `list<string>` (id tak dikenal / tanpa `stt_models` → `[]`)
  - `public static function normalizeBase(string $raw): string` — rtrim `/`; bila path mengandung segmen versi `~/(v\d+(?:beta|alpha)?)(/|$)~i` → return apa adanya; selain itu tambah `/v1`
- `all()` **tidak** ikut berubah (payload `providers` tetap `{id,label,base,stt_strategy}`)

- [ ] **Step 1: Tulis test yang gagal (ProviderCatalogTest)**

Tambahkan:

```php
#[Test]
public function test_stt_strategy_static_and_models_per_provider(): void
{
    $this->assertSame('static', ProviderCatalog::sttStrategy('gemini'));
    $this->assertTrue(ProviderCatalog::supportsStt('gemini'));
    $this->assertSame(['gemini-3.5-transcribe'], ProviderCatalog::sttModels('gemini'));
    $this->assertSame([], ProviderCatalog::sttModels('groq'));
    $this->assertSame([], ProviderCatalog::sttModels('unknown-id'));
}

#[Test]
public function test_normalize_base_appends_v1_only_when_versionless(): void
{
    $this->assertSame('https://generativelanguage.googleapis.com/v1beta/openai',
        ProviderCatalog::normalizeBase('https://generativelanguage.googleapis.com/v1beta/openai/'));
    $this->assertSame('https://openrouter.ai/api/v1',
        ProviderCatalog::normalizeBase('https://openrouter.ai/api/v1'));
    $this->assertSame('https://api.groq.com/openai/v1',
        ProviderCatalog::normalizeBase('https://api.groq.com/openai/v1/'));
    $this->assertSame('http://localhost:20128/v1', ProviderCatalog::normalizeBase('http://localhost:20128'));
}
```

Edit test lama:
- `test_supports_stt_only_for_audio_capable_providers` (baris 32): `assertFalse(supportsStt('gemini'))` → `assertTrue(...)`
- `test_stt_strategy_per_provider` (baris 45): `'none'` → `'static'` untuk gemini

- [ ] **Step 2: Jalankan test — pasti FAIL**

Run: `php artisan test --filter=test_stt_strategy_static_and_models_per_provider`
Expected: FAIL (metode `sttModels`/`normalizeBase` tidak ada, strategi masih `none`)

- [ ] **Step 3: Implement di `app/Services/ProviderCatalog.php`**

1. Entry gemini (baris 32) → `'stt_strategy' => 'static', 'stt_models' => ['gemini-3.5-transcribe']`.
2. Update docblock `@var array<string, array{label: string, base: string, stt_strategy: string, stt_models?: list<string>}>`.
3. Tambah dua method statis (di dekat `sttStrategy`):

```php
public static function sttModels(string $id): array { /* PROVIDERS[$id]['stt_models'] ?? [] */ }
public static function normalizeBase(string $raw): string { /* regex segmen versi; else tambah /v1 */ }
```

- [ ] **Step 4: Update test lama di `SettingsSlotTest`**

`test_stt_supported_false_when_audio_provider_unsupported` (baris 191-201) — ganti provider ke `openrouter`:

```php
$this->actingAs($user)->postJson('/settings', ['provider_stt' => 'openrouter'])->assertOk();
$this->actingAs($user)->getJson('/settings')
    ->assertJsonPath('data.provider_stt', 'openrouter')
    ->assertJsonPath('data.stt_supported', false);
```

- [ ] **Step 5: Jalankan test terkait — pasti PASS**

Run: `php artisan test --filter="ProviderCatalogTest|SettingsSlotTest"`
Expected: PASS semua (tidak ada jalur lain yang memakai strategi gemini)

- [ ] **Step 6: Pint + commit**

Run: `vendor/bin/pint --test` (lolos) lalu:

```bash
git add app/Services/ProviderCatalog.php tests/Unit/ProviderCatalogTest.php tests/Feature/Settings/SettingsSlotTest.php
git commit -m "feat: strategi model statis dan normalisasi base url berversi di katalog provider"
```

---

### Task 2: SettingsController — branch `static` untuk daftar model & tes koneksi

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php:163-172` (`modelsStt`), `:273-286` (`testStt`), `:321-330` (`baseFromRaw`)
- Test: `tests/Feature/Settings/SettingsSlotTest.php`

**Interfaces:**
- Consumes: `ProviderCatalog::normalizeBase()`, `ProviderCatalog::sttModels()`, `ProviderCatalog::sttStrategy()` (Task 1)
- Produces: perilaku endpoint `GET /settings/models/stt` & `POST /settings/test` untuk provider `static` (dipakai UI modal — tanpa perubahan JS)

- [ ] **Step 1: Tulis 3 test yang gagal (SettingsSlotTest)**

```php
public function test_models_stt_static_strategy_returns_models_without_upstream_call(): void
{
    $user = User::factory()->create();

    Http::fake();

    $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://generativelanguage.googleapis.com/v1beta/openai/'))
        ->assertOk()
        ->assertJsonPath('data.models', ['gemini-3.5-transcribe'])
        ->assertJsonPath('data.manual', false);

    Http::assertNothingSent();
}

public function test_connection_check_static_strategy_uses_models_endpoint(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/settings', [
        'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
        'chat_model' => 'gemini-2.5-flash',
        'stt_base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
        'stt_api_key' => 'AIzaSyTestKey123',
    ])->assertOk();

    Http::fake(['*' => Http::response(['data' => [['id' => 'gemini-3.5-transcribe']]])]);

    $this->actingAs($user)->postJson('/settings/test')
        ->assertOk()
        ->assertJsonPath('data.stt', true)
        ->assertJsonPath('data.stt_message', 'STT OK.');

    Http::assertSent(fn (Request $r): bool => $r->method() === 'GET'
        && $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/models');
}

public function test_models_base_url_version_segment_kept(): void
{
    $user = User::factory()->create();

    Http::fake(['*' => Http::response(['data' => [['id' => 'm1']]])]);

    $this->actingAs($user)->getJson('/settings/models?base_url='.urlencode('https://generativelanguage.googleapis.com/v1beta/openai/'))
        ->assertOk();

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/models');
}
```

Catatan: `test_connection_check_...` juga memakai cabang `testChat` (2xx → `Chat OK.`); jika urutan asersi `data.stt` gagal dulu, tetap oke — fokus ke `stt`.

- [ ] **Step 2: Jalankan — pasti FAIL**

Run: `php artisan test --filter=test_models_stt_static_strategy_returns_models_without_upstream_call`
Expected: FAIL (strategi `static` jatuh ke jalur `models/stt` → Http::fake default 200 tapi path salah / `assertNothingSent` gagal)

- [ ] **Step 3: Implement 3 perubahan di `SettingsController`**

1. `modelsStt()` — setelah `$strategy = ...` (baris 163), sebelum cabang `none`:

```php
if ($strategy === 'static') {
    return response()->json([
        'success' => true,
        'data' => ['models' => ProviderCatalog::sttModels(ProviderCatalog::detect($base)), 'manual' => false],
    ]);
}
```

2. `testStt(AiSetting $setting, string $base)` — di awal method:

```php
if (ProviderCatalog::sttStrategy(ProviderCatalog::detect($base)) === 'static') {
    $response = $this->client($setting, 'stt')->get("{$base}/models");

    return $response->successful()
        ? [true, 'STT OK.']
        : [false, "STT gagal (HTTP {$response->status()})."];
}
```

(Gagal 400/401 → `STT gagal (HTTP …)` — pesan kontrak `Permintaan ke …` hanya untuk `modelsStt`/`models`, konsisten dengan `testStt` lama.)

3. `baseFromRaw()` — ganti body baris 323-329: cek kosong dulu (return `null`), lalu `return ProviderCatalog::normalizeBase($base);`. Update docblock: "rtrim '/' lalu tambah '/v1' **kecuali** path sudah berversi; null bila kosong."

- [ ] **Step 4: Jalankan — pasti PASS + regresi file**

Run: `php artisan test --filter=SettingsSlotTest`
Expected: PASS semua (test lama endpoint/keyword/probe tidak berubah perilaku)

- [ ] **Step 5: Pint + commit**

```bash
vendor/bin/pint --test
git add app/Http/Controllers/SettingsController.php tests/Feature/Settings/SettingsSlotTest.php
git commit -m "feat: daftar model stt statis dan tes koneksi untuk provider gemini"
```

---

### Task 3: NineRouterClient — normalisasi + `transcribeGemini()` + timeout job

**Files:**
- Modify: `app/Services/NineRouterClient.php:17-40` (const + konstruktor), `:145-166` (`transcribe`), tambah method private + const MIME
- Modify: `app/Jobs/TranscribeMeetingAudio.php:25`, `app/Jobs/GenerateMeetingMinutes.php:28`
- Test: `tests/Unit/NineRouterClientTest.php`

**Interfaces:**
- Consumes: `ProviderCatalog::normalizeBase()`, `ProviderCatalog::detect()` (Task 1)
- Produces:
  - `private const int GEMINI_TIMEOUT = 1800` dan `private const array AUDIO_MIME` (`mp3→audio/mpeg, wav→audio/wav, m4a→audio/mp4, webm→audio/webm, ogg→audio/ogg, flac→audio/flac`)
  - `private function transcribeGemini(string $filePath, string $contents, string $model): string` — melempar `NineRouterException`
  - `TranscribeMeetingAudio::$timeout = 7200` dan `GenerateMeetingMinutes::$timeout = 7200`
  - `transcribe()` non-Gemini **tidak berubah** (multipart, 120 dtk)

- [ ] **Step 1: Tulis 7 test yang gagal (NineRouterClientTest)**

Helper baru di test (pola `userWithSettings` sudah ada):

```php
private function geminiUser(): User
{
    return $this->userWithSettings([
        'provider_stt' => 'gemini',
        'stt_base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/',
        'stt_api_key' => 'AIzaSyTestKey123',
        'stt_model' => 'gemini-3.5-transcribe',
    ]);
}
```

Test:

1. `transcribe_gemini_uses_interactions_endpoint` — file audio kecil; `Http::fake` (catat `$options['timeout']`); panggil `transcribe($path, 'gemini-3.5-transcribe', 'id')`; assert: return teks; `$timeout === 1800`; `Http::assertSent`: method POST, url `https://generativelanguage.googleapis.com/v1beta/interactions`, `hasHeader('x-goog-api-key', 'AIzaSyTestKey123')`, **tidak** `hasHeader('Authorization')`, `$data['model'] === 'gemini-3.5-transcribe'`, `$data['input'][0]['type'] === 'audio'`, `input[0]['mime_type'] === 'audio/mpeg'` (file dibuat dengan ekstensi `.mp3` — pakai `sys_get_temp_dir().'/gemini-audio.mp3'`), `! isset($data['generation_config'])`.
2. `transcribe_gemini_parses_steps_content_text` — fake 200 `['steps' => [['content' => [['type' => 'text', 'text' => 'Halo dunia']]]]]` → assert `'Halo dunia'`.
3. `transcribe_gemini_throws_on_incomplete_status` — fake 200 `['status' => 'incomplete', 'steps' => [['content' => [['text' => 'pot']]]]]` → `try/fail/catch NineRouterException` assert message `Transkripsi Gemini tidak lengkap (status: incomplete) — coba lagi.`
4. `transcribe_gemini_throws_on_empty_text` — fake 200 `['steps' => []]` → exception message `Transkripsi berhasil tetapi teks kosong — coba upload ulang.`
5. `transcribe_gemini_connection_error_message` — `Http::fake(fn () => throw new ConnectException('cURL error 7', new PsrRequest('POST', 'https://generativelanguage.googleapis.com/v1beta/interactions')))` → exception `Koneksi ke Google Gemini gagal — periksa Base URL & API Key.`
6. `transcribe_gemini_http_error_message` — fake 401 → exception diawali `Permintaan ke Google Gemini gagal (HTTP 401):` (pakai `assertStringStartsWith`)
7. `base_url_version_segment_not_appended` — `userWithSettings(['base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/', 'provider_chat' => 'gemini'])`; `Http::fake` `['data' => [['id' => 'gemini-2.5-flash']]]`; `listModels()`; assert url `https://generativelanguage.googleapis.com/v1beta/openai/models`

- [ ] **Step 2: Jalankan — pasti FAIL**

Run: `php artisan test --filter=NineRouterClientTest`
Expected: test baru FAIL (url salah `/v1`/jalur lama), test lama PASS

- [ ] **Step 3: Implement di `NineRouterClient`**

1. Const: tambah `private const int GEMINI_TIMEOUT = 1800;` dan `private const array AUDIO_MIME = [...];`
2. Konstruktor baris 31-36 → `ProviderCatalog::normalizeBase()`:

```php
$this->baseUrl = ProviderCatalog::normalizeBase(trim((string) $setting->base_url));
$sttRaw = trim((string) ($setting->stt_base_url ?? ''));
$this->sttBaseUrl = ProviderCatalog::normalizeBase($sttRaw === '' ? $setting->base_url : $sttRaw);
```

3. `transcribe()` — setelah `$contents = file_get_contents($filePath);`, cabang:

```php
if (ProviderCatalog::detect($this->sttBaseUrl) === 'gemini') {
    return $this->transcribeGemini($filePath, $contents, $model);
}
```

4. Method baru (blok kode yang TIDAK ditentukan test — ikuti persis):

```php
private function transcribeGemini(string $filePath, string $contents, string $model): string
{
    $key = trim((string) ($this->setting->stt_api_key ?? ''));
    $url = preg_replace('~/openai$~', '', $this->sttBaseUrl).'/interactions';
    $mime = self::AUDIO_MIME[strtolower(pathinfo($filePath, PATHINFO_EXTENSION))] ?? 'application/octet-stream';

    $response = $this->send($this->sttLabel, fn (): ClientResponse => Http::timeout(self::GEMINI_TIMEOUT)
        ->withHeaders(['x-goog-api-key' => $key])
        ->post($url, [
            'model' => $model,
            'input' => [[
                'type' => 'audio',
                'data' => base64_encode($contents),
                'mime_type' => $mime,
            ]],
        ]));

    $this->ensureSuccess($response, $this->sttLabel);

    $status = $response->json('status');

    if (is_string($status) && $status !== 'completed') {
        throw new NineRouterException("Transkripsi Gemini tidak lengkap (status: {$status}) — coba lagi.");
    }

    $parts = [];

    foreach ((array) $response->json('steps', []) as $step) {
        foreach ((array) ($step['content'] ?? []) as $chunk) {
            if (isset($chunk['text']) && is_string($chunk['text'])) {
                $parts[] = $chunk['text'];
            }
        }
    }

    $text = implode('', $parts);

    if (trim($text) === '') {
        throw new NineRouterException('Transkripsi berhasil tetapi teks kosong — coba upload ulang.');
    }

    return $text;
}
```

5. Job: `TranscribeMeetingAudio::$timeout` 3600 → **7200**; `GenerateMeetingMinutes::$timeout` 3600 → **7200** (keduanya memanggil `AudioTranscriber`). `tries` tetap 2.

- [ ] **Step 4: Jalukan test — pasti PASS + regresi client**

Run: `php artisan test --filter=NineRouterClientTest`
Expected: PASS semua (termasuk test lama multipart 120 dtk — membuktikan provider non-Gemini tidak berubah)

- [ ] **Step 5: Pint + commit**

```bash
vendor/bin/pint --test
git add app/Services/NineRouterClient.php app/Jobs/TranscribeMeetingAudio.php app/Jobs/GenerateMeetingMinutes.php tests/Unit/NineRouterClientTest.php
git commit -m "feat: transkripsi audio via gemini interactions api dengan timeout 1800 detik"
```

---

### Task 4: Regresi penuh + checklist E2E

**Files:**
- Test: seluruh suite; checklist manual (tanpa perubahan kode kecuali bila ada kegagalan)

**Interfaces:**
- Consumes: semua hasil Task 1-3

- [ ] **Step 1: Suite penuh + pint**

Run: `php artisan test`
Expected: **semua hijau** (133 baseline + ±12 test baru; total ±145 — yang penting 0 gagal)

Run: `vendor/bin/pint --test`
Expected: no issues

- [ ] **Step 2: Verifikasi server dev jalan**

```powershell
curl.exe -s -o NUL -w "%{http_code}" http://localhost:8000/login
```
Expected: `200` (bila tidak: start ulang `php artisan serve` + `php artisan queue:work --tries=2 --timeout=1800` — catat PID)

- [ ] **Step 3: Minta user input API key (tanpa key lewat chat)**

User membuka `http://localhost:8000` → Pengaturan AI → slot Transkripsi Audio: provider `Google Gemini`, isi Base URL preset (otomatis) + API key AI Studio, pilih model `gemini-3.5-transcribe`, Simpan.

- [ ] **Step 4: Checklist E2E browser**

1. **Periksa Ulang** → dua baris status, slot STT: `STT OK.`
2. **Upload audio** (mp3 pendek, id/en) → status "Transkripsi selesai" → teks transkrip muncul di `#transkrip`
3. **Generate** → "MoM selesai disusun" → markdown `# MINUTES OF MEETING` → unduh PDF sukses
4. **Chat** singkat jalan (bukti fix normalisasi base URL chat Gemini)
5. Ambil screenshot bukti tiap langkah

- [ ] **Step 5: Konfirmasi & commit final bila ada perbaikan E2E**

Bila E2E menemukan bug: perbaiki + test + commit terpisah (`fix: ...`). Bila bersih: laporkan hasil ke user — **push/deploy hanya dengan approval user**.
