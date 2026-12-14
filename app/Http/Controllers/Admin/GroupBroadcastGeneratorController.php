<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\LojaController;
use App\Models\Item;
use App\Services\Ai\InstagramReelCuratorService;
use App\Services\Instagram\InstagramService;
use App\Services\Marketing\TrafficAttributionService;
use App\Services\Whatsapp\LiveClosingFiveFlowsService;
use App\Services\Whatsapp\MetaWhatsappCloudService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Painel exclusivo da Matriz (Minha Mania):
 * - Gerador em 1 clique de mensagens com links rastreados (UTM) para os 2 grupos de WhatsApp
 *   (Clube Mania + Grupo Geral) e Instagram (Stories + Bio).
 * - Painel de resultados por canal (Visitas + Peças extras na sacolinha + Valor R$).
 * - Status e teste do motor 1-a-1 Pré-PIX ("Sacolinha Aberta -> Tamanho Dela").
 */
class GroupBroadcastGeneratorController extends Controller
{
    protected function ensureMatrizOnly(): void
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            abort(403, 'Funcionalidade disponível apenas para a Matriz (Minha Mania).');
        }
    }

    public function index(Request $request, TrafficAttributionService $attribution)
    {
        $this->ensureMatrizOnly();

        $days = (int) $request->query('days', 30);
        if (!in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $stats = $attribution->getDashboardStats($days);
        $baseQuery = LojaController::applyEligibleScope(Item::query());

        $totalStoreItems = (clone $baseQuery)->count();
        $totalVideoItems = (clone $baseQuery)
            ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
            ->count();

        $under39Total = (clone $baseQuery)->where('preco', '<=', 39)->count();
        $under39Video = (clone $baseQuery)->where('preco', '<=', 39)
            ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
            ->count();

        $under59Total = (clone $baseQuery)->where('preco', '<=', 59)->count();
        $under59Video = (clone $baseQuery)->where('preco', '<=', 59)
            ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
            ->count();

        // Última live da Matriz com sobras elegíveis na loja (priorizando sobras com vídeo)
        $latestLive = $this->resolveLatestLiveLeftovers();

        // Tamanhos mais fortes em estoque (total e com vídeo)
        $sizeCounts = $this->getSizeBreakdown($baseQuery);

        // Top marcas disponíveis (>= 8 peças)
        $brandCounts = (clone $baseQuery)
            ->whereNotNull('marca')
            ->where('marca', '!=', '')
            ->whereRaw("UPPER(TRIM(marca)) NOT IN ('OUTRAS', 'OUTROS', 'SEM MARCA', 'N/A', '-')")
            ->selectRaw('TRIM(marca) as label, COUNT(*) as total')
            ->groupBy('label')
            ->havingRaw('COUNT(*) >= 8')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->map(function ($row) use ($baseQuery) {
                $videoCount = (clone $baseQuery)
                    ->whereRaw('TRIM(marca) = ?', [$row->label])
                    ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
                    ->count();
                return [
                    'label'       => (string) $row->label,
                    'total'       => (int) $row->total,
                    'video_count' => $videoCount,
                ];
            })
            ->values()
            ->all();

        $openBagsCount = (int) DB::table('sacolinhas')
            ->where('status', '!=', 'pedido')
            ->distinct('user_id')
            ->count('user_id');

        $upsellEnabled = (bool) config('services.whatsapp_cloud.sacolinha_size_upsell_enabled', true);

        $siteBaseUrl = rtrim((string) config('app.url', 'https://minhamania.net'), '/');
        if (!str_starts_with($siteBaseUrl, 'http')) {
            $siteBaseUrl = 'https://minhamania.net';
        }

        // Payload enxuto para o gerador dinâmico Alpine.js
        $generatorConfig = [
            'baseUrl'     => $siteBaseUrl,
            'latestLive'  => $latestLive,
            'totals'      => [
                'all'         => $totalStoreItems,
                'videos'      => $totalVideoItems,
                'under39'     => $under39Total,
                'under39_vid' => $under39Video,
                'under59'     => $under59Total,
                'under59_vid' => $under59Video,
            ],
            'sizes'       => $sizeCounts,
            'brands'      => $brandCounts,
        ];

        // Status do Instagram (Direct DM, Robô de Comentários e Fila do Severino Cliper)
        $igService = app(InstagramService::class);
        $igAccount = $igService->getActiveAccount();
        $igHasDmPermission = $igAccount ? $igService->hasMessagingPermission() : false;

        $igComments7d = Schema::hasTable('social_cut_comments')
            ? [
                'total'   => (int) DB::table('social_cut_comments')->where('platform', 'instagram')->where('created_at', '>=', now()->subDays(7))->count(),
                'replied' => (int) DB::table('social_cut_comments')->where('platform', 'instagram')->where('reply_sent', 1)->where('created_at', '>=', now()->subDays(7))->count(),
            ]
            : ['total' => 0, 'replied' => 0];

        $cliperQueue = Schema::hasTable('severino_cliper_posts')
            ? [
                'reels_queued'   => (int) DB::table('severino_cliper_posts')->where('channel', 'instagram_reels')->where('status', 'queued')->count(),
                'stories_queued' => (int) DB::table('severino_cliper_posts')->where('channel', 'instagram_stories')->where('status', 'queued')->count(),
            ]
            : ['reels_queued' => 0, 'stories_queued' => 0];

        $curatorLives = app(InstagramReelCuratorService::class)->getRecentLivesWithCuts(12);

        return view('admin.divulgacao.index', compact(
            'days',
            'stats',
            'latestLive',
            'openBagsCount',
            'upsellEnabled',
            'generatorConfig',
            'igAccount',
            'igHasDmPermission',
            'igComments7d',
            'cliperQueue',
            'curatorLives'
        ));
    }

    /**
     * Avalia os melhores cortes (Top 3) de uma live para Reels e Stories do Instagram.
     */
    public function evaluateInstagramTopCuts(Request $request, InstagramReelCuratorService $curator)
    {
        $this->ensureMatrizOnly();

        $validated = $request->validate([
            'live_id'   => ['nullable', 'integer'],
            'top_limit' => ['nullable', 'integer', 'min:1', 'max:6'],
            'use_ai'    => ['nullable', 'boolean'],
        ]);

        $result = $curator->evaluateTopCuts(
            !empty($validated['live_id']) ? (int) $validated['live_id'] : null,
            (int) ($validated['top_limit'] ?? 3),
            array_key_exists('use_ai', $validated) ? (bool) $validated['use_ai'] : true
        );

        return response()->json([
            'success' => true,
            'data'    => $result,
        ]);
    }

    /**
     * Agenda os cortes escolhidos (Reels e Stories) na fila do Severino Cliper em horários de pico.
     */
    public function scheduleInstagramCurated(Request $request, InstagramReelCuratorService $curator)
    {
        $this->ensureMatrizOnly();

        $validated = $request->validate([
            'live_id'     => ['nullable', 'integer'],
            'reel_ids'    => ['nullable', 'array'],
            'reel_ids.*'  => ['integer'],
            'story_ids'   => ['nullable', 'array'],
            'story_ids.*' => ['integer'],
            'captions'    => ['nullable', 'array'],
        ]);

        $res = $curator->scheduleCuratedInstagram(
            $validated['reel_ids'] ?? [],
            $validated['story_ids'] ?? [],
            !empty($validated['live_id']) ? (int) $validated['live_id'] : null,
            $validated['captions'] ?? []
        );

        return response()->json($res, !empty($res['success']) ? 200 : 422);
    }

    /**
     * Executa o robô de comentários do Instagram sob demanda.
     */
    public function runInstagramCommentsBot(Request $request)
    {
        $this->ensureMatrizOnly();

        try {
            Artisan::call('app:check-instagram-reels-comments');
            $output = trim(Artisan::output());
            return back()->with('success', $output !== '' ? $output : 'Verificação de comentários do Instagram concluída!');
        } catch (\Throwable $e) {
            return back()->with('error', 'Erro ao verificar comentários do Instagram: ' . $e->getMessage());
        }
    }

    /**
     * Dispara um balão de teste do convite 1-a-1 Pré-PIX para o WhatsApp informado (Exclusivo Matriz).
     */
    public function sendTestUpsell(Request $request, LiveClosingFiveFlowsService $flows)
    {
        $this->ensureMatrizOnly();

        $validated = $request->validate([
            'phone'          => ['required', 'string', 'min:10', 'max:25'],
            'trigger_action' => ['nullable', 'in:guardar_sacolinha,confirmar_clube'],
            'sample_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $phone = MetaWhatsappCloudService::normalizeBrazilPhone($validated['phone']);
        if (strlen($phone) < 12) {
            return back()->with('error', 'Informe um número de WhatsApp válido com DDD (ex: 48984136870).');
        }

        $targetUserId = !empty($validated['sample_user_id'])
            ? (int) $validated['sample_user_id']
            : (int) (auth()->id() ?: 2);

        $latestLive = $this->resolveLatestLiveLeftovers();
        $liveId = $latestLive['id'] ?? null;
        $action = $validated['trigger_action'] ?? 'guardar_sacolinha';

        $res = $flows->sendPrePixSizeUpsell(
            $targetUserId,
            $liveId,
            $phone,
            $action,
            true,
            (int) (auth()->id() ?: $targetUserId)
        );

        if (!empty($res['success'])) {
            $tamLabel = !empty($res['size_info']['size'])
                ? 'Tam ' . $res['size_info']['size'] . ' (' . $res['size_info']['count'] . ' peças)'
                : 'Sobras em vídeo';
            return back()->with('success', "Teste enviado para +{$phone}! Destino: {$tamLabel} ({$res['short_url']}).");
        }

        return back()->with('error', 'Falha no envio de teste: ' . ($res['error'] ?? 'Verifique se você enviou uma mensagem nas últimas 24h para o +55 48 8869-6081 (janela gratuita).'));
    }

    protected function resolveLatestLiveLeftovers(): ?array
    {
        if (!Schema::hasTable('lives') || !Schema::hasTable('live_items')) {
            return null;
        }

        $recentLives = DB::table('lives')
            ->where(function ($q) {
                $q->whereNull('brecho_id')->orWhere('brecho_id', 1);
            })
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'data', 'created_at']);

        foreach ($recentLives as $live) {
            $leftoverIds = DB::table('live_items')
                ->where('live_id', $live->id)
                ->whereNull('user_id')
                ->where(function ($sub) {
                    $sub->whereNull('buyer_name')
                        ->orWhere('buyer_name', '')
                        ->orWhere('buyer_name', '0');
                })
                ->pluck('item_id')
                ->unique()
                ->all();

            if (empty($leftoverIds)) {
                continue;
            }

            $q = LojaController::applyEligibleScope(Item::query())
                ->whereIn('items.id', $leftoverIds);

            $total = (clone $q)->count();
            if ($total < 3) {
                continue;
            }

            $videoCount = (clone $q)
                ->whereHas('medias', fn($mq) => $mq->where('media_type', 'video'))
                ->count();

            $minPrice = (float) ((clone $q)->min('preco') ?? 0);
            $topBrands = (clone $q)
                ->whereNotNull('marca')
                ->where('marca', '!=', '')
                ->whereRaw("UPPER(TRIM(marca)) NOT IN ('OUTRAS', 'OUTROS', 'SEM MARCA', 'N/A', '-')")
                ->selectRaw('TRIM(marca) as marca, COUNT(*) as total')
                ->groupBy('marca')
                ->orderByDesc('total')
                ->limit(4)
                ->pluck('marca')
                ->all();

            return [
                'id'          => (int) $live->id,
                'date_fmt'    => !empty($live->data)
                    ? \Carbon\Carbon::parse($live->data)->format('d/m')
                    : (!empty($live->created_at) ? \Carbon\Carbon::parse($live->created_at)->format('d/m') : ''),
                'total'       => $total,
                'video_count' => $videoCount,
                'min_price'   => round($minPrice, 2),
                'top_brands'  => $topBrands,
            ];
        }

        return null;
    }

    protected function getSizeBreakdown($baseQuery): array
    {
        $ignored = ['U', 'UNICO', 'ÚNICO', 'TAMANHO UNICO', 'TAMANHO ÚNICO', 'N/A', 'NA', '-', '0'];
        $letterOrder = ['PP' => 1, 'P' => 2, 'P/M' => 3, 'M' => 4, 'M/G' => 5, 'G' => 6, 'GG' => 7, 'XG' => 8, 'G1' => 9, 'G2' => 10];

        $rows = (clone $baseQuery)
            ->whereNotNull('tamanho')
            ->where('tamanho', '!=', '')
            ->selectRaw('UPPER(TRIM(tamanho)) as label, COUNT(*) as total')
            ->groupBy('label')
            ->havingRaw('COUNT(*) >= 10')
            ->orderByDesc('total')
            ->limit(16)
            ->get()
            ->filter(fn($r) => !in_array((string) $r->label, $ignored, true) && mb_strlen((string) $r->label) <= 6);

        $videoRows = (clone $baseQuery)
            ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
            ->whereNotNull('tamanho')
            ->where('tamanho', '!=', '')
            ->selectRaw('UPPER(TRIM(tamanho)) as label, COUNT(*) as total')
            ->groupBy('label')
            ->pluck('total', 'label')
            ->all();

        return $rows->sort(function ($a, $b) use ($letterOrder) {
            $la = (string) $a->label;
            $lb = (string) $b->label;
            $oa = $letterOrder[$la] ?? (is_numeric($la) ? (100 + (int) $la) : 500);
            $ob = $letterOrder[$lb] ?? (is_numeric($lb) ? (100 + (int) $lb) : 500);
            return $oa !== $ob ? ($oa <=> $ob) : ((int) $b->total <=> (int) $a->total);
        })->map(fn($r) => [
            'label'       => (string) $r->label,
            'total'       => (int) $r->total,
            'video_count' => (int) ($videoRows[(string) $r->label] ?? 0),
        ])->values()->all();
    }
}
