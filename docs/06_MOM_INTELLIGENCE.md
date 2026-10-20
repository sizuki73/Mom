# 06 — MoM Intelligence

Status: pemisahan AS-IS dan arah produk • Baseline `2677651`, 20 Oktober 2026.

## Yang tersedia: intelligence dalam dokumen

[PromptBuilder](../app/Services/PromptBuilder.php) meminta 17 bagian bernomor dan penutup Final Management Summary:

1. Identitas Meeting.
2. Executive Summary.
3. Ringkasan Pembahasan.
4. Key Decision / Keputusan Rapat.
5. Action Plan.
6. Analisa Masalah.
7. Root Cause Analysis.
8. Risk Analysis.
9. Open Issues.
10. Data / Informasi yang Harus Dilengkapi.
11. Analisa KPI, bila data tersedia.
12. Management Highlight.
13. AI Meeting Analysis.
14. Priority Matrix.
15. Follow-up Meeting.
16. Ringkasan Otomatis untuk WhatsApp.
17. AI Follow-up Check.

Prompt menginstruksikan agar keputusan tidak dikarang; PIC/deadline yang tidak jelas ditandai belum ditentukan; kemungkinan penyebab dibedakan dari fakta. Ini **instruksi kepada model**, bukan validasi schema atau jaminan bahwa keluaran selalu benar.

Seluruh hasil disimpan sebagai `meetings.markdown`. Status/alert yang muncul pada tabel action plan adalah teks hasil generasi, bukan state workflow database. Perhitungan Days Remaining di dokumen juga bukan scheduler pengingat otomatis.

## Batas fitur saat ini

| Area | AS-IS | Belum tersedia |
|---|---|---|
| Keputusan/action item/risiko | Bagian Markdown | Entity, filter, edit terstruktur, status review |
| Bukti/sumber | Transcript utuh sebagai input | Citation ID, timestamp, tautan audio per item |
| Follow-up | Usulan dan tabel di MoM | Pelacakan lintas meeting, notifikasi terjadwal |
| Template | SOP pada PromptBuilder | Pengelolaan template oleh pengguna |
| Ask/Search | Membuka kembali history | Retrieval semantic, Q&A meeting, cross-meeting memory |
| Approval | Label dalam teks keluaran | Persetujuan formal dan audit trail perubahan |
| WhatsApp/email | Membuka aplikasi/draft berbagi dari browser | Pengiriman otomatis server atau integrasi bisnis |

Ringkasan cepat adalah keluaran Markdown tiga bagian dari prompt terpisah. Import dokumen menambahkan teks ke transcript; tidak membuat koleksi knowledge-base atau entity sumber tersendiri.

## Arah produk yang diusulkan

Urutan mengikuti dependency data, bukan daftar fitur sekaligus:

1. **Transcript yang dapat ditelusuri:** segment ID, offset/waktu yang benar-benar tersedia, asal teks, serta versi transcript.
2. **Ekstraksi per unit terbatas:** keluaran terstruktur keputusan, action item, risiko, isu, dan topik dengan sumber.
3. **Konsolidasi:** gabungkan item duplikat, pertahankan konflik, serta pisahkan fakta rapat dari interpretasi AI.
4. **Review pengguna:** koreksi PIC, tanggal, isi, dan status sebelum item dianggap resmi sesuai kebijakan produk.
5. **Memory:** pencarian dan retrieval dari item/segmen yang telah diizinkan untuk pengguna tersebut.

Rancangan ini belum diimplementasikan. Spesifikasi kontrak dan penyimpanan ada pada [Target Architecture](10_TARGET_ARCHITECTURE.md); urutan delivery ada pada [Roadmap](11_IMPLEMENTATION_ROADMAP.md).

## Kontrak konseptual hasil ekstraksi

Sebelum migration/API baru, sepakati:

- Jenis item, isi utama, status review, dan referensi run yang menghasilkannya.
- Sumber berupa segment ID atau rentang transcript yang valid; timestamp nullable jika provider tidak memberikannya.
- PIC/due date boleh tidak diketahui. Tidak ada inferensi nama/tanggal yang dianggap fakta tanpa penanda.
- Perubahan transcript atau rerun tidak boleh diam-diam menghapus edit manusia.
- Identitas item dan aturan deduplikasi harus stabil terhadap retry; keputusan berubah harus mempunyai jejak, bukan overwrite tanpa riwayat.
- Akses sumber dan hasil mengikuti ownership/admin yang disepakati; tenant isolation baru memerlukan desain tersendiri.

## Evaluasi kualitas yang perlu dibangun

Gunakan corpus meeting yang diizinkan dan dihilangkan identitas sensitifnya. Uji percakapan berulang, speaker tidak jelas, tidak ada keputusan, tanggal relatif, revisi keputusan, campuran bahasa, dan transcript panjang.

| Dimensi | Bukti penerimaan yang disarankan |
|---|---|
| Ketepatan | Reviewer dapat mencocokkan keputusan/PIC/deadline dengan sumber |
| Cakupan | Keputusan dan tindakan penting dalam anotasi pembanding tidak terlewat |
| Traceability | Referensi menunjuk segment/rentang yang ada dan mendukung isi item |
| Non-hallucination | Informasi tidak tersedia ditandai tidak diketahui, bukan dibuat |
| Konsistensi | Duplikasi/konflik antar unit teridentifikasi saat konsolidasi |
| Compatibility | MoM final tetap memenuhi struktur bisnis yang digunakan |
| Operasional | Durasi, biaya/usage yang tersedia, jumlah retry, dan kegagalan dapat diukur |

Target angka kualitas/latency belum ditentukan; tetapkan bersama pemilik produk setelah baseline corpus tersedia. Unit test prompt tidak menggantikan evaluasi kualitas keluaran model nyata.

Tes existing untuk format/pipeline: [PromptBuilderTest](../tests/Unit/PromptBuilderTest.php), [MomPdfGeneratorTest](../tests/Unit/MomPdfGeneratorTest.php), [MeetingPipelineTest](../tests/Feature/Meeting/MeetingPipelineTest.php).
