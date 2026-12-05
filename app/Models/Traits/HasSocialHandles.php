<?php

namespace App\Models\Traits;

use App\Models\UserSocialHandle;
use Illuminate\Support\Facades\Schema;

trait HasSocialHandles
{
    protected static bool $syncingSocialHandles = false;
    protected static ?bool $hasSocialHandlesTableCache = null;

    public static function hasSocialHandlesTable(): bool
    {
        if (self::$hasSocialHandlesTableCache === null) {
            self::$hasSocialHandlesTableCache = Schema::hasTable('user_social_handles');
        }
        return self::$hasSocialHandlesTableCache;
    }

    public function socialHandles()
    {
        return $this->hasMany(UserSocialHandle::class, 'user_id')
            ->orderByDesc('is_primary')
            ->orderBy('id');
    }

    /**
     * Anexa um handle social ao usuário sem apagar os já existentes.
     * Se ainda não houver principal nessa plataforma, define como principal e sincroniza a coluna legada em users.
     */
    public function attachSocialHandle(string $platform, ?string $username, bool $makePrimary = false): ?UserSocialHandle
    {
        $plat = UserSocialHandle::normalizePlatform($platform);
        $clean = UserSocialHandle::normalizeUsername($username);
        if (!$clean || !$this->id) {
            return null;
        }

        if (!self::hasSocialHandlesTable()) {
            if (empty($this->{$plat}) || $makePrimary) {
                $this->forceFill([$plat => $clean])->saveQuietly();
            }
            return null;
        }

        $norm = UserSocialHandle::normalizeKey($clean);
        $compact = UserSocialHandle::compactKey($clean);

        $existing = UserSocialHandle::where('user_id', $this->id)
            ->where('plataforma', $plat)
            ->where('username_normalized', $norm)
            ->first();

        $hasPrimary = UserSocialHandle::where('user_id', $this->id)
            ->where('plataforma', $plat)
            ->where('is_primary', true)
            ->exists();

        if ($existing) {
            $updates = [
                'username' => $clean,
                'username_compact' => $compact,
                'updated_at' => now(),
            ];
            if ($makePrimary || !$hasPrimary) {
                if ($makePrimary) {
                    UserSocialHandle::where('user_id', $this->id)
                        ->where('plataforma', $plat)
                        ->where('id', '!=', $existing->id)
                        ->update(['is_primary' => false]);
                }
                $updates['is_primary'] = true;
            }
            $existing->update($updates);
            $handle = $existing;
        } else {
            $shouldBePrimary = $makePrimary || !$hasPrimary;
            if ($shouldBePrimary) {
                UserSocialHandle::where('user_id', $this->id)
                    ->where('plataforma', $plat)
                    ->update(['is_primary' => false]);
            }

            $handle = UserSocialHandle::create([
                'user_id' => $this->id,
                'plataforma' => $plat,
                'username' => $clean,
                'username_normalized' => $norm,
                'username_compact' => $compact,
                'is_primary' => $shouldBePrimary,
            ]);
        }

        $this->syncLegacySocialColumnsFromHandles();

        return $handle;
    }

    /**
     * Sincroniza completamente os handles de uma ou mais plataformas para o usuário.
     * Ex: ['instagram' => ['ig1', 'ig2'], 'youtube' => ['yt1'], 'tiktok' => ['tt1']]
     */
    public function syncSocialHandles(array $handlesByPlatform): void
    {
        if (!$this->id) {
            return;
        }

        if (!self::hasSocialHandlesTable()) {
            $legacyUpdates = [];
            foreach (UserSocialHandle::PLATFORMS as $plat) {
                if (!array_key_exists($plat, $handlesByPlatform)) {
                    continue;
                }
                $list = UserSocialHandle::parseMultipleInput($handlesByPlatform[$plat]);
                $legacyUpdates[$plat] = $list[0] ?? null;
            }
            if (!empty($legacyUpdates)) {
                $this->forceFill($legacyUpdates)->saveQuietly();
            }
            return;
        }

        self::$syncingSocialHandles = true;
        try {
            foreach (UserSocialHandle::PLATFORMS as $plat) {
                if (!array_key_exists($plat, $handlesByPlatform)) {
                    continue;
                }

                $cleanList = UserSocialHandle::parseMultipleInput($handlesByPlatform[$plat]);
                $keepNormalized = [];

                foreach ($cleanList as $idx => $cleanUsername) {
                    $norm = UserSocialHandle::normalizeKey($cleanUsername);
                    $compact = UserSocialHandle::compactKey($cleanUsername);
                    if (!$norm) {
                        continue;
                    }
                    $keepNormalized[] = $norm;

                    UserSocialHandle::updateOrCreate(
                        [
                            'user_id' => $this->id,
                            'plataforma' => $plat,
                            'username_normalized' => $norm,
                        ],
                        [
                            'username' => $cleanUsername,
                            'username_compact' => $compact,
                            'is_primary' => ($idx === 0),
                        ]
                    );
                }

                $deleteQuery = UserSocialHandle::where('user_id', $this->id)
                    ->where('plataforma', $plat);
                if (!empty($keepNormalized)) {
                    $deleteQuery->whereNotIn('username_normalized', $keepNormalized);
                }
                $deleteQuery->delete();
            }

            $this->syncLegacySocialColumnsFromHandles();
            $this->unsetRelation('socialHandles');
        } finally {
            self::$syncingSocialHandles = false;
        }
    }

