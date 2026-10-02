# Transcribe Progress Bar Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menambahkan bar progres persentase di bawah tombol "Transkrip File Audio" yang menampilkan fase unggah ( % byte asli ) → antre → transkripsi → 100% selesai.

**Architecture:** Murni frontend (blade + `public/js/mom.js`), tanpa perubahan backend. Upload beralih dari `fetch` ke helper XHR `apiUpload` agar mendapat event `upload.onprogress`; objek kecil `tpBar` menggerakkan bar per fase; interupsi hanya pada jalur `run.mode === 'transcribe'` di `handlePollStatus`/`endRun`.

**Tech Stack:** Laravel 13 blade, vanilla JS (tanpa bundler), XHR upload progress, PHPUnit untuk markup test.

**Spec:** `docs/superpowers/specs/2026-10-02-transcribe-progress-bar-design.md`

## Global Constraints

- `public/css/mom.css` **TIDAK boleh diubah** (harus byte-identik dengan `mom-generator.html`); semua style bar via blok `<style>` `.tp-*` di `index.blade.php`.
- Cakupan: **hanya** mode `transcribe` (tombol Transkrip File Audio); tombol *Buat MoM* / mode `generate` tidak berubah perilaku.
- Angka fase persis: unggah 0→20%, antre 20%, transkripsi crawl 30→95% (cap), selesai 100%, gagal/hentikan → reset & sembunyi.
- Teks/`copy` UI berbahasa Indonesia.
- Proyek tanpa npm/test runner JS → perilaku JS diverifikasi via browser checklist (pola WebWiringTest); test PHPUnit yang ada (82) harus tetap hijau; `vendor\bin\pint --test` bersih.
- Semua teks error tonjolan memakai `setNotice`/`ApiError` yang sudah ada.

## Review Focus

1. **Paritas semantics `apiUpload` dengan `apiFetch`** (401→`/login`, non-2xx→`ApiError`+`setNotice`, body `success:false`→gagal) — implementasi XHR yang salah membuat error upload senyap. Test di Task 2: browser check memicu respons non-JSON/404 dan memastikan notice merah muncul + janji melempar.
2. **Transkrip mode selesai lewat status `draft`+transkrip, bukan `done`** — bila cabang sukses salah di-wire, bar berhenti di 95% dan transkrip tak terisi. Test di Task 3: checklist E2E assert `#transcribePct` = "100%" **dan** kolom `#transkrip` terisi.
3. **Mode `generate` tidak boleh menampilkan bar** — regresi akibat wiring di fungsi bersama. Test di Task 3: checklist — klik *Buat MoM*, `#transcribeProgress` tetap tersembunyi.
4. **Hentikan/gagal di tengah jalan harus mereset bar** (termasuk timer crawl berhenti — tidak boleh jalan terus setelah `endRun`). Test di Task 3: checklist — klik Hentikan saat antre/transkripsi → bar sembunyi, `#transcribePct` tidak berubah lagi setelah 2 detik.
5. **Durasi crawl tak terbatas** — audio sangat panjang membuat bar mentok 95% (by design) dan `POLL_MAX_MS` (10 menit) tetap menghentikan run → `endRun` me-reset. Test di Task 3: konstanta cap 95 diverifikasi via kode (step Task 3) + checklist timeout tidak menampilkan % > 100.

---

### Task 1: Elemen bar + style di blade

**Files:**
- Modify: `resources/views/mom/index.blade.php` (tepat setelah `#transcribeAudioBtn`, baris 95; + blok `<style>` `.tp-*`)
- Test: `tests/Feature/Meeting/MomPageTest.php`

**Interfaces:**
- Produces: elemen `#transcribeProgress` (wrapper, `display:none`), `#transcribeFill` (dalam `.tp-track`), `#transcribePct` (teks persen) — Task 2/3 memakai ID persis ini.

- [ ] **Step 1: Tulis test gagal**

Tambahkan test method ini di `MomPageTest`:

