# MoM — Dokumen Pengembangan Produk dan Teknis

**Status:** Draft baseline pengembangan  
**Tanggal:** 20 Oktober 2026  
**Jenis dokumen:** Dokumen induk pengembangan (agent-agnostic)  
**Sistem:** Aplikasi Minutes of Meeting (MoM) berbasis Laravel

---

## 1. Tujuan Dokumen

Dokumen ini menjadi acuan bersama untuk pengembangan aplikasi MoM yang sudah ada. Dokumen ditujukan untuk developer manusia maupun coding agent seperti Hermes, OpenCode, CommandCode, Freebuff, Codex, dan agent lain.

Dokumen ini bukan instruksi untuk membangun ulang aplikasi dari nol. Pengembangan harus berangkat dari kondisi aktual source code, database, route, test, dan konfigurasi yang ada.

Tujuan pengembangan:

1. Memperkuat pemrosesan audio, terutama meeting berdurasi panjang.
2. Membuat proses transkripsi dapat dilanjutkan setelah gagal atau restart.
3. Meningkatkan kualitas, keterlacakan, dan struktur hasil transkripsi.
4. Memecah analisis AI menjadi tahapan yang dapat diuji dan diulang.
5. Mengembangkan MoM menjadi platform Meeting Intelligence secara bertahap.
6. Mempertahankan fitur yang sudah berfungsi dan kompatibilitas API.
7. Menyediakan konteks bersama untuk seluruh developer dan coding agent.

## 2. Prinsip Utama

- **Existing application first:** pahami implementasi saat ini sebelum mengubahnya.
- **No unnecessary rewrite:** jangan mengganti framework, frontend, provider, atau subsistem yang sudah bekerja tanpa alasan teknis yang terukur.
- **Incremental delivery:** setiap perubahan harus kecil, dapat diuji, dan idealnya mudah di-rollback.
- **Backward compatibility:** pertahankan alur meeting, output, route, dan API yang sudah digunakan kecuali perubahan disetujui secara eksplisit.
- **Source of truth:** jika dokumentasi berbeda dari implementasi, source code dan schema/migration yang berjalan menjadi bukti kondisi AS-IS. Catat perbedaan; jangan diam-diam menganggap dokumentasi lama masih benar.
- **Provider-neutral:** fitur AI tidak boleh terikat secara tidak perlu pada satu provider/model.
- **Resumable processing:** pekerjaan panjang harus memiliki status, checkpoint, retry, dan recovery yang jelas.
- **Data traceability:** keputusan, action item, risiko, dan ringkasan harus dapat ditelusuri ke sumber jika memungkinkan.
- **Security by default:** audio, transcript, credential, dan hasil meeting adalah data sensitif.
- **Agent-agnostic:** `AGENTS.md` dan dokumen di `docs/` menjadi sumber konteks bersama, bukan dokumentasi khusus satu agent.
- **No unsupported claims:** jangan mengklaim test lulus bila test belum benar-benar dijalankan di environment yang sesuai.

## 3. Ringkasan Kondisi AS-IS

Berdasarkan audit source ZIP yang tersedia, aplikasi memiliki fondasi berikut:

- Laravel 13.x dan PHP `^8.3`.
- MariaDB/MySQL sebagai database aplikasi; konfigurasi PHPUnit menggunakan SQLite in-memory.
- Laravel Database Queue.
- FFmpeg dan FFprobe untuk pemrosesan audio.
- Frontend berbasis Blade/JavaScript, termasuk `public/js/mom.js`.
- DomPDF untuk PDF.
- Sanctum untuk API authentication.
- Abstraksi provider AI melalui komponen seperti `NineRouterClient` dan katalog provider.
- Provider yang ditemukan mencakup OpenRouter, 9Router, OpenCode Zen, Groq, Google Gemini, dan Custom Router.
- Entitas utama meliputi `users`, `ai_settings`, dan `meetings`, serta tabel queue/cache/session Laravel.
- Fitur yang telah ada mencakup meeting CRUD, upload/recording audio, transkripsi, generasi MoM, status/progress polling, PDF/Markdown, ringkasan WhatsApp/email, pengaturan provider, serta import dokumen.

