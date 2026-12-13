<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pedidos') && !Schema::hasColumn('pedidos', 'rastreio_notificado_em')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->timestamp('rastreio_notificado_em')->nullable()->after('codigo_rastreamento');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pedidos') && Schema::hasColumn('pedidos', 'rastreio_notificado_em')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->dropColumn('rastreio_notificado_em');
            });
        }
    }
};