    /**
     * Mantém users.instagram, users.tiktok e users.youtube sincronizados com os handles principais.
     */
    public function syncLegacySocialColumnsFromHandles(): void
    {
        if (!$this->id || !self::hasSocialHandlesTable()) {
            return;
        }

        $handles = UserSocialHandle::where('user_id', $this->id)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->groupBy('plataforma');

        $updates = [];
        foreach (UserSocialHandle::PLATFORMS as $plat) {
            $group = $handles->get($plat);
            $primary = $group ? $group->first() : null;
            if ($primary && !$primary->is_primary) {
                $primary->update(['is_primary' => true]);
            }
            $expected = $primary ? $primary->username : null;
            if (($this->attributes[$plat] ?? null) !== $expected) {
                $updates[$plat] = $expected;
            }
        }

        if (!empty($updates)) {
            $prev = self::$syncingSocialHandles;
            self::$syncingSocialHandles = true;
            try {
                $this->forceFill($updates)->saveQuietly();
            } finally {
                self::$syncingSocialHandles = $prev;
            }
        }
    }

    /**
     * Garante que valores salvos nas colunas legadas (instagram, tiktok, youtube)
     * também existam em user_social_handles.
     */
    public function ensureLegacyColumnsMirroredToHandles(): void
    {
        if (self::$syncingSocialHandles || !$this->id || !self::hasSocialHandlesTable()) {
            return;
        }

        self::$syncingSocialHandles = true;
        try {
            foreach (UserSocialHandle::PLATFORMS as $plat) {
                $clean = UserSocialHandle::normalizeUsername($this->attributes[$plat] ?? null);
                if (!$clean) {
                    continue;
                }
                $norm = UserSocialHandle::normalizeKey($clean);
                $compact = UserSocialHandle::compactKey($clean);

                $exists = UserSocialHandle::where('user_id', $this->id)
                    ->where('plataforma', $plat)
                    ->where('username_normalized', $norm)
                    ->exists();

                if (!$exists) {
                    $hasPrimary = UserSocialHandle::where('user_id', $this->id)
                        ->where('plataforma', $plat)
                        ->where('is_primary', true)
                        ->exists();

                    UserSocialHandle::create([
                        'user_id' => $this->id,
                        'plataforma' => $plat,
                        'username' => $clean,
                        'username_normalized' => $norm,
                        'username_compact' => $compact,
                        'is_primary' => !$hasPrimary,
                    ]);
                }
            }
        } finally {
            self::$syncingSocialHandles = false;
        }
    }

    /**
     * Retorna array agrupado por plataforma: ['instagram' => [...], 'tiktok' => [...], 'youtube' => [...]]
     */
    public function getHandlesByPlatform(): array
    {
        $grouped = [
            'instagram' => [],
            'tiktok' => [],
            'youtube' => [],
        ];

        $handles = $this->relationLoaded('socialHandles')
            ? $this->socialHandles
            : (self::hasSocialHandlesTable() ? $this->socialHandles()->get() : collect());

        $seen = ['instagram' => [], 'tiktok' => [], 'youtube' => []];

        foreach ($handles as $h) {
            $plat = UserSocialHandle::normalizePlatform($h->plataforma);
            $key = $h->username_normalized ?: UserSocialHandle::normalizeKey($h->username);
            if (!$key || isset($seen[$plat][$key])) {
                continue;
            }
            $seen[$plat][$key] = true;
            $grouped[$plat][] = $h->username;
        }

        // Fallback seguro caso a coluna legada esteja preenchida mas ainda não espelhada
        foreach (UserSocialHandle::PLATFORMS as $plat) {
            $clean = UserSocialHandle::normalizeUsername($this->{$plat} ?? null);
            if ($clean) {
                $key = UserSocialHandle::normalizeKey($clean);
                if ($key && !isset($seen[$plat][$key])) {
                    array_unshift($grouped[$plat], $clean);
                }
            }
        }

        return $grouped;
    }

    /**
     * Retorna lista serializada pronta para JSON/frontend.
     */
    public function getSerializedSocialHandles(): array
    {
        $byPlat = $this->getHandlesByPlatform();
        $list = [];
        foreach (['instagram', 'youtube', 'tiktok'] as $plat) {
            foreach ($byPlat[$plat] as $idx => $username) {
                $list[] = [
                    'plataforma' => $plat,
                    'username' => $username,
                    'is_primary' => $idx === 0,
                    'url' => UserSocialHandle::buildProfileUrl($plat, $username),
                ];
            }
        }
        return $list;
    }

    public function getYoutubeUrlAttribute(): ?string
    {
        return UserSocialHandle::buildProfileUrl('youtube', $this->youtube ?? null);
    }

    public function temYoutube(): bool
    {
        if (!empty($this->youtube)) {
            return true;
        }
        $byPlat = $this->getHandlesByPlatform();
        return !empty($byPlat['youtube']);
    }
}
