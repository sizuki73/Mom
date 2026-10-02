# Desain: Bar Progres Persentase — Transkrip File Audio

**Tanggal:** 2026-10-02
**Status:** Disetujui (brainstorming)
**Cakupan:** Web only — tombol "Transkrip File Audio" di `/mom`.

## Konteks

Saat ini klik *Transkrip File Audio* hanya menampilkan dot + teks status
(`.doc-status`: "Mengunggah audio…" → "Menunggu antrean worker…" → "Transkripsi
berjalan" → selesai). Tidak ada indikator persentase. Proses STT 9Router adalah
satu panggilan blocking di dalam job queue — server tidak mengirim persentase
asli untuk fase transkripsi.

## Keputusan (dari Q&A)

1. **Bar berbasis fase dengan angka nyata** — bukan timer halus murni:
   unggah = % byte asli (XHR), antre = tetap, transkripsi = crawl terbatas,
   selesai = 100%.
2. **Hanya tombol Transkrip File Audio** — tombol *Buat MoM* tetap dot+teks.
3. **Posisi bar: di bawah tombol Transkrip File Audio** (panel kiri), bukan di
   baris status global.

## Desain

### 1. UI — `resources/views/mom/index.blade.php`

Elemen baru tepat di bawah `#transcribeAudioBtn`, awalnya `display:none`:

```html
<div id="transcribeProgress" style="display:none;">
  <div class="tp-track"><div id="transcribeFill"></div></div>
  <span id="transcribePct">0%</span>
</div>
```

- Styling via blok `<style>` kecil ber-class `.tp-*` di blade yang sama.
- **`public/css/mom.css` TIDAK diubah** (harus tetap byte-identik dengan
  `mom-generator.html`).
- Warna mengikuti token warna yang sudah ada (hijau = selesai, merah = gagal).

### 2. Upload % nyata — `public/js/mom.js`

Helper baru:

```js
apiUpload(url, file, { onProgress, signal }) → Promise<JSON>
```

- Berbasis **XHR** (fetch tidak punya event `upload.onprogress`).
- Header `Accept: application/json` + `X-CSRF-TOKEN` (sama seperti `apiFetch`).
- Semantics error identik `apiFetch`: 401/redirect `/login` → pindah halaman;
  non-2xx → `ApiError` + `setNotice`; respons JSON `success:false` → gagal.
- Handler `transcribeAudioBtn` beralih dari `apiFetch` ke `apiUpload`;
  `onProgress` menggerakkan bar **0→20%** = `20 * loaded/total` (clamp).

### 3. Mesin fase — `public/js/mom.js`

Objek kecil `tpBar` dengan API: `show()`, `setPct(n)`, `startCrawl()`
(idempoten, +1%/400 ms, cap 95), `hide()`, `reset()` (stop crawl + sembunyi).

| Fase | Sumber | Bar |
|---|---|---|
| Unggah | XHR `onProgress` | 0→20% (nyata) |
| Antre — status `queued`, atau `draft` tanpa transkrip | polling `/mom/{id}/status` | diam di 20% |
| Transkripsi — status `transcribing` | timer ±400 ms | crawl halus 30→95% (cap 95) |
| Selesai — mode transcribe: `draft`+transkrip, atau `done` | polling | 100%, warna hijau |
| Gagal / Hentikan | `endRun` dengan dot non-done | reset lalu sembunyikan |

Titik interupsi (hanya bila `run.mode === 'transcribe'`):

- `transcribeAudioBtn` handler: `show()` + upload progress → `setPct`.
- `handlePollStatus`: cabang `queued`/`draft`-tanpa-transkrip → 20%,
  cabang `transcribing` → mulai crawl, cabang sukses → 100%.
- `endRun`: dot `done` → kunci 100%; selain itu → `reset()` + `hide()`.

Alur antre-ke-transkripsi melompat 20→30 (satu langkah poll) — diterima sebagai
kompatibilitas antar fase.

### 4. Error handling

- Tombol **Hentikan** (`stopBtn`) → `endRun` non-done → bar reset & sembunyi
  (teks status sudah mengkomunikasikan "Dihentikan").
- Upload gagal / jaringan putus → `apiUpload` melempar → handler yang sama
  seperti sekarang (status dot merah) + bar di-reset.
- Poll gagal ≥5× → perilaku `endRun` yang sudah ada → bar ikut reset.
- Timeout `POLL_MAX_MS` → sama.

## Testing / Verifikasi

- **Tanpa perubahan backend** → tidak ada test PHPUnit baru; suite (82 test)
  wajib tetap hijau; `vendor\bin\pint --test` bersih.
- JS tanpa test runner (proyek tanpa npm) → verifikasi manual/Playwright
  (`webapp-testing`) di dev (`php artisan serve` + `queue:work`):
  1. Klik Transkrip File Audio dengan file → bar tampil, % naik saat unggah,
     diam 20% saat antre, crawl saat transkripsi, 100% hijau, transkrip terisi.
  2. Gagal (matikan worker / key kosong) → bar reset, teks error muncul.
  3. Hentikan di tengah → bar hilang, teks "Dihentikan".
  4. Tombol Buat MoM → TIDAK ada bar (dot+teks saja).

## Di luar cakupan

- Tombol *Buat MoM* / mode `generate` (tidak diubah).
- % reload-tahan / dari server (kolom `progress_percent`) — opsional backlog,
  pendekatan B pada diskusi.
- API `/api/v1` & Flutter — tidak terpengaruh.

## Deploy (bila disetujui diterapkan ke live)

Unggah `public/js/mom.js` + view, jalankan `php artisan view:cache` di server.
