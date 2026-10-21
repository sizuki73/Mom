# MoM — Panduan Agen

Aplikasi Laravel untuk mengubah rekaman/rapat menjadi notulen (MoM) Markdown/PDF, dengan transcript dari audio atau Web Speech API, riwayat rapat, pengaturan provider AI per pengguna, dan API v1.

Dokumen ini adalah aturan kerja untuk agen di repository ini. Bukti dan detail ada di `docs/`; jangan menyalin ulang seluruh isi dokumen ke sini.

> `CLAUDE.md` memuat instruksi yang sama untuk agen. Bila hanya satu file yang diubah, samakan juga yang lain.

## Urutan membaca

1. `docs/00_PROJECT_CONTEXT.md` — tujuan produk dan istilah.
2. `docs/01_CURRENT_STATE.md` — fitur dan batasan yang benar-benar ada.
3. `docs/02_ARCHITECTURE.md` — alur request/job dan komponen.
4. Dokumen topik sesuai task: `03_DATABASE.md`, `04_AUDIO_TRANSCRIPTION.md`, `05_AI_ARCHITECTURE.md`, `06_MOM_INTELLIGENCE.md`, `07_SECURITY.md`.
5. `docs/08_FEATURE_MAP.md` — fitur → route → komponen → test.
6. `docs/09_GAP_ANALYSIS.md`, `docs/10_TARGET_ARCHITECTURE.md`, `docs/11_IMPLEMENTATION_ROADMAP.md` — **usulan**, bukan perilaku saat ini.
7. `docs/audits/INITIAL_AUDIT.md` — baseline test dan hal yang belum diverifikasi.

Aturan interpretasi: dokumen berlabel AS-IS adalah kondisi source. Dokumen target/roadmap tidak memberi izin implementasi. Jangan mengubah kode berdasarkan asumsi dari dokumen usulan tanpa task yang disetujui.

## Stack dan titik masuk

- PHP `^8.3`, Laravel `^13.17`; dependency di `composer.json`. Jangan menambah library tanpa memeriksa pemakaian yang ada.
- Frontend: Blade + CSS/JS statis di `public/css/mom.css` dan `public/js/mom.js` (vendor browser di `public/js/vendor/`). **Tidak perlu build npm** untuk menjalankan aplikasi.
- Web: `routes/web.php`. API: `routes/api.php` (prefix `/api/v1`, Sanctum).
- Controller utama: `app/Http/Controllers/MomController.php`, `SettingsController.php`; adapter API di `app/Http/Controllers/Api/V1/`.
- Domain: `app/Models/Meeting.php` (owner/admin via `isVisibleTo()`), `app/Models/AiSetting.php` (key terenkripsi).
- Pipeline: `app/Jobs/TranscribeMeetingAudio.php`, `app/Jobs/TranscribeMeetingChunk.php`, `app/Jobs/FinalizeMeetingTranscript.php`, `app/Jobs/GenerateMeetingMinutes.php`, `app/Jobs/Concerns/HandlesMeetingFailures.php`.
- Layanan: `app/Services/{AudioTranscriber,AudioSegmenter,ChunkPlanner,ChunkRetry,MeetingTranscriber,NineRouterClient,ProviderCatalog,BaseUrlValidator,ProviderErrorClassifier,PromptBuilder,MomPdfGenerator}.php`.
- Schema: `database/migrations/`. Storage privat: `storage/app/private` (disk `local`, `FILESYSTEM_DISK=local`).

## Perintah

Jalankan dari root repository.

```sh
php artisan test                 # suite; baseline 330 lulus / 1533 assertions (+7 concurrency, lihat catatan)
composer test                    # config:clear + artisan test
vendor/bin/pint --dirty          # format PHP sebelum commit
node --check public/js/mom.js    # cek sintaks JS; tidak ada build step
php artisan route:list --except-vendor
php artisan serve                # server lokal
php artisan migrate --seed       # database lokal; seeder admin khusus development
php artisan mom:recover-transcriptions   # pulihkan chunk transkripsi yang menggantung
php artisan mom:prune-chunk-artifacts    # bersihkan artefak chunk yang orphan
php artisan mom:prune-meeting-audio      # hapus MP3 hasil konversi yang lebih tua dari 90 hari
php artisan schedule:list              # lihat jadwal recovery, sweep & retensi (butuh cron schedule:run)
```

Worker queue harus dijalankan terpisah untuk kedua nama queue:

