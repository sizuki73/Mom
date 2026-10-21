# ADR 0007 — Konversi audio otomatis ke MP3 dan unggah bertahap

- Status keputusan: Accepted
- Status implementasi: belum dimulai
- Tanggal dibuat: 2026-10-20
- Tanggal diterima: 2026-10-20
- Baseline source: `master` / `0b2dd76`
- Penyetuju: pemilik repository (20 Oktober 2026)
- Menggantikan / digantikan oleh: —
- Prerequisite: [ADR 0002](0002-identitas-run-chunk-dan-state.md), [ADR 0004](0004-klasifikasi-error-dan-kebijakan-retry.md)
- Amendemen: melonggarkan invariant 12 ADR 0002 (enum `meetings.status` tidak berubah) dengan menambah status `converting`.

## Konteks dan masalah

Dua keluhan operasional:

1. **Rekaman WAV besar sangat lambat diunggah.** WAV 44,1 kHz stereo 16-bit ≈ 176 KB/detik, sehingga rekaman 1 jam ≈ 635 MB. Unggahan satu permintaan seperti itu lambat, mudah gagal di tengah jalan, dan melewati batas `post_max_size`/`upload_max_filesize` bila keduanya dikonfigurasi kecil.
2. **Audio asli yang dipertahankan (ADR 0008) membebani storage.** MP3 64 kbps sekitar 8 KB/detik — sekitar 22× lebih kecil dari WAV stereo yang sama.

Selain itu, format yang diterima varied (mp3, wav, m4a, webm, ogg, flac). Provider yang berbeda menerima format berbeda; menyeragamkan ke MP3 64 kbps membuat perilaku konsisten dan hemat kuota.

## Scope dan constraint

- Konversi dilakukan di server memakai ffmpeg yang **sudah** menjadi syarat untuk audio besar; tidak menambah dependency Composer.
- Tidak menambah build frontend: JS tetap vanilla di `public/js/`.
- Unggahan bertahap harus benar-benar bisa diulang (resumable) dan menampilkan progres.
- Transkripsi tidak boleh dimulai sebelum konversi selesai.
- Audio asli (WAV) boleh dihapus setelah MP3 berhasil dibuat; MP3 yang dipakai untuk playback maupun STT.
- Endpoint unggah lama (`POST /mom/transcribe` dengan satu berkas) harus tetap bekerja untuk kompatibilitas API v1.

## Pilihan yang dipertimbangkan

### Kapan konversi

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Langsung setelah unggah, sebelum transkripsi (dipilih) | Format seragam; ukuran turun drastis; progres jelas; tidak menggandakan file | Butuh ffmpeg di semua deployment |
| B. Hanya untuk berkas besar (status quo sebelum ADR ini) | ffmpeg tidak wajib untuk file kecil | Format tetap varied; WAV besar tetap berat |
| C. Konversi di browser | Server tidak perlu ffmpeg; unggahan lebih kecil | Butuh pustaka encoder di browser; build step; boros memori untuk file besar |

### Cara unggah

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Unggah bertahap (chunk) yang bisa diulang (dipilih) | Tidak terpakai batas ukuran POST; progres akurat; koneksi putus tak mengulang semua; bisa paralel | Lebih banyak endpoint; state di server |
| B. Satu permintaan seperti sekarang | Sederhana | Lambat untuk WAV besar; sekali gagal = ulang semua |
| C. Unggah langsung ke object storage | Cepat | Butuh infra dan URL sementara; tidak ada di repo ini |

### Status meeting saat konversi

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Status baru `converting` (dipilih) | Klien bisa membedakan fase; progres meaningful | Melonggarkan enum (ADR 0002) |
| B. Pakai `queued` + `progress_note` | Enum tidak berubah | Klien tidak bisa membedakan konversi dari antrean |

## Keputusan

**Status baru `converting`.** Enum `meetings.status` menjadi
`draft|queued|converting|transcribing|generating|done|failed`. Kolom ini ditambahkan pada
[meetings](../database/migrations/2026_10_20_161000_add_converting_status_to_meetings_table.php).

**Kolom baru pada `meetings`:**

| Kolom | Isi |
|---|---|
| `audio_source_path` | Path berkas asli yang diunggah (WAV/dsb). Ada selama konversi, dihapus setelah MP3 jadi. |
| `follow_up` | Langkah setelah transkripsi selesai: `transcribe` (default) atau `generate`. |

**Alur (web dan API):**

```text
Unggah (bertahap, progres di browser)
   → berkas asli disimpan sebagai audio_source_path, status = converting
   → job ConvertMeetingAudio: ffmpeg → MP3 64 kbps mono 16 kHz (progres via progress_note/progress_percent)
   → berkas asli dihapus, audio_path = MP3
   → status = queued → job TranscribeMeetingAudio (atau GenerateMeetingMinutes bila follow_up = generate)
   → transkripsi berjalan seperti biasa
```

**Parameter konversi.** `-c:a libmp3lame -b:a 64k -ac 1 -ar 16000` — sama persis dengan format segmen audio besar, sehingga provider menerima berkas yang seragam. Bitrate 64 kbps dipilih karena cukup untuk pidato rapat dan menghasilkan berkas sekitar 8 KB/detik.

**Progres konversi.** `ffmpeg -progress` menulis `out_time_ms`; `AudioConverter` membacanya, lalu `duration` dari `ffprobe` untuk menghitung persentase. Persentase disimpan ke `meetings.progress_percent` (0–30 untuk fase konversi, 45–95 untuk fase transkripsi) dan `progress_note` berisi teks Bahasa Indonesia.

