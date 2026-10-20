<?php

namespace App\Console\Commands;

use App\Models\TranscriptionRun;
use Illuminate\Console\Command;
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
                            {--limit=200 : Maksimum direktori yang diproses per eksekusi}
                            {--dry-run : Tampilkan rencana tanpa menghapus apa pun}';

    protected $description = 'Hapus artefak chunk transkripsi yang orphan atau sudah tidak dibutuhkan';

    public function handle(): int
    {
        $olderThanDays = max(0, (int) $this->option('older-than-days'));
        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $disk = Storage::disk('local');
        $root = 'chunks';

        if (! $disk->exists($root)) {
            $this->info('Tidak ada direktori chunks — tidak ada yang dibersihkan.');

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
            'Selesai. %d direktori diperiksa, %d dihapus, %d dipertahankan.',
            $processed,
            $removed,
            $kept,
        ));

        return self::SUCCESS;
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
