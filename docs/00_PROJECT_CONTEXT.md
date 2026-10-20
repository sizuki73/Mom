# 00 — Konteks Proyek MoM

Status: konteks bersama • Baseline dokumentasi: 20 Oktober 2026, source `2677651`.

## Tujuan dan pembaca

MoM (Minutes of Meeting), dengan nama antarmuka **Sekretariat Rapat**, membantu pengguna mengubah transkrip rapat menjadi notulen terstruktur. Input dapat berupa teks manual, transkripsi langsung browser, teks hasil import dokumen, atau audio yang ditranskripsi melalui provider AI.

Dokumen ini ditujukan untuk developer, operator, pemilik produk, dan coding agent. Orientasi pengembangan berasal dari [dokumen induk](../MOM_DOKUMEN_PENGEMBANGAN.md): memperkuat aplikasi yang ada, kemudian mengembangkan meeting intelligence secara bertahap.

## Pengguna dan batas produk

- **User:** mengelola meeting miliknya, mengatur provider AI per akun, membuat dan mengunduh MoM.
- **Admin:** mengelola akun serta dapat mengakses meeting seluruh pengguna. Admin bukan batas tenant yang terisolasi.
- **Operator/developer:** menjalankan server, database, worker, dependency audio, pengujian, dan deployment.
- **Provider eksternal:** memproses audio atau teks sesuai slot STT dan Chat. Pemilihan provider berbeda dari izin akses data di aplikasi.

Output utama sekarang adalah Markdown dan PDF. Keputusan, action plan, dan risiko sudah dapat muncul sebagai bagian Markdown; belum merupakan entity terpisah dengan status, approval, atau pelacakan lintas meeting.

## Cara membaca dokumentasi

| Kebutuhan | Dokumen utama |
|---|---|
| Menyiapkan dan menjalankan aplikasi | [README](../README.md) |
| Memahami aturan kontribusi/agent | [AGENTS](../AGENTS.md) |
| Mengetahui kondisi terverifikasi | [01 — Current State](01_CURRENT_STATE.md), [Initial Audit](audits/INITIAL_AUDIT.md) |
| Menelusuri komponen dan data | [02 — Architecture](02_ARCHITECTURE.md), [03 — Database](03_DATABASE.md) |
| Mengubah pemrosesan audio | [04 — Audio Transcription](04_AUDIO_TRANSCRIPTION.md) |
| Mengubah integrasi provider | [05 — AI Architecture](05_AI_ARCHITECTURE.md) |
| Memahami intelligence dan batasnya | [06 — MoM Intelligence](06_MOM_INTELLIGENCE.md) |
| Menangani akses dan data sensitif | [07 — Security](07_SECURITY.md) |
| Mencari implementasi/test suatu fitur | [08 — Feature Map](08_FEATURE_MAP.md) |
| Memilih pekerjaan berikutnya | [09 — Gap Analysis](09_GAP_ANALYSIS.md), [11 — Roadmap](11_IMPLEMENTATION_ROADMAP.md) |
| Membahas desain masa depan | [10 — Target Architecture](10_TARGET_ARCHITECTURE.md), [ADR](adr/README.md) |

## Kepemilikan topik dan pembaruan

Setiap dokumen memiliki satu tanggung jawab sesuai tabel di atas. Kontributor yang mengubah sebuah subsistem memperbarui dokumen pemilik topiknya dan referensi terkait; maintainer meninjau konsistensinya. Penanggung jawab perorangan belum ditetapkan.

- `01` merangkum baseline; rincian hasil perintah disimpan di audit, bukan disalin ke setiap halaman.
- `03` memiliki fakta schema aktual; entity usulan diletakkan di `10`.
- `04` memiliki detail audio/queue; `05` memiliki kontrak provider.
- `09` memiliki daftar gap; `11` mengurutkan pekerjaannya tanpa menduplikasi semua bukti.
- `docs/superpowers/specs/` dan `docs/superpowers/plans/` adalah riwayat desain/implementasi. Tanggal atau status selesai di sana tidak menggantikan bukti source terbaru.
- Dokumen induk dipertahankan sebagai baseline arah produk. Koreksi terhadap ringkasan auditnya dicatat di `09`, bukan diam-diam mengubah catatan sejarah.

## Konvensi bukti

Gunakan penanda berikut dalam diskusi dan pembaruan dokumen:

- **AS-IS:** ditemukan pada source baseline; sebutkan file atau simbolnya.
- **Terverifikasi lokal:** perintah benar-benar dijalankan; catat environment, tanggal, hasil, dan scope.
- **Usulan / TO-BE:** belum diterapkan; memerlukan desain, pengujian, dan persetujuan yang sesuai.
- **Belum diverifikasi:** tidak diperiksa pada sesi audit, termasuk konfigurasi live dan kemampuan provider aktual.

Untuk mengetahui keadaan sistem, cocokkan source branch aktif, migration/schema, test yang dieksekusi, konfigurasi runtime, lalu dokumentasi. Urutan pembuktian ini tidak memberi izin mengabaikan instruksi kerja atau mengubah production. Konfigurasi live harus diverifikasi terpisah dari default repository.

## Istilah utama

| Istilah | Arti dalam proyek |
|---|---|
| Meeting | Record metadata, transcript, Markdown, path artefak, dan status |
| STT | Speech-to-text melalui provider slot audio |
| Chat | Completion/streaming untuk menyusun MoM atau ringkasan |
| Segment sementara | File hasil FFmpeg dalam satu pemanggilan; belum memiliki record database |
| Persistent chunk | Unit kerja tersimpan dengan checkpoint; masih rancangan |
| Transcript | Teks rapat di `meetings.transcript`; belum berstruktur speaker/timestamp |
| AI run | Jejak satu eksekusi AI yang direncanakan; belum entity aktual |
| Resume | Melanjutkan dari hasil yang tersimpan; jangan disamakan dengan retry seluruh job |

## Prinsip pengembangan

Pertahankan alur yang bekerja, provider abstraction, API v1, `meetings.transcript`, serta `meetings.markdown`. Kerjakan perubahan kecil dengan acceptance criteria dan rollback yang jelas. Fitur yang baru diusulkan tidak boleh ditampilkan sebagai kemampuan yang telah tersedia.
