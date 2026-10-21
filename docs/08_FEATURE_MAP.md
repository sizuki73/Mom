# 08 — Peta Fitur, Route, dan Test

Status: AS-IS • Baseline `2677651`, 20 Oktober 2026.

Daftar route terverifikasi dengan `php artisan route:list --except-vendor` (46 route). Method GET juga mendukung HEAD pada route Laravel terkait. Health route `/up` didaftarkan framework di bootstrap; route vendor/framework tidak semuanya tercantum pada keluaran `--except-vendor`.

## Peta implementasi

| Fitur | Route / entry point | Pemilik implementasi | Test utama |
|---|---|---|---|
| Login/logout web | GET/POST `/login`, POST `/logout` | [LoginController](../app/Http/Controllers/Auth/LoginController.php) | [LoginTest](../tests/Feature/Auth/LoginTest.php) |
| Aktivasi akun | GET `/email/verify/{id}/{hash}` | [VerifyEmailController](../app/Http/Controllers/Auth/VerifyEmailController.php) | [AccountActivationTest](../tests/Feature/Auth/AccountActivationTest.php) |
| Admin pengguna | GET/POST `/admin/users`; PATCH/DELETE `/{user}` | [UserController](../app/Http/Controllers/Admin/UserController.php) | [UserManagementTest](../tests/Feature/Admin/UserManagementTest.php) |
| Halaman/form | GET `/mom` | [mom view](../resources/views/mom/index.blade.php), [mom.js](../public/js/mom.js) | [MomPageTest](../tests/Feature/Meeting/MomPageTest.php) |
| History/detail/edit/delete | GET `/mom/history`, GET/DELETE `/mom/{meeting}`, POST `/mom/{meeting}/save` | [MomController](../app/Http/Controllers/MomController.php) | [MeetingCrudTest](../tests/Feature/Meeting/MeetingCrudTest.php) |
| Draft/live autosave | POST `/mom/draft`, POST `/mom/{meeting}/save`; Web Speech API | MomController, mom.js | MomPageTest, [WebWiringTest](../tests/Feature/Meeting/WebWiringTest.php) |
| Transkripsi file | POST `/mom/transcribe`, POST `/mom/{meeting}/transcribe` | [TranscribeMeetingAudio](../app/Jobs/TranscribeMeetingAudio.php), AudioTranscriber | [MeetingPipelineTest](../tests/Feature/Meeting/MeetingPipelineTest.php) |
| Konversi audio & unggah bertahap | POST `/mom/audio/chunk`, POST `/mom/audio/upload/complete`; status `converting` | [AudioConverter](../app/Services/AudioConverter.php), [ChunkedUploadStore](../app/Services/ChunkedUploadStore.php), [ConvertMeetingAudio](../app/Jobs/ConvertMeetingAudio.php) | [AudioConversionTest](../tests/Feature/Meeting/AudioConversionTest.php) |
| Lanjutkan ke MoM dari audio terkonversi | POST `/mom/{meeting}/generate` | MomController (`generateFromExisting`) | AudioConversionTest, MeetingPipelineTest |
| Audio besar | Dipanggil job melalui AudioTranscriber | [AudioTranscriber](../app/Services/AudioTranscriber.php), [AudioSegmenter](../app/Services/AudioSegmenter.php) | [AudioTranscriberTest](../tests/Unit/AudioTranscriberTest.php), [AudioSegmenterTest](../tests/Unit/AudioSegmenterTest.php) |
| Manifest chunk & job per chunk | Dipicu job transkripsi untuk audio besar | [ChunkPlanner](../app/Services/ChunkPlanner.php), [TranscribeMeetingChunk](../app/Jobs/TranscribeMeetingChunk.php), [FinalizeMeetingTranscript](../app/Jobs/FinalizeMeetingTranscript.php) | [ChunkedTranscriptionTest](../tests/Feature/Meeting/ChunkedTranscriptionTest.php), [ChunkConcurrencyTest](../tests/Concurrency/ChunkConcurrencyTest.php), [PersistFailureTest](../tests/Concurrency/PersistFailureTest.php) |
| Recovery chunk menggantung | CLI `mom:recover-transcriptions` | [RecoverTranscriptionRuns](../app/Console/Commands/RecoverTranscriptionRuns.php) | ChunkedTranscriptionTest |
| Sweep artefak chunk | CLI `mom:prune-chunk-artifacts` | [PruneChunkArtifacts](../app/Console/Commands/PruneChunkArtifacts.php) | [PruneChunkArtifactsTest](../tests/Feature/Meeting/PruneChunkArtifactsTest.php) |
| Retensi audio 90 hari | CLI `mom:prune-meeting-audio` (jadwal 03:30) | [PruneMeetingAudio](../app/Console/Commands/PruneMeetingAudio.php) | [PruneMeetingAudioTest](../tests/Feature/Meeting/PruneMeetingAudioTest.php) |
| Retry chunk gagal | POST `/mom/{meeting}/retry-transcription`, POST `/api/v1/meetings/{meeting}/retry-transcription` | [ChunkRetry](../app/Services/ChunkRetry.php), [MomController](../app/Http/Controllers/MomController.php) | [TranscriptionRetryTest](../tests/Feature/Meeting/TranscriptionRetryTest.php) |
| Routing queue | Dispatch dua job | Constructor `onQueue()` masing-masing job | [JobQueueRoutingTest](../tests/Unit/JobQueueRoutingTest.php) |
| Generasi MoM | POST `/mom/generate` | [GenerateMeetingMinutes](../app/Jobs/GenerateMeetingMinutes.php), [PromptBuilder](../app/Services/PromptBuilder.php), [MarkdownMerger](../app/Services/MarkdownMerger.php) | MeetingPipelineTest, [PromptBuilderTest](../tests/Unit/PromptBuilderTest.php), [MarkdownMergerTest](../tests/Unit/MarkdownMergerTest.php) |
| Polling hasil/progress | GET `/mom/{meeting}/status` | MomController, mom.js | MeetingPipelineTest, WebWiringTest |
| Ringkasan cepat | POST `/mom/quick-summary` | MomController, NineRouterClient | MeetingPipelineTest |
| PDF/Markdown server | GET `/mom/{meeting}/pdf`, GET `/mom/{meeting}/markdown` | MomController, [MomPdfGenerator](../app/Services/MomPdfGenerator.php) | [MomPdfGeneratorTest](../tests/Unit/MomPdfGeneratorTest.php), MeetingCrudTest |
| Word export | GET `/mom/{meeting}/docx` | MomController (`downloadDocx`, `buildDocxFromMarkdown`) | [MomDocxTest](../tests/Feature/Meeting/MomDocxTest.php) |
| Export/share browser | Tombol clipboard/print/PDF/Word/WhatsApp/email | mom.js | WebWiringTest, MomDocxTest; pengujian browser manual tetap diperlukan |
| Import dokumen | Input attachment di browser | mom.js + library vendor browser | WebWiringTest; fixture format nyata belum diaudit lengkap |
| Setting AI | GET/POST `/settings` | [SettingsController](../app/Http/Controllers/SettingsController.php), AiSetting | [SettingsTest](../tests/Feature/Settings/SettingsTest.php), [SettingsSlotTest](../tests/Feature/Settings/SettingsSlotTest.php) |
| Discovery/ping provider | GET `/settings/models`, GET `/settings/models/stt`, POST `/settings/test` | SettingsController, ProviderCatalog, [BaseUrlValidator](../app/Services/BaseUrlValidator.php) | SettingsSlotTest, [ProviderCatalogTest](../tests/Unit/ProviderCatalogTest.php), [BaseUrlGuardTest](../tests/Feature/Settings/BaseUrlGuardTest.php) |
| Pencarian model (chat & STT) | Kolom pencarian muncul saat dropdown model diaktifkan | [mom.js](../public/js/mom.js) (`openModelPicker`, `applyModelSearch`) | [ModelSearchTest](../tests/Feature/Settings/ModelSearchTest.php) |
| HTTP Chat/STT | Caller services/jobs | [NineRouterClient](../app/Services/NineRouterClient.php), [ProviderErrorClassifier](../app/Services/ProviderErrorClassifier.php) | [NineRouterClientTest](../tests/Unit/NineRouterClientTest.php), [HandlesMeetingFailuresTest](../tests/Unit/HandlesMeetingFailuresTest.php), [ProviderRetryPolicyTest](../tests/Feature/Meeting/ProviderRetryPolicyTest.php) |

