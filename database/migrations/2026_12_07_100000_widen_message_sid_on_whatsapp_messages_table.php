<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_messages') && Schema::hasColumn('whatsapp_messages', 'message_sid')) {
            DB::statement('ALTER TABLE whatsapp_messages MODIFY message_sid VARCHAR(191) NULL');
        }
    }

    public function down(): void
    {
        // Não reduzimos o tamanho no rollback para evitar truncar wamids da Meta Cloud API
    }
};
