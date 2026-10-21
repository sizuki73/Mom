<?php

use Database\Migrations\CreateMeetingsTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menambah status 'converting' untuk fase konversi audio → MP3.
 *
 * Invariant ADR 0002 ("tidak ada perubahan enum meetings.status") dilonggarkan
 * oleh ADR 0007 karena Pipeline Konversi Audio memerlukan status khusus.
 *
 * Definisi enum ditulis ulang penuh agar sama persis dengan
 * {@see CreateMeetingsTable} — termasuk di SQLite, di mana
 * enum disimpan sebagai varchar dengan check constraint.
 */
return new class extends Migration
{
    private const array STATUSES = [
        'draft', 'queued', 'converting', 'transcribing', 'generating', 'done', 'failed',
    ];

    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            $table->enum('status', self::STATUSES)->default('draft')->change();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            $table->enum('status', [
                'draft', 'queued', 'transcribing', 'generating', 'done', 'failed',
            ])->default('draft')->change();
        });
    }
};