```php
public function test_mom_page_contains_transcribe_progress_bar_under_button(): void
{
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/mom');

    $response->assertOk()
        ->assertSee('id="transcribeProgress"', false)
        ->assertSee('id="transcribeFill"', false)
        ->assertSee('id="transcribePct"', false)
        ->assertSee('class="tp-track"', false);

    $content = (string) $response->getContent();
    $btn = strpos($content, 'id="transcribeAudioBtn"');
    $bar = strpos($content, 'id="transcribeProgress"');

    $this->assertNotFalse($btn, 'Tombol transcribe tidak ditemukan.');
    $this->assertNotFalse($bar, 'Elemen progress bar tidak ditemukan.');
    $this->assertGreaterThan($btn, $bar, 'Bar harus berada setelah tombol Transkrip File Audio.');
}
```

- [ ] **Step 2: Jalankan test — FAIL**

Run: `php artisan test --filter=MomPageTest`
Expected: FAIL — `id="transcribeProgress"` tidak terlihat.

- [ ] **Step 3: Implement blade**

Di `index.blade.php`, persis setelah baris `<button ... id="transcribeAudioBtn" ...>` (baris 95), sisipkan:

```html
<div id="transcribeProgress" class="tp-wrap" style="display:none;">
  <div class="tp-track"><div id="transcribeFill"></div></div>
  <span id="transcribePct">0%</span>
</div>
```

Tambahkan satu blok `<style>` (di akhir blade sebelum `</body>` atau di kepala setelah layout yield — pilih satu, konsisten) berisi minimal:

```css
.tp-wrap { display: flex; align-items: center; gap: 8px; margin-top: 8px; font-size: 12px; color: var(--muted, #666); }
.tp-track { flex: 1; height: 6px; background: rgba(0,0,0,.12); border-radius: 3px; overflow: hidden; }
.tp-track > div { height: 100%; width: 0%; background: var(--green, #2e7d32); transition: width .3s linear; }
.tp-wrap.tp-done > .tp-track > div { background: var(--green, #2e7d32); }
.tp-wrap.tp-error > .tp-track > div { background: var(--red, #c62828); }
```

(Warna pakai token `var(--…)` yang sudah dipakai `mom.css`; nilai fallback wajib ada.)

- [ ] **Step 4: Jalankan test — PASS**

Run: `php artisan test --filter=MomPageTest`
Expected: PASS (semua method, termasuk yang lama).

- [ ] **Step 5: Commit**

```bash
git add resources/views/mom/index.blade.php tests/Feature/Meeting/MomPageTest.php
git commit -m "feat: elemen bar progres transkrip di blade mom"
```

---

### Task 2: Helper `apiUpload` (XHR + progress)

**Files:**
- Modify: `public/js/mom.js` (sisipkan tepat setelah fungsi `apiFetch`, sekitar baris 208)

**Interfaces:**
- Consumes: `CSRF_TOKEN`, `setNotice`, `esc`, `ApiError` (sudah ada di `mom.js`).
- Produces: `apiUpload(url, file, { onProgress, signal }) → Promise<any|null>` — `onProgress(fraction: number)` dipanggil 0..1 selama upload; dikonsumsi Task 3.

- [ ] **Step 1: Tulis checklist verifikasi (gagal dulu)**

Karena JS tanpa runner, "test gagal" = memastikan fungsi belum ada. Buka `/mom` (dev server), di console:

```js
typeof apiUpload   // → diharapkan "undefined" (belum ada)
```

Run: `node --check public/js/mom.js` → Expected: sukses (baseline sintaks bersih sebelum diubah).

- [ ] **Step 2: Implement `apiUpload`**

Signature persis:

```js
async function apiUpload(url, file, options = {}) { ... }
```

Body (algoritma yang tidak boleh diserahkan ke implementator — kontrak paritas):

