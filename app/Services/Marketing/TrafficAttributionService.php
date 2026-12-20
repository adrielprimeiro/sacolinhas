<?php

namespace App\Services\Marketing;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Rastreia cliques/visitas e peças extras adicionadas à sacolinha por canal de divulgação
 * (Sacolinha 1-a-1 Pré-PIX, Grupo Clube Mania, Grupo Geral WhatsApp, Instagram Stories/Bio).
 * Exclusivo Matriz (Minha Mania).
 */
class TrafficAttributionService
{
    public const SESSION_KEY = 'mm_traffic_attribution_v1';

    public const CHANNEL_LABELS = [
        'wa_sacolinha'   => 'Sacolinha 1-a-1 (Pré-PIX)',
        'wa_grupo_clube' => 'Grupo Clube Mania',
        'wa_grupo_geral' => 'Grupo Geral WhatsApp',
        'ig_reels_dm'    => 'Instagram Reels → Direct (DM)',
        'ig_stories'     => 'Instagram Stories',
        'ig_bio'         => 'Instagram Bio',
        'ig_reels'       => 'Instagram Reels',
        'tiktok'         => 'TikTok',
    ];

    public static function channelLabel(string $source): string
    {
        return self::CHANNEL_LABELS[$source] ?? ucfirst(str_replace('_', ' ', $source));
    }

    /**
     * Captura parâmetros UTM numa visita à Loja/Item e persiste na sessão + banco (ignorando crawlers de preview).
     */
    public function captureVisit(Request $request): void
    {
        try {
            $rawSource = trim((string) ($request->query('utm_source') ?? ''));
            if ($rawSource === '') {
                return;
            }

            // Ignora bots e crawlers de preview (ex: WhatsApp gerando miniatura ao colar link no grupo)
            $ua = (string) $request->userAgent();
            if ($ua === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|facebot|whatsapp|telegrambot|slackbot|discordbot|preview|curl|wget|headless/i', $ua)) {
                return;
            }

            $source = $this->sanitizeSlug($rawSource, 64);
            if ($source === '') {
                return;
            }

            $medium = $this->sanitizeSlug((string) ($request->query('utm_medium') ?? ''), 64) ?: null;
            $campaign = $this->sanitizeSlug((string) ($request->query('utm_campaign') ?? ''), 120) ?: null;

            $attribution = [
                'source'       => $source,
                'medium'       => $medium,
                'campaign'     => $campaign,
                'landing_path' => mb_substr($request->getRequestUri(), 0, 250),
                'captured_at'  => now()->toIso8601String(),
            ];

            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_KEY, $attribution);
            }

            if (!$this->tableReady()) {
                return;
            }

            $sessionId = $request->hasSession() ? (string) $request->session()->getId() : '';
            $dedupeKey = 'tce_visit:' . md5($sessionId . '|' . ($request->ip() ?? '') . '|' . $source . '|' . ($campaign ?? ''));
            if (!Cache::add($dedupeKey, 1, now()->addMinutes(30))) {
                return;
            }

            DB::table('traffic_channel_events')->insert([
                'event_type'   => 'visit',
                'source'       => $source,
                'medium'       => $medium,
                'campaign'     => $campaign,
                'user_id'      => auth()->id() ?: null,
                'session_id'   => $sessionId !== '' ? mb_substr($sessionId, 0, 100) : null,
                'item_id'      => null,
                'sacolinha_id' => null,
                'valor'        => 0,
                'landing_path' => $attribution['landing_path'],
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            Log::debug('TrafficAttributionService::captureVisit erro: ' . $e->getMessage());
        }
    }

