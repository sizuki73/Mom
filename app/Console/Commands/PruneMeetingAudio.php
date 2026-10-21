<?php

namespace App\Console\Commands;

use App\Models\Meeting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Hapus audio MP3 hasil konversi yang sudah melewati masa retensi.
 *
 * Transcript, markdown, dan PDF tetap disimpan; hanya berkas audio yang
 * dihapus dan referensinya di meetings dikosongkan. Meeting yang masih
 * diproses tidak pernah disentuh. Lihat ADR 0009.
 */
class PruneMeetingAudio extends Command
{
    /** Status yang masih membutuhkan berkas audio. */
    private const ACTIVE_STATUSES = ['converting', 'queued', 'transcribing', 'generating'];

    protected $signature = 'mom:prune-meeting-audio
                            {--older-than-days=90 : Umur minimum berkas MP3 (hari) sebelum dihapus}
                            {--limit=500 : Maksimum berkas yang diperiksa per eksekusi}
                            {--dry-run : Tampilkan rencana tanpa menghapus apa pun}';

    protected $description = 'Hapus audio MP3 hasil konversi yang lebih tua dari masa retensi';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('older-than-days'));
        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $disk = Storage::disk('local');
        $directory = 'uploads/meetings';

        if (! $disk->exists($directory)) {
            $this->info('Tidak ada direktori audio — tidak ada yang dibersihkan.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days)->getTimestamp();
        $processed = 0;
        $removed = 0;
        $kept = 0;

        foreach ($disk->files($directory) as $file) {
            if ($processed >= $limit) {
                $this->warn("Batas {$limit} berkas tercapai; jalankan lagi untuk sisanya.");

                break;
            }

            $normalized = str_replace('\\', '/', $file);

            if (dirname($normalized) !== $directory || ! str_ends_with(strtolower($normalized), '.mp3')) {
                continue;
            }

            $processed++;

            if ($disk->lastModified($file) > $cutoff) {
                $kept++;

                continue;
            }

            $meetings = Meeting::query()
                ->where('audio_path', $file)
                ->orWhere('audio_source_path', $file)
                ->get();

            if ($meetings->contains(fn (Meeting $meeting): bool => in_array($meeting->status, self::ACTIVE_STATUSES, true))) {
                $kept++;

                continue;
            }

            $this->line(($dryRun ? 'Akan dihapus: ' : 'Menghapus: ').$file);

            if ($dryRun) {
                $removed++;

                continue;
            }

            $disk->delete($file);

            foreach ($meetings as $meeting) {
                $updates = [];

                if ($meeting->audio_path === $file) {
                    $updates['audio_path'] = null;
                }

                if ($meeting->audio_source_path === $file) {
                    $updates['audio_source_path'] = null;
                }

                if ($updates !== []) {
                    Meeting::query()->whereKey($meeting->id)->update($updates);
                }
            }

            $removed++;
        }

        $this->info(sprintf(
            'Selesai. %d berkas diperiksa, %d dihapus, %d dipertahankan.',
            $processed,
            $removed,
            $kept,
        ));

        return self::SUCCESS;
    }
}
