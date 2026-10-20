# 07 — Keamanan dan Lifecycle Data

Status: referensi kontrol AS-IS dan pekerjaan yang diperlukan • Baseline `2677651`, 20 Oktober 2026.

Dokumen ini merupakan peninjauan source untuk dokumentasi, bukan sertifikasi keamanan atau hasil penetration test. Fakta runtime live dan isi credential tidak diperiksa.

## Aset dan batas kepercayaan

Audio, transcript, output MoM, metadata peserta, key AI, token API, dan backup adalah data sensitif. Data berpindah antara browser, aplikasi, storage/database, dan provider eksternal. Web Speech API dapat memakai layanan browser/vendor; jangan menganggap seluruh audio live diproses offline.

Import dokumen adalah ekstraksi teks di browser. Teks tersebut kemudian dapat disimpan sebagai transcript dan dikirim ke model saat generasi. Sanitasi HTML tidak menghapus risiko informasi sensitif di isi meeting.

## Kontrol yang ditemukan

| Area | Implementasi |
|---|---|
| Login web | Session Laravel, regenerasi session; login menolak akun belum aktif; throttle eksplisit `6,1` |
| Login API | Sanctum personal access token; logout mencabut token yang digunakan |
| Aktivasi | Signed link dan pemeriksaan hash email pada VerifyEmailController |
| Admin | Middleware `admin` pada manajemen pengguna |
| Meeting | Owner atau admin melalui `Meeting::isVisibleTo()`; akses tak berhak umumnya 404 |
| Mutasi/upload | `StoreMeetingRequest::authorize()` memeriksa route meeting sebelum validasi |
| Key AI | Encrypted casts dan hidden fields; respons settings memakai masking |
| Storage | Disk local berakar di `storage/app/private`; unduhan controller memeriksa akses |
| Render browser | Markdown disanitasi DOMPurify; bila sanitizer tidak tersedia, tampilkan teks mentah |
| PDF | CommonMark strip HTML/unsafe links; remote fetching DomPDF dimatikan |

Sumber: [web routes](../routes/web.php), [API routes](../routes/api.php), [bootstrap](../bootstrap/app.php), [Meeting](../app/Models/Meeting.php), [StoreMeetingRequest](../app/Http/Requests/StoreMeetingRequest.php), [AiSetting](../app/Models/AiSetting.php), [mom.js](../public/js/mom.js), [MomPdfGenerator](../app/Services/MomPdfGenerator.php).

Admin dapat mengakses dan mengubah meeting user lain. Itu perilaku sekarang, bukan kebocoran tenant yang telah diuji. Jika tenant organisasi ditambahkan, model akses ini harus ditinjau ulang secara eksplisit.

## Secret dan artefak distribusi

- Simpan key pengguna lewat UI/secret management yang sesuai, bukan source, prompt, log, screenshot, atau Markdown dokumentasi.
- `.env` dan `docs/credential.md` dikecualikan oleh [.gitignore](../.gitignore). Ignore Git tidak otomatis melindungi ZIP, backup, atau salinan folder.
- Paket audit/distribusi sebaiknya memakai daftar file yang diizinkan: source, migration, konfigurasi contoh yang disanitasi, test, dan dokumentasi publik. Kecualikan credential, runtime uploads, database dump, session/cache, log, serta file temporary yang berisi key.
- Dokumen induk melaporkan `.env` masuk ZIP audit sebelumnya. Perlakukan ini sebagai temuan historis; isi ZIP dan status pencabutan credential belum diperiksa ulang. Jika secret aktif pernah dibagikan di luar pihak yang berhak, pemilik perlu melakukan rotasi.
- Cadangkan database dan `APP_KEY` secara terpisah dan aman. Jangan menjalankan `key:generate` untuk mengganti key environment existing tanpa rencana migrasi ciphertext.

## Data dan penghapusan

Audio asli dihapus setelah transcript tersimpan, sedangkan segment sementara dibersihkan pada `finally`. `MomController::destroy()` menghapus path audio/PDF yang direferensikan meeting. Penghapusan user melalui controller admin menghapus baris dengan cascade tanpa cleanup file yang setara.

Belum ada kebijakan retensi tersimpan, scheduler cleanup, inventory orphan, atau jaminan penghapusan dari backup/provider. Rancangan playback timestamp memerlukan keputusan retensi baru; jangan mempertahankan audio tanpa kebijakan yang disepakati.

## Hal yang perlu ditindaklanjuti

Temuan berikut berasal dari struktur kode, bukan eksploitasi yang telah dibuktikan:

1. **Base URL yang dikendalikan user.** `SettingsRequest` memvalidasi panjang/tipe string, bukan allowlist jaringan. Server kemudian mengirim HTTP ke URL itu. Evaluasi skema, egress, redirect, DNS/private network, serta kebutuhan sah router lokal sebelum menerapkan kontrol SSRF. Jangan melarang semua alamat internal tanpa mempertimbangkan 9Router.
2. **Trust proxy luas.** `trustProxies(at: '*')` memerlukan deployment yang benar-benar berada di belakang proxy terpercaya dan akses origin yang sesuai. Jangan menganggap header forwarded selalu berasal dari sumber tepercaya.
3. **Rate limit API login.** Route API login tidak memiliki throttle eksplisit yang sama dengan web; kebijakan gateway/runtime belum diverifikasi.
4. **Penghapusan file vs cascade.** Tentukan cleanup berbasis ownership dan retensi, termasuk user deletion, regenerate PDF, dan hard-killed jobs.
5. **Sanitasi error/observability.** Jangan menyimpan raw provider body atau isi transcript ke log secara default. Evaluasi pesan exception sebelum memperluas logging.
6. **Default akun seeder.** AdminUserSeeder ditujukan untuk local development; credential contoh tidak layak digunakan sebagai bootstrap produksi.

Prioritas dan scope tindak lanjut berada di [Gap Analysis](09_GAP_ANALYSIS.md). Perubahan perilaku keamanan harus memiliki test dan review kompatibilitas.

## Aturan untuk fitur intelligence berikutnya

- Jalankan authorization sebelum retrieval, bukan hanya setelah hasil AI tersedia.
- Treat transcript dan teks import sebagai data tidak tepercaya, termasuk instruksi yang tertanam di dalamnya.
- Citation tidak boleh menunjuk meeting di luar hak akses pembaca.
- Provider metadata/run log cukup menyimpan ID, status, durasi, kategori error, dan usage yang tersedia; secret dan isi rapat bukan telemetry default.
- Review manusia dan audit trail untuk keputusan resmi harus ditentukan produk; keluaran AI bukan approval.

## Verifikasi yang relevan

Tes existing: [LoginTest](../tests/Feature/Auth/LoginTest.php), [AccountActivationTest](../tests/Feature/Auth/AccountActivationTest.php), [UserManagementTest](../tests/Feature/Admin/UserManagementTest.php), [ApiAuthTest](../tests/Feature/Api/ApiAuthTest.php), [ApiMeetingTest](../tests/Feature/Api/ApiMeetingTest.php), [MeetingCrudTest](../tests/Feature/Meeting/MeetingCrudTest.php), [TrustProxyTest](../tests/Feature/TrustProxyTest.php).

Tambahkan kasus owner lain, admin, user tidak aktif, token dicabut, URL berbahaya, file invalid, dan akses citation pada task yang menyentuh area itu. Lulusnya suite existing bukan bukti semua threat model tersebut sudah tercakup.
