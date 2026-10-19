# Dukungan STT OpenRouter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Slot STT provider OpenRouter menampilkan daftar model transkripsi OpenRouter dan Periksa Ulang memvalidasi key+model lewat ping transkripsi nyata.

**Architecture:** Strategi katalog baru `output_modality` untuk OpenRouter: daftar model dari `GET /models?output_modalities=transcription`; cek koneksi mengirim wav senyap 1 detik ke `POST /audio/transcriptions`. Jalur transkripsi (`NineRouterClient::transcribe`), job, form, blade, dan `public/js/mom.js` tidak berubah.

**Tech Stack:** PHP 8.5 / Laravel (Http client), PHPUnit feature+unit test, `vendor/bin/pint`.

**Spec:** `docs/superpowers/specs/2026-10-06-openrouter-stt-design.md`

## Global Constraints

- UI copy & pesan error berbahasa Indonesia; pesan gagal pola `STT gagal (HTTP {status}).`; koneksi pola `Koneksi ke {label} gagal — periksa Base URL & API Key.`
- Perubahan hanya di `app/Services/ProviderCatalog.php`, `app/Http/Controllers/SettingsController.php`, dan file test. **Tidak** menyentuh `NineRouterClient`, job, `resources/views`, `public/js`, `public/css`.
- Commit style repo (`feat:`/`fix:` + deskripsi Indonesia), `vendor/bin/pint` sebelum commit, jangan force-push, jangan commit `docs/credential.md`.
- Tes berjalan di SQLite `:memory:`; baseline suite **154 hijau**; perintah tiap task: `php artisan test` dan `vendor/bin/pint --dirty`.
- Nilai verbatim dari spec: konstanta query `output_modalities=transcription`; model kosong → pesan `Pilih model STT dulu.`; level sukses → `STT OK.`

## Review Focus

1. API key STT salah pada ping OpenRouter → pesan `STT gagal (HTTP 401).` (bukan positif-palsu "STT OK." dari endpoint publik).
2. Server OpenRouter tak terjangkau pada ping → `Koneksi ke OpenRouter gagal — periksa Base URL & API Key.`
3. Belum ada model STT dipilih → `Pilih model STT dulu.` tanpa panggilan HTTP.
4. Base URL `openrouter.ai` dipakai walau `provider_stt` bukan `openrouter` (strategy mengikuti base, bukan dropdown) → tetap dropdown model + ping, bukan jalur probe.
5. Response daftar model berisi entry tanpa `id` / daftar kosong → `data.models` array (bukan error/`null`), `manual=false`.

---

### Task 1: Katalog OpenRouter → `output_modality`

**Files:**
- Modify: `app/Services/ProviderCatalog.php:17` (tambah konstanta), `:28` (strategy openrouter)
- Modify: `tests/Unit/ProviderCatalogTest.php:33`, `:65`, `:97`
- Modify: `tests/Feature/Settings/SettingsSlotTest.php:191-201`, `:339-352`

**Interfaces:**
- Consumes: —
- Produces: `ProviderCatalog::STT_MODEL_QUERY = 'output_modalities=transcription'` (konstanta string publik); `ProviderCatalog::sttStrategy('openrouter') === 'output_modality'`; `ProviderCatalog::supportsStt('openrouter') === true`.

- [ ] **Step 1: Ubah tes yang mengunci perilaku lama** (ini yang menjadi "failing test")

`tests/Unit/ProviderCatalogTest.php`:
```php
// test_supports_stt_only_for_audio_capable_providers (baris 33)
$this->assertTrue(ProviderCatalog::supportsStt('openrouter'));
// test_stt_strategy_per_provider (baris 65)
$this->assertSame('output_modality', ProviderCatalog::sttStrategy('openrouter'));
// test_label_and_all_catalog (baris 97)
$this->assertSame('output_modality', $all[0]['stt_strategy']);
```