Ringkasan ini adalah baseline audit, bukan pengganti pemeriksaan source saat mengerjakan task. Sebelum implementasi, periksa ulang file terkait pada branch yang sedang digunakan.

### 3.1 Alur audio saat ini

Secara umum:

1. Pengguna membuat meeting dan mengunggah audio.
2. `TranscribeMeetingAudio` memanggil `AudioTranscriber`.
3. Audio berukuran besar disegmentasi oleh `AudioSegmenter` menggunakan FFmpeg.
4. Segment berukuran sekitar 10 menit diproses secara serial melalui STT.
5. Hasil segmen digabung menjadi satu transcript.
6. Transcript disimpan pada record meeting.
7. `GenerateMeetingMinutes` menggunakan `PromptBuilder` untuk mengirim transcript ke LLM dan membuat MoM.

`AudioTranscriber` menggunakan ambang inline sekitar 24 MiB. Detail aktual harus dikonfirmasi pada source sebelum mengubah konfigurasi.

### 3.2 Keterbatasan yang ditemukan

| ID | Temuan | Dampak | Prioritas |
|---|---|---|---|
| ASIS-01 | Tidak ada entity persistent untuk audio chunk | Tidak ada checkpoint/retry per chunk | P0 |
| ASIS-02 | Banyak panggilan STT serial dalam satu Job | Satu kegagalan dapat mengulang pekerjaan sebelumnya | P0 |
| ASIS-03 | Transcript utama tersimpan sebagai satu teks besar | Sulit menautkan kalimat ke timestamp/speaker | P0/P1 |
| ASIS-04 | Seluruh transcript dikirim ke satu proses generasi MoM | Risiko context limit, latency, biaya, dan kegagalan total | P1 |
| ASIS-05 | Konfigurasi `dev.bat` memakai worker timeout 1800 detik sementara Job memiliki timeout 7200 detik | Worker dapat menghentikan pekerjaan lebih awal | P0 |
| ASIS-06 | Chunk belum menggunakan overlap terkelola | Kalimat pada batas segmen dapat terpotong | P1 |
| ASIS-07 | Belum ada penyimpanan speaker/timestamp terstruktur | Fitur audio navigation dan diarization terbatas | P1 |
| ASIS-08 | Decision/action/risk/topic belum menjadi domain entity terpisah | Sulit melakukan tracking dan pencarian lintas meeting | P1/P2 |
| ASIS-09 | Status meeting belum merepresentasikan seluruh tahap pipeline | Observability dan recovery terbatas | P1 |
| ASIS-10 | Dokumentasi lama tidak seluruhnya sesuai source saat ini | Risiko agent mengambil keputusan berdasarkan asumsi usang | P1 |
| ASIS-11 | Test suite belum berhasil dieksekusi di environment audit | Status kualitas runtime belum terverifikasi | P0 untuk kesiapan CI |
| ASIS-12 | ZIP audit memuat `.env` | Risiko credential jika berisi secret aktif dan tersebar | P0 security hygiene |

**Catatan pengujian:** audit menemukan 80 file PHP lolos `php -l` dan smoke test segmentasi FFmpeg berhasil. PHPUnit tidak dapat dijalankan karena extension PHP seperti DOM, mbstring, XMLWriter, PDO SQLite, dan PDO MySQL tidak tersedia di environment audit. Catatan historical `.phpunit.result.cache` bukan bukti hasil test terkini.

## 4. Sasaran Produk

Arah produk yang disarankan adalah **AI Meeting Intelligence & Organizational Memory**. MoM tetap menjadi output utama, tetapi sistem secara bertahap juga membantu organisasi menemukan keputusan, action item, risiko, isu terbuka, dan konteks dari meeting terdahulu.

Sasaran kapabilitas jangka panjang:

1. Audio upload dan processing yang tangguh.
2. Transcript yang memiliki timestamp dan, bila didukung, speaker.
3. Executive summary dan ringkasan per topik.
4. Ekstraksi keputusan, action item, PIC, tenggat, risiko, dan open question.
5. Penelusuran hasil AI kembali ke bagian transcript/audio.
6. Template MoM yang dapat dikonfigurasi.
7. Pencarian dan tanya-jawab terhadap satu meeting.
8. Pencarian dan tanya-jawab lintas meeting.
9. Pelacakan tindak lanjut dari meeting ke meeting.
10. Approval workflow dan audit trail.
11. Integrasi eksternal setelah fondasi utama stabil.

