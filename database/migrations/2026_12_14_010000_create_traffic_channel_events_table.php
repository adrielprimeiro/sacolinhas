<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('traffic_channel_events')) {
            return;
        }

        Schema::create('traffic_channel_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 32); // visit, add_to_bag
            $table->string('source', 64);     // wa_sacolinha, wa_grupo_clube, wa_grupo_geral, ig_stories, ig_bio...
            $table->string('medium', 64)->nullable();
            $table->string('campaign', 120)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id', 100)->nullable();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->unsignedBigInteger('sacolinha_id')->nullable();
            $table->decimal('valor', 10, 2)->default(0);
            $table->string('landing_path', 255)->nullable();
            $table->timestamps();

            $table->index(['event_type', 'created_at'], 'tce_type_created_idx');
            $table->index(['source', 'event_type', 'created_at'], 'tce_src_type_created_idx');
            $table->index(['user_id', 'created_at'], 'tce_user_created_idx');
            $table->index(['sacolinha_id'], 'tce_sacolinha_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_channel_events');
    }
};
