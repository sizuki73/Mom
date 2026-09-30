<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->date('meeting_date')->nullable();
            $table->string('location')->nullable();
            $table->string('leader')->nullable();
            $table->string('notetaker')->nullable();
            $table->text('participants')->nullable();
            $table->text('agenda')->nullable();
            $table->string('start_time', 32)->nullable();
            $table->string('end_time', 32)->nullable();
            $table->string('duration', 64)->nullable();
            $table->string('audio_path')->nullable();
            $table->longText('transcript')->nullable();
            $table->longText('markdown')->nullable();
            $table->string('pdf_path')->nullable();
            $table->enum('status', ['draft', 'queued', 'transcribing', 'generating', 'done', 'failed'])->default('draft');
            $table->text('error_message')->nullable();
            $table->string('progress_note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meetings');
    }
};
