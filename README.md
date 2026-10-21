# MoM — Notulen Rapat Otomatis

Aplikasi Laravel untuk mengubah rekaman atau jalannya rapat menjadi notulen (Minutes of Meeting) dalam format Markdown dan PDF. Transcript dapat berasal dari audio yang diunggah, dokumen yang diimpor di browser, atau Web Speech API saat rapat berlangsung. Hasil MoM disusun oleh model AI melalui provider yang dikonfigurasi masing-masing pengguna, lalu disimpan dalam riwayat rapat.

## Fitur

- **Dua jalur transkripsi**: unggah audio (mp3, wav, m4a, webm, ogg, flac) atau rekam langsung lewat Web Speech API di browser.
- **Audio besar**: file di atas 24 MiB dipotong menjadi segmen 600 detik oleh FFmpeg, lalu tiap segmen diproses sebagai unit kerja terpisah dengan klaim atomik. Transkripsi yang sudah berhasil tidak diulang saat retry, dan transcript digabung satu kali oleh finalizer. Jika sebagian segmen gagal, tombol "Coba Lagi Transkripsi" mengulang hanya segmen yang gagal (maksimum 3 percobaan per segmen).
- **MoM terstruktur**: prompt menghasilkan 17 bagian (executive summary, keputusan, action plan, analisa masalah, risiko, open issues, prioritas, follow-up, dan lainnya).
- **Ringkasan cepat**: ringkasan tiga bagian tanpa pipeline penuh.
- **Riwayat rapat**: lihat, edit, unduh Markdown/PDF/Word, dan hapus meeting sesuai hak akses (owner atau admin).
- **Audio & transkrip**: audio sumber dikonversi ke MP3 64 kbps mono 16 kHz; berkas sumber dihapus otomatis setelah konversi berhasil. MP3 dipertahankan untuk playback hingga **90 hari**, lalu dibersihkan oleh scheduler. Transkrip dari provider yang mendukung timestamp disimpan per segmen beserta waktunya.
- **Pengaturan per pengguna**: slot Chat dan STT terpisah dengan provider, base URL, model, dan key sendiri. Key disimpan terenkripsi; kolom input hanya menampilkan 20 digit awal sehingga key tidak perlu diinput ulang saat provider diganti.
- **Pencarian model**: saat dropdown model diaktifkan pada modal Pengaturan AI, kolom pencarian muncul untuk menyaring daftar model chat dan STT, lengkap dengan jumlah model yang cocok.
- **API v1**: login token Sanctum, pengelolaan meeting, transkripsi, generasi, status, serta unduhan.
- **Tanpa build frontend**: aset memakai CSS/JS statis di `public/`.

## Stack

| Lapisan | Teknologi |
|---|---|
| Backend | PHP 8.3, Laravel 13 |
| Frontend | Blade, CSS/JS statis di `public/` (tanpa build npm) |
| Database | MySQL/MariaDB untuk produksi; SQLite `:memory:` untuk test |
| Queue | Driver `database`, queue `transcribe` dan `generate` |
| Scheduler | Laravel scheduler (`routes/console.php`) via cron |
| Audio | FFmpeg/FFprobe (konversi MP3 64 kbps mono 16 kHz, segmentasi) |
| API | Laravel Sanctum, prefix `/api/v1` |
| Dokumen | Markdown, PDF (html2pdf/print), Word (PhpWord) |
| Provider AI | OpenRouter, 9Router, OpenCode Zen, Groq, Google Gemini, custom OpenAI-compatible |

## Kebutuhan

- PHP 8.3 atau lebih baru dengan extension umum Laravel (DOM, mbstring, XML, PDO, OpenSSL, tokenizer).
- Composer 2.
- MySQL/MariaDB untuk penggunaan normal (SQLite dapat dipakai untuk eksperimen lokal).
- FFmpeg dan FFprobe di `PATH` (wajib untuk konversi dan segmentasi audio).
- Worker queue dan cron scheduler yang berjalan terpisah dari web server.
- Ruang penyimpanan yang cukup untuk audio sementara + MP3 hasil konversi (minimal beberapa GB untuk rekaman panjang).

## Instalasi

```sh
git clone https://github.com/sizuki73/Mom.git
cd Mom
composer install
cp .env.example .env        # Windows: copy .env.example .env
php artisan key:generate
```

Pastikan direktori berikut dapat ditulis oleh user web/queue:

```sh
chmod -R ug+rwx storage bootstrap/cache
```

