<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Jadwal pemeliharaan. Aktifkan dengan cron satu baris:
 *   * * * * * cd /path/app && php artisan schedule:run >> /dev/null 2>&1
 * Tanpa cron, seluruh perintah tetap dapat dijalankan manual.
 * Lihat docs/adr/0006-retensi-artefak-dan-penjadwalan-recovery.md.
 */
Schedule::command('mom:recover-transcriptions')->everyTenMinutes()->withoutOverlapping();
Schedule::command('mom:prune-chunk-artifacts')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('mom:prune-meeting-audio')->dailyAt('03:30')->withoutOverlapping();
