<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chat_comprovantes')) {
            Schema::create('chat_comprovantes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('whatsapp_message_id')->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->boolean('is_comprovante')->default(false)->index();
                $table->string('status_pagamento', 30)->nullable(); // concluido, agendado, outro
                $table->decimal('valor', 10, 2)->nullable()->index();
                $table->date('data_pagamento')->nullable()->index();
                $table->string('nome_pagador', 180)->nullable();
                $table->string('destinatario', 180)->nullable();
                $table->string('banco_origem', 100)->nullable();
                $table->string('observacao', 255)->nullable();
                $table->unsignedBigInteger('transacao_extrato_id')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_comprovantes');
    }
};
