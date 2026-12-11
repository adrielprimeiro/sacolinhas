<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sacolinha_expiry_reminders')) {
            return;
        }

        Schema::create('sacolinha_expiry_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->date('bag_opened_at')->index();
            $table->string('milestone', 16)->index(); // day_25, day_29, day_31
            $table->unsignedInteger('items_count')->default(0);
            $table->decimal('bag_total', 10, 2)->default(0);
            $table->string('channel_mode', 24)->default('template'); // template | free_24h
            $table->string('status', 24)->default('sent'); // sent | failed
            $table->string('message_sid', 120)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'bag_opened_at', 'milestone'], 'sacolinha_reminders_user_opened_milestone_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sacolinha_expiry_reminders');
    }
};