**Unggah bertahap.** Endpoint baru:

| Endpoint | Peran |
|---|---|
| `POST /mom/audio/chunk` | Menerima satu bagian berkas; menggabungkannya ke berkas staging `uploads/staging/{upload_id}.part`; mengembalikan jumlah byte yang sudah diterima. |
| `POST /mom/audio/upload/complete` | Menggabungkan bagian menjadi berkas final, membuat meeting, lalu dispatch job konversi. |

Bagian dikirim berurutan dengan ukuran tetap (5 MB) dari browser. Setiap bagian dapat diulang dengan aman karena ditulis append; `upload_id` dibuat acak dan tidak ditebak. Progres dihitung dari `bytes_received / total_bytes` yang dikirim browser.

**Endpoint lama tetap berlaku.** `POST /mom/transcribe` dengan berkas utuh tetap bekerja: berkas langsung disimpan sebagai `audio_source_path` lalu job konversi dijalankan. Ini menjaga kompatibilitas API v1 dan klien non-browser.

**Batas ukuran.** Unggah bertahap tidak terbatas `post_max_size` per permintaan karena tiap permintaan hanya membawa 5 MB.

**Setelah konversi.** Berkas asli dihapus; `audio_path` menunjuk MP3. Ini membatalkan storage WAV besar yangdiscussed di ADR 0008, tetapi tetap memenuhi kebutuhan playback (MP3 64 kbps memadai untuk pidato).

## Kontrak dan invariant

1. Transkripsi tidak dimulai sebelum konversi selesai; urutan dijamin oleh job, bukan oleh klien.
2. MP3 yang dihasilkan selalu 64 kbps mono 16 kHz.
3. `audio_path` selalu menunjuk berkas siap transkripsi (MP3) setelah fase konversi.
4. Berkas asli (`audio_source_path`) dihapus hanya setelah MP3 berhasil dibuat; kegagalan konversi menyisakan berkas asli.
5. Status `converting` hanya dipakai selama fase konversi; kegagalan mengembalikan `failed` dengan pesan Bahasa Indonesia.
6. Unggahan bertahap boleh diulang: penulisan append bersifat idempoten untuk bagian yang sama karena `upload_id` unik per unggahan.
7. `upload_id` harus acak dan tidak dapat ditebak; berkas staging tidak boleh dapat diakses tanpa otorisasi.
8. Endpoint unggah bertahap memeriksa `Meeting::isVisibleTo()`/kepemilikan pengguna.
9. Konversi memakai ffmpeg; pesan kegagalan menyebut ffmpeg bila binernya tidak ada.
10. Tidak ada perubahan pada kontrak API v1; `POST /meetings/{id}/transcribe` tetap menerima berkas utuh.

## Konsekuensi

- Rekaman WAV 1 jam (635 MB) menjadi MP3 sekitar 29 MB: unggahan berikutnya jauh lebih cepat, storage turun drastis, dan STT lebih cepat.
- ffmpeg menjadi syarat untuk **semua** unggah audio, bukan hanya berkas besar.
- Ada satu status enum baru; klien yang memeriksa status harus memperhitungkannya (kunci `transcribing`/others tidak berubah).
- Dua mode unggah (bertahap dan utuh) harus diuji keduanya.

## Rollout, migrasi, dan rollback

- Migration additive: dua kolom baru + perluasan enum status. Tidak mengubah tabel lain.
- Rollback kode: kembalikan status lama; kolom baru boleh dibiarkan (nullable/default) tanpa merusak data.
- Ordinal job: `ConvertMeetingAudio` masuk antrean `transcribe` yang sama.

## Verifikasi dan acceptance criteria

- Unggahan WAV stereo 44,1 kHz menghasilkan MP3 dengan `ffprobe`: `codec_name=mp3`, `bit_rate=64000`, `sample_rate=16000`, `channels=1`.
- Selama konversi, `progress_percent` meningkat dan `progress_note` menyebut MP3.
- Sebelum konversi selesai, status bukan `transcribing`/`done` dan transkrip masih kosong.
- Setelah konversi, `audio_path` menunjuk berkas `.mp3` dan `audio_source_path` kosong.
- Berkas asli terhapus setelah konversi sukses; tetap ada bila konversi gagal.
- Unggahan bertahap: bagian yang sama dapat dikirim ulang tanpa merusak berkas gabungan; jumlah byte diterima dilaporkan.
- Unggahan utuh (endpoint lama) tetap berfungsi dan menghasilkan MP3 yang sama.
- Gagal karena ffmpeg tidak ada menghasilkan pesan yang menyebut ffmpeg.

Hasil aktual: **belum dijalankan** — keputusan ini belum diimplementasikan.

## Referensi dan tindak lanjut

- [ADR 0002 — Identitas run/chunk](0002-identitas-run-chunk-dan-state.md) — enum status (invariant 12 dilonggarkan).
- [ADR 0004 — Kebijakan retry](0004-klasifikasi-error-dan-kebijakan-retry.md) — galat transient vs permanen.
- [ADR 0008 — Retensi audio & timestamp](0008-retensi-audio-dan-transkript-timestamp.md) — audio asli untuk playback.
- [Gap Analysis](../09_GAP_ANALYSIS.md) — GAP-12 (ambang & satuan byte).
- Tindak lanjut: (a) encoder sisi browser agar unggahan WAV kecil tanpa transfer penuh; (b) unggah paralel multi-koneksi; (c) retensi MP3 per meeting sesuai kebijakan bisnis.