- Buat `XMLHttpRequest`, set `responseType ''` + header `Accept: application/json` dan `X-CSRF-TOKEN: CSRF_TOKEN`.
- `xhr.upload.addEventListener('progress', e => { if (options.onProgress && e.lengthComputable) options.onProgress(e.loaded / e.total); })`.
- `xhr.upload.onabort` / `xhr.onerror` → reject `ApiError('Tidak dapat terhubung ke server.', 0)` + `setNotice(esc(...), 'error')` (kecuali `AbortError`-setara: jika `signal.aborted` → reject objek dengan `name:'AbortError'`).
- `signal.addEventListener('abort', () => xhr.abort())` bila signal diberikan.
- `onload`: parse JSON bila `Content-Type` mengandung `application/json` (sama seperti `apiFetch`), selain itu `data = null`.
- Status 401 atau `xhr.responseURL` mengandung `/login` → `window.location.href = '/login'`; reject `ApiError('Sesi Anda berakhir.', 401)`.
- Status non-2xx → `setNotice(esc(messageFromPayload(...)), 'error')` lalu reject `ApiError(message, status)` (pakai `messageFromPayload` yang sudah ada).
- `data && data.success === false` → `setNotice` + reject `ApiError(data.message || 'Permintaan gagal.', status)`.
- Selain itu resolve `data`.

- [ ] **Step 3: Verifikasi sintaks + keberadaan**

Run: `node --check public/js/mom.js` → Expected: sukses, tanpa error.
Buka `/mom`, console: `typeof apiUpload` → Expected: `"function"`.

- [ ] **Step 4: Verifikasi semantics error (browser)**

Dengan dev server mati (atau URL salah), dari console panggil:

```js
apiUpload('/mom/transcribe-tidak-ada', new File(['x'], 'a.mp3'), { onProgress: p => console.log(p) })
  .catch(e => console.log('REJECT', e.name, e.status))
```

Expected: `setNotice` merah muncul (teks bahasa Indonesia) dan log `REJECT ApiError <status>`; tidak ada exception tak tertangani.

- [ ] **Step 5: Commit**

```bash
git add public/js/mom.js
git commit -m "feat: apiUpload helper dengan progress upload XHR"
```

---

### Task 3: Mesin `tpBar` + wiring fase (mode transcribe)

**Files:**
- Modify: `public/js/mom.js`
  - objek `tpBar` (letakkan dekat `setRunUi`, sekitar baris 488)
  - handler `transcribeAudioBtn` (baris 715–751): ganti `apiFetch` → `apiUpload`
  - `handlePollStatus` (baris 617–677): cabang khusus mode `transcribe`
  - `endRun` (baris 587–595): status akhir bar

**Interfaces:**
- Consumes: `apiUpload` (Task 2), `#transcribeProgress/#transcribeFill/#transcribePct` (Task 1), `run.mode`, `pollRun`, `handlePollStatus`, `endRun`.
- Produces: `tpBar = { show(), setPct(n), startCrawl(), hide(), reset() }` — `reset()` = hentikan crawl + `setPct(0)` + `hide()`.

- [ ] **Step 1: Checklist verifikasi gagal (baseline)**

Jalankan dev (`php artisan serve` + `php artisan queue:work`), klik *Transkrip File Audio* dengan file audio: saat ini **tidak ada** bar (hanya dot+teks). Catat hasilnya (bukti "gagal" awal).

- [ ] **Step 2: Implement `tpBar` + konstanta**

```js
const TP = { UPLOAD_MAX: 20, QUEUE: 20, CRAWL_START: 30, CRAWL_CAP: 95, DONE: 100,
             CRAWL_INTERVAL_MS: 400 };
const tpBar = { show(), setPct(n /* int 0..100, clamp */, startCrawl() /* idempotent, +1%/400ms, cap 95 */, hide(), reset() /* stop crawl, setPct(0), hide */ };
```

`setPct` menulis `style.width` fill = `n + '%'` dan teks `#transcribePct` = `n + '%'`. Class wrapper: `tp-done` saat 100, `tp-error` tidak dipakai untuk reset (reset = sembunyi).

