# 03 — Database Aktual dan Aturan Evolusi

Status: AS-IS berdasarkan migration/model • Baseline `2677651`, 20 Oktober 2026.

Schema database live tidak diinspeksi pada audit ini. Migration repository menjadi sumber struktur yang didokumentasikan; deployment perlu memeriksa migration terpasang sebelum perubahan schema.

## Relasi domain

```text
users 1 ---- N meetings
users 1 ---- 0..1 ai_settings  (unique user_id)
```

Kedua foreign key domain menggunakan `cascadeOnDelete`. Cascade database menghapus baris, bukan file audio/PDF di filesystem.

## Tabel domain

### `users`

Migration: [create_users_table](../database/migrations/0001_01_01_000000_create_users_table.php).

- `id`, `name`, `email` (unique), `password`, `remember_token`, timestamps.
- `email_verified_at` nullable; flow login memeriksa aktivasi akun.
- `role`: enum `admin|user`, default `user`.
- [Backfill aktivasi](../database/migrations/2026_10_02_120000_backfill_email_verified_at_for_existing_users.php) menandai pengguna lama yang belum terverifikasi saat migration dijalankan. Ini migrasi historis, bukan aturan mengaktifkan otomatis semua akun baru.

### `meetings`

Migration utama: [create_meetings_table](../database/migrations/2026_09_30_102401_create_meetings_table.php).

| Kelompok | Kolom dan sifat |
|---|---|
| Ownership | `id`; `user_id` wajib, foreign key ke users |
| Metadata | `title`, `location`, `leader`, `notetaker`: string nullable; `meeting_date`: date nullable |
| Isi metadata | `participants`, `agenda`: text nullable, bukan tabel relasi peserta |
| Waktu tampilan | `start_time`, `end_time`: string(32); `duration`: string(64), semuanya nullable |
| Input/output | `audio_path`, `pdf_path`: string nullable; `transcript`, `markdown`: longText nullable |
| Proses | `status`: enum; `error_message`: text nullable; `progress_note`: string nullable |
| Progress | `progress_percent`: tambahan migration tersendiri; nullable |
| Waktu record | `created_at`, `updated_at` |

Index eksplisit: `(user_id, status)`. Nilai `duration` adalah teks metadata, bukan durasi terukur FFprobe atau satuan waktu chunk.

Tambahan progress: [add_progress_percent](../database/migrations/2026_10_02_150000_add_progress_percent_to_meetings_table.php). Model [Meeting](../app/Models/Meeting.php) meng-cast `meeting_date` menjadi `date:Y-m-d`.

### Status meeting saat ini

| Status | Arti aktual / caller |
|---|---|
| `draft` | Default record; juga hasil sukses transkripsi mandiri |
| `queued` | Ditetapkan sebelum dispatch generasi |
| `transcribing` | Job sedang memproses audio |
| `generating` | Job menyusun Markdown/PDF |
| `done` | Generasi dan artefak selesai |
| `failed` | Error yang ditangani pipeline atau callback kegagalan job |

Tidak ada class state machine terpusat yang mengunci semua transisi. Upload transkripsi mandiri dapat masih berstatus draft sebelum worker mulai; jangan mengasumsikan semua dispatch melewati `queued`. Status detail chunk tidak tersedia.

### `ai_settings`

Migration: [create_ai_settings_table](../database/migrations/2026_09_30_110000_create_ai_settings_table.php), [add_provider_slots](../database/migrations/2026_10_03_090000_add_provider_slots_to_ai_settings_table.php).

| Kolom | Fungsi |
|---|---|
| `user_id` | Foreign key cascade, unique per user |
| `provider_chat`, `provider_stt` | ID provider nullable, string(32) |
| `base_url`, `stt_base_url` | Base masing-masing slot, string(500); STT nullable |
| `api_key`, `stt_api_key` | Text ciphertext nullable; encrypted cast pada model |
| `chat_model`, `stt_model` | Model ID nullable |
| `quality_tier_full`, `quality_tier_quick` | String(32), default `complex` / `quick` |
| `rec_lang` | String(16), default `id-ID` |
| Timestamps | Waktu pembuatan/perubahan setting |

Migration lama memberi default base 9Router. Perilaku pembuatan setting baru melalui `AiSetting::forUser()` kini memakai **OpenRouter untuk Chat dan Groq untuk STT**. Bedakan default schema dengan default aplikasi.

`backfillLegacySlots()` mengisi slot legacy NULL dan menyalin ciphertext melalui `DB::raw`, bukan mengenkripsi ulang ciphertext. Jalankan melalui migration yang terkait; jangan menjadikannya reset rutin semua konfigurasi user.