Sasaran di atas adalah arah produk, bukan pernyataan bahwa semua fitur sudah tersedia.

## 5. Target Architecture — Konsep

Arsitektur target berikut adalah arah desain untuk divalidasi, bukan implementasi yang sudah ada.

```text
Meeting
  |
  v
Audio Upload & Validation
  |
  v
Audio Analysis / Metadata
  |
  v
Persistent Chunk Manifest
  |
  +--> TranscribeChunkJob 1
  +--> TranscribeChunkJob 2
  +--> TranscribeChunkJob N
           |
           v
  Per-chunk transcript, status, retries
           |
           v
  Ordered Merge + Boundary Deduplication
           |
           v
  Structured Transcript Segments
           |
           v
  Chunk/Topic Intelligence Extraction
           |
           v
  Consolidation / Final MoM
           |
           v
  Decisions + Action Items + Risks + Topics
           |
           v
  Search / Meeting Memory / Cross-meeting features
```

### 5.1 Prinsip pipeline

- Setiap chunk merupakan unit kerja yang dapat dilacak.
- Setiap chunk memiliki status dan jumlah retry sendiri.
- Hasil chunk yang sukses disimpan sebelum chunk sementara dibersihkan.
- Retry tidak boleh memaksa pengulangan chunk yang sudah selesai.
- Merge harus mengikuti urutan waktu dan menangani overlap.
- Tahap LLM harus memiliki batas ukuran input dan strategi untuk transcript panjang.
- Setiap tahap harus idempotent atau memiliki mekanisme mencegah duplikasi.
- Proses harus dapat dipulihkan setelah worker mati atau server restart.
- Penghapusan audio harus mengikuti kebijakan retensi yang eksplisit.

### 5.2 State pipeline

Status berikut adalah kandidat desain; finalisasi setelah meninjau status dan frontend saat ini:

- `uploaded`
- `analyzing_audio`
- `chunking`
- `transcribing`
- `transcription_partial`
- `transcription_completed`
- `analyzing`
- `generating_mom`
- `rendering`
- `completed`
- `failed`
- `cancelled`

Status meeting tidak boleh menggantikan status detail setiap chunk atau tahap AI. Perubahan state harus tervalidasi dan tercatat.

## 6. Rancangan Domain dan Database

Jangan membuat seluruh tabel di bawah sekaligus. Gunakan desain domain bertahap, berdasarkan kebutuhan fitur yang sedang dikerjakan.

### 6.1 Kandidat entity

| Entity | Tanggung jawab |
|---|---|
| `meetings` | Metadata meeting dan status tingkat tinggi |
| `meeting_audio_chunks` | Manifest chunk, status, retry, path, waktu, transcript chunk |
| `transcript_segments` | Segmen teks dengan start/end timestamp, speaker, dan metadata |
| `meeting_speakers` | Identitas speaker dalam satu meeting jika fitur tersedia |
| `meeting_topics` | Topik hasil ekstraksi AI |
| `meeting_decisions` | Keputusan yang diidentifikasi |
| `meeting_action_items` | Tindak lanjut, PIC, due date, status, sumber |
| `meeting_risks` | Risiko dan mitigasi |
| `meeting_questions` | Pertanyaan/isu yang belum terjawab |
| `meeting_ai_runs` | Jejak eksekusi AI, model/provider, status, dan error yang aman dicatat |
| `meeting_artifacts` | Output tambahan bila kebutuhan output berkembang |

### 6.2 Aturan desain

