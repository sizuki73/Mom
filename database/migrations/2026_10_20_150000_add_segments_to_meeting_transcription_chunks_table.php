<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meeting_transcription_chunks', function (Blueprint $table): void {
            // Durasi chunk menurut provider (ms); dipakai menghitung offset
            // waktu global saat segmen digabung.
            $table->unsignedInteger('duration_ms')->nullable()->after('path');

            // Segmen hasil STT per chunk, relatif terhadap awal chunk.
            $table->json('segments')->nullable()->after('duration_ms');
        });
    }

    public function down(): void
    {
        Schema::table('meeting_transcription_chunks', function (Blueprint $table): void {
            $table->dropColumn(['duration_ms', 'segments']);
        });
    }
};
