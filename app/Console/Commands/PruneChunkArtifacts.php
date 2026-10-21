<?php

namespace App\Console\Commands;

use App\Models\TranscriptionRun;
use App\Services\ChunkedUploadStore;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Membersihkan artefak chunk yang tidak lagi dibutuhkan.
 *
 * Direktori di bawah `chunks/` dihapus bila run-nya tidak ada, sudah berhasil,
 * sudah digantikan, atau sudah gagal melewati ambang usia. Run yang masih
 * diproses tidak pernah tersentuh. Lihat
 * docs/adr/0006-retensi-artefak-dan-penjadwalan-recovery.md.
 */
class PruneChunkArtifacts extends Command
{
    protected $signature = 'mom:prune-chunk-artifacts
                            {--older-than-days=7 : Umur minimum run gagal (hari) sebelum artefaknya dihapus}
                            {--staging-older-than-hours=24 : Umur minimum berkas staging unggahan (jam) sebelum dihapus}
                            {--limit=200 : Maksimum direktori yang diproses per eksekusi}
                            {--dry-run : Tampilkan rencana tanpa menghapus apa pun}';

    protected $description = 'Hapus artefak chunk transkripsi dan staging unggahan yang orphan atau kedaluwarsa';

    public function handle(): int
    {
        $olderThanDays = max(0, (int) $this->option('older-than-days'));
        $stagingHours = max(0, (int) $this->option('staging-older-than-hours'));
        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $disk = Storage::disk('local');
        $root = 'chunks';

        $stagingRemoved = $this->pruneStaging($disk, $stagingHours, $dryRun);

        if (! $disk->exists($root)) {
            $this->info('Tidak ada direktori chunks — tidak ada yang dibersihkan.');
            $this->info("Staging: {$stagingRemoved} berkas dihapus.");

            return self::SUCCESS;
        }

        $directories = $disk->directories($root);
        $processed = 0;
        $removed = 0;
        $kept = 0;

        foreach ($directories as $directory) {
            if ($processed >= $limit) {
                $this->warn("Batas {$limit} direktori tercapai; jalankan lagi untuk sisanya.");

                break;
            }

            $processed++;

            $name = basename(str_replace('\\', '/', $directory));

            if ($this->isUnsafeName($name)) {
                $this->warn("Melewati nama direktori yang tidak aman: {$name}");

                continue;
            }

            $run = TranscriptionRun::query()->where('run_id', $name)->first();

            if ($run !== null && ! $this->isRemovable($run, $olderThanDays)) {
                $kept++;

                continue;
            }

            $this->line($dryRun
                ? "Akan dihapus: {$directory}"
                : "Menghapus: {$directory}");

            if ($dryRun) {
                $removed++;

                continue;
            }

            $disk->deleteDirectory($directory);
            $removed++;
        }

        $this->info(sprintf(
            'Selesai. %d direktori diperiksa, %d dihapus, %d dipertahankan. Staging: %d berkas dihapus.',
            $processed,
            $removed,
            $kept,
            $stagingRemoved,
        ));

        return self::SUCCESS;
    }

    /**
     * Hapus berkas staging unggahan yang sudah lama tidak diperbarui.
     *
     * Berkas `.part` yang tertinggal karena unggahan gagal/dibatalkan dapat
     * berukuran ratusan MB dan menahan kuota. Berkas yang masih aktif diunggah
     * terus diperbarui mtime-nya, sehingga tidak tersentuh ambang ini.
     */
    private function pruneStaging(FilesystemAdapter $disk, int $hours, bool $dryRun): int
    {
        $root = ChunkedUploadStore::STAGING_DIR;

        if (! $disk->exists($root)) {
            return 0;
        }

        $cutoff = now()->subHours($hours)->getTimestamp();
        $removed = 0;

        foreach ($disk->files($root) as $file) {
            $normalized = str_replace('\\', '/', $file);

            if (! str_ends_with($normalized, '.part') || dirname($normalized) !== $root) {
                continue;
            }

            if ($disk->lastModified($file) > $cutoff) {
                continue;
            }

            $this->line(($dryRun ? 'Akan dihapus: ' : 'Menghapus: ').$file);

            if (! $dryRun) {
                $disk->delete($file);
            }

            $removed++;
        }

        return $removed;
    }

    /**
     * Run boleh dibersihkan bila sudah terminal atau sudah cukup tua.
     */
    private function isRemovable(TranscriptionRun $run, int $olderThanDays): bool
    {
        return match ($run->status) {
            TranscriptionRun::STATUS_SUCCEEDED,
            TranscriptionRun::STATUS_SUPERSEDED => true,
            TranscriptionRun::STATUS_FAILED => $olderThanDays === 0
                || $run->updated_at?->lessThanOrEqualTo(now()->subDays($olderThanDays)) === true,
            default => false,
        };
    }

    /**
     * Nama direktori dengan pemisah path ditolak agar sweep tidak keluar
     * dari direktori target.
     */
    private function isUnsafeName(string $name): bool
    {
        return $name === ''
            || $name === '.'
            || $name === '..'
            || str_contains($name, '/')
            || str_contains($name, '\\')
            || str_contains($name, '..');
    }
}
