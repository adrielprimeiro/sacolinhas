<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserSocialHandle extends Model
{
    use HasFactory;

    public const PLATFORMS = ['instagram', 'tiktok', 'youtube'];

    protected $table = 'user_social_handles';

    protected $fillable = [
        'user_id',
        'plataforma',
        'username',
        'username_normalized',
        'username_compact',
        'is_primary',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'is_primary' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function normalizePlatform(?string $platform): string
    {
        $plat = mb_strtolower(trim((string) $platform), 'UTF-8');
        if (str_contains($plat, 'tiktok') || $plat === 'tt') {
            return 'tiktok';
        }
        if (str_contains($plat, 'youtube') || $plat === 'yt') {
            return 'youtube';
        }
        return 'instagram';
    }

    public static function normalizeUsername(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim((string) $value);
        $clean = ltrim($clean, '@');
        $clean = preg_replace('/\s+/u', ' ', trim($clean));
        if ($clean === null || $clean === '') {
            return null;
        }
        return mb_substr($clean, 0, 255, 'UTF-8');
    }

    public static function normalizeKey(?string $value): ?string
    {
        $clean = self::normalizeUsername($value);
        if ($clean === null) {
            return null;
        }
        return mb_substr(mb_strtolower($clean, 'UTF-8'), 0, 191, 'UTF-8');
    }

    public static function compactKey(?string $value): string
    {
        $key = self::normalizeKey($value);
        if ($key === null) {
            return '';
        }
        $compact = preg_replace('/[^\p{L}\p{N}]+/u', '', $key);
        return mb_substr($compact ?? '', 0, 191, 'UTF-8');
    }

    /**
     * Divide strings múltiplas (ex: "maria.ig, maria.loja" ou quebras de linha) em lista limpa.
     * Preserva espaços internos (comum em nomes de canal do YouTube).
     */
    public static function parseMultipleInput($input): array
    {
        $rawList = is_array($input) ? $input : preg_split('/[,;\r\n]+/', (string) $input);
        $result = [];
        $seen = [];

        foreach ((array) $rawList as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $clean = self::normalizeUsername((string) $item);
            if ($clean === null) {
                continue;
            }
            $key = self::normalizeKey($clean);
            if ($key === null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $clean;
        }

        return $result;
    }

    public function getProfileUrlAttribute(): ?string
    {
        return self::buildProfileUrl($this->plataforma, $this->username);
    }

    public static function buildProfileUrl(?string $platform, ?string $username): ?string
    {
        $clean = self::normalizeUsername($username);
        if (!$clean) {
            return null;
        }

        return match (self::normalizePlatform($platform)) {
            'tiktok' => 'https://tiktok.com/@' . rawurlencode($clean),
            'youtube' => str_contains($clean, ' ')
                ? 'https://www.youtube.com/results?search_query=' . urlencode($clean)
                : 'https://www.youtube.com/@' . rawurlencode($clean),
            default => 'https://instagram.com/' . rawurlencode($clean),
        };
    }

    public static function platformLabel(?string $platform): string
    {
        return match (self::normalizePlatform($platform)) {
            'tiktok' => 'TikTok',
            'youtube' => 'YouTube',
            default => 'Instagram',
        };
    }
}