- [ ] **Step 3: Wiring upload (handler `transcribeAudioBtn`)**

- Setelah guard lolos & sebelum request: `tpBar.reset(); tpBar.show();`
- Ganti `apiFetch('/mom/transcribe', { method:'POST', body: fd, ... })` → `apiUpload('/mom/transcribe', file, { onProgress: f => tpBar.setPct(Math.round(f * TP.UPLOAD_MAX)), signal: controller.signal })` (FormData dibuat di dalam `apiUpload`; field tetap `'audio'`).
- Setelah respons sukses: `tpBar.setPct(TP.QUEUE);` sebelum `startPolling(...)`.
- Cabang `catch` yang sudah ada tetap; tambahkan `tpBar.reset()`.

- [ ] **Step 4: Wiring polling (`handlePollStatus`) — hanya bila `run.mode === 'transcribe'`**

- Cabang `queued` dan `draft`-tanpa-transkrip (baris 621 & 655): `if (run.mode === 'transcribe') tpBar.setPct(TP.QUEUE);`
- Cabang `transcribing` (631): `if (run.mode === 'transcribe') tpBar.startCrawl();`
- JANGAN sentuh cabang `generating`.
- (Sukses/gagal TIDAK di sini — semua finalisasi di `endRun`, Step 5.)

- [ ] **Step 5: Wiring status akhir (`endRun`)**

Di `endRun(run, statusText, dotClass)`, di akhir fungsi:

```js
if (run.mode === 'transcribe') {
  if (dotClass.indexOf('done') !== -1) { tpBar.setPct(TP.DONE); }
  else { tpBar.reset(); }
}
```

`tpBar.setPct(TP.DONE)` menambahkan class `tp-done` (fill hijau) dan crawl sudah berhenti via guard (crawl tidak boleh jalan setelah cap — pastikan `setPct(100)` tidak ditimpa tick crawl: `startCrawl` stop sendiri saat `>= TP.CRAWL_CAP` **dan** `endRun` memanggil `stopCrawl` implisit lewat flag internal `tpBar.done`).

- [ ] **Step 6: Verifikasi sintaks**

Run: `node --check public/js/mom.js` → Expected: sukses.

- [ ] **Step 7: Checklist E2E (browser, mode transcribe)**

Prasyarat: `php artisan serve` (port 8000), `php artisan queue:work`, login, settings AI valid, file audio siap (mis. WAV hasil sintesis).

1. Klik *Transkrip File Audio* → bar **terlihat**, % naik selama unggah (0→20).
2. Setelah unggah → bar diam **20%** ("Menunggu antrean worker…"/"Transkripsi berjalan" di dot).
3. Saat `transcribing` → bar crawl naik (amati ≥2 nilai berbeda, tidak pernah >95 sebelum selesai).
4. Selesai → `#transcribePct` = **"100%"**, class wrapper `tp-done`, **kolom `#transkrip` terisi** (status `draft`+transkrip).
5. Klik *Meeting Baru* → bar tersembunyi lagi.

- [ ] **Step 8: Checklist regresi & error (browser)**

1. Klik *Buat MoM* (mode generate) → `#transcribeProgress` **tidak pernah muncul**.
2. Klik *Transkrip File Audio* lalu **Hentikan** saat antre → bar sembunyi; tunggu 2 detik, `#transcribePct` tidak berubah.
3. `document.getElementById('transcribeFill').style.width` setelah selesai = `"100%"` (tidak ada nilai >100%).

- [ ] **Step 9: Suite + pint**

Run: `php artisan test` → Expected: 83+ test PASS (82 + test Task 1).
Run: `vendor\bin\pint --test` → Expected: bersih.

- [ ] **Step 10: Commit**

```bash
git add public/js/mom.js
git commit -m "feat: bar progres fase untuk transkrip file audio"
```

---

## Catatan deploy (di luar task)

Bila diterapkan ke live: unggah `public/js/mom.js` + `resources/views/mom/index.blade.php`, lalu `php artisan view:cache` di server.