- Pertahankan `meetings.transcript` dan `meetings.markdown` selama masih dipakai oleh fitur existing.
- Gunakan migration Laravel untuk setiap perubahan schema.
- Definisikan foreign key, index, cascade/restrict behavior secara sadar.
- Hindari menyimpan credential atau data sensitif ke log.
- Simpan waktu audio dalam detik atau milidetik dengan satu konvensi konsisten.
- Action item dan keputusan harus menyimpan sumber transcript/timestamp jika tersedia.
- Pertimbangkan indeks untuk `meeting_id`, `status`, `chunk_number`, `start_time`, `due_date`, dan kolom filter yang benar-benar digunakan.
- Jangan menganggap hasil AI selalu valid; gunakan validasi schema dan status review bila diperlukan.
- Tentukan retensi untuk audio asli, chunk sementara, transcript, dan artefak turunan.

## 7. AI dan Provider Abstraction

Pertahankan provider abstraction yang ada. Hindari membuat business logic bergantung langsung pada nama vendor atau format respons tertentu.

### 7.1 Kontrak konseptual

Kapabilitas yang perlu dibedakan:

- Speech-to-text (STT)
- Chat/completion
- Structured output
- Embedding (jika pencarian semantik dipilih)
- Diarization (jika provider mendukung)

Tidak semua provider mendukung semua kapabilitas. Gunakan capability detection/validation daripada menganggap setiap model kompatibel.

### 7.2 Aturan implementasi

- API key tetap encrypted dan tidak pernah ditampilkan di log.
- Timeout, retry, dan error mapping ditentukan per kapabilitas.
- Catat provider/model yang dipakai per run tanpa mencatat secret.
- Tangani rate limit dan transient error dengan backoff terbatas.
- Validasi structured output sebelum disimpan.
- Jangan mengulang request non-idempotent tanpa pertimbangan duplikasi.
- Pisahkan kegagalan provider dari kegagalan validasi atau kegagalan database.
- Pertahankan konfigurasi provider per user jika itu merupakan perilaku existing.

## 8. Roadmap Pengembangan

Urutan ini adalah usulan berdasarkan risiko dan dependency. Detail setiap fase harus disusun menjadi task kecil setelah baseline dikonfirmasi.

### Fase 0 — Engineering Baseline

**Tujuan:** memastikan developer dan semua agent bekerja dari keadaan yang sama.

Pekerjaan:
- [ ] Pastikan branch dan source yang diaudit sama dengan branch pengembangan.
- [ ] Inventarisasi route, controller, service, job, model, migration, dan test yang relevan.
- [ ] Siapkan environment test dengan extension PHP yang diperlukan.
- [ ] Jalankan baseline test dan simpan hasil aktual.
- [ ] Selaraskan timeout worker, Job, dan `retry_after`.
- [ ] Pastikan `.env` dan secret tidak masuk artefak distribusi/commit.
- [ ] Catat discrepancy antara docs dan source.

Kriteria selesai:
- Baseline test dapat dijalankan dan hasilnya terdokumentasi.
- Konfigurasi worker/Job konsisten.
- Tidak ada credential yang tidak sengaja dipublikasikan.
- Source baseline dan branch target jelas.

### Fase 1 — Resumable Audio Processing

**Prioritas tertinggi.**

Pekerjaan:
- [ ] Rancang status pipeline dan status chunk.
- [ ] Tambahkan persistent chunk manifest melalui migration.
- [ ] Pecah pekerjaan menjadi Job per chunk.
- [ ] Simpan transcript dan error setiap chunk secara independen.
- [ ] Retry hanya chunk yang gagal.
- [ ] Buat finalizer yang memeriksa semua chunk.
- [ ] Buat merge transcript berdasarkan urutan dan waktu.
- [ ] Tambahkan idempotency dan recovery untuk job yang terhenti.
- [ ] Tambahkan cleanup berdasarkan status/retensi, bukan hanya `finally`.
- [ ] Tambahkan test untuk failure, retry, resume, dan duplicate dispatch.

Kriteria selesai:
- Kegagalan satu chunk tidak menghapus hasil chunk lain.
- Meeting dapat dilanjutkan setelah worker/server restart.
- Chunk tidak diproses ulang bila sudah selesai kecuali diminta secara eksplisit.
- Status dan progress mencerminkan kondisi nyata.
- Fitur transkripsi yang lama tetap berfungsi.

### Fase 2 — Transcript Structure dan Audio Navigation

