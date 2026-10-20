<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_transcription_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run_id')->unique();
            $table->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
            $table->string('status', 32)->default('pending');
            $table->string('follow_up', 32)->default('none');
            $table->string('source_audio_path')->nullable();
            $table->unsignedInteger('total_chunks')->default(0);
            $table->unsignedInteger('completed_chunks')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['meeting_id', 'status']);
        });

        Schema::create('meeting_transcription_chunks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('run_id');
            $table->unsignedInteger('chunk_index');
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->string('path')->nullable();
            $table->longText('transcript')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->foreign('run_id')
                ->references('run_id')
                ->on('meeting_transcription_runs')
                ->cascadeOnDelete();

            $table->unique(['run_id', 'chunk_index']);
            $table->index(['status', 'claimed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_transcription_chunks');
        Schema::dropIfExists('meeting_transcription_runs');
    }
};
