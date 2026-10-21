<?php

namespace App\Services;

use App\Exceptions\InsufficientStorageException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Penyimpanan berkas audio yang diunggah secara bertahap (chunked upload).
 *
 * Setiap bagian diterima sebagai permintaan terpisah lalu digabung append ke
 * berkas staging. Ini membuat unggahan berkas besar:
 * - tidak terpakai batas `post_max_size` per permintaan;
 * - dapat diulang bila koneksi terputus di tengah jalan;
 * - menampilkan progres yang akurat per bagian.
 *
 * `upload_id` bernilai acak dan tidak dapat ditebak; berkas staging tidak
 * boleh diakses tanpa pemeriksaan kepemilikan.
 */
class ChunkedUploadStore
{
    /** Folder staging di disk privat. */
    public const string STAGING_DIR = 'uploads/staging';

    /** Ukuran bagian default saat pemotongan otomatis di browser (5 MB). */
    public const int DEFAULT_CHUNK_BYTES = 5 * 1024 * 1024;

    /**
     * Buat id unggahan baru.
     */
    public function newUploadId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Path relatif berkas staging untuk sebuah id unggahan.
     *
     * Id pengguna disertakan agar satu pengguna tidak dapat menebak atau
     * menyisipkan bagian ke unggahan pengguna lain.
     */
    public function stagingPath(int $userId, string $uploadId): string
    {
        return self::STAGING_DIR.'/'.$userId.'-'.$this->safeName($uploadId).'.part';
    }

    /**
     * Gabungkan satu bagian ke berkas staging.
     *
     * Penulisan memakai stream pada posisi akhir berkas agar data biner
     * tidak diubah (metode `append()` menambahkan separator dan merusak
     * berkas audio).
     *
     * @return int jumlah byte yang sudah diterima untuk unggahan ini
     */
    public function appendChunk(int $userId, string $uploadId, string $chunkPath): int
    {
        $disk = Storage::disk('local');
        $target = $this->stagingPath($userId, $uploadId);

        $absolute = $disk->path($target);
        $directory = dirname($absolute);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Tidak dapat membuat direktori staging: {$directory}");
        }

        $source = @fopen($chunkPath, 'rb');

        if ($source === false) {
            throw new \RuntimeException('Bagian berkas tidak dapat dibaca.');
        }

        // Mode 'ab' membuka berkas untuk append tanpa menimpa isi yang ada.
        $handle = @fopen($absolute, 'ab');

        if ($handle === false) {
            fclose($source);

            throw new \RuntimeException('Gagal menyimpan bagian berkas.');
        }

        $failure = null;

        try {
            $copied = stream_copy_to_stream($source, $handle);
        } catch (\Throwable $e) {
            $failure = $e;
            $copied = false;
        } finally {
            fclose($source);
            fclose($handle);
        }

        if ($failure !== null || $copied === false) {
            // Bagian yang setengah tertulis tidak boleh dipertahankan: unggahan
            // berikutnya memakai id baru, dan sisa berkas hanya memakan kuota.
            @unlink($absolute);

            $message = $failure?->getMessage() ?? (error_get_last()['message'] ?? '');

            if ($this->isStorageExhausted($message)) {
                throw new InsufficientStorageException('Kuota penyimpanan server habis saat menyimpan audio.', 0, $failure);
            }

            throw new \RuntimeException('Gagal menyimpan bagian berkas.', 0, $failure);
        }

        return (int) $disk->size($target);
    }

    /**
     * Pindahkan berkas staging menjadi berkas final.
     *
     * @return string path relatif berkas final
     */
    public function finalize(int $userId, string $uploadId, string $extension): string
    {
        $disk = Storage::disk('local');
        $staging = $this->stagingPath($userId, $uploadId);

        if (! $disk->exists($staging)) {
            throw new \RuntimeException('Berkas unggahan tidak ditemukan atau sudah selesai.');
        }

        $target = 'uploads/meetings/'.Str::uuid().'.'.$extension;
        $disk->move($staging, $target);

        return $target;
    }

    /**
     * Hapus berkas staging (dipakai saat unggahan gagal atau dibatalkan).
     */
    public function discard(int $userId, string $uploadId): void
    {
        Storage::disk('local')->delete($this->stagingPath($userId, $uploadId));
    }

    /**
     * Nama berkas staging dibersihkan agar tidak keluar dari folder target.
     */
    private function safeName(string $uploadId): string
    {
        $name = preg_replace('/[^A-Za-z0-9\-]/', '', $uploadId) ?? '';

        if ($name === '') {
            throw new \RuntimeException('Id unggahan tidak valid.');
        }

        return $name;
    }

    /**
     * Deteksi kegagalan tulis karena kuota/ruang penyimpanan habis.
     */
    private function isStorageExhausted(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'disk quota exceeded')
            || str_contains($message, 'no space left on device')
            || str_contains($message, 'errno=122')
            || str_contains($message, 'errno=28');
    }
}