Pekerjaan:
- [ ] Definisikan format transcript segment.
- [ ] Simpan timestamp bila provider menghasilkan timestamp; jangan mengarang timestamp.
- [ ] Pertahankan full transcript untuk kompatibilitas.
- [ ] Tambahkan UI untuk membuka posisi audio dari timestamp.
- [ ] Evaluasi diarization berdasarkan kemampuan provider dan kualitas yang terukur.
- [ ] Jika speaker diproses per chunk, desain strategi konsistensi speaker antar chunk.
- [ ] Tambahkan pencarian transcript.

Kriteria selesai:
- Transcript lama masih dapat dibaca.
- Timestamp dapat divalidasi terhadap durasi audio.
- Navigasi timestamp tidak merusak playback.
- Keterbatasan provider ditampilkan secara eksplisit.

### Fase 3 — Scalable MoM Generation

Pekerjaan:
- [ ] Ukur ukuran transcript, token, latency, dan error pada meeting panjang.
- [ ] Pecah analisis menjadi unit topik/chunk.
- [ ] Ekstrak keputusan, action item, risiko, dan open question secara terstruktur.
- [ ] Konsolidasikan hasil tanpa membuang sumber/atribusi.
- [ ] Hasilkan MoM final sesuai format `PromptBuilder` yang sudah ada.
- [ ] Tambahkan schema validation, retry, dan fallback.
- [ ] Uji kualitas dengan kumpulan meeting representatif yang diizinkan.

Kriteria selesai:
- Meeting panjang tidak mengharuskan satu request LLM menerima seluruh transcript mentah.
- Output tetap memenuhi format bisnis yang digunakan saat ini.
- Hasil penting dapat ditelusuri ke transcript jika sumber tersedia.
- Kegagalan satu tahap tidak selalu mengharuskan seluruh proses diulang.

### Fase 4 — Action Items dan Meeting Intelligence

Pekerjaan:
- [ ] Simpan action item sebagai entity.
- [ ] Simpan keputusan, risiko, topik, dan isu terbuka sesuai prioritas.
- [ ] Tambahkan status review dan pengeditan oleh pengguna.
- [ ] Tambahkan pencarian per meeting.
- [ ] Tambahkan template output.
- [ ] Tambahkan Ask This Meeting jika retrieval dan authorization sudah siap.

Kriteria selesai:
- Data hasil AI dapat diedit dan diverifikasi.
- Akses mengikuti ownership/role meeting.
- Setiap item menyimpan asal/sumber jika memungkinkan.
- Hasil AI tidak otomatis dianggap keputusan resmi tanpa proses yang ditetapkan.

### Fase 5 — Cross-meeting Memory dan Integrasi

Pekerjaan potensial:
- [ ] Search lintas meeting dengan kontrol akses.
- [ ] Deteksi action item yang belum selesai.
- [ ] Hubungkan keputusan lama dengan meeting baru.
- [ ] Meeting preparation dari konteks sebelumnya.
- [ ] Dashboard manajemen.
- [ ] Integrasi kalender, project management, chat, atau conferencing setelah kebutuhan diprioritaskan.

Kriteria selesai:
- Retrieval lintas meeting tidak membocorkan data antar pengguna/tenant.
- Sumber informasi ditampilkan dengan jelas.
- Integrasi memiliki retry, audit, dan kontrol akses.
- Fitur tambahan tidak mengganggu alur meeting inti.

## 9. Non-Functional Requirements

### Reliability
- Job panjang harus recoverable.
- Retry dibatasi dan menggunakan backoff.
- Status harus konsisten dengan hasil aktual.
- Kegagalan eksternal harus menghasilkan error yang dapat ditindaklanjuti.
- Cleanup tidak boleh menghapus data yang masih diperlukan untuk recovery.

### Performance
- Ukur waktu processing per menit audio.
- Ukur penggunaan CPU, RAM, disk, dan ukuran chunk.
- Batasi concurrency berdasarkan kapasitas server dan rate limit provider.
- Jangan langsung memaksimalkan parallelism tanpa load test.

