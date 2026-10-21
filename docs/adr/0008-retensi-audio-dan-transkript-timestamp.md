# ADR 0008 — Retensi audio asli dan transkript bertimestamp

- Status keputusan: Accepted
- Status implementasi: diterapkan (2026-10-20) - retensi audio, tabel `meeting_transcript_segments`, endpoint audio & segmen, dan pemutar audio di UI. Sorotan segmen yang mengikuti playback belum. Retensi audio tanpa batas digantikan sebagian oleh [ADR 0009](0009-retensi-audio-90-hari.md) (MP3 dihapus setelah 90 hari).
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `ea80b98`
- Penyetuju: pemilik repository (20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0001](0001-storage-dan-retensi-artefak.md), [ADR 0002](0002-identitas-run-chunk-dan-state.md)

## Konteks dan masalah

Fase 1 sudah memberi pipeline transkripsi yang dapat dilanjutkan. Fase 2 memerlukan dua hal yang saling terkait: navigasi audio (pengguna bisa memutar rekaman sambil membaca transkrip) dan transkrip yang dapat ditelusuri (mengetahui bagian mana yang berasal dari waktu berapa).

Keduanya memerlukan dua data yang sekarang tidak ada:

1. **Audio asli.** [ADR 0001](0001-storage-dan-retensi-artefak.md) menetapkan audio asli dihapus setelah transkripsi sukses, demi')<https://example.invalid>'시의. Keputusan itu diambil ketika playback belum menjadi kebutuhan. Sekarang playback adalah kebutuhan produk, jadi audio asli harus dipertahankan.
2. **Timestamp per segmen.** Saat ini transkrip disimpan sebagai satu kolom `meetings.transcript` berisi teks polos. Tidak ada hubungan antara kalimat dan posisi waktunya.

### Kapabilitas provider (terverifikasi 2026-10-20)

OpenRouter — provider yang dipilih untuk Fase 2 — mendukung endpoint `POST /audio/transcriptions` dengan:

| Parameter | Nilai | Arti |
|---|---|---|
| `response_format` | `json` (default) atau `verbose_json` | `verbose_json` menambah `task`, `language`, `duration`, dan **timestamp level segmen** |
| `timestamp_granularities[]` | `segment` atau `word` | Menentukan tingkat detail waktu (butuh `verbose_json`) |
| `diarize` | boolean | Menandai pembicara per kata (`words[].speaker`); hanya sebagian provider |
| `language` | ISO-639-1 | `id` untuk Bahasa Indonesia |
| `file` | binary | Maks 25 MB; lebih besar harus dipecah (sudah ada di Fase 1) |
| `model` | string | `openai/whisper-large-v3`, `openai/whisper-large-v3-turbo`, `openai/whisper-1` tersedia di katalog transkripsi OpenRouter |

Batas penting dari spesifikasi OpenRouter: `verbose_json` dengan timestamp **hanya untuk provider yang kompatibel OpenAI**. Bila provider/model tidak mendukung, respons dapat 400 atau mengembalikan bentuk `json` biasa. Karena itu aplikasi harus memperlakukan timestamp sebagai **opsional**, bukan wajib.

## Scope dan constraint

- Audio asli dipertahankan setelah transkripsi sukses.
- `meetings.transcript` (teks polos) tetap dipertahankan sebagai kompatibilitas lama.
- Tidak menambah dependency.
- Skema transkrip terstruktur harus kompatibel dengan data yang sudah ada (transkrip lama tanpa timestamp).
- Tidak ada perubahan enum `meetings.status`.

## Pilihan yang dipertimbangkan

### Retensi audio

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Pertahankan audio asli selamanya (dipilih) | Playback selalu tersedia; tidak ada re-upload | Storage bertambah; data sensitif lebih lama tersimpan |
| B. Pertahankan dengan masa simpan (mis. 30 hari) | Storage terkendali | Pengguna perlu mengunggah ulang untuk playback lama |
| C. Dual: audio penuh + potongan pendek | Playback tetap tersedia, storage kecil | Kompleks; potongan-potongan tidak sinkron |

