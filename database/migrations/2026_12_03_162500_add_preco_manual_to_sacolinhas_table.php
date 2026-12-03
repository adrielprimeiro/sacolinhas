<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('sacolinhas', 'preco_manual')) {
            Schema::table('sacolinhas', function (Blueprint $table) {
                $table->boolean('preco_manual')->default(false)->after('price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sacolinhas', 'preco_manual')) {
            Schema::table('sacolinhas', function (Blueprint $table) {
                $table->dropColumn('preco_manual');
            });
        }
    }
};