### Security
- Semua endpoint meeting harus memeriksa authorization.
- Audio dan transcript dianggap data sensitif.
- Secret dienkripsi dan disembunyikan dari log.
- Validasi file type, size, dan akses file.
- Gunakan storage private atau URL bertanda tangan jika akses eksternal diperlukan.
- Pertimbangkan retensi, penghapusan, dan audit trail.
- Jika multi-tenant ditambahkan, tenant isolation harus diuji secara eksplisit.

### Observability
- Gunakan correlation ID atau identitas run yang aman.
- Catat tahap, durasi, status, retry count, provider/model, dan error yang sudah disanitasi.
- Jangan mencatat API key atau isi meeting sensitif secara default.
- Sediakan cara mengidentifikasi chunk/job yang gagal.

### Compatibility
- Pertahankan route dan API v1 yang digunakan.
- Jika format API berubah, lakukan versioning atau perubahan kompatibel.
- Pertahankan output PDF/Markdown dan alur manual transcript.
- Perubahan schema harus melalui migration yang dapat di-deploy secara bertahap.

## 10. Strategi Testing

Setiap perubahan harus memiliki test yang relevan.

### Unit tests
- Segmentasi audio.
- Perhitungan rentang chunk dan overlap.
- Merge transcript.
- Deduplication boundary.
- Transisi status.
- Provider response mapping.
- Structured output validation.

### Integration tests
- Meeting → chunk manifest.
- Dispatch chunk jobs.
- Simpan hasil per chunk.
- Retry chunk gagal.
- Finalizer setelah semua chunk selesai.
- Generasi MoM dari hasil terstruktur.
- Authorization untuk meeting dan artefak.

### Failure/recovery tests
- STT timeout.
- Provider rate limit.
- Chunk gagal di tengah proses.
- Worker berhenti setelah beberapa chunk sukses.
- Job ter-dispatch dua kali.
- Server restart.
- Storage penuh/tidak tersedia.
- Database sementara tidak tersedia.

### Regression tests
- Meeting manual tanpa audio.
- Meeting dengan audio kecil.
- Meeting dengan audio besar.
- PDF/Markdown export.
- Autosave dan draft.
- Meeting ownership/admin access.
- API v1.
- Provider Chat dan STT yang telah didukung.

Jalankan test dalam environment yang sesuai dengan dependency project. Jika test tidak dapat dijalankan, laporkan kendala dan jangan mengklaim hasil lulus.

## 11. Aturan Kerja untuk Semua Developer dan Agent

Sebelum mengubah kode:

1. Baca dokumen ini dan `AGENTS.md`.
2. Identifikasi route, controller, model, service, Job, migration, frontend, dan test yang terdampak.
3. Baca implementasi dan caller yang relevan.
4. Tuliskan rencana perubahan kecil.
5. Identifikasi risiko kompatibilitas dan cara rollback.
6. Jangan membuat perubahan di luar scope task tanpa persetujuan.

Saat implementasi:

1. Pertahankan pola dan konvensi repository jika masih layak.
2. Hindari duplikasi business logic.
3. Gunakan dependency injection dan abstraction yang sudah ada.
4. Semua perubahan database menggunakan migration.
5. Jangan menghapus fitur atau mengubah kontrak API tanpa persetujuan.
6. Jangan melakukan destructive operation terhadap data.
7. Jangan menampilkan atau menyimpan secret dalam log.
8. Jangan menyatakan fitur selesai hanya karena kode telah ditulis.

Setelah implementasi:

1. Jalankan test yang relevan.
2. Jalankan static/syntax check jika tersedia.
3. Periksa diff dan perubahan yang tidak disengaja.
4. Perbarui dokumentasi yang relevan.
5. Laporkan file yang diubah, test yang benar-benar dijalankan, hasil, risiko, dan pekerjaan tersisa.
6. Jangan commit/push kecuali diminta atau workflow repository secara eksplisit mengizinkannya.

## 12. Definition of Done

Sebuah task dinyatakan selesai jika:

- [ ] Scope dan acceptance criteria terpenuhi.
- [ ] Perubahan sesuai pola arsitektur yang disepakati.
- [ ] Tidak ada regression yang diketahui pada fitur terkait.
- [ ] Test relevan ditambahkan/diubah dan dijalankan jika environment memungkinkan.
- [ ] Migration aman dan terdokumentasi bila ada perubahan schema.
- [ ] Authorization dan penanganan data sensitif diperiksa.
- [ ] Error handling, retry, dan logging sesuai kebutuhan.
- [ ] Dokumentasi diperbarui.
- [ ] Diff ditinjau.
- [ ] Keterbatasan dan test yang tidak dapat dijalankan dilaporkan dengan jujur.

