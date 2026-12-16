<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('live_messages')) {
            DB::statement("ALTER TABLE `live_messages` MODIFY COLUMN `plataforma` ENUM('instagram','tiktok','youtube','whatsapp','instagram_dm') NOT NULL DEFAULT 'instagram'");
        }
    }

    public function down(): void
    {
        // Mantém compatibilidade sem perder registros existentes
    }
};