`tests/Feature/Settings/SettingsSlotTest.php` — dua tes memakai OpenRouter karena ia satu-satunya provider `none`; pindahkan ke `opencode` (masih `none`):
```php
// test_stt_supported_false_when_audio_provider_unsupported → provider_stt 'opencode'
$this->actingAs($user)->postJson('/settings', ['provider_stt' => 'opencode'])->assertOk();
$this->actingAs($user)->getJson('/settings')
    ->assertOk()
    ->assertJsonPath('data.provider_stt', 'opencode')
    ->assertJsonPath('data.stt_supported', false);
// test_models_stt_none_strategy_returns_unsupported_without_upstream_call → base opencode
->getJson('/settings/models/stt?base_url='.urlencode('https://opencode.ai/zen/v1'))
```

- [ ] **Step 2: Jalankan untuk memastikan gagal**

Run: `php artisan test tests/Unit/ProviderCatalogTest.php tests/Feature/Settings/SettingsSlotTest.php`
Expected: FAIL — `expected 'output_modality', got 'none'` (dan supportsStt false).

- [ ] **Step 3: Implementasi katalog**

Di `ProviderCatalog`, tambah konstanta (setelah `AUDIO_INCLUDE_PATTERN`) dan ubah entri openrouter:
```php
public const string STT_MODEL_QUERY = 'output_modalities=transcription';
// ...
'openrouter' => ['label' => 'OpenRouter', 'base' => 'https://openrouter.ai/api/v1', 'stt_strategy' => 'output_modality'],
```
Tidak ada perubahan lain di `ProviderCatalog` (`supportsStt` generic sudah `!== 'none'`).

- [ ] **Step 4: Jalankan sampai hijau**

Run: `php artisan test tests/Unit/ProviderCatalogTest.php tests/Feature/Settings/SettingsSlotTest.php`
Expected: PASS. Lalu `php artisan test` (seluruh suite) → PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty
git add app/Services/ProviderCatalog.php tests/Unit/ProviderCatalogTest.php tests/Feature/Settings/SettingsSlotTest.php
git commit -m "feat: tandai provider openrouter mendukung stt dengan strategi output modality"
```

---

### Task 2: `modelsStt()` — cabang `output_modality`

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php:179`
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (tambah 3 tes)

**Interfaces:**
- Consumes: `ProviderCatalog::STT_MODEL_QUERY` (Task 1); `$this->clientWithKey($key)`, `$this->modelEntries($response)`, `$this->connectionError($label)`, `$this->upstreamError($status, $label)` (sudah ada).
- Produces: endpoint `GET /settings/models/stt` dengan base `openrouter.ai` → `{success:true, data:{models: list<string>, manual:false}}` (tanpa `unsupported`).

- [ ] **Step 1: Tulis tes yang gagal**

Tambahkan di `SettingsSlotTest` (dekat `test_models_stt_endpoint_strategy_uses_models_stt`):
```php
public function test_models_stt_output_modality_lists_all_transcription_models(): void
{
    $user = User::factory()->create();

    Http::fake(['*' => Http::response(['data' => [
        ['id' => 'openai/whisper-large-v3-turbo'],
        ['id' => 'google/chirp-3'],
        ['id' => 'deepgram/nova-3'],
    ]])]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', ['openai/whisper-large-v3-turbo', 'google/chirp-3', 'deepgram/nova-3'])
        ->assertJsonPath('data.manual', false)
        ->assertJsonMissingPath('data.unsupported');

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://openrouter.ai/api/v1/models?output_modalities=transcription');
}

public function test_models_stt_output_modality_ignores_entries_without_id(): void
{
    $user = User::factory()->create();

    Http::fake(['*' => Http::response(['data' => [['id' => 'a'], ['name' => 'x'], []]])]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', ['a'])
        ->assertJsonPath('data.manual', false);
}

public function test_models_stt_output_modality_follows_base_not_provider_dropdown(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/settings', ['provider_stt' => '9router'])->assertOk();

    Http::fake(['*' => Http::response(['data' => [['id' => 'openai/whisper-1']]])]);

    $this->actingAs($user)->getJson('/settings/models/stt?base_url='.urlencode('https://openrouter.ai/api/v1'))
        ->assertOk()
        ->assertJsonPath('data.models', ['openai/whisper-1']);

    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://openrouter.ai/api/v1/models?output_modalities=transcription');
}
```

- [ ] **Step 2: Jalankan untuk memastikan gagal**

