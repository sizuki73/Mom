<?php

namespace App\Services;

use App\Models\Meeting;
use App\Models\TranscriptionRun;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus seluruh artefak berkas milik seorang pengguna.
 *
 * Penghapusan baris database memakai cascade, tetapi berkas di storage tidak
 * ikut terhapus. Service ini menutup celah tersebut: audio, PDF, dan artefak
 * chunk milik meeting pengguna dihapus sebelum/bersamaan dengan user.
 */
class UserFilePurger
{
    /**
     * Hapus semua berkas milik meeting milik user.
     *
     * @return int jumlah berkas yang dihapus
     */
    public function purgeForUser(User $user): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;

        $meetingIds = Meeting::query()
            ->where('user_id', $user->id)
            ->pluck('id');

        if ($meetingIds->isEmpty()) {
            return 0;
        }

        $paths = Meeting::query()
            ->whereIn('id', $meetingIds)
            ->get(['audio_path', 'pdf_path']);

        $files = $paths
            ->flatMap(fn (Meeting $meeting) => array_filter([$meeting->audio_path, $meeting->pdf_path]))
            ->unique()
            ->values();

        foreach ($files as $file) {
            if ($disk->exists($file)) {
                $disk->delete($file);
                $deleted++;
            }
        }

        // Artefak chunk per run transkripsi milik meeting pengguna.
        $runIds = TranscriptionRun::query()
            ->whereIn('meeting_id', $meetingIds)
            ->pluck('run_id');

        foreach ($runIds as $runId) {
            $directory = 'chunks/'.$runId;

            if ($disk->exists($directory)) {
                $disk->deleteDirectory($directory);
                $deleted++;
            }
        }

        return $deleted;
    }
}
