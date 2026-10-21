<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            // Berkas asli yang diunggah (mis. WAV). Dipakai selama konversi
            // berjalan, lalu dihapus setelah MP3 berhasil dibuat.
            $table->string('audio_source_path')->nullable()->after('audio_path');

            // Langkah lanjutan setelah transkripsi selesai: 'transcribe' atau 'generate'.
            $table->string('follow_up', 16)->default('transcribe')->after('audio_source_path');
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table): void {
            $table->dropColumn(['audio_source_path', 'follow_up']);
        });
    }
};