Sesuaikan `.env` minimal:

```dotenv
APP_NAME="MoM"
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=mom_app
DB_USERNAME=root
DB_PASSWORD=

FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=7300
```

`FILESYSTEM_DISK` harus tetap `local`: audio diproses FFmpeg dari path fisik di `storage/app/private`. Nilai `DB_QUEUE_RETRY_AFTER` harus lebih besar dari waktu eksekusi job maksimum (job memakai timeout 7200 detik).

Siapkan database:

```sh
php artisan migrate
php artisan migrate --seed    # opsional; membuat akun development
```

Seeder development membuat `admin@local.test` dengan password `password`. Jangan gunakan akun contoh ini di produksi; buat akun melalui pengelolaan admin setelah login.

Jalankan aplikasi:

```sh
php artisan serve
```

Di terminal terpisah, jalankan worker untuk kedua nama queue:

```sh
php artisan queue:work database --queue=transcribe --tries=2 --timeout=7200
php artisan queue:work database --queue=generate --tries=2 --timeout=7200
```

`dev.bat` (Windows) menjalankan server dan satu worker dengan `--queue=transcribe,generate` serta `DB_QUEUE_RETRY_AFTER=7300`. Untuk produksi, jalankan worker terpisah per queue memakai perintah di atas.

Jika worker mati di tengah pemrosesan audio besar, jalankan `php artisan mom:recover-transcriptions` untuk mengembalikan chunk yang menggantung ke antrean dan menyelesaikan run yang transkripsinya sudah lengkap. Artefak chunk dan staging unggahan yang tidak lagi dipakai dibersihkan oleh `php artisan mom:prune-chunk-artifacts`.

## Retensi audio

- Setelah konversi ke MP3 64 kbps berhasil, berkas audio sumber otomatis dihapus dan `audio_source_path` dikosongkan.
- MP3 hasil konversi disimpan untuk playback dan dihapus otomatis setelah **90 hari** oleh `php artisan mom:prune-meeting-audio`.
- Yang dihapus hanya berkas audio; transcript, markdown, dan PDF tetap disimpan. Meeting yang masih diproses tidak disentuh.
- Periksa rencana penghapusan tanpa menghapus apa pun:

```sh
php artisan mom:prune-meeting-audio --dry-run
```

Ketiga perintah pemeliharaan dijalankan otomatis bila cron scheduler aktif:

```cron
* * * * * cd /path/ke/app && php artisan schedule:run >> /dev/null 2>&1
```

Jadwal: recovery setiap 10 menit, prune chunk 03:15, prune audio 03:30. Jadwal lengkap dapat dilihat dengan `php artisan schedule:list`.

## Konfigurasi provider AI

Buka `/settings` setelah login. Isi slot **Chat** dan **STT** secara terpisah:

| Provider | Catatan singkat |
|---|---|
| OpenRouter | Model chat OpenRouter; STT memakai endpoint `/audio/transcriptions` |
| 9Router | Base URL router lokal/kompatibel; discovery lewat `/models/stt` |
| OpenCode Zen | Chat saja; tidak menyediakan STT |
| Groq | Filter model STT berdasarkan nama model |
| Google Gemini | STT memakai model transkripsi Gemini |
| Custom Router | Endpoint OpenAI-compatible; model diambil dengan probe |

Gunakan tombol **Periksa Ulang** untuk menguji koneksi. Untuk OpenRouter, pengujian STT mengirim sampel audio hening satu detik sehingga memerlukan key valid dan dapat menimbulkan biaya sangat kecil.

Key disimpan terenkripsi di database dan tidak pernah ditampilkan kembali secara utuh. Jangan menaruh key di source, log, screenshot, atau dokumen repository.

## Alur pemakaian

1. Login, lalu buka `/mom`.
2. Rekam rapat dengan mikrofon browser, impor dokumen, atau unggah file audio.
3. Untuk audio, jalankan transkripsi dan tunggu progress selesai.
4. Periksa/edit transcript, lalu generate MoM.
5. Lihat hasil, unduh PDF/Markdown/Word, atau bagikan lewat WhatsApp/email. Tombol berbagi membuka aplikasi/draft di browser; aplikasi tidak mengirim pesan otomatis.
6. Riwayat rapat tersedia di `/mom/history`.

## API v1

Semua endpoint menggunakan prefix `/api/v1`. Login:

```sh
curl -X POST https://host/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"..."}'
```