## 13. Risiko dan Keputusan yang Masih Terbuka

Hal-hal ini perlu diputuskan sebelum desain rinci atau implementasi:

1. Apakah chunk audio disimpan di local disk, NAS, MinIO, atau S3?
2. Berapa lama audio asli dan chunk disimpan?
3. Apakah chunk processing akan paralel dan berapa batas concurrency?
4. Apakah overlap default 5–15 detik sesuai karakteristik audio dan provider?
5. Provider STT mana yang menjadi baseline untuk evaluasi kualitas?
6. Apakah timestamp tersedia dari provider saat ini atau perlu alignment tambahan?
7. Apakah diarization masuk fase awal atau fase berikutnya?
8. Bagaimana kebijakan user/admin dan kemungkinan multi-tenant ke depan?
9. Apakah action item memerlukan approval sebelum dianggap resmi?
10. Apakah pencarian lintas meeting menggunakan SQL/full-text, vector search, atau pendekatan hybrid?
11. Apakah fitur lama mengandalkan bentuk persis `meetings.transcript` dan `meetings.markdown`?
12. Environment CI apa yang akan digunakan untuk menjalankan seluruh test?

Jangan membuat keputusan permanen pada poin-poin tersebut tanpa memeriksa kebutuhan, source, dan kapasitas deployment.

## 14. Struktur Dokumentasi yang Disarankan

Dokumentasi sebaiknya disimpan bersama repository dan digunakan oleh semua agent.

```text
AGENTS.md
README.md
docs/
├── 00_PROJECT_CONTEXT.md
├── 01_CURRENT_STATE.md
├── 02_ARCHITECTURE.md
├── 03_DATABASE.md
├── 04_AUDIO_TRANSCRIPTION.md
├── 05_AI_ARCHITECTURE.md
├── 06_MOM_INTELLIGENCE.md
├── 07_SECURITY.md
├── 08_FEATURE_MAP.md
├── 09_GAP_ANALYSIS.md
├── 10_TARGET_ARCHITECTURE.md
├── 11_IMPLEMENTATION_ROADMAP.md
└── audits/
    └── INITIAL_AUDIT.md
```

Dokumen ini dapat menjadi dokumen induk awal. Jika kemudian dipecah menjadi beberapa dokumen, tetapkan pemilik/topik tiap dokumen dan hindari menyalin konten yang sama ke banyak tempat.

## 15. Source of Truth

Jika terjadi perbedaan informasi, gunakan urutan berikut untuk mengetahui keadaan sistem saat ini:

1. Source code pada branch yang sedang digunakan.
2. Database migrations dan schema aktual.
3. Test yang dapat dijalankan dan hasilnya.
4. Konfigurasi runtime/deployment yang aktif.
5. Dokumentasi AS-IS.
6. Dokumen target architecture.
7. Instruksi agent.

Dokumen target architecture menjelaskan keadaan yang diinginkan, bukan keadaan yang sudah diterapkan. Tandai fitur yang belum diimplementasikan dengan jelas.

## 16. Langkah Berikutnya

Urutan kerja yang direkomendasikan:

1. Tetapkan dokumen ini sebagai baseline pengembangan.
2. Buat dokumentasi AS-IS terpisah dengan referensi file aktual.
3. Perbaiki kesiapan environment testing dan validasi konfigurasi worker.
4. Rancang state machine dan skema persistent chunk.
5. Buat ADR (Architecture Decision Record) untuk keputusan yang berdampak besar.
6. Implementasikan fase 1 secara incremental.
7. Setelah fase 1 stabil, lanjutkan transcript structure dan pipeline MoM bertahap.

**Prinsip penutup:** pertahankan apa yang sudah bekerja, perbaiki akar masalah, buat perubahan yang dapat diuji, dan pastikan semua developer maupun agent bekerja dari konteks bersama yang sama.
