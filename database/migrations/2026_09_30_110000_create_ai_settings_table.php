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
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('base_url', 500)->default('http://localhost:20128/v1');
            $table->text('api_key')->nullable();
            $table->string('chat_model')->nullable();
            $table->string('stt_model')->nullable();
            $table->string('quality_tier_full', 32)->default('complex');
            $table->string('quality_tier_quick', 32)->default('quick');
            $table->string('rec_lang', 16)->default('id-ID');
            $table->timestamps();

            $table->unique('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_settings');
    }
};