### Bentuk transkrip terstruktur

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Tabel `transcript_segments` terpisah (dipilih) | Query per segmen, timestamp per baris, kompatibel dengan data lama | Migration + join saat render |
| B. JSON di kolom `meetings` | Migration kecil | Sulit di-index; update parsial berat |
| C. Chunk yang sudah ada diperluas | Tidak perlu tabel baru | Chunk adalah unit kerja, bukan unit makna; timestamp per chunk kasar |

### Sumber timestamp

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Minta `verbose_json` ke provider (dipilih) | Timestamp asli provider, akurat | Tidak semua model/provider mendukung |
| B. Estimasi lokal dari offset chunk | Selalu tersedia | Kasar; hanya batas chunk |
| C. Gabung keduanya | Paling lengkap | Kompleks; estimasi bisa menyesatkan bila ditampilkan sebagai fakta |

## Keputusan

**Retensi audio.** Audio asli **dipertahankan** setelah transkripsi sukses. Ini amends [ADR 0001](0001-storage-dan-retensi-artefak.md): audio tidak lagi dihapus otomatis.

> **Direvisi 2026-10-21:** retensi tanpa batas digantikan sebagian oleh [ADR 0009](0009-retensi-audio-90-hari.md). Audio sumber tetap dihapus setelah konversi MP3 berhasil; MP3 hasil konversi dihapus otomatis setelah 90 hari.

Konsekuensi dan pengaman:

- Audio disimpan pada lokasi yang sama seperti sekarang: `uploads/meetings/`.
- Audio dihapus hanya pada dua peristiwa eksplisit: pengguna menghapus meeting, atau pengguna meminta penghapusan audio.
- Metadata ukuran dan durasi audio disimpan agar UI dapat menampilkan durasi tanpa decoding berkas.
- Before uninstall dan backup, operator harus ingat bahwa `uploads/` kini berisi data sensitif yang tidak dihapus otomatis. Dokumentasi deployment harus menyebutkannya.
- Chunk artefak (`chunks/{run_id}/`) **tetap** dihapus setelah run terminal - yang diperlukan untuk playback hanyalah audio asli, bukan segmen kerja.

**Bentuk transkrip terstruktur.** Tabel baru `meeting_transcript_segments`:

| Kolom | Isi |
|---|---|
| `id` | PK |
| `meeting_id` | FK ke `meetings`, `cascadeOnDelete` |
| `run_id` | UUID run transkripsi; FK logis ke `meeting_transcription_runs.run_id` |
| `seq` | urutan segmen (1-based) |
| `start_ms` | milidetik dari awal audio, nullable |
| `end_ms` | milidetik dari awal audio, nullable |
| `text` | teks segmen |
| `speaker` | label pembicara, nullable (hanya bila `diarize` didukung) |

Index: `(meeting_id, seq)`. `meetings.transcript` tetap diisi penuh sebagai proyeksi kompatibilitas (gabungan seluruh segmen dengan newline).

**Sumber timestamp.** Aplikasi meminta `response_format=verbose_json` dan `timestamp_granularities[]=segment` pada transkripsi. Bila respons tidak berisi segmen (provider/model tidak mendukung), transkrip disimpan sebagai **satu segmen** tanpa waktu (`start_ms`/`end_ms` null). Tidak ada estimasi lokal yang ditampilkan sebagai fakta — batas chunk bukan timestamp.

**Satuan waktu.** Milidetik sejak awal audio. Konversi dari detik float memakai pembulatan ke bawah. Audio asli adalah sumber kebenaran; waktu relatif terhadap chunk di-offset dengan durasi kumulatif segmen sebelumnya.

**Playback.** Endpoint baru `GET /mom/{meeting}/audio` (dan padanan API) mengembalikan berkas audio asli dengan pemeriksaan `Meeting::isVisibleTo()` yang sama seperti unduhan PDF/Markdown. UI menampilkan pemutar audio di panel dokumen; transkrip dapat menyorot segmen aktif mengikuti posisi playback (Fase 2 lanjutan, bukan syarat ADR ini).

