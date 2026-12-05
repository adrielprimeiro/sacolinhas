<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'youtube')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('youtube', 255)->nullable()->after('tiktok');
                $table->index('youtube', 'users_youtube_idx');
            });
        }

        if (!Schema::hasTable('user_social_handles')) {
            Schema::create('user_social_handles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('plataforma', 32); // instagram, tiktok, youtube
                $table->string('username', 255);
                $table->string('username_normalized', 191);
                $table->string('username_compact', 191)->default('');
                $table->boolean('is_primary')->default(false);
                $table->timestamps();

                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->onDelete('cascade');

                $table->unique(['user_id', 'plataforma', 'username_normalized'], 'ush_user_plat_norm_unique');
                $table->index(['plataforma', 'username_normalized'], 'ush_plat_norm_idx');
                $table->index('username_normalized', 'ush_norm_idx');
                $table->index('username_compact', 'ush_compact_idx');
                $table->index('user_id', 'ush_user_idx');
            });
        }

        // Backfill de todos os handles existentes em users (instagram, tiktok, youtube)
        $now = now();
        $normalize = static function (?string $raw): ?array {
            if ($raw === null) {
                return null;
            }
            $clean = preg_replace('/\s+/u', ' ', trim(ltrim(trim($raw), '@')));
            if ($clean === '' || $clean === null) {
                return null;
            }
            $norm = mb_substr(mb_strtolower($clean, 'UTF-8'), 0, 191, 'UTF-8');
            $compact = mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', $norm) ?? '', 0, 191, 'UTF-8');
            return [
                'username' => mb_substr($clean, 0, 255, 'UTF-8'),
                'username_normalized' => $norm,
                'username_compact' => $compact,
            ];
        };

        DB::table('users')
            ->select(['id', 'instagram', 'tiktok', 'youtube'])
            ->where(function ($q) {
                $q->where(function ($s) {
                    $s->whereNotNull('instagram')->where('instagram', '!=', '');
                })->orWhere(function ($s) {
                    $s->whereNotNull('tiktok')->where('tiktok', '!=', '');
                })->orWhere(function ($s) {
                    $s->whereNotNull('youtube')->where('youtube', '!=', '');
                });
            })
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($normalize, $now) {
                $batch = [];
                foreach ($users as $u) {
                    foreach (['instagram', 'tiktok', 'youtube'] as $platform) {
                        $parsed = $normalize($u->{$platform} ?? null);
                        if (!$parsed) {
                            continue;
                        }
                        $batch[] = [
                            'user_id' => $u->id,
                            'plataforma' => $platform,
                            'username' => $parsed['username'],
                            'username_normalized' => $parsed['username_normalized'],
                            'username_compact' => $parsed['username_compact'],
                            'is_primary' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
                if (!empty($batch)) {
                    DB::table('user_social_handles')->insertOrIgnore($batch);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_social_handles');

        if (Schema::hasColumn('users', 'youtube')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex('users_youtube_idx');
                $table->dropColumn('youtube');
            });
        }
    }
};