Run: `php artisan test tests/Feature/Settings/SettingsSlotTest.php --filter=output_modality`
Expected: FAIL — request aktual ke `…/models/stt` (assertion URL tidak cocok).

- [ ] **Step 3: Implementasi**

Ganti baris 179 `$path = $strategy === 'keyword' ? "{$base}/models" : "{$base}/models/stt";` menjadi:
```php
$path = match ($strategy) {
    'keyword' => "{$base}/models",
    'output_modality' => "{$base}/models?".ProviderCatalog::STT_MODEL_QUERY,
    default => "{$base}/models/stt",
};
```
Filter keyword (baris ~202) dan blok 404/405 (baris ~187) **tidak diubah** — keduanya memang tidak berlaku untuk `output_modality`.

- [ ] **Step 4: Jalankan sampai hijau**

Run: `php artisan test tests/Feature/Settings/SettingsSlotTest.php`
Expected: PASS (termasuk tes lama `endpoint`/`keyword`/`static`/`probe`). Lalu `php artisan test` → PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty
git add app/Http/Controllers/SettingsController.php tests/Feature/Settings/SettingsSlotTest.php
git commit -m "feat: daftar model stt openrouter lewat output_modalities transcription"
```

---

### Task 3: `testStt()` — ping transkripsi mini untuk `output_modality`

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php:280-301` (cabang baru sebelum blok `/models/stt`), tambah helper `silentWav()` sesudah `testStt()`
- Test: `tests/Feature/Settings/SettingsSlotTest.php` (tambah 3 tes)

**Interfaces:**
- Consumes: `ProviderCatalog::sttStrategy(ProviderCatalog::detect($base))` (Task 1); `$this->client($setting, 'stt')` (token slot STT + timeout 10 dtk, sudah ada).
- Produces: `testStt(AiSetting $setting, string $base): array{0: bool, 1: string}` menangani `output_modality`; private `silentWav(int $seconds = 1, int $sampleRate = 16000): string` mengembalikan byte WAV siap diunggah.

- [ ] **Step 1: Tulis tes yang gagal**

Tambahkan di `SettingsSlotTest`:
```php
public function test_stt_output_modality_requires_model_without_http_call(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/settings', [
        'stt_base_url' => 'https://openrouter.ai/api/v1',
        'stt_api_key' => 'sk-or-test',
    ])->assertOk();

    Http::fake();

    $this->actingAs($user)->postJson('/settings/test')
        ->assertOk()
        ->assertJsonPath('data.stt', false)
        ->assertJsonPath('data.stt_message', 'Pilih model STT dulu.');

    Http::assertNothingSent();
}

public function test_stt_output_modality_pings_transcription_endpoint(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/settings', [
        'stt_base_url' => 'https://openrouter.ai/api/v1',
        'stt_api_key' => 'sk-or-test',
        'stt_model' => 'openai/whisper-large-v3-turbo',
    ])->assertOk();

    Http::fake(['*' => Http::response(['text' => ''])]);

    $this->actingAs($user)->postJson('/settings/test')
        ->assertOk()
        ->assertJsonPath('data.stt', true)
        ->assertJsonPath('data.stt_message', 'STT OK.');

    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
        && $r->url() === 'https://openrouter.ai/api/v1/audio/transcriptions'
        && $r->hasHeader('Authorization', 'Bearer sk-or-test')
        && str_contains(json_encode($r->data()), 'openai/whisper-large-v3-turbo'));
}

public function test_stt_output_modality_reports_http_status_and_connection_error(): void
{
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/settings', [
        'stt_base_url' => 'https://openrouter.ai/api/v1',
        'stt_api_key' => 'sk-or-salah',
        'stt_model' => 'openai/whisper-1',
    ])->assertOk();

    Http::fake(['*' => Http::response(['error' => 'Unauthorized'], 401)]);

    $this->actingAs($user)->postJson('/settings/test')
        ->assertOk()
        ->assertJsonPath('data.stt', false)
        ->assertJsonPath('data.stt_message', 'STT gagal (HTTP 401).');

    Http::fake(fn () => throw new ConnectionException('cURL error 7: Connection refused'));

    $this->actingAs($user)->postJson('/settings/test')
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Koneksi ke OpenRouter gagal — periksa Base URL & API Key.');
}
```

