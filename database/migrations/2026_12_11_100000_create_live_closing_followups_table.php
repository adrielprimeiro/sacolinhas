<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('live_closing_followups')) {
            return;
        }

        Schema::create('live_closing_followups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('live_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('flow', 32)->nullable();
            $table->string('status', 32)->default('active')->index();
            $table->string('pause_reason', 255)->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->decimal('live_total', 10, 2)->default(0);
            $table->timestamp('stage1_sent_at')->nullable()->index();
            $table->timestamp('stage2_opened_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('unopened_reminder_sent_at')->nullable();
            $table->timestamp('touch1_sent_at')->nullable();
            $table->timestamp('touch2_sent_at')->nullable();
            $table->timestamp('expired_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['live_id', 'user_id'], 'live_closing_followups_live_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_closing_followups');
    }
};
