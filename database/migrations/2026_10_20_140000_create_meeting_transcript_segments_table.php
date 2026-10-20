<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_transcript_segments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
            $table->uuid('run_id')->nullable();
            $table->unsignedInteger('seq');
            $table->unsignedInteger('start_ms')->nullable();
            $table->unsignedInteger('end_ms')->nullable();
            $table->text('text');
            $table->string('speaker')->nullable();
            $table->timestamps();

            $table->unique(['meeting_id', 'seq']);
            $table->index('run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_transcript_segments');
    }
};
