<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Permite espelhar mensagens recebidas no WhatsApp ao vivo dentro do feed da live
        if (Schema::hasTable('live_messages')) {
            DB::statement("ALTER TABLE `live_messages` MODIFY COLUMN `plataforma` ENUM('instagram','tiktok','youtube','whatsapp') NOT NULL DEFAULT 'instagram'");
        }

        // 2. Fila e histórico de mensagens enviadas para os chats das lives (YouTube API oficial + Extensão Chrome IG/TikTok)
        if (!Schema::hasTable('live_chat_outbound_messages')) {
            Schema::create('live_chat_outbound_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('live_id');
                $table->string('platform', 32); // youtube, instagram, tiktok
                $table->string('target_username', 120)->nullable();
                $table->text('message');
                $table->string('reason', 40)->default('manual_broadcast'); // missing_phone, manual_broadcast, welcome_whatsapp
                $table->string('status', 24)->default('pending'); // pending, sent, failed
                $table->string('external_id', 160)->nullable();
                $table->string('error_message', 255)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->index(['live_id', 'platform', 'status'], 'lcom_live_plat_status_idx');
                $table->index(['live_id', 'target_username', 'reason'], 'lcom_dedup_user_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_chat_outbound_messages');
    }
};