Nama test pada tabel menunjukkan lokasi coverage, bukan jaminan E2E semua variasi fitur tersebut.

## API v1

Prefix lengkap: `/api/v1`. Sumber: [routes/api.php](../routes/api.php).

| Method | Path sesudah prefix | Fungsi |
|---|---|---|
| POST | `/auth/login` | Login dan token |
| POST | `/auth/logout` | Cabut token saat ini |
| GET | `/auth/me` | Profil pemakai token |
| GET / PUT | `/settings` | Baca / ubah setting |
| GET | `/settings/models`, `/settings/models/stt` | Daftar model |
| POST | `/settings/test` | Periksa provider |
| GET / POST | `/meetings` | Daftar / buat meeting |
| GET / PUT / DELETE | `/meetings/{meeting}` | Detail / ubah / hapus |
| POST | `/meetings/{meeting}/transcribe` | Upload audio untuk transkripsi |
| POST | `/meetings/{meeting}/generate` | Jadwalkan generasi |
| POST | `/meetings/{meeting}/quick-summary` | Ringkasan cepat |
| GET | `/meetings/{meeting}/status` | Status/progress/hasil + objek `transcription` (ADR 0003) |
| POST | `/meetings/{meeting}/retry-transcription` | Ulangi chunk yang gagal |
| GET | `/meetings/{meeting}/pdf`, `/meetings/{meeting}/markdown` | Unduh hasil |