**Migrasi data lama.** Transkrip lama tanpa timestamp **tidak** dimigrasikan menjadi segmen. Meeting lama tetap dapat dibaca; hanya playback dan sorotan segmen yang tidak tersedia.

## Kontrak dan invariant

1. Audio asli dipertahankan setelah transkripsi sukses; tidak ada penghapusan otomatis.
2. Audio hanya dihapus saat meeting dihapus atau atas permintaan eksplisit pengguna.
3. `meetings.transcript` selalu berisi gabungan teks segmen (atau teks polos bila belum ada segmen).
4. Setiap segmen memiliki `seq` unik per meeting, berurutan tanpa bolong.
5. `start_ms`/`end_ms` nullable; `0 <= start_ms <= end_ms` bila keduanya ada.
6. Waktu selalu relatif terhadap awal audio meeting, bukan terhadap chunk.
7. Transkrip tanpa timestamp tetap valid dan tidak boleh dianggap rusak.
8. Endpoint audio wajib memakai pemeriksaan akses yang sama dengan unduhan lain.
9. Segmentasi│voice — sorry. Poin 9: SegmentASI tidak boleh memakai `diarize` sebagai syarat; label pembicara boleh null.
10. Migration bersifat additive; tidak mengubah tabel `meetings`.

## Konsekuensi

- Storage bertambah: satu berkas audio asli per meeting yang pernah ditranskripsi.
- Data sensitif tersimpan lebih lama; harus dicatat dalam prosedur backup dan penghapusan akun.
- UI dapat menawarkan playback; transkrip dapat disorot per segmen.
- Kemampuan timestamp bergantung provider: OpenRouter umumnya mendukung, provider lain belum tentu.

## Rollout, migrasi, dan rollback

- Migration additive `meeting_transcript_segments`; tidak mengubah data lama.
- Perubahan perilaku: audio tidak lagi dihapus setelah transkripsi sukses.
- Rollback kode: transkrip segmen tetap ada di tabel tetapi tidak dipakai; audio yang tertahan tidak otomatis dihapus (penghapusan manual).
- Jalur unduhan audio baru harus memeriksa akses; kegagalan otorisasi mengembalikan 404, bukan 403.

## Verifikasi dan acceptance criteria

- Setelah transkripsi sukses, berkas audio asli masih ada dan `meetings.audio_path` tidak null.
- Menghapus meeting menghapus berkas audio.
- Endpoint audio mengembalikan berkas untuk owner/admin, dan 404 untuk user lain.
- Transkripsi OpenRouter `verbose_json` menghasilkan baris segmen dengan `start_ms`/`end_ms` terisi dan `seq` berurutan.
- Provider yang tidak mendukung `verbose_json` tetap menghasilkan transkrip dengan satu segmen tanpa waktu, dan `meetings.transcript` tetap terisi.
- `meetings.transcript` sama dengan gabungan `text` segmen yang dipisah newline.
- Transkrip lama tanpa segmen tetap dapat dibaca dan ditampilkan.
- Migrasi berjalan pada MySQL dan SQLite; `seq` unik per meeting.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0001 — Storage dan retensi artefak](0001-storage-dan-retensi-artefak.md) — amendemen retensi audio.
- [ADR 0002 — Identitas run/chunk](0002-identitas-run-chunk-dan-state.md) — run dan chunk sebagai sumber offset.
- [OpenRouter OpenAPI](https://openrouter.ai/openapi.yaml) — `POST /audio/transcriptions` (diverifikasi 2026-10-20).
- [Target Architecture](../10_TARGET_ARCHITECTURE.md) — target transcript structure.
- [Implementation Roadmap](../11_IMPLEMENTATION_ROADMAP.md) — Fase 2.
- Tindak lanjut: (a) sorotan segmen yang mengikuti playback; (b) STRAT retrieval; (c) jendela retensi audio opsional; (d) dukungan timestamp untuk provider selain OpenRouter.
