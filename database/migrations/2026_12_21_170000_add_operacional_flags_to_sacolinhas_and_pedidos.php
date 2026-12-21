<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sacolinhas')) {
            Schema::table('sacolinhas', function (Blueprint $table) {
                if (!Schema::hasColumn('sacolinhas', 'separado_em')) {
                    $table->timestamp('separado_em')->nullable()->after('obs');
                }
                if (!Schema::hasColumn('sacolinhas', 'separado_por')) {
                    $table->unsignedBigInteger('separado_por')->nullable()->after('separado_em');
                }
            });
        }

        if (Schema::hasTable('pedidos')) {
            Schema::table('pedidos', function (Blueprint $table) {
                if (!Schema::hasColumn('pedidos', 'embalado_em')) {
                    $table->timestamp('embalado_em')->nullable()->after('data_envio');
                }
                if (!Schema::hasColumn('pedidos', 'embalado_por')) {
                    $table->unsignedBigInteger('embalado_por')->nullable()->after('embalado_em');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sacolinhas')) {
            Schema::table('sacolinhas', function (Blueprint $table) {
                if (Schema::hasColumn('sacolinhas', 'separado_por')) {
                    $table->dropColumn('separado_por');
                }
                if (Schema::hasColumn('sacolinhas', 'separado_em')) {
                    $table->dropColumn('separado_em');
                }
            });
        }

        if (Schema::hasTable('pedidos')) {
            Schema::table('pedidos', function (Blueprint $table) {
                if (Schema::hasColumn('pedidos', 'embalado_por')) {
                    $table->dropColumn('embalado_por');
                }
                if (Schema::hasColumn('pedidos', 'embalado_em')) {
                    $table->dropColumn('embalado_em');
                }
            });
        }
    }
};