- [ ] **Step 2: Jalankan untuk memastikan gagal**

Run: `php artisan test tests/Feature/Settings/SettingsSlotTest.php --filter=output_modality`
Expected: FAIL — pesan `STT gagal (HTTP 404).` (jalur lama `GET /models/stt`) untuk ketiga tes.

- [ ] **Step 3: Implementasi**

Sisipkan di awal `testStt()` **sebelum** blok `static`/`/models/stt`:
```php
if (ProviderCatalog::sttStrategy(ProviderCatalog::detect($base)) === 'output_modality') {
    $model = trim((string) ($setting->stt_model ?? ''));

    if ($model === '') {
        return [false, 'Pilih model STT dulu.'];
    }

    $response = $this->client($setting, 'stt')->asMultipart()->post("{$base}/audio/transcriptions", [
        ['name' => 'model', 'contents' => $model],
        ['name' => 'response_format', 'contents' => 'json'],
        ['name' => 'file', 'contents' => $this->silentWav(), 'filename' => 'silence.wav'],
    ]);

    return $response->successful()
        ? [true, 'STT OK.']
        : [false, "STT gagal (HTTP {$response->status()})."];
}
```
Helper WAV (header RIFF mono 16-bit + sampel nol; header ini tidak ditentukan oleh tes sehingga diberikan utuh):
```php
private function silentWav(int $seconds = 1, int $sampleRate = 16000): string
{
    $samples = str_repeat("\x00\x00", $sampleRate * $seconds);
    $dataSize = strlen($samples);

    return 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '
        .pack('V', 16).pack('v', 1).pack('v', 1)
        .pack('V', $sampleRate).pack('V', $sampleRate * 2)
        .pack('v', 2).pack('v', 16)
        .'data'.pack('V', $dataSize).$samples;
}
```

- [ ] **Step 4: Jalankan sampai hijau**

Run: `php artisan test tests/Feature/Settings/SettingsSlotTest.php`
Expected: PASS — termasuk tes lama `test_connection_checks_each_slot_against_its_own_base` (kustom/probe tetap `GET /models/stt`). Lalu `php artisan test` → PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty
git add app/Http/Controllers/SettingsController.php tests/Feature/Settings/SettingsSlotTest.php
git commit -m "feat: periksa ulang slot stt openrouter dengan ping transkripsi mini"
```

---

### Task 4: Verifikasi akhir & E2E

**Files:**
- Tidak ada perubahan kode.

**Interfaces:**
- Consumes: seluruh task sebelumnya.
- Produces: bukti suite hijau + bukti E2E pada aplikasi dev.

- [ ] **Step 1: Verifikasi otomatis**

Run: `php artisan test`
Expected: PASS, jumlah tes ≥ 154 + 6 tes baru, 0 failure.

- [ ] **Step 2: Style & JS tidak berubah**

Run: `vendor/bin/pint --dirty --test` → PASS (tidak ada file berubah).
Run: `node --check public/js/mom.js` → tidak ada error (memastikan tidak ada perubahan JS yang perlu).

- [ ] **Step 3: E2E manual di aplikasi dev** (user mengisi key sendiri di Pengaturan AI; jangan tulis key ke chat/log)

1. Aktifkan provider STT = OpenRouter, base `https://openrouter.ai/api/v1`, key `sk-or-…`, lalu buka daftar model → terisi model transkripsi, tanpa peringatan amber.
2. Pilih `openai/whisper-large-v3-turbo` → Simpan → Periksa Ulang → `Chat OK. STT OK.`
3. Klik Periksa Ulang 2× → hasil konsisten.
4. Upload audio kecil → Transkrip File Audio → transkrip muncul (bukan pesan error).
5. Buat MoM dari transkrip → selesai.

- [ ] **Step 4: Laporkan hasil**

Catat: jumlah tes, hasil periksa ulang, ada/tidak error transkripsi. Untuk menaikkan ke live `mom.patasindo.com`, tunggu persetujuan user dulu (deploy = unggah `ProviderCatalog.php` + `SettingsController.php`, lalu `php artisan optimize:clear`).
