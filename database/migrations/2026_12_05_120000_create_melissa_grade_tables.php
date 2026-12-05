<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('melissa_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->string('source', 40)->default('meninashoes')->index(); // meninashoes | manual_memory | google_lens | melissa_oficial
            $table->string('external_id', 100)->nullable()->unique();
            $table->string('codigo_ref', 24)->nullable()->index();
            $table->string('modelo', 255)->index();
            $table->string('cor', 150)->nullable();
            $table->string('cor_codigo', 40)->nullable();
            $table->string('nome_completo', 255)->nullable();
            $table->decimal('preco_site', 10, 2)->nullable();
            $table->string('product_url', 600)->nullable();
            $table->string('image_url', 600)->nullable();
            $table->string('local_image_path', 300)->nullable();
            $table->boolean('has_embedding')->default(false)->index();
            $table->boolean('is_memory')->default(false)->index();
            $table->unsignedInteger('times_matched')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('melissa_grade_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('titulo', 200);
            $table->string('parceiro', 120)->default('Clube Melissa Continente');
            $table->string('status', 30)->default('revisao')->index(); // processando | revisao | concluido | erro
            $table->unsignedInteger('total_imagens')->default(0);
            $table->unsignedInteger('total_pares')->default(0);
            $table->decimal('valor_total_ref', 12, 2)->default(0);
            $table->string('google_sheet_url', 500)->nullable();
            $table->text('log_resumo')->nullable();
            $table->timestamp('exported_at')->nullable();
            $table->timestamps();
        });

        Schema::create('melissa_grade_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('melissa_grade_batches')->cascadeOnDelete();
            $table->unsignedInteger('ordem')->default(1);
            $table->string('original_filename', 255);
            $table->string('print_image_path', 350);
            $table->string('crop_image_path', 350)->nullable();
            $table->foreignId('catalog_item_id')->nullable()->constrained('melissa_catalog_items')->nullOnDelete();
            $table->string('modelo', 255)->nullable();
            $table->string('codigo_ref', 24)->nullable();
            $table->string('cor', 150)->nullable();
            $table->decimal('preco_site', 10, 2)->nullable();
            $table->string('product_url', 600)->nullable();
            $table->string('matched_image_url', 600)->nullable();
            $table->string('match_source', 30)->default('unmatched'); // memory | catalog | google_lens | manual | unmatched
            $table->decimal('match_confidence', 5, 2)->default(0);
            $table->json('candidates_json')->nullable();
            $table->json('grade_json')->nullable();
            $table->unsignedInteger('grade_total_lido')->default(0);
            $table->unsignedInteger('grade_total_calculado')->default(0);
            $table->boolean('grade_divergencia')->default(false);
            $table->boolean('confirmado')->default(false);
            $table->boolean('memorizado')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('melissa_grade_batch_items');
        Schema::dropIfExists('melissa_grade_batches');
        Schema::dropIfExists('melissa_catalog_items');
    }
};