Gunakan token pada header `Authorization: Bearer <token>`. Daftar endpoint lengkap ada di [docs/08_FEATURE_MAP.md](docs/08_FEATURE_MAP.md).

## Pengembangan dan pengujian

```sh
php artisan test                 # suite lengkap (lihat baseline di bawah)
composer test                    # config:clear + artisan test
vendor/bin/pint --dirty          # format PHP
node --check public/js/mom.js    # cek sintaks JS tanpa build
php artisan route:list --except-vendor
```

Testsuite `tests/Concurrency` memverifikasi klaim chunk, finalizer, dan recovery memakai MySQL sungguhan dan dua proses worker nyata. Test itu dilewati pada suite biasa; jalankan bila mengubah kode tersebut:

```sh
set MOE_CONCURRENCY=1 && vendor\bin\phpunit --testsuite=Concurrency
```

Butuh database MySQL lokal yang boleh dibuat/di-hapus (`mom_app_concurrency`) dan ekstensi `proc_open`.

Test memakai SQLite `:memory:` dan `QUEUE_CONNECTION=sync`. Hasil suite bukan bukti perilaku worker, concurrency, atau provider nyata.

Baseline suite saat ini: **337 test, 330 lulus, 7 dilewati, 1.533 assertion** (diperbarui 21 Oktober 2026 setelah retensi audio).

Aturan kerja agen dan kontributor ada di [AGENTS.md](AGENTS.md). Dokumentasi teknis:

| Dokumen | Isi |
|---|---|
| [00 — Konteks Proyek](docs/00_PROJECT_CONTEXT.md) | Tujuan, istilah, dan aktor |
| [01 — Kondisi Aktual](docs/01_CURRENT_STATE.md) | Fitur dan batasan AS-IS |
| [02 — Arsitektur](docs/02_ARCHITECTURE.md) | Alur request, job, dan komponen |
| [03 — Database](docs/03_DATABASE.md) | Schema dan aturan evolusi |
| [04 — Audio & Queue](docs/04_AUDIO_TRANSCRIPTION.md) | Segmentasi, storage, retry, operasi worker |
| [05 — Arsitektur AI](docs/05_AI_ARCHITECTURE.md) | Provider, model, prompt, STT |
| [06 — MoM Intelligence](docs/06_MOM_INTELLIGENCE.md) | Struktur keluaran dan arah intelligence |
| [07 — Keamanan](docs/07_SECURITY.md) | Kontrol akses, secret, retensi |
| [08 — Peta Fitur](docs/08_FEATURE_MAP.md) | Fitur → route → komponen → test |
| [09 — Gap Analysis](docs/09_GAP_ANALYSIS.md) | Selisih kondisi aktual vs target |
| [10 — Arsitektur Target](docs/10_TARGET_ARCHITECTURE.md) | Usulan pipeline resumable (belum diimplementasikan) |
| [11 — Roadmap](docs/11_IMPLEMENTATION_ROADMAP.md) | Urutan delivery dan acceptance criteria |
| [Audit Awal](docs/audits/INITIAL_AUDIT.md) | Baseline test dan hal yang belum diverifikasi |
| [ADR](docs/adr/README.md) | Format dan agenda keputusan arsitektur |

## Batasan yang perlu diketahui

- File kecil ditranskripsi inline; file besar dipecah menjadi chunk dengan retry per chunk (maksimum 3 percobaan). Worker queue tetap perlu dipantau.
- Error provider 429/5xx di-retry terbatas; error 4xx lain langsung menggagalkan meeting.
- Audio MP3 hasil konversi dihapus otomatis setelah 90 hari; playback rekaman lama tidak tersedia, tetapi transcript, markdown, dan PDF tetap ada.
- Web Speech API bergantung pada browser dan izin mikrofon; tidak semua browser mendukung.
- Import PDF tidak melakukan OCR, dan file `.doc` lama tidak didukung.
- Tidak ada pengiriman WhatsApp/email otomatis dari server, pembatalan job dari UI, atau entity action item terpisah.

Detail dan backlog ada di [docs/09_GAP_ANALYSIS.md](docs/09_GAP_ANALYSIS.md).

## Keamanan

- Jangan commit `.env`, `docs/credential.md`, key provider, token, atau dump database.
- Akses meeting dibatasi owner/admin melalui `Meeting::isVisibleTo()`.
- Key AI disimpan dengan encrypted cast dan dimasker pada respons.
- Laporkan masalah keamanan kepada pemilik repository, bukan melalui issue publik berisi data sensitif.
