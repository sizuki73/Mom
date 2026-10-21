# ADR 0009 — Retensi audio MP3 hasil konversi selama 90 hari

- Status keputusan: Accepted
- Status implementasi: diterapkan (2026-10-21)
- Tanggal dibuat: 2026-10-21
- Tanggal diterima: 2026-10-21
- Baseline source: `master` / `862961c`
- Penyetuju: pemilik repository (21 Oktober 2026)
- Menggantikan / digantikan oleh: menggantikan sebagian [ADR 0008](0008-retensi-audio-dan-transkript-timestamp.md) tentang retensi audio tanpa batas

## Konteks dan masalah

[ADR 0008](0008-retensi-audio-dan-transkript-timestamp.md) memutuskan audio dipertahankan tanpa batas agar playback selalu tersedia. Keputusan itu membuat storage tumbuh terus-menerus: satu meeting menyimpan satu MP3, dan rekaman rapat berdurasi panjang dapat berukuran puluhan hingga ratusan MB. Pada deployment dengan kuota terbatas, akumulasi audio lama dapat menghabiskan ruang dan menggagalkan unggahan baru.

Pipeline aktual sudah mengonversi audio sumber menjadi MP3 64 kbps mono 16 kHz di `uploads/meetings/{id}.mp3`, lalu menghapus berkas sumber setelah konversi berhasil. Yang belum ada adalah batas retensi untuk MP3 hasil konversi.

## Scope dan constraint

- Berlaku untuk MP3 hasil konversi di `uploads/meetings/` pada disk `local`.
- Tidak mengubah schema maupun enum status.
- Transcript, markdown, dan PDF tetap disimpan setelah audio dihapus.
- Meeting yang masih diproses (`converting`, `queued`, `transcribing`, `generating`) tidak boleh kehilangan audio.
- Penghapusan dilakukan oleh scheduler Laravel, bukan request web.
- Tidak menambah dependency.

## Pilihan yang dipertimbangkan

| Pilihan | Kelebihan | Kekurangan/risiko |
|---|---|---|
| A. Pertahankan selamanya (ADR 0008) | Playback selalu tersedia | Storage dan biaya terus bertambah; kuota cepat habis |
| B. Hapus MP3 setelah 90 hari (dipilih) | Storage terkendali; playback masih tersedia untuk rapat relatif baru | Audio rapat lama tidak dapat diputar lagi |
| C. Hapus MP3 setelah 30 hari | Storage lebih kecil | Terlalu agresif untuk kebutuhan audit/playback |
| D. Hapus berdasarkan ukuran total | Memanfaatkan kuota secara adaptif | Batas tidak dapat diprediksi pengguna; implementasi lebih kompleks |

## Keputusan

1. Audio sumber dihapus otomatis setelah konversi MP3 berhasil. Perilaku ini dipertahankan dan dipertegas.
2. MP3 hasil konversi dihapus otomatis setelah **90 hari** sejak berkas terakhir ditulis (mtime berkas).
3. Penghapusan dijalankan oleh `php artisan mom:prune-meeting-audio` yang dijadwalkan setiap hari pukul **03:30** melalui Laravel scheduler.
4. Hanya berkas `.mp3` di `uploads/meetings/` yang menjadi target. Berkas sumber/WAV yang masih ada tidak dihapus oleh perintah ini.
5. Meeting dengan status aktif tidak disentuh. Untuk meeting terminal, `audio_path` (atau `audio_source_path` bila menunjuk berkas yang sama) dikosongkan agar UI tidak menampilkan pemutar yang rusak.
6. Transcript, markdown, dan PDF tidak diubah.

## Kontrak dan invariant

- Retensi default 90 hari; dapat diubah dengan `--older-than-days`.
- `--dry-run` tidak menghapus berkas maupun mengubah database.
- `--limit` membatasi jumlah berkas yang diperiksa per eksekusi.
- Berkas MP3 yang tidak direferensikan meeting tetap dibersihkan bila melewati ambang.
- Operasi idempoten: menjalankan perintah berulang tidak mengubah hasil.
- Penghapusan audio tidak menghapus riwayat meeting maupun hasil MoM.

## Konsekuensi

- Pengguna dapat memutar audio rapat hingga 90 hari; setelah itu hanya transcript/markdown/PDF yang tersedia.
- Kuota storage tidak lagi tumbuh tanpa batas karena audio lama.
- Backup yang dibuat sebelum penghapusan tetap dapat memuat audio lama; kebijakan retensi backup berada di luar cakupan ADR ini.
- Inventory orphan menyeluruh dan audit storage berkala masih menjadi tindak lanjut terpisah.

## Rollout, migrasi, dan rollback

- Tidak ada migration. Perubahan additive: command baru dan satu entri scheduler.
- Deploy kode, jalankan `php artisan schedule:list` untuk memastikan jadwal muncul, lalu uji `--dry-run`.
- Rollback kode menghentikan penghapusan berikutnya, tetapi berkas yang sudah dihapus tidak dapat dipulihkan tanpa backup.

## Verifikasi dan acceptance criteria

- Test `PruneMeetingAudioTest` membuktikan: MP3 lama terhapus dan referensi dikosongkan; MP3 baru dipertahankan; MP3 meeting aktif dipertahankan; MP3 orphan lama terhapus; WAV tidak tersentuh; `--dry-run` tidak menghapus.
- Transcript, markdown, dan PDF tetap ada setelah penghapusan.
- `php artisan schedule:list` menampilkan `mom:prune-meeting-audio` pukul 03:30.

## Referensi dan tindak lanjut

- [ADR 0008](0008-retensi-audio-dan-transkript-timestamp.md)
- [Audio Transcription](../04_AUDIO_TRANSCRIPTION.md)
- [Security](../07_SECURITY.md)
- Implementasi: `app/Console/Commands/PruneMeetingAudio.php`, `routes/console.php`
