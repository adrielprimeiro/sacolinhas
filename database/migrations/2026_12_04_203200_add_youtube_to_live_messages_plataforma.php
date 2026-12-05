<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `live_messages` MODIFY COLUMN `plataforma` ENUM('instagram', 'tiktok', 'youtube') NOT NULL");
        }
    }

    public function down(): void
    {
        // Mantido como no-op para não truncar mensagens já salvas do YouTube
    }
};