Key tersembunyi dari serialisasi model. `APP_KEY` diperlukan untuk dekripsi; penggantian key aplikasi tanpa strategi migrasi akan membuat credential tersimpan tidak terbaca.

## Tabel infrastruktur

| Migration | Tabel |
|---|---|
| [users](../database/migrations/0001_01_01_000000_create_users_table.php) | `password_reset_tokens`, `sessions` selain users |
| [cache](../database/migrations/0001_01_01_000001_create_cache_table.php) | `cache`, `cache_locks` |
| [jobs](../database/migrations/0001_01_01_000002_create_jobs_table.php) | `jobs`, `job_batches`, `failed_jobs` |
| [Sanctum](../database/migrations/2026_10_01_074221_create_personal_access_tokens_table.php) | `personal_access_tokens` |

Keberadaan `job_batches` belum berarti pipeline audio sudah memakai batching. Keberadaan `password_reset_tokens` juga tidak membuktikan adanya UI reset password. `sessions.user_id` di migration adalah nullable/indexed tanpa constraint foreign key eksplisit.

### Tabel transkripsi (Fase 1)

Migration: [create_meeting_transcription_tables](../database/migrations/2026_10_20_120000_create_meeting_transcription_tables.php).

`meeting_transcription_runs` — satu upaya mentranskripsi satu file audio untuk satu meeting.

| Kolom | Fungsi |
|---|---|
| `id` | PK auto-increment |
| `run_id` | UUID v4, unik; identitas run dan nama direktori chunk |
| `meeting_id` | FK ke `meetings`, `cascadeOnDelete` |
| `status` | varchar(32): `pending` / `processing` / `succeeded` / `failed` / `superseded` |
| `follow_up` | varchar(32): `none` / `generate` — lanjut ke generasi MoM setelah transkripsi sukses |
| `source_audio_path` | Path relatif upload asli; dipakai untuk hapus artefak setelah sukses |
| `total_chunks`, `completed_chunks` | unsigned int, penghitung progres |
| `error_message` | text nullable |
| `started_at`, `finished_at` | timestamp nullable |

Index: `(meeting_id, status)`. Unique: `run_id`.

`meeting_transcription_chunks` — satu unit kerja STT.

| Kolom | Fungsi |
|---|---|
| `id` | PK auto-increment |
| `run_id` | UUID run; FK ke `meeting_transcription_runs.run_id`, `cascadeOnDelete` |
| `chunk_index` | unsigned int, mulai dari 1 |
| `status` | varchar(32): `pending` / `processing` / `succeeded` / `failed` |
| `attempts` | unsigned int, bertambah setiap klaim |
| `claimed_at` | timestamp nullable; dasar recovery chunk yang menggantung |
| `path` | Path relatif chunk di disk |
| `transcript` | longText nullable; hasil STT per chunk |
| `error_message` | text nullable |
| `started_at`, `finished_at` | timestamp nullable |

Unique: `(run_id, chunk_index)`. Index: `(status, claimed_at)`.

Diverifikasi di MySQL lokal: duplikat `(run_id, chunk_index)` ditolak, penghapusan meeting cascades ke run dan chunk.

## Entity yang belum ada

`transcript_segments`, `meeting_speakers`, `meeting_topics`, `meeting_decisions`, `meeting_action_items`, `meeting_risks`, `meeting_questions`, `meeting_ai_runs`, dan `meeting_artifacts` masih kandidat. Struktur, index, key idempotency, serta retensinya harus diputuskan lewat desain fase terkait; lihat [Target Architecture](10_TARGET_ARCHITECTURE.md).

## Aturan perubahan schema

1. Gunakan migration baru; jangan menyunting migration terpasang untuk mengubah production.
2. Pertahankan transcript/Markdown dan status yang dikonsumsi caller lama selama fase kompatibilitas.
3. Terapkan pola additive dahulu, backfill terukur, lalu pindahkan read/write setelah verifikasi.
4. Tentukan foreign key, unique key, index, satuan waktu, dan perilaku penghapusan sebelum menulis migration.
5. Uji SQLite untuk regresi cepat dan MySQL/MariaDB untuk constraint, locking, serta query yang bergantung engine.
6. Rollback kode tidak identik dengan rollback schema. Hindari `migrate:fresh` atau penghapusan kolom berisi hasil baru pada database yang dipakai pengguna.

Rencana penerapan bertahap: [Roadmap](11_IMPLEMENTATION_ROADMAP.md). Kontrol akses dan retensi: [Security](07_SECURITY.md).