    /**
     * Registra uma peça colocada na sacolinha pela loja online vinculada ao canal que trouxe a cliente.
     */
    public function recordAddToBag(
        Request $request,
        int $userId,
        int $itemId,
        ?int $sacolinhaId,
        float $valor
    ): void {
        try {
            if (!$this->tableReady()) {
                return;
            }

            $attr = $this->resolveAttributionForUser($request, $userId);
            if (!$attr || empty($attr['source'])) {
                return;
            }

            // Evita duplicidade se o mesmo item/sacolinha já foi atribuído
            if ($sacolinhaId) {
                $exists = DB::table('traffic_channel_events')
                    ->where('event_type', 'add_to_bag')
                    ->where('sacolinha_id', $sacolinhaId)
                    ->exists();
                if ($exists) {
                    return;
                }
            }

            $sessionId = $request->hasSession() ? (string) $request->session()->getId() : null;

            DB::table('traffic_channel_events')->insert([
                'event_type'   => 'add_to_bag',
                'source'       => $attr['source'],
                'medium'       => $attr['medium'] ?? null,
                'campaign'     => $attr['campaign'] ?? null,
                'user_id'      => $userId,
                'session_id'   => $sessionId ? mb_substr($sessionId, 0, 100) : null,
                'item_id'      => $itemId,
                'sacolinha_id' => $sacolinhaId,
                'valor'        => round(max(0.0, $valor), 2),
                'landing_path' => isset($attr['landing_path']) ? mb_substr((string) $attr['landing_path'], 0, 250) : null,
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            Log::debug('TrafficAttributionService::recordAddToBag erro: ' . $e->getMessage());
        }
    }

    /**
     * Retorna métricas consolidadas por canal nos últimos N dias.
     */
    public function getDashboardStats(int $days = 30): array
    {
        $since = now()->subDays($days);
        $channels = [];

        foreach (['wa_sacolinha', 'wa_grupo_clube', 'wa_grupo_geral', 'ig_reels_dm', 'ig_stories', 'ig_bio'] as $key) {
            $channels[$key] = [
                'source'        => $key,
                'label'         => self::channelLabel($key),
                'visits'        => 0,
                'bag_items'     => 0,
                'bag_buyers'    => 0,
                'bag_value'     => 0.0,
            ];
        }

        if ($this->tableReady()) {
            $rows = DB::table('traffic_channel_events')
                ->where('created_at', '>=', $since)
                ->selectRaw("
                    source,
                    SUM(CASE WHEN event_type = 'visit' THEN 1 ELSE 0 END) as visits,
                    SUM(CASE WHEN event_type = 'add_to_bag' THEN 1 ELSE 0 END) as bag_items,
                    COUNT(DISTINCT CASE WHEN event_type = 'add_to_bag' THEN user_id ELSE NULL END) as bag_buyers,
                    COALESCE(SUM(CASE WHEN event_type = 'add_to_bag' THEN valor ELSE 0 END), 0) as bag_value
                ")
                ->groupBy('source')
                ->get();

            foreach ($rows as $row) {
                $src = (string) $row->source;
                if (!isset($channels[$src])) {
                    $channels[$src] = [
                        'source'     => $src,
                        'label'      => self::channelLabel($src),
                        'visits'     => 0,
                        'bag_items'  => 0,
                        'bag_buyers' => 0,
                        'bag_value'  => 0.0,
                    ];
                }
                $channels[$src]['visits'] = (int) $row->visits;
                $channels[$src]['bag_items'] = (int) $row->bag_items;
                $channels[$src]['bag_buyers'] = (int) $row->bag_buyers;
                $channels[$src]['bag_value'] = round((float) $row->bag_value, 2);
            }
        }

        $upsellSent = (int) DB::table('whatsapp_messages')
            ->where('account_sid', 'meta_cloud')
            ->where('message_type', 'upsell_size')
            ->where('status', '!=', 'failed')
            ->where('created_at', '>=', $since)
            ->count();

        $upsellShortClicks = 0;
        if (Schema::hasTable('portal_short_links')) {
            $upsellShortClicks = (int) DB::table('portal_short_links')
                ->where('redirect_path', 'like', '%utm_source=wa_sacolinha%')
                ->where('created_at', '>=', $since)
                ->sum('clicks');
        }

        $totals = [
            'visits'             => array_sum(array_column($channels, 'visits')),
            'bag_items'          => array_sum(array_column($channels, 'bag_items')),
            'bag_value'          => round(array_sum(array_column($channels, 'bag_value')), 2),
            'upsell_sent'        => $upsellSent,
            'upsell_link_clicks' => $upsellShortClicks,
        ];

        $recentConversions = [];
        if ($this->tableReady()) {
            $recentConversions = DB::table('traffic_channel_events as t')
                ->leftJoin('users as u', 'u.id', '=', 't.user_id')
                ->leftJoin('items as i', 'i.id', '=', 't.item_id')
                ->where('t.event_type', 'add_to_bag')
                ->where('t.created_at', '>=', $since)
                ->orderByDesc('t.id')
                ->limit(15)
                ->get([
                    't.id',
                    't.user_id',
                    't.source',
                    't.campaign',
                    't.valor',
                    't.created_at',
                    'u.name as user_name',
                    'i.codigo as item_codigo',
                    'i.nome_do_produto as item_name',
                    'i.tamanho as item_size',
                ])
                ->map(function ($r) {
                    $r->channel_label = self::channelLabel((string) $r->source);
                    return $r;
                })
                ->all();
        }

        return [
            'days'               => $days,
            'channels'           => array_values($channels),
            'totals'             => $totals,
            'recent_conversions' => $recentConversions,
        ];
    }

    protected function resolveAttributionForUser(Request $request, int $userId): ?array
    {
        if ($request->hasSession()) {
            $attr = $request->session()->get(self::SESSION_KEY);
            if (is_array($attr) && !empty($attr['source']) && !empty($attr['captured_at'])) {
                try {
                    if (Carbon::parse($attr['captured_at'])->gte(now()->subDays(7))) {
                        return $attr;
                    }
                } catch (\Throwable $ignore) {
                }
            }
        }

        // Fallback: se o usuário clicou num link curto /p/{code} com utm_source nas últimas 24h
        if (Schema::hasTable('portal_short_links')) {
            $short = DB::table('portal_short_links')
                ->where('user_id', $userId)
                ->whereNotNull('last_clicked_at')
                ->where('last_clicked_at', '>=', now()->subHours(24))
                ->where('redirect_path', 'like', '%utm_source=%')
                ->orderByDesc('last_clicked_at')
                ->first(['redirect_path']);

            if ($short && !empty($short->redirect_path)) {
                $qStr = (string) parse_url((string) $short->redirect_path, PHP_URL_QUERY);
                parse_str($qStr, $params);
                $src = $this->sanitizeSlug((string) ($params['utm_source'] ?? ''), 64);
                if ($src !== '') {
                    return [
                        'source'       => $src,
                        'medium'       => $this->sanitizeSlug((string) ($params['utm_medium'] ?? ''), 64) ?: null,
                        'campaign'     => $this->sanitizeSlug((string) ($params['utm_campaign'] ?? ''), 120) ?: null,
                        'landing_path' => (string) $short->redirect_path,
                    ];
                }
            }
        }

        return null;
    }

    protected function sanitizeSlug(string $value, int $maxLen): string
    {
        $clean = strtolower(trim($value));
        $clean = preg_replace('/[^a-z0-9_\-]/', '_', $clean) ?? '';
        $clean = trim(preg_replace('/_+/', '_', $clean) ?? '', '_');
        return mb_substr($clean, 0, $maxLen);
    }

    protected function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            $ready = Schema::hasTable('traffic_channel_events');
        }
        return $ready;
    }
}
