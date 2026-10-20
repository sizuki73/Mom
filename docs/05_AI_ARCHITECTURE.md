# 05 — Arsitektur AI dan Provider

Status: AS-IS • Baseline `2677651`, 20 Oktober 2026.

## Konfigurasi per user

[AiSetting](../app/Models/AiSetting.php) menyimpan slot Chat dan STT secara terpisah. Masing-masing memiliki provider, base URL, model, dan key. Kedua key memakai encrypted cast dan hidden attribute; respons pengaturan hanya menampilkan indikator/masking.

Setting baru melalui `forUser()` memakai OpenRouter Chat dan Groq STT. Ini bukan kewajiban memilih dua vendor; kedua slot dapat memakai OpenRouter dengan key/model yang sesuai. `hasValidConfig()` saat ini memerlukan keenam field URL/key/model terisi, termasuk untuk aksi chat-only yang memakai guard tersebut.

Job memakai konfigurasi **pemilik meeting**, bukan otomatis konfigurasi admin yang menekan tombol. Setting dibaca saat eksekusi; belum ada snapshot provider/model per AI run.

## Katalog dan strategi discovery STT

Sumber: [ProviderCatalog](../app/Services/ProviderCatalog.php), [SettingsController](../app/Http/Controllers/SettingsController.php).

| Provider | Base preset | Strategy STT | Discovery |
|---|---|---|---|
| OpenRouter | `https://openrouter.ai/api/v1` | `output_modality` | `/models?output_modalities=transcription` |
| 9Router | `http://localhost:20128/v1` | `endpoint` | `/models/stt` |
| OpenCode Zen | `https://opencode.ai/zen/v1` | `none` | Manual + flag unsupported; bukan klaim semua model vendor mendukung STT |
| Groq | `https://api.groq.com/openai/v1` | `keyword` | `/models`, filter `whisper|transcribe` |
| Google Gemini | `https://generativelanguage.googleapis.com/v1beta/openai/` | `static` | List source `gemini-3.5-transcribe` |
| Custom Router | Diisi user | `probe` | `/models/stt`; 404/405 menjadi input manual |

Strategi request ditentukan dari **host base URL**, bukan hanya dropdown provider. Label pesan memakai provider tersimpan jika ada. Base custom/proxy tidak otomatis mendapat strategi OpenRouter walau dropdown menyebut OpenRouter.

Normalisasi mempertahankan path yang sudah memiliki segmen versi (`v1`, `v1beta`, `v1alpha`); base tanpa versi mendapat suffix `/v1`. Normalisasi ini bukan validasi keamanan tujuan URL.

Discovery Chat memakai endpoint model dan filter audio/TTS berbasis keyword serta dukungan combo yang ada. Strategi keyword adalah heuristik, bukan capability registry lengkap.

## Jalur transkripsi

### Multipart kompatibel OpenAI

`NineRouterClient::transcribe()` mengirim `file`, `model`, `language`, `response_format=json` ke `{base}/audio/transcriptions`. Bahasa `id-ID` dinormalisasi menjadi `id`. Hasil diambil dari field `text`; nilai non-string menjadi teks kosong pada jalur ini.

OpenRouter memakai jalur multipart yang sama. Daftar modelnya dinamis; jangan mengunci jumlah model atau tarif dari hasil probe historis di dokumentasi operasional.

### Gemini

Adapter `transcribeGemini()` membentuk `{base tanpa /openai}/interactions`, memakai header `x-goog-api-key` dan audio base64 dengan MIME berdasarkan ekstensi. Ia menggabungkan `steps[].content[].text`, menolak status eksplisit yang tidak `completed`, dan menolak teks kosong.

Daftar model statis serta bentuk API ini adalah perilaku implementasi, bukan verifikasi ulang ketersediaan vendor pada tanggal audit. Capability/tarif provider perlu dicek terpisah sebelum memilih baseline kualitas.

## Periksa Ulang: makna hasil

Endpoint web `/settings/test` dan adapter API menjalankan Chat lalu STT secara berurutan. Error koneksi dapat mengakhiri respons sebelum slot berikutnya diperiksa.

