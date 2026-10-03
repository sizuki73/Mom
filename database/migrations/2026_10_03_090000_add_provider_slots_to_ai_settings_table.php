<?php

use App\Models\AiSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_settings', function (Blueprint $table): void {
            $table->string('provider_chat', 32)->nullable()->after('user_id');
            $table->string('provider_stt', 32)->nullable()->after('provider_chat');
            $table->string('stt_base_url', 500)->nullable()->after('base_url');
            $table->text('stt_api_key')->nullable()->after('api_key');
        });

        AiSetting::backfillLegacySlots();
    }

    public function down(): void
    {
        Schema::table('ai_settings', function (Blueprint $table): void {
            $table->dropColumn(['provider_chat', 'provider_stt', 'stt_base_url', 'stt_api_key']);
        });
    }
};