```sh
php artisan queue:work database --queue=transcribe --tries=2 --timeout=7200
php artisan queue:work database --queue=generate --tries=2 --timeout=7200
```

Catatan operasi penting:

- `dev.bat` (Windows dev) kini menjalankan worker dengan `--queue=transcribe,generate` dan `DB_QUEUE_RETRY_AFTER=7300`; gunakan perintah worker terpisah pada produksi atau sampai skrip diselaraskan.
- Timeout pada job (7200) didahulukan Laravel atas opsi `--timeout` worker. `retry_after` adalah lease queue; jangan turunkan di bawah waktu eksekusi efektif + margin.
- Error provider transient (429, 5xx) di-retry queue dengan batas 3 percobaan dan backoff 10/30/60 detik; error 4xx (kecuali 429) langsung menggagalkan meeting.
- Test memakai SQLite `:memory:`, `QUEUE_CONNECTION=sync`, dan FFmpeg dapat di-fake. Suite hijau bukan bukti concurrency/worker produksi.
- Testsuite `tests/Concurrency` memakai MySQL sungguhan + dua proses `queue:work`; dilewati kecuali dijalankan dengan `MOE_CONCURRENCY=1`. Jalankan bila mengubah klaim chunk, finalizer, atau recovery.

## Aturan perubahan

- **CSS**: `public/css/mom.css` dibekukan. Untuk penyesuaian UI, gunakan inline style atau kelas yang sudah ada; jangan menambah dependency/build frontend.
- **Bahasa UI**: teks yang dilihat pengguna dalam Bahasa Indonesia; kode/komentar mengikuti gaya sekitar.
- **Database**: migration additive dan deploy-safe. Jangan mengedit migration yang sudah dijalankan. Pertahankan kompatibilitas kolom lama (`meetings.transcript`, `meetings.markdown`, status enum) sampai ada rencana migrasi teruji.
- **Kompatibilitas**: perubahan perilaku harus mempertahankan caller web/API yang ada atau memperbarui keduanya beserta test.
- **Keamanan**: jangan pernah membaca, menyalin, atau meng-commit `.env`, `docs/credential.md`, key provider, token, atau dump database. Key AI disimpan terenkripsi dan dimasker; jangan menambah logging isi transcript/secret. Prefix API key yang dikirim ke klien dibatasi 20 karakter dan hanya bila key lebih panjang dari itu — key utuh tidak boleh pernah keluar di respons.
- **SSRF**: Base URL provider divalidasi (`BaseUrlValidator`) saat disimpan dan saat dipakai. Alamat privat/metadata ditolak; `localhost`/`127.0.0.1` diizinkan untuk router lokal. Jangan menambah jalur HTTP baru yang melewati validasi ini.
- **Akses data**: periksa ownership/admin sebelum operasi meeting. Jangan menambah endpoint yang melewati `Meeting::isVisibleTo()`.
- **Test**: setiap bugfix/fitur menyertakan test yang relevan. Sebutkan test yang tidak dijalankan; jangan mengklaim E2E/queue/keamanan tanpa bukti.
- **Dokumentasi**: perbarui dokumen pemilik topik bila fakta source berubah. Jangan mencampur AS-IS dengan usulan target.

## Git dan deployment

- Commit hanya bila diminta. Format: `feat:`/`fix:`/`docs:`/`test:`/`refactor:` + deskripsi Bahasa Indonesia, mengikuti riwayat repo.
- Sebelum commit: tinjau `git status`, `git diff`, jalankan test relevan dan `vendor/bin/pint --dirty`.
- Jangan force-push, jangan commit credential, jangan deploy/push ke server tanpa persetujuan eksplisit pengguna.
- Prosedur deploy live dan kredensial ada di `docs/credential.md` (gitignored). Jangan menyalin isinya ke dokumen lain atau output.

## Referensi cepat

| Kebutuhan | Lokasi |
|---|---|
| Route web/API | `routes/web.php`, `routes/api.php` |
| Alur audio & retry | `docs/04_AUDIO_TRANSCRIPTION.md` |
| Provider/model/STT | `docs/05_AI_ARCHITECTURE.md`, `app/Services/ProviderCatalog.php` |
| Schema & aturan evolusi | `docs/03_DATABASE.md` |
| Keamanan & retensi | `docs/07_SECURITY.md` |
| Fitur dan test | `docs/08_FEATURE_MAP.md` |
| Keputusan arsitektur | `docs/adr/README.md` |