- Chat: completion singkat dengan pesan `ping` dan `max_tokens=1`.
- OpenRouter STT: POST WAV senyap 1 detik, PCM mono 16 kHz/16-bit, 32.044 byte, dengan model terpilih. Model kosong menghasilkan `Pilih model STT dulu.`; 2xx menghasilkan `STT OK.`; non-2xx menghasilkan `STT gagal (HTTP n).`.
- Gemini/static: GET model pada base kompatibel.
- Strategy lainnya: masih probe `/models/stt`. Karena itu hasil pengecekan Groq/custom tidak selalu membuktikan kemampuan transkripsi aktual.

Ping Chat dan OpenRouter STT merupakan panggilan nyata yang dapat berbiaya. List model publik bukan validasi key. Sebaliknya, 2xx pada audio senyap tidak mengukur akurasi, diarization, atau ketahanan audio panjang.

Ada implementasi lama `NineRouterClient::listSttModels()`/`testConnection()` yang masih memakai `/models/stt`. Jalur settings memakai controller yang lebih capability-aware. Periksa caller sebelum memakai helper lama untuk fitur baru.

## Generasi MoM

- [PromptBuilder](../app/Services/PromptBuilder.php) menyusun prompt dari metadata dan seluruh transcript.
- Client mengirim chat streaming dan membaca SSE hingga selesai.
- [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php) menyimpan Markdown parsial, kemudian [MomPdfGenerator](../app/Services/MomPdfGenerator.php) membuat PDF.
- Jika Markdown parsial sudah ada, job menyertakannya sebagai pesan assistant dan meminta lanjutan. [MarkdownMerger](../app/Services/MarkdownMerger.php) menggabungkan kelanjutan model dengan Markdown lama: prefix lama dipertahankan, bagian yang diulang model pada batas sambungan dihapus satu kali, dan model yang menulis ulang dokumen dari awal menggantikan dokumen lama.

Tier `quick`: temperature 0.2 / max_tokens 4000; `default`: 0.4 / 8000; fallback termasuk `complex`: 0.5 tanpa `max_tokens` eksplisit. Nilai ini tidak menghilangkan context limit provider.

Ringkasan cepat memiliki prompt terpisah dengan tiga bagian: Ringkasan, Keputusan Penting, dan Tindak Lanjut. Jalur ini sinkron dengan timeout 60 detik.

## Kontrak error dan batas abstraksi

`NineRouterException` membungkus kegagalan provider; status HTTP dibawa pada properti `status` sehingga klasifikasi transient vs permanent tidak bergantung pada penguraian pesan. Status transient (408, 425, 429, 500, 502, 503, 504) memicu retry queue dengan batas 3 percobaan dan backoff 10/30/60 detik; status permanent (4xx lain) langsung menandai meeting `failed`. Klasifikasi ada di [ProviderErrorClassifier](../app/Services/ProviderErrorClassifier.php), keputusannya di [ADR 0004](adr/0004-klasifikasi-error-dan-kebijakan-retry.md).

Base URL provider divalidasi sebelum dipakai: skema harus http/https, tanpa kredensial, dan alamat metadata/jaringan privat ditolak; `localhost`/`127.0.0.1` diizinkan untuk router lokal. Lihat [ADR 0005](adr/0005-validasi-base-url-provider.md).

Belum ada kontrak umum embedding, diarization, structured output, usage ledger, atau AI run persistent. Ekstensi berikutnya sebaiknya membedakan kapabilitas sambil mempertahankan caller lama; lihat [Target Architecture](10_TARGET_ARCHITECTURE.md).

## Pengujian dan konfigurasi praktis

Gunakan fake HTTP untuk menguji URL, header slot yang benar, body multipart, parsing, error, dan tanpa-request pada input tidak lengkap. Tes utama: [NineRouterClientTest](../tests/Unit/NineRouterClientTest.php), [ProviderCatalogTest](../tests/Unit/ProviderCatalogTest.php), [SettingsSlotTest](../tests/Feature/Settings/SettingsSlotTest.php), [ApiSettingsTest](../tests/Feature/Api/ApiSettingsTest.php).

Untuk beralih STT ke OpenRouter: pilih preset, isi key slot STT sendiri, pilih model dari discovery, lalu Periksa Ulang. Mengganti provider tidak otomatis menghapus key/model lama; jangan memakai slug provider sebelumnya yang tidak ada pada daftar baru. Tidak perlu memasukkan key ke source atau dokumentasi.