Semua route selain login menggunakan `auth:sanctum`. Create meeting menerima opsi `auto_transcribe` saat audio ada. Upload ulang melalui aksi transcribe tetap memerlukan file audio; bukan route resume chunk.

Adapter API [MeetingController](../app/Http/Controllers/Api/V1/MeetingController.php) memakai controller web untuk beberapa operasi. Envelope JSON normal memakai `success`, `data`, `message`; validation error dapat memuat `errors`, dan unduhan tidak dibungkus JSON. Jangan menyeragamkan bentuk respons web ke API tanpa mengaudit caller.

Daftar meeting API default hanya milik user, termasuk jika user admin; `all=true` memerlukan admin. History web admin langsung menampilkan semua meeting. Tests: [ApiMeetingTest](../tests/Feature/Api/ApiMeetingTest.php), [ApiSettingsTest](../tests/Feature/Api/ApiSettingsTest.php), [ApiAuthTest](../tests/Feature/Api/ApiAuthTest.php).

## Batas fitur browser

- Live speech memakai `SpeechRecognition`/`webkitSpeechRecognition`; dukungan bergantung browser dan izin mikrofon. Tidak ada MediaRecorder archive dalam alur tersebut.
- Import: TXT/CSV, XLS/XLSX, DOCX, dan PDF berbasis teks; `.doc` ditolak, OCR scan tidak tersedia. Isi ditambahkan ke transcript, bukan disimpan sebagai document entity server.
- WhatsApp memakai bagian 16 dari Markdown; email membuka draft `mailto` dengan petunjuk lampiran manual. Ini bukan pengiriman otomatis server.

## Fitur yang belum memiliki route/entity

Persistent chunk/retry per chunk, cancel pipeline, streaming audio real-time server, download audio bernavigasi timestamp, diarization terstruktur, action-item tracking, approval, template editor, semantic search, dan Ask/Cross-meeting Memory. Referensi [Target Architecture](10_TARGET_ARCHITECTURE.md) adalah usulan, bukan API yang dapat dipanggil.
