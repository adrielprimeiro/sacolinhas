<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Models\Live;
use App\Models\Item;
use App\Models\ItemMedia;
use App\Services\LiveClipOverlayService;
use App\Services\LiveCutAuditService;

class LiveVideoCutsController extends Controller
{
    /**
     * Redireciona para a tela de cortes da live mais recente
     */
    public function indexLatest(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $liveId = $request->query('live_id');
        if ($liveId) {
            return redirect()->route('admin.lives.cortes', ['liveId' => $liveId]);
        }
        $latest = Live::where('ativo', true)->orderBy('id', 'desc')->first()
            ?? Live::orderBy('id', 'desc')->first();
        if (!$latest) {
            abort(404, 'Nenhuma live cadastrada.');
        }
        return redirect()->route('admin.lives.cortes', ['liveId' => $latest->id]);
    }

    /**
     * Feed Simplificado e Mobile-First para Publicações em Redes Sociais
     */
    public function socialIndex(Request $request, $liveId = null)
    {
        $selectedLiveId = $liveId ?: $request->query('live_id');
        
        $live = null;
        if ($selectedLiveId) {
            $live = Live::find($selectedLiveId);
        }
        if (!$live) {
            $live = Live::where('ativo', true)->orderBy('id', 'desc')->first()
                ?? Live::orderBy('id', 'desc')->first();
        }

        if (!$live) {
            return view('admin.lives.social_cuts', [
                'live' => null,
                'lives' => collect([]),
                'liveItems' => collect([]),
                'stats' => ['total' => 0, 'unsold' => 0, 'ready' => 0],
                'filters' => [
                    'unsold_only' => false,
                    'ready_only' => false,
                    'search' => '',
                ]
            ]);
        }

        $lives = Live::orderBy('id', 'desc')->limit(50)->get();

        $unsoldOnly = $request->boolean('unsold_only') || $request->query('unsold') === '1' || $request->query('nao_vendidos') === '1';
        $search = trim((string) $request->query('search', ''));

        // Query dos itens da live com corte de vídeo pronto
        $query = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->leftJoin('users', 'live_items.user_id', '=', 'users.id')
            ->where('live_items.live_id', $live->id)
            ->where(function ($q) {
                $q->whereIn('live_items.video_cut_status', ['recorded', 'edited'])
                  ->orWhereNotNull('live_items.video_cut_url')
                  ->orWhereNotNull('live_items.video_cut_path');
            });
        $selectCols = [
            'live_items.id as live_item_id',
            'live_items.live_id',
            'live_items.item_id',
            'live_items.codigo_live',
            'live_items.user_id',
            'live_items.buyer_username',
            'live_items.buyer_name',
            'live_items.cut_start_sec',
            'live_items.cut_end_sec',
            'live_items.transcription_snippet',
            'live_items.video_cut_path',
            'live_items.video_cut_filename',
            'live_items.video_cut_url',
            'live_items.video_cut_duration',
            'live_items.video_cut_status',
            'live_items.updated_at',
            'items.nome_do_produto as item_nome',
            'items.descricao as item_descricao',
            'items.codigo as item_codigo',
            'items.preco as item_price',
            'items.status as item_status',
            'items.image as item_image',
            'users.name as user_full_name'
        ];

        if (Schema::hasColumn('live_items', 'youtube_video_id')) {
            $selectCols[] = 'live_items.youtube_video_id';
            $selectCols[] = 'live_items.youtube_url';
            $selectCols[] = 'live_items.youtube_status';
        }
        if (Schema::hasColumn('live_items', 'instagram_media_id')) {
            $selectCols[] = 'live_items.instagram_media_id';
            $selectCols[] = 'live_items.instagram_url';
            $selectCols[] = 'live_items.instagram_status';
        }
        if (Schema::hasColumn('live_items', 'middle_cut_start_sec')) {
            $selectCols[] = 'live_items.middle_cut_start_sec';
            $selectCols[] = 'live_items.middle_cut_end_sec';
        }

        $query->select($selectCols);

        // Contagens globais da live para vídeos prontos
        $allReadyItems = (clone $query)->get();
        $totalReadyCount = $allReadyItems->count();
        $unsoldReadyCount = $allReadyItems->filter(function ($row) {
            $buyer = $row->buyer_name ?: ($row->user_full_name ?: ($row->buyer_username ? '@' . $row->buyer_username : null));
            return empty($row->user_id) && (empty($buyer) || trim($buyer) === '' || trim($buyer) === '0');
        })->count();

        // Aplicar filtro de não vendidos
        if ($unsoldOnly) {
            $query->where(function ($q) {
                $q->whereNull('live_items.user_id')
                  ->where(function ($sub) {
                      $sub->whereNull('live_items.buyer_name')
                          ->orWhere('live_items.buyer_name', '')
                          ->orWhere('live_items.buyer_name', '0');
                  });
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $cleanCode = ltrim($search, '#');
                $q->where('live_items.codigo_live', 'like', "%{$cleanCode}%")
                  ->orWhere('items.codigo', 'like', "%{$search}%")
                  ->orWhere('items.nome_do_produto', 'like', "%{$search}%")
                  ->orWhere('items.descricao', 'like', "%{$search}%")
                  ->orWhere('live_items.buyer_name', 'like', "%{$search}%")
                  ->orWhere('users.name', 'like', "%{$search}%");
            });
        }

        $query->orderByRaw('CAST(live_items.codigo_live AS UNSIGNED) ASC')->orderBy('live_items.id', 'asc');

        $liveItems = $query->get()->map(function ($row) use ($live) {
            $name = $row->item_nome ?: ($row->item_descricao ?: 'Produto #' . $row->item_id);

            $rawImage = $row->item_image;
            $image = $rawImage;
            if ($image && !str_starts_with($image, 'http') && !str_starts_with($image, '/storage/')) {
                $image = '/storage/' . ltrim($image, '/');
            }

            $videoUrl = $row->video_cut_url;
            if (!$videoUrl && $row->video_cut_path) {
                $videoUrl = str_starts_with($row->video_cut_path, 'http')
                    ? $row->video_cut_path
                    : Storage::url($row->video_cut_path);
            }
            if ($videoUrl && !str_contains($videoUrl, '?v=')) {
                $ver = !empty($row->updated_at) ? strtotime($row->updated_at) : time();
                $videoUrl .= (str_contains($videoUrl, '?') ? '&' : '?') . 'v=' . $ver;
            }

            $isReady = (!empty($videoUrl) || in_array($row->video_cut_status, ['recorded', 'edited']));
            $buyer = $row->buyer_name ?: ($row->user_full_name ?: ($row->buyer_username ? '@' . $row->buyer_username : null));
            $isSold = !empty($row->user_id) || (!empty($buyer) && trim($buyer) !== '' && trim($buyer) !== '0');

            $codeLive = $row->codigo_live ?: $row->item_codigo;
            $safeProdName = \Illuminate\Support\Str::slug($name);
            $downloadFilename = "corte_live_{$live->id}_item_{$codeLive}_{$safeProdName}.mp4";

            return [
                'live_item_id' => $row->live_item_id,
                'item_id' => $row->item_id,
                'codigo_live' => $codeLive,
                'item_name' => $name,
                'item_sku' => $row->item_codigo,
                'item_price' => number_format((float) ($row->item_price ?: 0), 2, ',', '.'),
                'item_image' => $image ?: 'https://placehold.co/150x150?text=Sem+Foto',
                'buyer_name' => $buyer,
                'is_sold' => $isSold,
                'is_ready' => $isReady,
                'video_cut_url' => $videoUrl,
                'video_cut_status' => $row->video_cut_status ?: ($isReady ? 'recorded' : 'none'),
                'cut_start_sec' => $row->cut_start_sec,
                'cut_end_sec' => $row->cut_end_sec,
                'middle_cut_start_sec' => $row->middle_cut_start_sec ?? null,
                'middle_cut_end_sec' => $row->middle_cut_end_sec ?? null,
                'download_filename' => $downloadFilename,
                'youtube_video_id' => $row->youtube_video_id ?? null,
                'youtube_url' => $row->youtube_url ?? null,
                'youtube_status' => $row->youtube_status ?? 'none',
                'instagram_media_id' => $row->instagram_media_id ?? null,
                'instagram_url' => $row->instagram_url ?? null,
                'instagram_status' => $row->instagram_status ?? 'none',
            ];
        });

        $recordingUrl = null;
        if ($live && $live->recording_path) {
            $recordingUrl = str_starts_with($live->recording_path, 'http')
                ? $live->recording_path
                : Storage::url($live->recording_path);
        }

        $youtubeAccount = \App\Models\SocialChannelAccount::getActiveAccount('youtube');
        $instagramAccount = \App\Models\SocialChannelAccount::getActiveAccount('instagram');

        return view('admin.lives.social_cuts', [
            'live' => $live,
            'lives' => $lives,
            'liveItems' => $liveItems,
            'recordingUrl' => $recordingUrl,
            'youtubeAccount' => $youtubeAccount,
            'instagramAccount' => $instagramAccount,
            'stats' => [
                'total' => $totalReadyCount,
                'unsold' => $unsoldReadyCount,
            ],
            'filters' => [
                'unsold_only' => $unsoldOnly,
                'search' => $search,
            ]
        ]);
    }

    /**
     * Download Direto do Corte MP4
     */
    public function downloadCut($liveItemId)
    {
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->first();
        if (!$liveItem) {
            abort(404, 'Item não encontrado.');
        }

        $path = $liveItem->video_cut_path;
        $name = 'corte_live_' . $liveItem->live_id . '_item_' . ($liveItem->codigo_live ?: $liveItem->item_id) . '.mp4';

        if ($path && Storage::disk('public')->exists($path)) {
            return Storage::disk('public')->download($path, $name);
        }

        if ($liveItem->video_cut_url) {
            return redirect($liveItem->video_cut_url);
        }

        return back()->with('error', 'Vídeo do corte não encontrado.');
    }

    /**
     * Tela Principal de Gerenciamento e Revisão de Cortes da Live
     */
    public function index($liveId)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $live = Live::findOrFail($liveId);
        $lives = Live::orderBy('id', 'desc')->limit(40)->get();

        // Buscar itens vinculados a esta live
        $hasCandCol = Schema::hasColumn('live_items', 'thumbnail_candidates');
        $selectCols = [
            'live_items.id as live_item_id',
            'live_items.live_id',
            'live_items.item_id',
            'live_items.codigo_live',
            'live_items.user_id',
            'live_items.buyer_username',
            'live_items.buyer_name',
            'live_items.cut_start_sec',
            'live_items.cut_end_sec',
            'live_items.transcription_snippet',
            'live_items.video_cut_path',
            'live_items.video_cut_filename',
            'live_items.video_cut_url',
            'live_items.video_cut_duration',
            'live_items.video_cut_status',
            'live_items.created_at as linked_at',
            'items.nome_do_produto as item_nome',
            'items.descricao as item_descricao',
            'items.codigo as item_codigo',
            'items.preco as item_price',
            'items.status as item_status',
            'items.image as item_image',
            'items.marca as item_marca',
            'items.cor as item_cor',
            'items.tamanho as item_tamanho',
            'users.name as user_full_name'
        ];
        if ($hasCandCol) {
            $selectCols[] = 'live_items.thumbnail_candidates';
        }
        if (Schema::hasColumn('live_items', 'is_reviewed')) {
            $selectCols[] = 'live_items.is_reviewed';
        }
        if (Schema::hasColumn('live_items', 'review_quality')) {
            $selectCols[] = 'live_items.review_quality';
        }
        if (Schema::hasColumn('live_items', 'audit_status')) {
            $selectCols[] = 'live_items.audit_status';
            $selectCols[] = 'live_items.audit_score';
            $selectCols[] = 'live_items.audit_reason';
            $selectCols[] = 'live_items.audit_detected_code';
            $selectCols[] = 'live_items.audit_method';
            $selectCols[] = 'live_items.audited_at';
        }
        if (Schema::hasColumn('live_items', 'youtube_video_id')) {
            $selectCols[] = 'live_items.youtube_video_id';
            $selectCols[] = 'live_items.youtube_url';
            $selectCols[] = 'live_items.youtube_status';
            $selectCols[] = 'live_items.youtube_published_at';
            $selectCols[] = 'live_items.youtube_error';
        }
        if (Schema::hasColumn('live_items', 'tiktok_publish_id')) {
            $selectCols[] = 'live_items.tiktok_publish_id';
            $selectCols[] = 'live_items.tiktok_url';
            $selectCols[] = 'live_items.tiktok_status';
            $selectCols[] = 'live_items.tiktok_published_at';
            $selectCols[] = 'live_items.tiktok_error';
        }
        if (Schema::hasColumn('live_items', 'instagram_media_id')) {
            $selectCols[] = 'live_items.instagram_media_id';
            $selectCols[] = 'live_items.instagram_url';
            $selectCols[] = 'live_items.instagram_status';
            $selectCols[] = 'live_items.instagram_published_at';
            $selectCols[] = 'live_items.instagram_error';
        }

        $query = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->leftJoin('users', 'live_items.user_id', '=', 'users.id')
            ->where('live_items.live_id', $liveId)
            ->select($selectCols)
            ->orderBy('live_items.id', 'asc');

        $videoDurationSec = null;
        if ($live->recording_path) {
            $rawInputPath = Storage::disk('public')->path($live->recording_path);
            if (!file_exists($rawInputPath) && file_exists($live->recording_path)) {
                $rawInputPath = $live->recording_path;
            }
            if (file_exists($rawInputPath)) {
                $videoDurationSec = $this->getVideoDuration($rawInputPath);
            }
        }

        $rawRows = $query->get();

        // Carrega em lote quais itens realmente possuem capa válida em item_media (regra real da Loja Online)
        $itemIds = $rawRows->pluck('item_id')->filter()->unique()->values()->all();
        $itemCoverIds = [];
        if (!empty($itemIds) && Schema::hasTable('item_media')) {
            $itemCoverIds = DB::table('item_media')
                ->whereIn('item_id', $itemIds)
                ->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('media_type', 'image')
                           ->whereNotNull('url')
                           ->where('url', '!=', '');
                    })->orWhere(function ($sq) {
                        $sq->where('media_type', 'video')
                           ->whereNotNull('thumbnail_url')
                           ->where('thumbnail_url', '!=', '');
                    });
                })
                ->pluck('item_id')
                ->flip()
                ->all();
        }

        $eligibilityCtx = $this->preloadCutEligibilityContext($rawRows, (int) $liveId);

        $liveItems = $rawRows->map(function ($row) use ($videoDurationSec, $itemCoverIds, $eligibilityCtx, $liveId) {
            // Nome do produto
            $name = $row->item_nome ?: ($row->item_descricao ?: 'Produto #' . $row->item_id);

            // Foto / Imagem do item
            $rawImage = $row->item_image;
            $image = $rawImage;
            if ($image && !str_starts_with($image, 'http') && !str_starts_with($image, '/storage/')) {
                $image = '/storage/' . ltrim($image, '/');
            }

            // Candidatas de Thumbnail
            $rawCandidates = !empty($row->thumbnail_candidates) ? json_decode($row->thumbnail_candidates, true) : [];
            $candidates = [];
            $hasStaleThumbnails = false;
            if (is_array($rawCandidates)) {
                foreach ($rawCandidates as $cand) {
                    if (is_array($cand) && !empty($cand['path'])) {
                        $cand['url'] = str_starts_with($cand['path'], 'http') ? $cand['path'] : Storage::url($cand['path']);
                        $candidates[] = $cand;
                        if (!$hasStaleThumbnails && $row->cut_start_sec !== null && $row->cut_end_sec !== null && isset($cand['timestamp']) && is_numeric($cand['timestamp'])) {
                            $ts = (float) $cand['timestamp'];
                            if ($ts < ((float) $row->cut_start_sec - 45.0) || $ts > ((float) $row->cut_end_sec + 45.0)) {
                                $hasStaleThumbnails = true;
                            }
                        }
                    } elseif (is_string($cand)) {
                        $candidates[] = [
                            'path' => $cand,
                            'url' => str_starts_with($cand, 'http') ? $cand : Storage::url($cand),
                            'label' => 'Opção',
                            'timestamp' => null
                        ];
                    }
                }
            }

            // Capa real elegível na Loja Online (NÃO considera candidatas órfãs não vinculadas ao item!)
            $hasStoreCover = !empty($rawImage) || isset($itemCoverIds[$row->item_id]);

            // URL do corte se existir
            $videoUrl = $row->video_cut_url;
            if (!$videoUrl && $row->video_cut_path) {
                if (str_starts_with($row->video_cut_path, 'http')) {
                    $videoUrl = $row->video_cut_path;
                } else {
                    $videoUrl = Storage::url($row->video_cut_path);
                }
            }

            $isPastVideo = ($videoDurationSec !== null && $row->cut_start_sec !== null && (float) $row->cut_start_sec >= $videoDurationSec);
            $eligibility = $this->evaluateCutNecessity($row, (int) $liveId, false, $eligibilityCtx);

            return [
                'live_item_id' => $row->live_item_id,
                'item_id' => $row->item_id,
                'item_status' => $row->item_status ?? null,
                'cut_eligibility' => $eligibility['action'],
                'cut_eligibility_reason' => $eligibility['reason'],
                'reused_from_live_id' => $eligibility['existing_live_id'],
                'reused_video_url' => $eligibility['existing_video_url'],
                'reused_video_duration' => $eligibility['existing_duration'],
                'codigo_live' => $row->codigo_live ?: $row->item_codigo,
                'item_name' => $name,
                'item_sku' => $row->item_codigo,
                'item_codigo' => $row->item_codigo,
                'item_price' => number_format((float) ($row->item_price ?: 0), 2, ',', '.'),
                'item_price_raw' => (float) ($row->item_price ?: 0),
                'item_marca' => $row->item_marca ?? '',
                'item_cor' => $row->item_cor ?? '',
                'item_tamanho' => $row->item_tamanho ?? '',
                'item_image' => $image ?: 'https://placehold.co/100x100?text=Sem+Foto',
                'raw_image_path' => $rawImage,
                'has_thumbnail' => $hasStoreCover,
                'has_stale_thumbnails' => $hasStaleThumbnails,
                'audit_status' => $row->audit_status ?? null,
                'audit_score' => isset($row->audit_score) ? (int) $row->audit_score : null,
                'audit_reason' => $row->audit_reason ?? null,
                'audit_detected_code' => $row->audit_detected_code ?? null,
                'audit_method' => $row->audit_method ?? null,
                'audited_at' => $row->audited_at ?? null,
                'buyer_name' => $row->buyer_name ?: ($row->user_full_name ?: ($row->buyer_username ? '@' . $row->buyer_username : null)),
                'buyer_username' => $row->buyer_username,
                'cut_start_sec' => $row->cut_start_sec !== null ? (float) $row->cut_start_sec : null,
                'cut_end_sec' => $row->cut_end_sec !== null ? (float) $row->cut_end_sec : null,
                'cut_start_formatted' => $row->cut_start_sec !== null ? $this->formatSecondsToTime($row->cut_start_sec) : '',
                'cut_end_formatted' => $row->cut_end_sec !== null ? $this->formatSecondsToTime($row->cut_end_sec) : '',
                'duration_sec' => ($row->cut_start_sec !== null && $row->cut_end_sec !== null) ? max(0, round($row->cut_end_sec - $row->cut_start_sec, 1)) : ($row->video_cut_duration ?: null),
                'transcription_snippet' => $row->transcription_snippet,
                'video_cut_url' => $videoUrl,
                'video_cut_status' => $row->video_cut_status ?: 'none',
                'thumbnail_candidates' => $candidates,
                'is_reviewed' => !empty($row->is_reviewed),
                'review_quality' => $row->review_quality ?? null,
                'is_past_video' => $isPastVideo,
                'youtube_video_id' => $row->youtube_video_id ?? null,
                'youtube_url' => $row->youtube_url ?? null,
                'youtube_status' => $row->youtube_status ?? 'none',
                'youtube_published_at' => $row->youtube_published_at ?? null,
                'youtube_error' => $row->youtube_error ?? null,
                'tiktok_publish_id' => $row->tiktok_publish_id ?? null,
                'tiktok_url' => $row->tiktok_url ?? null,
                'tiktok_status' => $row->tiktok_status ?? 'none',
                'tiktok_published_at' => $row->tiktok_published_at ?? null,
                'tiktok_error' => $row->tiktok_error ?? null,
                'instagram_media_id' => $row->instagram_media_id ?? null,
                'instagram_url' => $row->instagram_url ?? null,
                'instagram_status' => $row->instagram_status ?? 'none',
                'instagram_published_at' => $row->instagram_published_at ?? null,
                'instagram_error' => $row->instagram_error ?? null,
                'linked_at' => $row->linked_at
            ];
        });

        // Parse da transcrição se disponível
        $transcriptionData = [];
        if (!empty($live->transcription_raw)) {
            $transcriptionData = json_decode($live->transcription_raw, true) ?: [];
        }

        // Conta do YouTube
        $youtubeAccount = \App\Models\SocialChannelAccount::getActiveAccount('youtube');
        $youtubeService = app(\App\Services\YouTube\YouTubeService::class);
        $youtubeConfigured = $youtubeService->isConfigured();

        // Conta do TikTok
        $tiktokAccount = \App\Models\SocialChannelAccount::getActiveAccount('tiktok');
        $tiktokService = app(\App\Services\TikTok\TikTokService::class);
        $tiktokConfigured = $tiktokService->isConfigured();

        // Conta do Instagram
        $instagramAccount = \App\Models\SocialChannelAccount::getActiveAccount('instagram');
        $instagramService = app(\App\Services\Instagram\InstagramService::class);
        $instagramConfigured = $instagramService->isConfigured();

        // Estatísticas
        $totalItems = $liveItems->count();
        $itemsWithCuts = $liveItems->whereNotNull('cut_start_sec')->whereNotNull('cut_end_sec')->count();
        $itemsWithoutCuts = max(0, $totalItems - $itemsWithCuts);
        $itemsRendered = $liveItems->filter(function ($i) {
            $status = is_array($i) ? ($i['video_cut_status'] ?? '') : ($i->video_cut_status ?? '');
            $url = is_array($i) ? ($i['video_cut_url'] ?? '') : ($i->video_cut_url ?? '');
            if ($status === 'pending') {
                return false;
            }
            return in_array($status, ['recorded', 'edited']) || !empty($url);
        })->count();
        $itemsEdited = $liveItems->filter(function ($i) {
            $status = is_array($i) ? ($i['video_cut_status'] ?? '') : ($i->video_cut_status ?? '');
            return $status === 'edited';
        })->count();
        $itemsReused = $liveItems->filter(fn($i) => ($i['video_cut_status'] ?? '') === 'reused')->count();
        $itemsSkippedSold = $liveItems->filter(fn($i) => ($i['video_cut_status'] ?? '') === 'sold_cleaned')->count();
        $itemsSmartPending = $liveItems->filter(function ($i) {
            $hasCut = ($i['cut_start_sec'] ?? null) !== null && ($i['cut_end_sec'] ?? null) !== null;
            $st = $i['video_cut_status'] ?? '';
            $isAlreadyDone = ($st !== 'pending') && (in_array($st, ['recorded', 'edited', 'reused', 'sold_cleaned', 'replaced'], true) || !empty($i['video_cut_url']));
            return $hasCut && !$isAlreadyDone && (($i['cut_eligibility'] ?? 'cut') === 'cut');
        })->count();
        $itemsWouldReuse = $liveItems->filter(function ($i) {
            $hasCut = ($i['cut_start_sec'] ?? null) !== null && ($i['cut_end_sec'] ?? null) !== null;
            $st = $i['video_cut_status'] ?? '';
            $isAlreadyDone = ($st !== 'pending') && (in_array($st, ['recorded', 'edited', 'reused', 'sold_cleaned', 'replaced'], true) || !empty($i['video_cut_url']));
            return $hasCut && !$isAlreadyDone && (($i['cut_eligibility'] ?? '') === 'reuse');
        })->count();
        $itemsWouldSkipPedido = $liveItems->filter(function ($i) {
            $hasCut = ($i['cut_start_sec'] ?? null) !== null && ($i['cut_end_sec'] ?? null) !== null;
            $st = $i['video_cut_status'] ?? '';
            $isAlreadyDone = ($st !== 'pending') && (in_array($st, ['recorded', 'edited', 'reused', 'sold_cleaned', 'replaced'], true) || !empty($i['video_cut_url']));
            return $hasCut && !$isAlreadyDone && (($i['cut_eligibility'] ?? '') === 'skip_pedido');
        })->count();
        $itemsInvalidTimes = $liveItems->where('is_past_video', true)->count();
        $itemsWithoutThumbnail = $liveItems->filter(function ($i) {
            $hasCut = ($i['cut_start_sec'] ?? null) !== null && ($i['cut_end_sec'] ?? null) !== null;
            $st = $i['video_cut_status'] ?? '';
            $auditSt = $i['audit_status'] ?? '';
            return $hasCut && empty($i['has_thumbnail']) && !in_array($st, ['sold_cleaned', 'reused', 'replaced'], true) && $auditSt !== 'rejected';
        })->count();
        $itemsPendingRecut = $liveItems->filter(fn($i) => ($i['video_cut_status'] ?? '') === 'pending')->count();
        $itemsStaleThumbnails = $liveItems->filter(fn($i) => !empty($i['has_stale_thumbnails']) && !in_array($i['video_cut_status'] ?? '', ['sold_cleaned', 'reused', 'replaced'], true))->count();
        $itemsPublishedYouTube = $liveItems->whereNotNull('youtube_video_id')->count();
        $itemsPublishedTikTok = $liveItems->whereNotNull('tiktok_publish_id')->count();
        $itemsPublishedInstagram = $liveItems->whereNotNull('instagram_media_id')->count();
        $itemsPublishedTotal = $liveItems->filter(function ($i) {
            $yt = is_array($i) ? ($i['youtube_video_id'] ?? null) : ($i->youtube_video_id ?? null);
            $tt = is_array($i) ? ($i['tiktok_publish_id'] ?? null) : ($i->tiktok_publish_id ?? null);
            $ig = is_array($i) ? ($i['instagram_media_id'] ?? null) : ($i->instagram_media_id ?? null);
            return !empty($yt) || !empty($tt) || !empty($ig);
        })->count();

        // URL da gravação bruta
        $recordingUrl = null;
        if ($live->recording_path) {
            $recordingUrl = str_starts_with($live->recording_path, 'http')
                ? $live->recording_path
                : Storage::url($live->recording_path);
        }

        $auditDrift = app(LiveCutAuditService::class)->detectCascadeDrift($liveItems);

        return view('admin.lives.video_cuts', [
            'live' => $live,
            'lives' => $lives,
            'liveItems' => $liveItems,
            'auditDrift' => $auditDrift,
            'transcriptionData' => $transcriptionData,
            'recordingUrl' => $recordingUrl,
            'videoDurationSec' => $videoDurationSec,
            'videoDurationFormatted' => $videoDurationSec !== null ? $this->formatSecondsToTime($videoDurationSec) : null,
            'youtubeAccount' => $youtubeAccount,
            'youtubeConfigured' => $youtubeConfigured,
            'tiktokAccount' => $tiktokAccount,
            'tiktokConfigured' => $tiktokConfigured,
            'instagramAccount' => $instagramAccount,
            'instagramConfigured' => $instagramConfigured,
            'stats' => [
                'total_items' => $totalItems,
                'items_with_cuts' => $itemsWithCuts,
                'items_without_cuts' => $itemsWithoutCuts,
                'items_rendered' => $itemsRendered,
                'items_edited' => $itemsEdited,
                'items_reused' => $itemsReused,
                'items_skipped_sold' => $itemsSkippedSold,
                'items_smart_pending' => $itemsSmartPending,
                'items_would_reuse' => $itemsWouldReuse,
                'items_would_skip_pedido' => $itemsWouldSkipPedido,
                'items_invalid_times' => $itemsInvalidTimes,
                'items_without_thumbnail' => $itemsWithoutThumbnail,
                'items_pending_recut' => $itemsPendingRecut,
                'items_stale_thumbnails' => $itemsStaleThumbnails,
                'items_audit_mismatch' => $auditDrift['mismatch_count'],
                'items_audit_warning' => $auditDrift['warning_count'],
                'items_audit_ok' => $auditDrift['ok_count'] + $auditDrift['approved_count'],
                'items_youtube' => $itemsPublishedYouTube,
                'items_tiktok' => $itemsPublishedTikTok,
                'items_instagram' => $itemsPublishedInstagram,
                'items_published_total' => $itemsPublishedTotal,
            ]
        ]);
    }

    /**
     * Upload ou Associação do Vídeo Completo da Live
     */
    public function uploadVideo(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);

        if ($request->hasFile('video_file')) {
            $request->validate([
                'video_file' => 'required|file|mimes:mp4,mov,mkv,webm,avi|max:2097152' // até 2GB
            ]);

            $file = $request->file('video_file');
            $filename = 'live_' . $liveId . '_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('live_recordings', $filename, 'public');

            $live->recording_path = $path;
            $live->recording_filename = $filename;
            $live->save();

            return response()->json([
                'success' => true,
                'message' => 'Vídeo da live enviado com sucesso!',
                'recording_path' => $path,
                'recording_url' => Storage::url($path)
            ]);
        }

        if ($request->filled('video_path_manual')) {
            $path = trim((string) $request->input('video_path_manual'));

            // Limpa query strings de rastreamento do Instagram (ex: ?utm_source=...&exln=...)
            if (preg_match('#https?://(?:www\.)?instagram\.com/(reel|p|tv)/([a-zA-Z0-9_-]+)#i', $path, $m)) {
                $path = "https://www.instagram.com/{$m[1]}/{$m[2]}/";
            }

            // Se for uma URL externa (Instagram, TikTok, YouTube, ou link web)
            if (preg_match('/^https?:\/\//i', $path)) {
                $isSocialOrWebUrl = preg_match('/instagram\.com|tiktok\.com|youtube\.com|youtu\.be|facebook\.com|fb\.watch|twitter\.com|x\.com/i', $path)
                    || !preg_match('/\.(mp4|webm|mov|mkv|avi)(\?.*)?$/i', $path);

                if ($isSocialOrWebUrl) {
                    try {
                        $filename = 'live_' . $liveId . '_' . time() . '.mp4';
                        $destFolder = storage_path('app/public/live_recordings');
                        if (!is_dir($destFolder)) {
                            mkdir($destFolder, 0775, true);
                        }
                        $destPath = $destFolder . DIRECTORY_SEPARATOR . $filename;
                        $logPath = $destFolder . DIRECTORY_SEPARATOR . 'download_' . $liveId . '.log';

                        // Limpa log anterior
                        if (file_exists($logPath)) {
                            @unlink($logPath);
                        }

                        // Grava estado inicial no cache
                        \Illuminate\Support\Facades\Cache::put("live_video_download_{$liveId}", [
                            'status' => 'downloading',
                            'filename' => $filename,
                            'dest_path' => $destPath,
                            'log_path' => $logPath,
                            'rel_path' => 'live_recordings/' . $filename,
                            'url' => $path,
                            'started_at' => now()->toDateTimeString()
                        ], 3600);

                        $escapedUrl = escapeshellarg($path);
                        $escapedDest = escapeshellarg($destPath);
                        $escapedLog = escapeshellarg($logPath);

                        $isYoutubeUrl = (bool) preg_match('/youtube\.com|youtu\.be/i', $path);
                        // Para YouTube, prioriza H.264 (avc1) até 720p/1280px (rápido para baixar e fatiar no FFmpeg, evitando AV1 pesado)
                        $formatSpec = $isYoutubeUrl
                            ? 'bestvideo[vcodec^=avc1][width<=1280][height<=1280][ext=mp4]+bestaudio[ext=m4a]/bestvideo[vcodec^=avc1][ext=mp4]+bestaudio[ext=m4a]/bestvideo[ext=mp4]+bestaudio[ext=m4a]/best[ext=mp4]/best'
                            : 'bestvideo[ext=mp4]+bestaudio[ext=m4a]/best[ext=mp4]/best';

                        // Dispara em background via nohup escrevendo marcador __YTDLP_DONE__ somente após merge 100% concluído
                        $cmd = sprintf(
                            'nohup sh -c %s > %s 2>&1 &',
                            escapeshellarg("yt-dlp -f \"{$formatSpec}\" --concurrent-fragments 6 --merge-output-format mp4 --retries 5 --fragment-retries 5 --no-warnings --no-playlist --newline -o {$escapedDest} {$escapedUrl} && echo \"__YTDLP_DONE__\""),
                            $escapedLog
                        );
                        exec($cmd);

                        return response()->json([
                            'success' => true,
                            'is_async' => true,
                            'message' => 'Download do vídeo iniciado em segundo plano!',
                            'status_url' => route('admin.lives.cortes.video-download-status', ['liveId' => $liveId])
                        ]);
                    } catch (\Exception $e) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Erro ao iniciar download: ' . $e->getMessage()
                        ], 422);
                    }
                }
            }

            $live->recording_path = $path;
            $live->recording_filename = basename($path);
            $live->save();

            return response()->json([
                'success' => true,
                'message' => 'Caminho do vídeo associado com sucesso!',
                'recording_path' => $path,
                'recording_url' => str_starts_with($path, 'http') ? $path : Storage::url($path)
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Nenhum arquivo ou caminho fornecido.'], 400);
    }

    /**
     * Consulta o status do download em background do vídeo
     */
    public function getVideoDownloadStatus($liveId)
    {
        $info = \Illuminate\Support\Facades\Cache::get("live_video_download_{$liveId}");
        if (!$info) {
            $live = Live::find($liveId);
            if ($live && $live->recording_path) {
                return response()->json([
                    'status' => 'completed',
                    'progress' => 100,
                    'message' => 'Vídeo já vinculado!',
                    'recording_url' => str_starts_with($live->recording_path, 'http') ? $live->recording_path : Storage::url($live->recording_path)
                ]);
            }
            return response()->json(['status' => 'idle', 'progress' => 0]);
        }

        $logPath = $info['log_path'] ?? null;
        $destPath = $info['dest_path'] ?? null;
        $relPath = $info['rel_path'] ?? null;
        $filename = $info['filename'] ?? null;

        $progressPct = 0;
        $statusText = 'Baixando vídeo...';
        $isCompleted = false;
        $isError = false;
        $errorMessage = null;

        if ($logPath && file_exists($logPath)) {
            $content = file_get_contents($logPath);
            $lines = array_filter(explode("\n", trim($content)));

            if (!empty($lines)) {
                $lastLines = array_slice($lines, -15);
                foreach (array_reverse($lastLines) as $line) {
                    // Erro
                    if (str_contains($line, 'ERROR:') || str_contains($line, 'Permission denied')) {
                        $isError = true;
                        $errorMessage = $line;
                        break;
                    }
                    // Concluído / Merging
                    if (str_contains($line, '[Merger] Merging formats into') || str_contains($line, '100% of')) {
                        $progressPct = 99;
                        $statusText = 'Finalizando junção de áudio e vídeo...';
                    }
                    // Progresso download
                    if (preg_match('/\[download\]\s+([\d\.]+)%\s+of\s+([^\s]+)\s+at\s+([^\s]+)\s+ETA\s+([^\s]+)/', $line, $m)) {
                        $progressPct = (float) $m[1];
                        $totalSize = $m[2];
                        $speed = $m[3];
                        $eta = $m[4];
                        $statusText = "Baixando: {$progressPct}% de {$totalSize} ({$speed} - Restam {$eta})";
                        break;
                    } elseif (preg_match('/\[download\]\s+([\d\.]+)%/', $line, $m)) {
                        $progressPct = (float) $m[1];
                        $statusText = "Baixando: {$progressPct}%...";
                        break;
                    }
                }
            }
        }

        // Verificar se o download e a junção (merge) concluíram 100%
        if ($destPath && file_exists($destPath) && filesize($destPath) > 500000) {
            $logContent = file_exists($logPath) ? file_get_contents($logPath) : '';
            $isDone = str_contains($logContent, '__YTDLP_DONE__')
                || str_contains($logContent, 'Deleting original file')
                || (str_contains($logContent, '[download] 100%') && !str_contains($logContent, '[Merger]'));
            if ($isDone) {
                $live = Live::find($liveId);
                if ($live) {
                    $live->recording_path = $relPath;
                    $live->recording_filename = $filename;
                    $live->save();
                }

                \Illuminate\Support\Facades\Cache::forget("live_video_download_{$liveId}");

                return response()->json([
                    'status' => 'completed',
                    'progress' => 100,
                    'message' => 'Vídeo baixado e vinculado com sucesso!',
                    'recording_url' => Storage::url($relPath)
                ]);
            }
        }

        if ($isError) {
            \Illuminate\Support\Facades\Cache::forget("live_video_download_{$liveId}");
            return response()->json([
                'status' => 'error',
                'progress' => 0,
                'message' => $errorMessage ?: 'Falha ao baixar vídeo do link.'
            ]);
        }

        return response()->json([
            'status' => 'downloading',
            'progress' => $progressPct,
            'message' => $statusText
        ]);
    }

    /**
     * Dispara o processamento automático completo (Download Instagram + Transcrição + Minutagem + Cortes)
     */
    public function autoProcessLive(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $username = $request->input('username', 'de_minha_mania');
        $url = $request->input('url');

        // Limpa URL do Instagram removendo query strings de rastreamento
        if ($url) {
            $url = trim($url);
            if (preg_match('#https?://(?:www\.)?instagram\.com/(reel|p|tv)/([a-zA-Z0-9_-]+)#i', $url, $m)) {
                $url = "https://www.instagram.com/{$m[1]}/{$m[2]}/";
            }
        }

        $statusKey = "live_transcription_status_{$liveId}";

        $lastSourceUrl = \Illuminate\Support\Facades\Cache::get("live_{$liveId}_source_url");
        $force = $request->boolean('force') || ($url && $lastSourceUrl && $url !== $lastSourceUrl);

        // Diagnóstico Inteligente: verifica se tudo ou parte já foi executado
        $processor = app(\App\Services\LiveVideoAutoProcessorService::class);
        $summary = $processor->getPipelineSummary($live, $url);

        if (!$force && $summary['is_all_completed']) {
            $msg = "Esta live já está 100% processada! Todos os {$summary['total_items']} cortes já foram fatiados no formato original limpo.";

            \Illuminate\Support\Facades\Cache::put($statusKey, [
                'status' => 'completed',
                'progress' => 100,
                'message' => $msg
            ], 3600);

            return response()->json([
                'success' => true,
                'already_completed' => true,
                'message' => $msg,
                'summary' => $summary
            ]);
        }

        // Se já está processando em segundo plano, verifica se o processo está realmente vivo antes de bloquear
        $currentStatus = \Illuminate\Support\Facades\Cache::get($statusKey);
        if ($currentStatus && ($currentStatus['status'] ?? '') === 'processing') {
            $isStillRunning = trim((string) shell_exec("pgrep -f 'auto-process-live-video.*--live_id={$liveId}' 2>/dev/null")) !== '';
            if ($isStillRunning) {
                $extraNotice = ($force && $url)
                    ? ' Aguarde terminar antes de iniciar a substituição pelo novo link.'
                    : '';
                return response()->json([
                    'success' => true,
                    'is_async' => true,
                    'in_progress' => true,
                    'message' => '⏳ Já existe um processamento desta live em andamento (' . ($currentStatus['progress'] ?? 0) . '%: ' . ($currentStatus['message'] ?? '') . ').' . $extraNotice,
                    'status_url' => route('admin.lives.cortes.transcribe-status', ['liveId' => $liveId]),
                    'summary' => $summary
                ]);
            }
        }

        $initialPct = 5;
        if ($summary['phase3']['done']) {
            $initialPct = 75;
        } elseif ($summary['phase2']['done']) {
            $initialPct = 70;
        } elseif ($summary['phase1']['done']) {
            $initialPct = 20;
        }

        $pendingDesc = !empty($summary['pending_steps']) ? implode(', ', $summary['pending_steps']) : 'cortes pendentes';
        $initialMsg = "Iniciando processamento inteligente: executando " . $pendingDesc;

        \Illuminate\Support\Facades\Cache::put($statusKey, [
            'status' => 'processing',
            'progress' => $initialPct,
            'message' => $initialMsg
        ], 3600);

        $artisan = base_path('artisan');
        $urlArg = $url ? sprintf('--url=%s', escapeshellarg($url)) : '';
        $userArg = sprintf('--username=%s', escapeshellarg($username));
        $forceArg = $force ? '--force' : '';
        $cmd = sprintf('nohup php %s app:auto-process-live-video --live_id=%d %s %s %s > /dev/null 2>&1 &', escapeshellarg($artisan), $liveId, $userArg, $urlArg, $forceArg);
        exec($cmd);

        return response()->json([
            'success' => true,
            'is_async' => true,
            'message' => $initialMsg,
            'status_url' => route('admin.lives.cortes.transcribe-status', ['liveId' => $liveId]),
            'summary' => $summary
        ]);
    }

    /**
     * Salva ou Atualiza a Transcrição da Live (com timestamps)
     */
    public function saveTranscription(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);

        $sentences = $request->input('sentences', []);
        if (is_string($sentences)) {
            $sentences = json_decode($sentences, true) ?: [];
        }

        $live->transcription_raw = json_encode($sentences, JSON_UNESCAPED_UNICODE);
        $live->transcription_status = 'completed';
        $live->save();

        return response()->json([
            'success' => true,
            'message' => 'Transcrição salva com sucesso!',
            'total_sentences' => count($sentences)
        ]);
    }

    /**
     * Localiza o caminho absoluto do arquivo de vídeo no servidor

     */
    public function getLocalVideoPath(Live $live): ?string
    {
        if (empty($live->recording_path)) return null;

        $path = $live->recording_path;
        if (file_exists($path) && filesize($path) > 100000) {
            return $path;
        }

        $publicPath = Storage::disk('public')->path($path);
        if (file_exists($publicPath) && filesize($publicPath) > 100000) {
            return $publicPath;
        }

        $cleanRel = ltrim(preg_replace('/^(\/?storage\/)/i', '', $path), '/');

        $storageAppPublic = storage_path('app/public/' . $cleanRel);
        if (file_exists($storageAppPublic) && filesize($storageAppPublic) > 100000) {
            return $storageAppPublic;
        }

        $publicDir = public_path($cleanRel);
        if (file_exists($publicDir) && filesize($publicDir) > 100000) {
            return $publicDir;
        }

        $publicDirStorage = public_path('storage/' . $cleanRel);
        if (file_exists($publicDirStorage) && filesize($publicDirStorage) > 100000) {
            return $publicDirStorage;
        }

        return null;
    }

    /**
     * Transcreve o áudio do vídeo da Live com IA (Whisper) - Disparo Assíncrono para suportar lives longas (3h+)
     */
    public function transcribeAudio(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $videoPath = $this->getLocalVideoPath($live);

        if (!$videoPath) {
            return response()->json([
                'success' => false,
                'message' => 'Nenhum arquivo de vídeo local encontrado para transcrição. Faça o upload ou download do vídeo primeiro.'
            ], 400);
        }

        \Illuminate\Support\Facades\Cache::put("live_transcription_status_{$liveId}", [
            'status' => 'processing',
            'progress' => 5,
            'message' => 'Iniciando extração e fatiamento do áudio...'
        ], 3600);

        $artisan = base_path('artisan');
        $cmd = sprintf('nohup php %s app:transcribe-live-video --live_id=%d --auto_detect=0 > /dev/null 2>&1 &', escapeshellarg($artisan), $liveId);
        exec($cmd);

        return response()->json([
            'success' => true,
            'is_async' => true,
            'message' => 'Transcrição de áudio iniciada em segundo plano!',
            'status_url' => route('admin.lives.cortes.transcribe-status', ['liveId' => $liveId])
        ]);
    }

    /**
     * Consulta o status do processamento da transcrição/detecção em tempo real
     */
    public function getTranscriptionStatus($liveId)
    {
        $info = \Illuminate\Support\Facades\Cache::get("live_transcription_status_{$liveId}");
        if (!$info) {
            $live = Live::find($liveId);
            if ($live && $live->transcription_status === 'completed') {
                return response()->json([
                    'status' => 'completed',
                    'progress' => 100,
                    'message' => 'Transcrição e minutagens concluídas!'
                ]);
            }
            return response()->json(['status' => 'idle', 'progress' => 0]);
        }
        return response()->json($info);
    }

    /**
     * Executa a lógica de auto-detecção em cima de uma Live já transcrita
     */
    /**
     * Converte número em representações textuais em Português
     */
    protected function numberToPortugueseWords(int $num): array
    {
        $units = [
            0 => 'zero', 1 => 'um', 2 => 'dois', 3 => 'três', 4 => 'quatro',
            5 => 'cinco', 6 => 'seis', 7 => 'sete', 8 => 'oito', 9 => 'nove',
            10 => 'dez', 11 => 'onze', 12 => 'doze', 13 => 'treze', 14 => 'quatorze',
            15 => 'quinze', 16 => 'dezesseis', 17 => 'dezessete', 18 => 'dezoito', 19 => 'dezenove'
        ];
        $tens = [
            20 => 'vinte', 30 => 'trinta', 40 => 'quarenta', 50 => 'cinquenta',
            60 => 'sessenta', 70 => 'setenta', 80 => 'oitenta', 90 => 'noventa'
        ];
        $hundreds = [
            100 => 'cem', 200 => 'duzentos', 300 => 'trezentos', 400 => 'quatrocentos',
            500 => 'quinhentos', 600 => 'seiscentos', 700 => 'setecentos', 800 => 'oitocentos', 900 => 'novecentos'
        ];

        $results = [];

        if ($num < 20) {
            $results[] = $units[$num] ?? (string)$num;
            if ($num === 1) { $results[] = 'uma'; }
            if ($num === 2) { $results[] = 'duas'; }
            if ($num === 3) { $results[] = 'tres'; }
            if ($num === 6) { $results[] = 'meia'; }
        } elseif ($num < 100) {
            $t = (int) (floor($num / 10) * 10);
            $u = $num % 10;
            if ($u === 0) {
                $results[] = $tens[$t] ?? (string)$num;
            } else {
                $uWords = $this->numberToPortugueseWords($u);
                foreach ($uWords as $uw) {
                    $results[] = ($tens[$t] ?? '') . ' e ' . $uw;
                }
            }
        } elseif ($num === 100) {
            $results[] = 'cem';
        } elseif ($num < 1000) {
            $h = (int) (floor($num / 100) * 100);
            $rest = $num % 100;
            $hPrefix = ($h === 100) ? 'cento' : ($hundreds[$h] ?? '');
            if ($rest === 0) {
                $results[] = $hPrefix;
            } else {
                $restWords = $this->numberToPortugueseWords($rest);
                foreach ($restWords as $rw) {
                    $results[] = $hPrefix . ' e ' . $rw;
                }
            }
        }

        return array_unique($results);
    }

    /**
     * Retorna todas as variações faladas e numéricas de um código
     */
    protected function getCodeSearchVariations(string $code): array
    {
        $clean = trim($code);
        $variations = [$clean];
        if (is_numeric($clean)) {
            $intVal = (int) $clean;
            $variations[] = (string) $intVal;
            $variations[] = sprintf('%02d', $intVal);
            $words = $this->numberToPortugueseWords($intVal);
            $variations = array_merge($variations, $words);

            // Variações com dígitos espaçados ou por extenso dígito-a-dígito (Ex: "133" -> "1, 3, 3", "um três três")
            $digits = str_split((string)$intVal);
            if (count($digits) > 1) {
                $variations[] = implode(', ', $digits);
                $variations[] = implode(' ', $digits);
                $variations[] = implode(',', $digits);

                $digitWordMap = [
                    '0' => 'zero', '1' => 'um', '2' => 'dois', '3' => 'três', '4' => 'quatro',
                    '5' => 'cinco', '6' => 'seis', '7' => 'sete', '8' => 'oito', '9' => 'nove'
                ];
                $digitWords = array_map(fn($d) => $digitWordMap[$d] ?? $d, $digits);
                $variations[] = implode(' ', $digitWords);
                $variations[] = implode(', ', $digitWords);
                $variations[] = str_replace('três', 'tres', implode(' ', $digitWords));
                $variations[] = str_replace('três', 'tres', implode(', ', $digitWords));
                if (in_array('6', $digits, true)) {
                    $meiaWords = array_map(fn($d) => $d === '6' ? 'meia' : ($digitWordMap[$d] ?? $d), $digits);
                    $variations[] = implode(' ', $meiaWords);
                    $variations[] = implode(', ', $meiaWords);
                }
            }

            // Variações compostas faladas em português
            // Ex: 38 -> "30 e 8"
            if ($intVal >= 21 && $intVal <= 99) {
                $tens = (int)($digits[0] . '0');
                $unit = (int)$digits[1];
                if ($unit > 0) {
                    $variations[] = "{$tens} e {$unit}";
                }
            } elseif ($intVal >= 101 && $intVal <= 199) {
                $remainder = (int)substr((string)$intVal, 1);
                $variations[] = "cento e {$remainder}";
                $variations[] = "100 e {$remainder}";
                if ($remainder >= 21 && $remainder <= 99) {
                    $rDigits = str_split((string)$remainder);
                    $rTens = (int)($rDigits[0] . '0');
                    $rUnit = (int)$rDigits[1];
                    if ($rUnit > 0) {
                        $variations[] = "cento e {$rTens} e {$rUnit}";
                        $variations[] = "100 e {$rTens} e {$rUnit}";
                    }
                }
            }
        }
        return array_unique(array_filter($variations));
    }

    /**
     * Subdivide segmentos longos do Whisper que misturam frases de bate-papo/transição ("Vamos lá! Continuando!")
     * com o início da apresentação da peça na mesma linha da transcrição.
     */
    protected function normalizeTranscriptSentences(array $sentences): array
    {
        if (empty($sentences)) {
            return [];
        }

        $fillerClausePatterns = [
            'mais coisas', 'vamos lá', 'vamos la', 'bora lá', 'bora la',
            'começando de novo', 'comecando de novo', 'boa noite', 'boa tarde', 'deixa eu ver',
            'tem sim', 'tentar fazer rápido', 'tentar fazer rapido', 'só um minutinho',
            'continuando', 'ok, ok', 'vamos fazer umas', 'saiu para', 'saiu pra', 'saiu a ', 'saiu o ',
            'fila pro', 'fila para', 'fila pra', 'quem pediu', 'ficou para', 'ficou pra',
            'tá bom', 'ta bom', 'pronto, a live', 'respondi lá'
        ];

        $productProtectWords = [
            'olha', 'vestido', 'conjunto', 'conjuntinho', 'blusa', 'blusinha', 'calça', 'calca',
            'saia', 'sainha', 'camiseta', 'camisetinha', 'melissa', 'melissinha', 'macacão', 'macacao',
            'macaquinho', 'short', 'shortinho', 'pijama', 'pijaminha', 'casaco', 'jaqueta', 'tamanho', 'reais', 'código', 'codigo'
        ];

        // Pré-passo: Junta segmentos onde o Whisper quebrou a pronúncia do código no meio entre duas linhas consecutivas (ex: "...código um" + "três três.")
        $mergedSentences = [];
        $countRaw = count($sentences);
        for ($i = 0; $i < $countRaw; $i++) {
            $curr = $sentences[$i];
            $currText = trim($curr['text'] ?? '');
            if ($i + 1 < $countRaw && preg_match('/\b(?:c[oó]digo|pe[cç]a)(?:\s+(?:um|dois|tr[eê]s|quatro|cinco|seis|meia|sete|oito|nove|\d+))?\s*[, ]*$/iu', $currText)) {
                $next = $sentences[$i + 1];
                $nextText = trim($next['text'] ?? '');
                if (preg_match('/^(?:[\d,\s]+|(?:zero|um|dois|tr[eê]s|quatro|cinco|seis|meia|sete|oito|nove|e|\s|,)+)[.!?]?$/iu', $nextText)) {
                    $curr['end'] = $next['end'] ?? $curr['end'];
                    $curr['text'] = $currText . ' ' . $nextText;
                    $mergedSentences[] = $curr;
                    $i++;
                    continue;
                }
            }
            $mergedSentences[] = $curr;
        }
        $sentences = $mergedSentences;

        $normalized = [];

        foreach ($sentences as $s) {
            $text = trim($s['text'] ?? '');
            $sStart = (float) ($s['start'] ?? 0);
            $sEnd = (float) ($s['end'] ?? $sStart);
            $duration = max(0.1, $sEnd - $sStart);

            if ($text === '' || $duration < 3.0) {
                $normalized[] = $s;
                continue;
            }

            $clauses = preg_split('/(?<=[.!?])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            if (!is_array($clauses) || count($clauses) <= 1) {
                $normalized[] = $s;
                continue;
            }

            $fillerPrefixClauses = [];
            $remainingClauses = [];
            $inPrefix = true;

            foreach ($clauses as $clause) {
                $cClean = trim(mb_strtolower($clause));
                if ($inPrefix) {
                    $isClauseFiller = false;
                    foreach ($fillerClausePatterns as $fp) {
                        if (str_contains($cClean, $fp)) {
                            $isClauseFiller = true;
                            break;
                        }
                    }
                    if (!$isClauseFiller && preg_match('/\b\d+\s+saiu\b/iu', $cClean)) {
                        $isClauseFiller = true;
                    }

                    if ($isClauseFiller) {
                        $fillerPrefixClauses[] = $clause;
                    } else {
                        $inPrefix = false;
                        $remainingClauses[] = $clause;
                    }
                } else {
                    $remainingClauses[] = $clause;
                }
            }

            if (!empty($fillerPrefixClauses) && !empty($remainingClauses)) {
                $prefixText = implode(' ', $fillerPrefixClauses);
                $restText = implode(' ', $remainingClauses);
                $totalLen = max(1, mb_strlen($prefixText) + 1 + mb_strlen($restText));
                $prefixRatio = (mb_strlen($prefixText) + 1) / $totalLen;
                $splitTime = round($sStart + ($prefixRatio * $duration), 2);

                if ($splitTime > ($sStart + 0.3) && $splitTime < ($sEnd - 0.3)) {
                    $normalized[] = [
                        'start' => $sStart,
                        'end' => $splitTime,
                        'text' => $prefixText
                    ];
                    $normalized[] = [
                        'start' => $splitTime,
                        'end' => $sEnd,
                        'text' => $restText
                    ];
                    continue;
                }
            }

            $normalized[] = $s;
        }

        return $normalized;
    }

    /**
     * Segmentação de IA de Alta Precisão usando Gemini 2.5 Flash / Groq LLaMA 3.3 70B com Aprendizado Severino (Few-Shot Feedback)
     */
    protected function detectItemTimestampsWithAI(Live $live, array $sentences, $liveItems, ?int $startCode = null, bool $onlyUnreviewed = false, ?callable $progressCallback = null): array
    {
        $sentences = $this->normalizeTranscriptSentences($sentences);
        $geminiKey = config('services.gemini.paid_api_key') ?: (config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        $groqKey = config('services.groq.api_key') ?: env('GROQ_API_KEY');
        $openrouterKey = config('services.openrouter.api_key') ?: env('OPENROUTER_API_KEY', '');

        if (empty($geminiKey) && empty($groqKey) && empty($openrouterKey)) {
            Log::warning("[LiveVideoCuts] Nenhuma chave de IA configurada para segmentação.");
            return [];
        }

        // Filtra itens se houver startCode ou onlyUnreviewed
        $targetItems = $liveItems;
        $anchorContext = '';
        $initialAnchorSec = null;

        if ($startCode !== null) {
            // Acha o último item anterior a startCode para servir como âncora de tempo inicial
            $priorItem = $liveItems->filter(function($li) use ($startCode) {
                return (int) $li->codigo_live < $startCode && !empty($li->cut_end_sec);
            })->sortByDesc('cut_end_sec')->first();

            if ($priorItem && !empty($priorItem->cut_end_sec)) {
                $initialAnchorSec = (float) $priorItem->cut_end_sec;
                $anchorContext = "\nÂNCORA TEMPORAL: Os itens anteriores já estão fixados. A peça #{$priorItem->codigo_live} encerrou em {$priorItem->cut_end_sec}s. Portanto, a peça #{$startCode} COMEÇA a partir de {$priorItem->cut_end_sec}s em diante.\n";
            }

            $targetItems = $liveItems->filter(function($li) use ($startCode) {
                return (int) $li->codigo_live >= $startCode;
            });
        }

        if ($onlyUnreviewed && Schema::hasColumn('live_items', 'is_reviewed')) {
            $targetItems = $targetItems->filter(function($li) {
                return empty($li->is_reviewed);
            });
        }

        // Formata itens do catálogo em ordem enriquecendo com dados do produto (tamanho, marca, cor, preço)
        $itemsCatalog = [];
        foreach ($targetItems as $li) {
            $code = trim($li->codigo_live ?: '');
            if (!$code) continue;
            $itemsCatalog[] = [
                'live_item_id' => $li->id,
                'codigo_live' => $code,
                'nome' => $li->nome_do_produto ?? 'Peça',
                'tamanho' => !empty($li->tamanho) ? $li->tamanho : null,
                'marca' => !empty($li->marca) ? $li->marca : null,
                'cor' => !empty($li->cor) ? $li->cor : null,
                'preco' => !empty($li->preco) ? ('R$ ' . number_format($li->preco, 2, ',', '.')) : ''
            ];
        }

        if (empty($itemsCatalog)) {
            return [];
        }

        // Formata as frases da transcrição de forma compacta e indexada por tempo
        $transcriptFormatted = [];
        foreach ($sentences as $s) {
            $sStart = round((float) ($s['start'] ?? 0), 2);
            $sEnd = round((float) ($s['end'] ?? 0), 2);
            $text = trim($s['text'] ?? '');
            if ($text) {
                $transcriptFormatted[] = "[{$sStart}s - {$sEnd}s] {$text}";
            }
        }
        $transcriptText = implode("\n", $transcriptFormatted);

        // Busca na memória do Severino os cortes aprovados por humanos (Few-Shot Exemplars)
        $fewShotSection = '';
        if (Schema::hasTable('live_cut_feedbacks')) {
            $feedbacks = DB::table('live_cut_feedbacks')
                ->whereNotNull('start_sentence_snippet')
                ->where('cut_end_sec', '>', DB::raw('cut_start_sec'))
                ->orderBy('id', 'desc')
                ->limit(8)
                ->get();

            if ($feedbacks->isNotEmpty()) {
                $examples = [];
                foreach ($feedbacks as $fb) {
                    $prodName = $fb->product_name ?: 'Peça';
                    $cCode = $fb->codigo_live ?: '?';
                    $dur = round($fb->cut_end_sec - $fb->cut_start_sec, 1);
                    $startTxt = addslashes(trim(mb_substr($fb->start_sentence_snippet, 0, 120)));
                    $endTxt = addslashes(trim(mb_substr($fb->end_sentence_snippet, 0, 120)));
                    $examples[] = "- Exemplo (#{$cCode} - {$prodName}):\n  * Início da fala: \"{$startTxt}\"\n  * Fim da fala: \"{$endTxt}\"\n  * Duração: {$dur}s";
                }
                $fewShotSection = "\n\n### PADRÕES DE CORTES PADRÃO-OURO REVISADOS POR HUMANOS (APRENDA COM ESTE ESTILO REAL DA APRESENTADORA):\n" . implode("\n", $examples);
            }
        }

        $systemPrompt = <<<PROMPT
Você é o Severino Cortes, especialista sênior em inteligência artificial e minutagem de vídeo para Live Shopping de Brechó (Minha Mania).
Sua missão é identificar o intervalo EXATO de tempo (cut_start_sec e cut_end_sec) para o corte de vídeo de apresentação individual de cada peça da live.

REGRAS DE OURO E PADRÕES DA APRESENTADORA (MINHA MANIA):
1. PADRÃO FREQUENTE DE ENCERRAMENTO (NA MAIORIA DAS VEZES):
   - Na maioria das vezes, a apresentadora finaliza a apresentação de uma peça dizendo as características finais, o preço e/ou o código da peça atual (Ex: "...tamanho 39,40, 65 reais, código 1.").
   - O `cut_end_sec` DEVE terminar logo após essa fala final de fechamento da peça atual (com folga mínima de ~0.5s após a pronúncia).
   - O `cut_end_sec` NUNCA deve englobar o início da próxima peça!

2. TRANSIÇÃO E SEPARAÇÃO RÍGIDA ENTRE ITENS:
   - Assim que a apresentadora passa a descrever um novo item (muda de tamanho, de marca, de cor ou anuncia a próxima peça como "Uma Melissa 38...", "Próxima peça...", "Olha esse vestido..."), o corte da peça anterior JÁ ENCERROU.
   - O corte da peça N NUNCA deve conter a apresentação ou anúncio do código N+1, N+2, etc. Cada peça deve ter seu corte 100% isolado e individual.

3. VALIDAÇÃO CRUZADA COM O CATÁLOGO (TAMANHO, MARCA, PREÇO):
   - Compare o que a apresentadora fala na transcrição com os dados cadastrais da peça (`nome`, `tamanho`, `marca`, `cor`, `preco`).
   - Exemplo Real: A peça #101 é uma "Melissa Ulitsa" tamanho 39/40 por R$ 65. Quando ela fala "...tamanho 39,40, 65 reais, código 101.", a peça 101 ACABOU.
   - Quando ela começa a falar "Uma Melissa 38, topzera...", ela já começou a apresentar a peça #102 (tamanho 38). O corte da peça #101 NÃO PODE conter a fala da peça #102!

4. ORDEM CRONOLÓGICA MONOTÔNICA:
   - As peças são apresentadas sequencialmente em 3 dígitos (#101, #102, #103, ...).
   - O início da peça K+1 DEVE ser posterior ou igual ao fim da peça K.

5. DURAÇÃO TÍPICA:
   - A maioria dos cortes dura entre 15 e 60 segundos por peça. Cuidado com cortes longos de mais de 1 minuto, pois quase sempre indicam sobreposição indevida com itens vizinhos.

6. PRECISÃO DOS TIMESTAMPS (ALINHAMENTO COM A TRANSCRIÇÃO):
   - O `cut_start_sec` DEVE coincidir EXATAMENTE com o início (o número antes de 's -' no colchete `[start - end]`) da PRIMEIRA frase em que a apresentadora começou a falar da peça. NUNCA defina um timestamp arbitrário no meio de uma frase, pois isso cortará as primeiras palavras ditas pela apresentadora.
   - O `cut_end_sec` DEVE coincidir com o término (o número depois de '- ' no colchete) da frase de fechamento da peça atual.{$fewShotSection}

Retorne OBRIGATORIAMENTE um objeto JSON no formato:
{
  "cuts": [
    {
      "live_item_id": 123,
      "codigo_live": "101",
      "cut_start_sec": 570.0,
      "cut_end_sec": 605.5,
      "snippet": "Texto exato da fala correspondente APENAS a esta peça"
    }
  ]
}
PROMPT;

        $results = [];
        $liveItemsById = $liveItems->keyBy('id');
        $itemChunks = array_chunk($itemsCatalog, 6);
        $totalChunks = count($itemChunks);
        $lastKnownEndSec = $initialAnchorSec;
        $lastKnownStartSec = null;

        foreach ($itemChunks as $chunkIdx => $chunk) {
            $chunkNumber = $chunkIdx + 1;
            $currentAnchor = '';

            // Localiza na transcrição onde os códigos deste lote aparecem de fato (evita perder o Lote 1 quando há 10+ min de intro/brindes no início da live)
            $chunkFirstMentionSec = null;
            $chunkLastMentionSec = null;
            $minSearchSec = ($lastKnownEndSec !== null && $lastKnownEndSec > 0) ? max(0.0, $lastKnownEndSec - 5.0) : 0.0;

            foreach ($chunk as $cItem) {
                $cCode = trim((string) ($cItem['codigo_live'] ?? ''));
                if ($cCode === '') continue;
                $cVars = $this->getCodeSearchVariations($cCode);
                $cPatList = [];
                foreach ($cVars as $cv) {
                    $esc = preg_quote($cv, '/');
                    $cPatList[] = '(?:codigo|c.{1,3}digo|c[oó]digo|pe[cç]a|n[uú]mero|item)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?[:.]?\s*' . $esc;
                    $cPatList[] = $esc . '\s*[,.]?\s*(?:o\s+)?(?:codigo|c.{1,3}digo|c[oó]digo)';
                }
                $cPatRegex = '/\b(?:' . implode('|', $cPatList) . ')\b/iu';

                foreach ($sentences as $s) {
                    $sStart = (float) ($s['start'] ?? 0);
                    if ($sStart < $minSearchSec) continue;
                    if ($chunkFirstMentionSec !== null && $sStart > ($chunkFirstMentionSec + 420.0)) break;
                    $normTxt = preg_replace('/c\s*digo/iu', 'codigo', $s['text'] ?? '');
                    if (preg_match($cPatRegex, $normTxt)) {
                        if ($chunkFirstMentionSec === null || $sStart < $chunkFirstMentionSec) {
                            $chunkFirstMentionSec = $sStart;
                        }
                        $sEnd = (float) ($s['end'] ?? $sStart);
                        if ($chunkLastMentionSec === null || $sEnd > $chunkLastMentionSec) {
                            $chunkLastMentionSec = $sEnd;
                        }
                        break;
                    }
                }
            }

            if ($lastKnownEndSec !== null && $lastKnownEndSec > 0) {
                $currentAnchor = "\nÂNCORA TEMPORAL: A peça anterior foi finalizada exatamente em {$lastKnownEndSec}s. Os itens desta lista começam a partir de {$lastKnownEndSec}s em diante.\n";
                $windowStart = max(0, $lastKnownEndSec - 10);
                if ($chunkFirstMentionSec !== null && $chunkFirstMentionSec > ($lastKnownEndSec + 180)) {
                    $windowStart = max($lastKnownEndSec, $chunkFirstMentionSec - 45);
                }
                $windowEnd = max($windowStart + 280, ($chunkLastMentionSec !== null ? $chunkLastMentionSec + 45 : 0));
            } elseif ($chunkFirstMentionSec !== null) {
                $windowStart = max(0, $chunkFirstMentionSec - 45);
                $windowEnd = max($windowStart + 300, ($chunkLastMentionSec !== null ? $chunkLastMentionSec + 45 : 0));
            } else {
                $estimatedStartSec = max(0, ($chunkIdx * count($chunk) * 35) - 60);
                $windowStart = $estimatedStartSec;
                $windowEnd = $estimatedStartSec + 320;
            }

            // Segmenta apenas a janela temporal da transcrição relevante para este lote
            $transcriptFormatted = [];
            foreach ($sentences as $s) {
                $sStart = round((float) ($s['start'] ?? 0), 2);
                $sEnd = round((float) ($s['end'] ?? 0), 2);
                if ($sStart < $windowStart) continue;
                if ($sStart > $windowEnd) break;
                $text = trim($s['text'] ?? '');
                if ($text) {
                    $transcriptFormatted[] = "[{$sStart}s - {$sEnd}s] {$text}";
                    if (count($transcriptFormatted) >= 75) break; // Limita a 75 falas para nunca estourar tokens
                }
            }

            // Fallback de janela segura se estiver vazia (para nunca enviar a transcrição inteira de 30k tokens)
            if (empty($transcriptFormatted)) {
                $sliceStart = max(0, (int) (($chunkIdx / max(1, $totalChunks)) * count($sentences)) - 10);
                $slice = array_slice($sentences, $sliceStart, 40);
                foreach ($slice as $s) {
                    $sStart = round((float) ($s['start'] ?? 0), 2);
                    $sEnd = round((float) ($s['end'] ?? 0), 2);
                    $text = trim($s['text'] ?? '');
                    if ($text) {
                        $transcriptFormatted[] = "[{$sStart}s - {$sEnd}s] {$text}";
                    }
                }
            }

            $chunkTranscriptText = implode("\n", $transcriptFormatted);
            $userPrompt = "{$currentAnchor}Itens a Segmentar na Live (Lote {$chunkNumber}/{$totalChunks}):\n" . json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\nTranscrição do Trecho da Live:\n" . $chunkTranscriptText;

            $rawResponse = null;

            // 1. Google Gemini Nativo (Prioritário - Chave Paga e Contexto Amplo)
            if (empty($rawResponse) && !empty($geminiKey)) {
                $geminiModels = ['gemini-2.5-flash', 'gemini-flash-latest'];
                foreach ($geminiModels as $gModel) {
                    try {
                        $geminiUrl = "https://generativelanguage.googleapis.com/v1beta/models/{$gModel}:generateContent?key={$geminiKey}";
                        $geminiPayload = [
                            'system_instruction' => [
                                'parts' => [['text' => $systemPrompt]]
                            ],
                            'contents' => [
                                ['parts' => [['text' => $userPrompt]]]
                            ],
                            'generationConfig' => [
                                'response_mime_type' => 'application/json',
                                'temperature' => 0.1
                            ]
                        ];

                        $response = Http::timeout(25)->post($geminiUrl, $geminiPayload);
                        if ($response->successful()) {
                            $json = $response->json();
                            $rawResponse = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
                            if (!empty($rawResponse)) {
                                break;
                            }
                        } else {
                            Log::warning("[LiveVideoCuts] Gemini nativo ({$gModel}) falhou no lote {$chunkNumber}: " . $response->status() . " - " . $response->body());
                        }
                    } catch (\Exception $e) {
                        Log::warning("[LiveVideoCuts] Exceção no Gemini nativo ({$gModel}) (Lote {$chunkNumber}): " . $e->getMessage());
                    }
                }
            }

            // 2. Groq (LPU Ultrarrápido com modelos oficiais ativos)
            if (empty($rawResponse) && !empty($groqKey)) {
                $groqModels = ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant'];
                foreach ($groqModels as $grModel) {
                    try {
                        $groqPayload = [
                            'model' => $grModel,
                            'messages' => [
                                ['role' => 'system', 'content' => $systemPrompt],
                                ['role' => 'user', 'content' => $userPrompt]
                            ],
                            'response_format' => ['type' => 'json_object'],
                            'temperature' => 0.1,
                            'max_tokens' => 800
                        ];

                        $response = Http::withToken($groqKey)->timeout(20)->post('https://api.groq.com/openai/v1/chat/completions', $groqPayload);
                        if ($response->successful()) {
                            $json = $response->json();
                            $rawResponse = $json['choices'][0]['message']['content'] ?? null;
                            if (!empty($rawResponse)) {
                                break;
                            }
                        } else {
                            Log::warning("[LiveVideoCuts] Groq ({$grModel}) falhou no lote {$chunkNumber}: " . $response->status() . " - " . $response->body());
                            if ($response->status() === 429) {
                                sleep(2);
                            }
                        }
                    } catch (\Exception $e) {
                        Log::warning("[LiveVideoCuts] Exceção no Groq ({$grModel}) (Lote {$chunkNumber}): " . $e->getMessage());
                    }
                }
            }

            // 3. OpenRouter (Fallback)
            if (empty($rawResponse) && !empty($openrouterKey)) {
                $orModels = ['meta-llama/llama-3.3-70b-instruct', 'google/gemini-2.0-flash-001'];
                foreach ($orModels as $orModel) {
                    try {
                        $orPayload = [
                            'model' => $orModel,
                            'messages' => [
                                ['role' => 'system', 'content' => $systemPrompt],
                                ['role' => 'user', 'content' => $userPrompt]
                            ],
                            'response_format' => ['type' => 'json_object'],
                            'temperature' => 0.1
                        ];

                        $response = Http::withToken($openrouterKey)->timeout(30)->post('https://openrouter.ai/api/v1/chat/completions', $orPayload);
                        if ($response->successful()) {
                            $json = $response->json();
                            $rawResponse = $json['choices'][0]['message']['content'] ?? null;
                            if (!empty($rawResponse)) {
                                break;
                            }
                        } else {
                            Log::warning("[LiveVideoCuts] OpenRouter ({$orModel}) falhou no lote {$chunkNumber}: " . $response->status() . " - " . $response->body());
                        }
                    } catch (\Exception $e) {
                        Log::warning("[LiveVideoCuts] Exceção no OpenRouter ({$orModel}) (Lote {$chunkNumber}): " . $e->getMessage());
                    }
                }
            }

            // Pausa de 500ms para respeitar limites de requisição
            usleep(500000);

            $decoded = null;
            if (!empty($rawResponse)) {
                $cleanJson = trim($rawResponse);
                if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $cleanJson, $m)) {
                    $cleanJson = trim($m[1]);
                }
                $parsed = json_decode($cleanJson, true);
                if (is_array($parsed)) {
                    if (isset($parsed['items']) && is_array($parsed['items'])) {
                        $decoded = $parsed['items'];
                    } elseif (isset($parsed['cuts']) && is_array($parsed['cuts'])) {
                        $decoded = $parsed['cuts'];
                    } else {
                        $decoded = $parsed;
                    }
                }
                Log::info("[LiveVideoCuts] Lote {$chunkNumber}: " . (is_array($decoded) ? count($decoded) : 0) . " itens decodificados da IA.");
            }

            if (is_array($decoded) && !empty($decoded)) {
                foreach ($decoded as $entry) {
                    $liveItemId = $entry['live_item_id'] ?? null;
                    if (!$liveItemId || !$liveItemsById->has($liveItemId)) {
                        $code = (string) ($entry['codigo_live'] ?? '');
                        $matchedItem = $liveItems->firstWhere('codigo_live', $code);
                        if ($matchedItem) {
                            $liveItemId = $matchedItem->id;
                        } else {
                            continue;
                        }
                    }

                    $li = $liveItemsById->get($liveItemId);
                    $liCode = trim((string) ($li ? $li->codigo_live : ($entry['codigo_live'] ?? '')));

                    $start = round((float) ($entry['cut_start_sec'] ?? 0), 2);
                    $end = round((float) ($entry['cut_end_sec'] ?? 0), 2);

                    if ($start < 0 || $end <= $start) continue;

                    // Alinhamento exato de timestamps com as frases/palavras da transcrição (Whisper)
                    $alignedStart = $start;
                    $alignedEnd = $end;
                    $snippetRaw = trim($entry['snippet'] ?? '');

                    // 1. Se fornecido snippet, busca a correspondência exata por palavra ou frase
                    if (!empty($snippetRaw)) {
                        $snippetHead = mb_strtolower(trim(mb_substr($snippetRaw, 0, 40)));
                        $snippetWords = array_values(array_filter(explode(' ', $snippetHead)));

                        foreach ($sentences as $s) {
                            $sStart = (float) ($s['start'] ?? 0);
                            $sEnd = (float) ($s['end'] ?? 0);
                            $sText = mb_strtolower(trim($s['text'] ?? ''));

                            if (empty($sText)) continue;

                            // 1a. Se tiver array de palavras com timestamps (word-level)
                            if (!empty($s['words']) && is_array($s['words']) && !empty($snippetWords)) {
                                foreach ($s['words'] as $wObj) {
                                    $wText = mb_strtolower(trim($wObj['word'] ?? ''));
                                    if (!empty($wText) && str_contains($wText, $snippetWords[0])) {
                                        $alignedStart = (float) ($wObj['start'] ?? $sStart);
                                        break 2;
                                    }
                                }
                            }

                            // 1b. Se a frase contém o início do snippet, calcula o offset preciso
                            $pos = mb_strpos($sText, $snippetHead);
                            if ($pos !== false) {
                                if ($pos === 0) {
                                    $alignedStart = $sStart;
                                } else {
                                    // Posição proporcional dentro da frase
                                    $ratio = $pos / max(1, mb_strlen($sText));
                                    $alignedStart = round($sStart + ($ratio * ($sEnd - $sStart)), 2);
                                }
                                break;
                            } elseif (str_contains($snippetHead, mb_substr($sText, 0, 20))) {
                                $alignedStart = $sStart;
                                break;
                            }
                        }
                    }

                    // 2. Se o start caiu no meio de uma frase, ajusta para o início real da fala daquela frase
                    if ($alignedStart === $start) {
                        foreach ($sentences as $s) {
                            $sStart = (float) ($s['start'] ?? 0);
                            $sEnd = (float) ($s['end'] ?? 0);
                            if ($start >= $sStart && $start < ($sEnd - 0.1)) {
                                $alignedStart = $sStart;
                                break;
                            }
                        }
                    }

                    // 3. Ajusta o end: se a peça menciona seu código, o término do corte deve ser logo na conclusão dessa frase
                    $foundCodeSentence = false;

                    if (!empty($liCode)) {
                        $codeVariations = $this->getCodeSearchVariations($liCode);
                        $cRegexList = [];
                        foreach ($codeVariations as $cv) {
                            $cRegexList[] = '(?:c[oó]digo|pe[cç]a|n[uú]mero|item)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?[:.]?\s*' . preg_quote($cv, '/');
                        }
                        $cRegex = '/\b(?:' . implode('|', $cRegexList) . ')\b/iu';

                        $mentionIndex = null;
                        foreach ($sentences as $sIdx => $s) {
                            $sStart = (float) ($s['start'] ?? 0);
                            $sEnd = (float) ($s['end'] ?? 0);
                            $sText = $s['text'] ?? '';

                            if ($sStart >= ($alignedStart - 5.0) && $sStart <= ($end + 30.0) && preg_match($cRegex, $sText)) {
                                $mentionIndex = $sIdx;
                                $alignedEnd = $sEnd;
                                $foundCodeSentence = true;
                                break;
                            }
                        }

                        // Se encontrou a menção do código, verifica se a frase anterior era o início da apresentação da peça
                        if ($mentionIndex !== null && $mentionIndex > 0) {
                            $transPatterns = ['olha essa', 'olha esse', 'olha que', 'olha aí', 'olha ai', 'olha só', 'mais uma', 'mais um', 'essa daqui', 'esse daqui', 'próxima peça', 'vamos para', 'agora vamos'];
                            $fillerStopPatterns = ['mais coisas', 'vamos lá', 'vamos la', 'bora lá', 'bora la', 'começando de novo', 'boa noite', 'deixa eu ver', 'tem sim', 'tentar fazer rápido', 'só um minutinho'];
                            for ($bk = $mentionIndex - 1; $bk >= max(0, $mentionIndex - 4); $bk--) {
                                $bkStart = (float) ($sentences[$bk]['start'] ?? 0);
                                if ($lastKnownEndSec !== null && $lastKnownEndSec > 0 && $bkStart < ($lastKnownEndSec - 0.1)) break;
                                
                                $bkText = trim(mb_strtolower($sentences[$bk]['text'] ?? ''));
                                if (preg_match('/\b(?:c[oó]digo|pe[cç]a|n[uú]mero)\s*\d+/iu', $bkText)) break;

                                $isFiller = false;
                                foreach ($fillerStopPatterns as $fp) {
                                    if (str_contains($bkText, $fp)) {
                                        $isFiller = true;
                                        break;
                                    }
                                }
                                if ($isFiller) break;

                                foreach ($transPatterns as $tp) {
                                    if (str_contains($bkText, $tp)) {
                                        $alignedStart = $bkStart;
                                        break 2;
                                    }
                                }
                            }
                        }
                    }

                    if (!$foundCodeSentence) {
                        foreach ($sentences as $s) {
                            $sStart = (float) ($s['start'] ?? 0);
                            $sEnd = (float) ($s['end'] ?? 0);
                            if ($end > ($sStart + 0.1) && $end <= $sEnd) {
                                $alignedEnd = $sEnd;
                                break;
                            }
                        }
                    }

                    // 4. Garante que não sobrepõe a peça anterior e previne início idêntico acidental
                    if ($lastKnownStartSec !== null && abs($alignedStart - $lastKnownStartSec) < 1.0) {
                        if ($lastKnownEndSec !== null && $lastKnownEndSec > $alignedStart) {
                            $alignedStart = $lastKnownEndSec;
                        }
                    }
                    if ($lastKnownEndSec !== null && $lastKnownEndSec > 0 && $alignedStart < $lastKnownEndSec) {
                        $alignedStart = max($lastKnownEndSec, $alignedStart);
                    }
                    if ($alignedEnd <= $alignedStart) {
                        $alignedEnd = max($end, $alignedStart + 5.0);
                    }

                    $alignedStart = round($alignedStart, 2);
                    $alignedEnd = round($alignedEnd, 2);
                    $lastKnownStartSec = $alignedStart;

                    $snippet = $this->getSnippetForTimeRange($live, $alignedStart, $alignedEnd);
                    if (empty($snippet) && !empty($snippetRaw)) {
                        $snippet = $snippetRaw;
                    }

                    $li = $liveItemsById->get($liveItemId);
                    $timeChanged = !$li
                        || $li->cut_start_sec === null
                        || $li->cut_end_sec === null
                        || abs((float) $li->cut_start_sec - $alignedStart) >= 2.0
                        || abs((float) $li->cut_end_sec - $alignedEnd) >= 2.0;

                    $updatePayload = [
                        'cut_start_sec' => $alignedStart,
                        'cut_end_sec' => $alignedEnd,
                        'transcription_snippet' => $snippet,
                        'updated_at' => now()
                    ];

                    if ($timeChanged && $li && in_array($li->video_cut_status ?? '', ['recorded', 'edited'], true)) {
                        $updatePayload['video_cut_status'] = 'pending';
                    }

                    if (Schema::hasColumn('live_items', 'audit_status')) {
                        $updatePayload['audit_status'] = null;
                        $updatePayload['audit_score'] = null;
                        $updatePayload['audit_reason'] = null;
                        $updatePayload['audit_detected_code'] = null;
                        $updatePayload['audit_method'] = null;
                        $updatePayload['audited_at'] = null;
                    }

                    DB::table('live_items')
                        ->where('id', $liveItemId)
                        ->update($updatePayload);

                    $lastKnownEndSec = $alignedEnd;

                    $results[] = [
                        'live_item_id' => $liveItemId,
                        'codigo_live' => $li ? $li->codigo_live : ($entry['codigo_live'] ?? ''),
                        'cut_start_sec' => $alignedStart,
                        'cut_end_sec' => $alignedEnd,
                        'cut_start_formatted' => $this->formatSecondsToTime($alignedStart),
                        'cut_end_formatted' => $this->formatSecondsToTime($alignedEnd),
                        'duration_sec' => round($alignedEnd - $alignedStart, 1),
                        'snippet' => $snippet
                    ];
                }
            }

            if ($progressCallback) {
                $pct = min(95, 10 + (int) round(($chunkNumber / $totalChunks) * 85));
                $firstCode = $chunk[0]['codigo_live'] ?? '';
                $lastCode = end($chunk)['codigo_live'] ?? '';
                $progressCallback($pct, "Severino IA minutando peças #{$firstCode} a #{$lastCode} (Lote {$chunkNumber}/{$totalChunks})...");
            }
        }

        return $results;
    }

    /**
     * Algoritmo de Fallback: Detecção Cronológica Monotônica Sequencial
     */
    protected function performChronologicalHeuristicDetection(Live $live, array $sentences, $liveItems, ?float $initialStartSec = 0.0): array
    {
        $sentences = $this->normalizeTranscriptSentences($sentences);

        $results = [];
        $inputPath = Storage::disk('public')->path($live->recording_path);
        if (!file_exists($inputPath) && file_exists($live->recording_path)) {
            $inputPath = $live->recording_path;
        }
        $videoDuration = $this->getVideoDuration($inputPath);

        // Inicializa a âncora cronológica
        $lastEndSec = (float) ($initialStartSec ?? 0.0);
        $itemsList = $liveItems instanceof \Illuminate\Support\Collection ? $liveItems->values()->all() : array_values((array) $liveItems);
        $totalItems = count($itemsList);
        $winnerAnnounceRegex = '/\b(?:saiu\s+(?:para|pra|pro|a|o)|fila\s+(?:para|pra|pro)|ficou\s+(?:para|pra))\b/iu';

        foreach ($itemsList as $itemIdx => $li) {
            $code = trim(strtolower($li->codigo_live ?: ''));
            if (!$code) continue;

            $searchAnchor = max(0.0, $lastEndSec - 5.0);

            // Calcula o teto temporal ($nextItemCeilingSec) olhando a menção explícita da próxima peça (evita pular peças quando a apresentadora erra/repete um código)
            $nextItemCeilingSec = null;
            for ($lookIdx = $itemIdx + 1; $lookIdx <= min($totalItems - 1, $itemIdx + 2); $lookIdx++) {
                $nextCode = trim(strtolower($itemsList[$lookIdx]->codigo_live ?: ''));
                if ($nextCode === '' || $nextCode === $code) continue;

                $nextVars = $this->getCodeSearchVariations($nextCode);
                $nextPats = [];
                foreach ($nextVars as $nv) {
                    $escNv = preg_quote($nv, '/');
                    $nextPats[] = '(?:codigo|c.{1,3}digo|c[oó]digo|pe[cç]a|n[uú]mero|item|c[oó]d\.?|\bc\b)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?[:.]?\s*' . $escNv;
                    $nextPats[] = $escNv . '\s*[,.]?\s*(?:o\s+)?(?:codigo|c.{1,3}digo|c[oó]digo)';
                }
                $nextRegex = '/\b(?:' . implode('|', $nextPats) . ')\b/iu';

                foreach ($sentences as $s) {
                    $sStart = (float) ($s['start'] ?? 0);
                    if ($sStart < max(0.0, $lastEndSec + 5.0)) continue;
                    if ($lastEndSec > 0 && $sStart > ($lastEndSec + 480.0)) break;

                    $sText = $s['text'] ?? '';
                    if (preg_match($winnerAnnounceRegex, $sText)) continue;

                    $normNext = preg_replace('/c\s*digo/iu', 'codigo', $sText);
                    if (preg_match($nextRegex, $normNext)) {
                        $nextItemCeilingSec = $sStart;
                        break 2;
                    }
                }
            }

            $variations = $this->getCodeSearchVariations($code);
            $regexPatterns = [];
            foreach ($variations as $var) {
                $escaped = preg_quote($var, '/');
                $regexPatterns[] = '(?:codigo|c.{1,3}digo|c[oó]digo|pe[cç]a|n[uú]mero|item|c[oó]d\.?|\bc\b)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?[:.]?\s*' . $escaped;
                $regexPatterns[] = $escaped . '\s*[,.]?\s*(?:o\s+)?(?:codigo|c.{1,3}digo|c[oó]digo)';
            }
            $combinedRegex = '/\b(?:' . implode('|', $regexPatterns) . ')\b/iu';

            $bestMention = null;

            // 1ª tentativa: Menção explícita de apresentação na janela sequencial à frente ($searchAnchor até +8 minutos)
            foreach ($sentences as $idx => $s) {
                $sStart = (float) ($s['start'] ?? 0);
                if ($searchAnchor > 0 && $sStart < $searchAnchor) continue;
                if ($nextItemCeilingSec !== null && $sStart >= $nextItemCeilingSec) break;
                if ($searchAnchor > 0 && $sStart > ($searchAnchor + 480.0)) break;

                $text = $s['text'] ?? '';
                if (preg_match($winnerAnnounceRegex, $text)) continue;

                // Normaliza ruído e caracteres corrompidos de encoding (ex: cdigo -> codigo)
                $normText = preg_replace('/c\s*digo/iu', 'codigo', $text);
                if (preg_match($combinedRegex, $normText)) {
                    $bestMention = [
                        'index' => $idx,
                        'start' => $sStart,
                        'end' => (float) ($s['end'] ?? 0),
                        'text' => $text
                    ];
                    break;
                }
            }

            // 2ª tentativa: Se não achou em 8min, expande a janela para até 15 minutos à frente
            if (!$bestMention) {
                foreach ($sentences as $idx => $s) {
                    $sStart = (float) ($s['start'] ?? 0);
                    if ($searchAnchor > 0 && $sStart < $searchAnchor) continue;
                    if ($nextItemCeilingSec !== null && $sStart >= $nextItemCeilingSec) break;
                    if ($searchAnchor > 0 && $sStart > ($searchAnchor + 900.0)) break;

                    $text = $s['text'] ?? '';
                    if (preg_match($winnerAnnounceRegex, $text)) continue;

                    $normText = preg_replace('/c\s*digo/iu', 'codigo', $text);
                    if (preg_match($combinedRegex, $normText)) {
                        $bestMention = [
                            'index' => $idx,
                            'start' => $sStart,
                            'end' => (float) ($s['end'] ?? 0),
                            'text' => $text
                        ];
                        break;
                    }
                }
            }

            // 3ª tentativa: Se a apresentadora trocou/repetiu o número do código por engano entre a peça anterior e a próxima peça conhecida
            if (!$bestMention && $lastEndSec > 0 && $nextItemCeilingSec !== null && ($nextItemCeilingSec - $lastEndSec) <= 180.0) {
                $anyCodeClosingRegex = '/\b(?:codigo|c.{1,3}digo|c[oó]digo|pe[cç]a|n[uú]mero|item)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?[:.]?\s*\d+/iu';
                foreach ($sentences as $idx => $s) {
                    $sStart = (float) ($s['start'] ?? 0);
                    if ($sStart < ($lastEndSec + 1.0)) continue;
                    if ($sStart >= ($nextItemCeilingSec - 2.0)) break;

                    $text = $s['text'] ?? '';
                    if (preg_match($winnerAnnounceRegex, $text)) continue;
                    $normText = preg_replace('/c\s*digo/iu', 'codigo', $text);
                    if (preg_match($anyCodeClosingRegex, $normText)) {
                        $bestMention = [
                            'index' => $idx,
                            'start' => $sStart,
                            'end' => (float) ($s['end'] ?? 0),
                            'text' => $text
                        ];
                        break;
                    }
                }
            }

            // 4ª tentativa: Número isolado no texto na janela sequencial à frente (ignorando anúncios de ganhadoras)
            if (!$bestMention && is_numeric($code)) {
                $numRegex = '/\b' . preg_quote($code, '/') . '\b/i';
                foreach ($sentences as $idx => $s) {
                    $sStart = (float) ($s['start'] ?? 0);
                    if ($searchAnchor > 0 && $sStart < $searchAnchor) continue;
                    if ($nextItemCeilingSec !== null && $sStart >= $nextItemCeilingSec) break;
                    if ($searchAnchor > 0 && $sStart > ($searchAnchor + 360.0)) break;

                    $text = $s['text'] ?? '';
                    if (preg_match($winnerAnnounceRegex, $text)) continue;
                    if (preg_match($numRegex, $text)) {
                        $bestMention = [
                            'index' => $idx,
                            'start' => $sStart,
                            'end' => (float) ($s['end'] ?? 0),
                            'text' => $text
                        ];
                        break;
                    }
                }
            }

            // 5ª tentativa: Correspondência por palavras-chave do produto (marca/nome) na janela à frente
            if (!$bestMention) {
                $pName = trim(strtolower($li->nome_do_produto ?? ''));
                $pBrand = trim(strtolower($li->marca ?? ''));
                $keyWords = array_filter(explode(' ', "{$pName} {$pBrand}"), function($w) {
                    return mb_strlen($w) >= 4 && !in_array($w, ['peca', 'peça', 'tamanho', 'para', 'com', 'feminino', 'masculino', 'adulto', 'infantil']);
                });

                if (!empty($keyWords)) {
                    foreach ($sentences as $idx => $s) {
                        $sStart = (float) ($s['start'] ?? 0);
                        if ($searchAnchor > 0 && $sStart < $searchAnchor) continue;
                        if ($nextItemCeilingSec !== null && $sStart >= $nextItemCeilingSec) break;
                        if ($searchAnchor > 0 && $sStart > ($searchAnchor + 360.0)) break;

                        $sText = mb_strtolower($s['text'] ?? '');
                        if (preg_match($winnerAnnounceRegex, $sText)) continue;
                        foreach ($keyWords as $kw) {
                            if (str_contains($sText, $kw)) {
                                $bestMention = [
                                    'index' => $idx,
                                    'start' => $sStart,
                                    'end' => (float) ($s['end'] ?? 0),
                                    'text' => $s['text'] ?? ''
                                ];
                                break 2;
                            }
                        }
                    }
                }
            }

            // 5ª tentativa: Se não achou na janela local, busca menção explícita de código em toda a live (inclusive fora de ordem)
            if (!$bestMention) {
                foreach ($sentences as $idx => $s) {
                    $text = $s['text'] ?? '';
                    if (preg_match($combinedRegex, $text)) {
                        $bestMention = [
                            'index' => $idx,
                            'start' => (float) ($s['start'] ?? 0),
                            'end' => (float) ($s['end'] ?? 0),
                            'text' => $text
                        ];
                        break;
                    }
                }
            }

            if ($bestMention) {
                $mentionIndex = $bestMention['index'];
                $mentionTime = $bestMention['start'];

                // Busca início do bloco respeitando transições de fala e descartando frases curtas de bate-papo/transição vazia
                $startIndex = max(0, $mentionIndex - 6);
                $startTime = $mentionTime;
                $fillerStopPatterns = [
                    'mais coisas', 'vamos lá', 'vamos la', 'bora lá', 'bora la',
                    'começando de novo', 'comecando de novo', 'boa noite', 'boa tarde', 'deixa eu ver',
                    'tem sim', 'tentar fazer rápido', 'tentar fazer rapido', 'só um minutinho',
                    'continuando', 'ok, ok', 'vamos fazer umas', 'saiu para', 'saiu pra', 'fila pro', 'fila para',
                    'quem pediu', 'ficou para', 'ficou pra'
                ];

                for ($i = $mentionIndex; $i >= $startIndex; $i--) {
                    $sStart = (float) ($sentences[$i]['start'] ?? 0);
                    $sEnd = (float) ($sentences[$i]['end'] ?? 0);
                    if (($mentionTime - $sStart) > 38) break;

                    // Nunca recuar para antes do término da peça anterior
                    if ($lastEndSec !== null && $lastEndSec > 0 && $sStart < ($lastEndSec - 0.1)) {
                        break;
                    }

                    // Se houver um buraco de silêncio maior que 10s entre esta frase e a próxima, o bloco da peça começou depois do silêncio
                    if ($i < $mentionIndex) {
                        $nextSentenceStart = (float) ($sentences[$i + 1]['start'] ?? $sEnd);
                        if (($nextSentenceStart - $sEnd) > 10.0) {
                            break;
                        }
                    }

                    $sText = trim(mb_strtolower($sentences[$i]['text'] ?? ''));

                    if ($i < $mentionIndex) {
                        // Se a frase anterior já cita código numérico de outra peça, ela pertence à peça anterior!
                        if (preg_match('/\b(?:c[oó]digo|pe[cç]a|n[uú]mero|c)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?\d+/iu', $sText)) {
                            break;
                        }

                        // Ignora frases de bate-papo/transição de bloco (ex: "Mais coisas.", "Vamos lá!", "Continuando")
                        $isFiller = false;
                        foreach ($fillerStopPatterns as $fp) {
                            if (str_contains($sText, $fp)) {
                                $isFiller = true;
                                break;
                            }
                        }
                        if ($isFiller) {
                            break;
                        }
                    }

                    $startTime = $sStart;
                }

                $endTime = (float) ($sentences[$mentionIndex]['end'] ?? ($mentionTime + 15));
                $finalStart = max(0, round($startTime, 2));
                if ($lastEndSec !== null && $lastEndSec > 0) {
                    $finalStart = max($lastEndSec, $finalStart);
                }
                $finalEnd = round($endTime, 2);
                if (isset($sentences[$mentionIndex + 1])) {
                    $nextStart = (float) ($sentences[$mentionIndex + 1]['start'] ?? 0);
                    if ($nextStart >= $endTime && $finalEnd > $nextStart) {
                        $finalEnd = round($nextStart, 2);
                    }
                }

                $lastEndSec = max($lastEndSec, $finalEnd);
            } else {
                // Fallback sequencial estimado cronologicamente
                $finalStart = round(max(0, $lastEndSec), 1);
                $finalEnd = round($finalStart + 35.0, 1);

                // Evita que o fallback sequencial extrapole o fim do vídeo
                if ($videoDuration !== null && $finalStart >= ($videoDuration - 10)) {
                    $finalStart = max(0.0, round($videoDuration - 30.0, 1));
                    $finalEnd = round($videoDuration, 1);
                }

                $lastEndSec = $finalEnd;
            }

            if ($videoDuration !== null) {
                if ($finalStart >= $videoDuration) {
                    $finalStart = max(0.0, round($videoDuration - 20.0, 1));
                }
                if ($finalEnd > $videoDuration) {
                    $finalEnd = $videoDuration;
                }
            }
            if ($finalEnd <= $finalStart) {
                $finalEnd = $videoDuration !== null ? min($videoDuration, $finalStart + 20.0) : ($finalStart + 20.0);
            }

            $lastEndSec = $finalEnd;
            $snippet = $this->getSnippetForTimeRange($live, $finalStart, $finalEnd);

            $timeChanged = $li->cut_start_sec === null
                || $li->cut_end_sec === null
                || abs((float) $li->cut_start_sec - $finalStart) >= 2.0
                || abs((float) $li->cut_end_sec - $finalEnd) >= 2.0;

            $heurUpdate = [
                'cut_start_sec' => $finalStart,
                'cut_end_sec' => $finalEnd,
                'transcription_snippet' => $snippet,
                'updated_at' => now()
            ];

            if ($timeChanged && in_array($li->video_cut_status ?? '', ['recorded', 'edited'], true)) {
                $heurUpdate['video_cut_status'] = 'pending';
            }

            if (Schema::hasColumn('live_items', 'audit_status')) {
                $heurUpdate['audit_status'] = null;
                $heurUpdate['audit_score'] = null;
                $heurUpdate['audit_reason'] = null;
                $heurUpdate['audit_detected_code'] = null;
                $heurUpdate['audit_method'] = null;
                $heurUpdate['audited_at'] = null;
            }

            DB::table('live_items')
                ->where('id', $li->id)
                ->update($heurUpdate);

            $results[] = [
                'live_item_id' => $li->id,
                'codigo_live' => $li->codigo_live,
                'cut_start_sec' => $finalStart,
                'cut_end_sec' => $finalEnd,
                'cut_start_formatted' => $this->formatSecondsToTime($finalStart),
                'cut_end_formatted' => $this->formatSecondsToTime($finalEnd),
                'duration_sec' => round($finalEnd - $finalStart, 1),
                'snippet' => $snippet
            ];
        }

        return $results;
    }

    /**
     * Algoritmo inteligente de correspondência de transcrição fonética + IA
     */
    public function performAutoDetection(Live $live, ?int $startCode = null, bool $onlyUnreviewed = false, ?callable $progressCallback = null): array
    {
        $sentences = json_decode($live->transcription_raw, true) ?: [];
        if (empty($sentences)) {
            return [];
        }

        $liveItems = DB::table('live_items')
            ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $live->id)
            ->select('live_items.*', 'items.nome_do_produto', 'items.preco', 'items.tamanho', 'items.marca', 'items.cor', 'items.descricao')
            ->orderBy('live_items.id', 'asc')
            ->get();

        if ($liveItems->isEmpty()) {
            return [];
        }

        // 1. Segmentação global / em lote com IA (Groq / OpenRouter / Gemini)
        Log::info("[LiveVideoCuts] Executando segmentação de minutagem com IA para Live #{$live->id} (startCode: " . ($startCode ?: 'todos') . ")...");
        $aiResults = $this->detectItemTimestampsWithAI($live, $sentences, $liveItems, $startCode, $onlyUnreviewed, $progressCallback);

        // 2. Complementação: verifica os itens pendentes que não foram processados pela IA e aplica o matcher cronológico neles
        $alreadyDetectedIds = array_filter(array_column($aiResults, 'live_item_id'));
        $pendingQuery = DB::table('live_items')
            ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $live->id);

        if (!empty($alreadyDetectedIds)) {
            $pendingQuery->whereNotIn('live_items.id', $alreadyDetectedIds);
        }

        if ($startCode !== null) {
            $pendingQuery->where('live_items.codigo_live', '>=', $startCode);
        }

        if ($onlyUnreviewed && Schema::hasColumn('live_items', 'is_reviewed')) {
            $pendingQuery->where(function($q) {
                $q->whereNull('live_items.is_reviewed')
                  ->orWhere('live_items.is_reviewed', false);
            });
        }

        $pendingItems = $pendingQuery->select('live_items.*', 'items.nome_do_produto', 'items.preco', 'items.tamanho', 'items.marca', 'items.cor', 'items.descricao')
            ->orderBy('live_items.id', 'asc')
            ->get();

        if ($pendingItems->isNotEmpty()) {
            Log::info("[LiveVideoCuts] Complementando minutagem com fallback heurístico para " . $pendingItems->count() . " itens pendentes na Live #{$live->id}...");
            $heuristicResults = $this->performChronologicalHeuristicDetection($live, $sentences, $pendingItems);
            $aiResults = array_merge($aiResults, $heuristicResults);
        }

        // 3. Re-audita rapidamente os itens recém-minutados com base nos NOVOS horários para atualizar o painel na hora
        $processedIds = array_values(array_unique(array_filter(array_column($aiResults, 'live_item_id'))));
        if (!empty($processedIds) && Schema::hasColumn('live_items', 'audit_status')) {
            try {
                $auditService = app(LiveCutAuditService::class);
                $allRowsForAudit = DB::table('live_items')
                    ->join('items', 'live_items.item_id', '=', 'items.id')
                    ->where('live_items.live_id', $live->id)
                    ->select([
                        'live_items.*',
                        'items.nome_do_produto as item_nome',
                        'items.descricao as item_descricao',
                        'items.codigo as item_codigo',
                        'items.preco as item_price',
                        'items.image as item_image',
                        'items.marca as item_marca',
                        'items.cor as item_cor',
                        'items.tamanho as item_tamanho',
                    ])
                    ->orderBy('live_items.id', 'asc')
                    ->get();

                $batchCtx = $auditService->buildBatchContext($allRowsForAudit);
                $processedSet = array_flip($processedIds);

                foreach ($allRowsForAudit as $aRow) {
                    if (!isset($processedSet[$aRow->id])) {
                        continue;
                    }
                    $aRes = $auditService->auditLiveItem($aRow, $live, false, $batchCtx[$aRow->id] ?? []);
                    $auditService->persistAuditResult((int) $aRow->id, $aRes);
                }
            } catch (\Throwable $e) {
                Log::warning("[LiveVideoCuts] Falha na re-auditoria pós-minutagem da Live #{$live->id}: " . $e->getMessage());
            }
        }

        Log::info("[LiveVideoCuts] Minutagem concluída para Live #{$live->id}: " . count($aiResults) . " itens totalizados.");
        return $aiResults;
    }

    /**
     * Endpoint de Detecção Automática de Início e Fim por Código / Transcrição
     */
    public function autoDetectTimestamps(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $sentences = json_decode($live->transcription_raw, true) ?: [];
        $startCode = $request->input('start_code') ? (int) $request->input('start_code') : null;
        $onlyUnreviewed = $request->has('only_unreviewed') ? (bool) $request->input('only_unreviewed') : true;

        // Se a transcrição estiver vazia, dispara transcrição assíncrona do vídeo
        if (empty($sentences)) {
            $videoPath = $this->getLocalVideoPath($live);
            if ($videoPath) {
                Cache::put("live_transcription_status_{$liveId}", [
                    'status' => 'processing',
                    'progress' => 5,
                    'message' => 'Iniciando extração do áudio e transcrição da live...'
                ], 3600);

                $artisan = base_path('artisan');
                $cmd = sprintf('nohup php %s app:transcribe-live-video --live_id=%d --auto_detect=1 > /dev/null 2>&1 &', escapeshellarg($artisan), $liveId);
                exec($cmd);

                return response()->json([
                    'success' => true,
                    'is_async' => true,
                    'message' => 'Transcrição e detecção iniciadas em segundo plano!',
                    'status_url' => route('admin.lives.cortes.transcribe-status', ['liveId' => $liveId])
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Nenhum vídeo carregado para esta live. Carregue o vídeo primeiro ou clique em Auto-Processar Instagram.'
            ], 400);
        }

        // Se já possui transcrição, dispara a minutagem assíncrona com Severino IA
        Cache::put("live_transcription_status_{$liveId}", [
            'status' => 'processing',
            'progress' => 10,
            'message' => 'Severino IA iniciando análise de minutagem dos cortes...'
        ], 3600);

        $artisan = base_path('artisan');
        $cmd = sprintf(
            'nohup php %s app:auto-detect-live-cuts --live_id=%d %s %s > /dev/null 2>&1 &',
            escapeshellarg($artisan),
            $liveId,
            $startCode ? '--start_code=' . $startCode : '',
            $onlyUnreviewed ? '--only_unreviewed=1' : ''
        );
        exec($cmd);

        return response()->json([
            'success' => true,
            'is_async' => true,
            'message' => 'Minutagem com Severino IA iniciada em segundo plano!',
            'status_url' => route('admin.lives.cortes.transcribe-status', ['liveId' => $liveId])
        ]);
    }

    /**
     * Extrai trecho do texto da transcrição e limites de frases de início e fim
     */
    protected function extractBoundarySentences(Live $live, float $start, float $end): array
    {
        $sentences = json_decode($live->transcription_raw, true) ?: [];
        if (empty($sentences)) {
            return ['start_sentence' => '', 'end_sentence' => '', 'full_text' => ''];
        }
        $sentences = $this->normalizeTranscriptSentences($sentences);

        $matchedTexts = [];
        $firstSentence = '';
        $lastSentence = '';

        foreach ($sentences as $s) {
            $sStart = (float) ($s['start'] ?? 0);
            $sEnd = (float) ($s['end'] ?? 0);

            // Frases que sobrepõem o intervalo [start, end] com margem para evitar invasão de frases vizinhas
            if ($sEnd > ($start + 0.2) && $sStart < ($end - 0.2)) {
                $text = trim($s['text'] ?? '');
                if (!empty($text)) {
                    if (empty($firstSentence)) {
                        $firstSentence = $text;
                    }
                    $lastSentence = $text;
                    $matchedTexts[] = $text;
                }
            }
        }

        // Fallback se não pegou nenhuma frase pelo filtro estrito
        if (empty($matchedTexts)) {
            foreach ($sentences as $s) {
                $sStart = (float) ($s['start'] ?? 0);
                $sEnd = (float) ($s['end'] ?? 0);
                if ($sEnd >= ($start - 0.5) && $sStart <= ($end + 0.5)) {
                    $text = trim($s['text'] ?? '');
                    if (!empty($text)) {
                        if (empty($firstSentence)) $firstSentence = $text;
                        $lastSentence = $text;
                        $matchedTexts[] = $text;
                    }
                }
            }
        }

        return [
            'start_sentence' => $firstSentence,
            'end_sentence' => $lastSentence,
            'full_text' => implode(' ', $matchedTexts)
        ];
    }

    /**
     * Extrai trecho do texto da transcrição correspondente ao intervalo de tempo especificado
     */
    protected function getSnippetForTimeRange(Live $live, float $start, float $end): string
    {
        $res = $this->extractBoundarySentences($live, $start, $end);
        return $res['full_text'];
    }

    /**
     * Salva Manualmente os Timestamps de um Item e Alimenta o Aprendizado do Severino
     */
    public function saveItemTimestamp(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $startRaw = $request->input('cut_start_sec');
        $endRaw = $request->input('cut_end_sec');

        $start = $this->parseTimeToSeconds($startRaw);
        $end = $this->parseTimeToSeconds($endRaw);

        if ($start === null || $end === null || $end <= $start) {
            return response()->json([
                'success' => false,
                'message' => 'O tempo de fim deve ser maior que o tempo de início.'
            ], 422);
        }

        $boundaries = $this->extractBoundarySentences($live, $start, $end);

        $middleStartRaw = $request->input('middle_cut_start_sec');
        $middleEndRaw = $request->input('middle_cut_end_sec');

        $middleStart = ($middleStartRaw !== null && $middleStartRaw !== '') ? (float) $middleStartRaw : null;
        $middleEnd = ($middleEndRaw !== null && $middleEndRaw !== '') ? (float) $middleEndRaw : null;

        if ($middleStart !== null && $middleEnd !== null) {
            if ($middleEnd <= $middleStart || $middleStart <= $start || $middleEnd >= $end) {
                $middleStart = null;
                $middleEnd = null;
            }
        } else {
            $middleStart = null;
            $middleEnd = null;
        }

        $updateData = [
            'cut_start_sec' => round($start, 2),
            'cut_end_sec' => round($end, 2),
            'transcription_snippet' => $boundaries['full_text'],
            'updated_at' => now()
        ];

        if (Schema::hasColumn('live_items', 'middle_cut_start_sec')) {
            $updateData['middle_cut_start_sec'] = $middleStart !== null ? round($middleStart, 2) : null;
            $updateData['middle_cut_end_sec'] = $middleEnd !== null ? round($middleEnd, 2) : null;
        }

        if (Schema::hasColumn('live_items', 'is_reviewed')) {
            $updateData['is_reviewed'] = true;
        }
        if (Schema::hasColumn('live_items', 'review_quality')) {
            $updateData['review_quality'] = 'human_adjusted';
        }
        if (Schema::hasColumn('live_items', 'audit_status')) {
            $updateData['audit_status'] = null;
            $updateData['audit_score'] = null;
            $updateData['audit_reason'] = null;
            $updateData['audit_detected_code'] = null;
            $updateData['audit_method'] = null;
            $updateData['audited_at'] = null;
        }

        DB::table('live_items')
            ->where('id', $liveItemId)
            ->where('live_id', $liveId)
            ->update($updateData);

        // Alimenta a memória do Severino (Few-Shot Feedback)
        $liveItem = DB::table('live_items')
            ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.id', $liveItemId)
            ->select('live_items.*', 'items.nome_do_produto', 'items.preco')
            ->first();

        if ($liveItem && Schema::hasTable('live_cut_feedbacks')) {
            DB::table('live_cut_feedbacks')->updateOrInsert(
                ['live_item_id' => $liveItemId],
                [
                    'live_id' => $liveId,
                    'item_id' => $liveItem->item_id,
                    'codigo_live' => $liveItem->codigo_live,
                    'product_name' => $liveItem->nome_do_produto,
                    'product_price' => $liveItem->preco,
                    'cut_start_sec' => round($start, 2),
                    'cut_end_sec' => round($end, 2),
                    'start_sentence_snippet' => $boundaries['start_sentence'],
                    'end_sentence_snippet' => $boundaries['end_sentence'],
                    'full_transcription_snippet' => $boundaries['full_text'],
                    'feedback_type' => 'human_adjusted',
                    'updated_at' => now(),
                    'created_at' => now()
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Minutagem salva e memorizada pelo Severino!',
            'cut_start_sec' => round($start, 2),
            'cut_end_sec' => round($end, 2),
            'cut_start_formatted' => $this->formatSecondsToTime($start),
            'cut_end_formatted' => $this->formatSecondsToTime($end),
            'duration_sec' => round($end - $start, 1),
            'snippet' => $boundaries['full_text'],
            'is_reviewed' => true,
            'review_quality' => 'human_adjusted'
        ]);
    }

    /**
     * Atualiza o ajuste de sincronia de áudio (offset em segundos) para a Live
     */
    public function saveAudioOffset(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $offset = (float) $request->input('audio_offset_sec', 0.0);

        $live->audio_offset_sec = $offset;
        $live->save();

        return response()->json([
            'success' => true,
            'message' => sprintf('Sincronia de áudio atualizada para %+.2fs.', $offset),
            'audio_offset_sec' => $offset
        ]);
    }

    /**
     * Executa a análise e reparo automático de sincronia/congelamentos na gravação da Live
     */
    public function repairRecording(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        if (empty($live->recording_path)) {
            return response()->json(['success' => false, 'message' => 'Nenhum vídeo vinculado para reparar.'], 400);
        }

        $artisan = base_path('artisan');
        $cmd = sprintf('nohup php %s app:repair-live-recording %d --force > /dev/null 2>&1 &', escapeshellarg($artisan), (int) $liveId);
        exec($cmd);

        return response()->json([
            'success' => true,
            'message' => 'Reparo e normalização de sinal da live iniciados em segundo plano via FFmpeg! O vídeo será atualizado automaticamente ao concluir.'
        ]);
    }

    /**
     * Aprova um Corte como Padrão-Ouro (Severino grava como exemplo de alta qualidade)
     */
    public function approveItemCut(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $liveItem = DB::table('live_items')
            ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.id', $liveItemId)
            ->where('live_items.live_id', $liveId)
            ->select('live_items.*', 'items.nome_do_produto', 'items.preco')
            ->first();

        if (!$liveItem || empty($liveItem->cut_start_sec) || empty($liveItem->cut_end_sec)) {
            return response()->json(['success' => false, 'message' => 'Item não possui minutagem definida para aprovar.'], 422);
        }

        $start = (float) $liveItem->cut_start_sec;
        $end = (float) $liveItem->cut_end_sec;
        $boundaries = $this->extractBoundarySentences($live, $start, $end);

        $updateData = [
            'transcription_snippet' => $boundaries['full_text'],
            'updated_at' => now()
        ];
        if (Schema::hasColumn('live_items', 'is_reviewed')) {
            $updateData['is_reviewed'] = true;
        }
        if (Schema::hasColumn('live_items', 'review_quality')) {
            $updateData['review_quality'] = 'gold';
        }
        if (Schema::hasColumn('live_items', 'audit_status')) {
            $updateData['audit_status'] = 'approved';
            $updateData['audit_score'] = 100;
            $updateData['audit_reason'] = 'Aprovado manualmente como Padrão-Ouro.';
            $updateData['audit_method'] = 'human';
            $updateData['audited_at'] = now();
        }

        DB::table('live_items')->where('id', $liveItemId)->update($updateData);

        if (Schema::hasTable('live_cut_feedbacks')) {
            DB::table('live_cut_feedbacks')->updateOrInsert(
                ['live_item_id' => $liveItemId],
                [
                    'live_id' => $liveId,
                    'item_id' => $liveItem->item_id,
                    'codigo_live' => $liveItem->codigo_live,
                    'product_name' => $liveItem->nome_do_produto,
                    'product_price' => $liveItem->preco,
                    'cut_start_sec' => round($start, 2),
                    'cut_end_sec' => round($end, 2),
                    'start_sentence_snippet' => $boundaries['start_sentence'],
                    'end_sentence_snippet' => $boundaries['end_sentence'],
                    'full_transcription_snippet' => $boundaries['full_text'],
                    'feedback_type' => 'human_approved',
                    'updated_at' => now(),
                    'created_at' => now()
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Corte da Peça #{$liveItem->codigo_live} aprovado como Padrão-Ouro e memorizado pelo Severino!",
            'is_reviewed' => true,
            'review_quality' => 'gold'
        ]);
    }


    /**
     * Converte string HH:MM:SS, MM:SS ou valor numérico em segundos (float)
     */
    private function parseTimeToSeconds($time): ?float
    {
        if ($time === null || $time === '') return null;
        if (is_numeric($time)) return (float) $time;

        $time = str_replace(',', '.', trim((string) $time));
        $parts = explode(':', $time);

        if (count($parts) === 3) {
            return ((float) $parts[0] * 3600) + ((float) $parts[1] * 60) + (float) $parts[2];
        } elseif (count($parts) === 2) {
            return ((float) $parts[0] * 60) + (float) $parts[1];
        }

        return is_numeric($time) ? (float) $time : null;
    }


    /**
     * Normaliza caminho de arquivo salvo em storage/app/public para forma relativa (ex: live_cuts/live_400/arquivo.mp4)
     */
    private function normalizePublicStoragePath(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }
        $clean = trim($path);
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
            $clean = (string) (parse_url($clean, PHP_URL_PATH) ?? '');
        }
        $clean = str_replace('\\', '/', $clean);
        $clean = preg_replace('#^/?storage/#', '', $clean);
        $clean = ltrim($clean, '/');
        return $clean !== '' ? $clean : null;
    }

    /**
     * Pré-carrega em lote dados de pedidos ativos, vídeos já existentes em item_media e cortes de lives anteriores
     * para avaliar necessidade de fatiamento sem consultas N+1.
     */
    public function preloadCutEligibilityContext($liveItemsRows, int $liveId): array
    {
        $itemIds = collect($liveItemsRows)->pluck('item_id')->filter()->unique()->values()->all();
        if (empty($itemIds)) {
            return [
                'items_by_id' => [],
                'active_pedido_item_ids' => [],
                'video_media_by_item' => [],
                'prev_cuts_by_path' => [],
            ];
        }

        $itemsById = DB::table('items')
            ->whereIn('id', $itemIds)
            ->select('id', 'status', 'preco', 'image')
            ->get()
            ->keyBy('id')
            ->all();

        $activePedidoItemIds = [];
        if (Schema::hasTable('items_pedido') && Schema::hasTable('pedidos')) {
            $activePedidoItemIds = DB::table('items_pedido')
                ->join('pedidos', 'items_pedido.pedido_id', '=', 'pedidos.id')
                ->whereIn('items_pedido.item_id', $itemIds)
                ->where('items_pedido.status_item', 'ativo')
                ->where('pedidos.status_pedido', '!=', 'cancelado')
                ->pluck('items_pedido.item_id')
                ->flip()
                ->all();
        }

        $videoMediaByItem = [];
        if (Schema::hasTable('item_media')) {
            $medias = ItemMedia::whereIn('item_id', $itemIds)
                ->where('media_type', 'video')
                ->get();
            foreach ($medias as $m) {
                $videoMediaByItem[$m->item_id] = $m;
            }
        }

        $prevCutsByPath = [];
        $prevRows = DB::table('live_items')
            ->whereIn('item_id', $itemIds)
            ->where('live_id', '!=', $liveId)
            ->whereNotNull('video_cut_path')
            ->where('video_cut_path', '!=', '')
            ->select('item_id', 'live_id', 'video_cut_path', 'video_cut_duration', 'audit_status', 'cut_start_sec', 'cut_end_sec')
            ->get();

        foreach ($prevRows as $pr) {
            $norm = $this->normalizePublicStoragePath($pr->video_cut_path);
            if ($norm) {
                $prevCutsByPath[$norm] = $pr;
            }
        }

        return [
            'items_by_id' => $itemsById,
            'active_pedido_item_ids' => $activePedidoItemIds,
            'video_media_by_item' => $videoMediaByItem,
            'prev_cuts_by_path' => $prevCutsByPath,
        ];
    }

    /**
     * Avalia se um item da live realmente precisa ser fatiado via FFmpeg no Passo 4:
     * - Pula se já está em PEDIDO ativo ou vendido/devolvido/indisponível (MANTÉM itens em sacolinha!).
     * - Reaproveita se já possui vídeo válido de live anterior em disco (evitando sobrescrever vídeo bom),
     *   exceto se o anterior foi rejeitado/mismatch, era curto demais (<12s com novo trecho melhor),
     *   estava sem capa, ou o preço da peça mudou desde o corte anterior.
     */
    public function evaluateCutNecessity(object $liveItem, int $liveId, bool $forceReplace = false, array $preloaded = []): array
    {
        $defaultCut = [
            'action' => 'cut',
            'reason' => 'Corte necessário',
            'existing_media' => null,
            'existing_live_id' => null,
            'existing_video_url' => null,
            'existing_duration' => null,
        ];

        if ($forceReplace) {
            $defaultCut['reason'] = 'Forçado manualmente';
            return $defaultCut;
        }

        $itemId = (int) ($liveItem->item_id ?? 0);
        if ($itemId <= 0) {
            return $defaultCut;
        }

        // 1. Dados do item (pré-carregado ou consulta pontual)
        if (array_key_exists('items_by_id', $preloaded)) {
            $itemRow = $preloaded['items_by_id'][$itemId] ?? null;
        } else {
            $itemRow = DB::table('items')->where('id', $itemId)->select('id', 'status', 'preco', 'image')->first();
        }

        // 2. Verifica PEDIDO ativo ou status definitivo (NÃO pula 'sacolinha' / 'live'!)
        if (array_key_exists('active_pedido_item_ids', $preloaded)) {
            $hasActivePedido = isset($preloaded['active_pedido_item_ids'][$itemId]);
        } else {
            $hasActivePedido = Schema::hasTable('items_pedido') && Schema::hasTable('pedidos')
                && DB::table('items_pedido')
                    ->join('pedidos', 'items_pedido.pedido_id', '=', 'pedidos.id')
                    ->where('items_pedido.item_id', $itemId)
                    ->where('items_pedido.status_item', 'ativo')
                    ->where('pedidos.status_pedido', '!=', 'cancelado')
                    ->exists();
        }

        $itemStatus = strtolower(trim((string) ($itemRow->status ?? '')));
        $definitiveNonSellable = in_array($itemStatus, ['vendido', 'devolvido', 'indisponivel'], true);

        if ($hasActivePedido || $definitiveNonSellable) {
            return [
                'action' => 'skip_pedido',
                'reason' => $hasActivePedido
                    ? 'Item já vinculado a pedido ativo'
                    : "Item com status definitivo ({$itemStatus})",
                'existing_media' => null,
                'existing_live_id' => null,
                'existing_video_url' => null,
                'existing_duration' => null,
            ];
        }

        // 3. Verifica se já existe vídeo válido de uma live ANTERIOR em item_media
        if (array_key_exists('video_media_by_item', $preloaded)) {
            $existingMedia = $preloaded['video_media_by_item'][$itemId] ?? null;
        } else {
            $existingMedia = Schema::hasTable('item_media')
                ? ItemMedia::where('item_id', $itemId)->where('media_type', 'video')->first()
                : null;
        }

        if (!$existingMedia || empty($existingMedia->url)) {
            return $defaultCut;
        }

        $existingRelPath = $this->normalizePublicStoragePath($existingMedia->url);
        if (!$existingRelPath) {
            return $defaultCut;
        }

        $currentRelPath = $this->normalizePublicStoragePath($liveItem->video_cut_path ?? null);

        // Descobre de qual live veio o vídeo atual do item_media
        $meta = is_array($existingMedia->metadata) ? $existingMedia->metadata : [];
        $sourceLiveId = !empty($meta['live_id']) ? (int) $meta['live_id'] : null;
        if (!$sourceLiveId && preg_match('#live_cuts/live_(\d+)/#', $existingRelPath, $m)) {
            $sourceLiveId = (int) $m[1];
        }

        // Se o vídeo do item_media é desta MESMA live (ex: re-minutagem local), precisa cortar
        if (($currentRelPath && $existingRelPath === $currentRelPath) || ($sourceLiveId !== null && $sourceLiveId === $liveId)) {
            return $defaultCut;
        }

        // Confirma que o arquivo físico do vídeo anterior realmente existe e é válido
        $existingDiskPath = Storage::disk('public')->path($existingRelPath);
        if (!file_exists($existingDiskPath) || filesize($existingDiskPath) < 5000) {
            return $defaultCut;
        }

        // Confirma que o item tem capa válida na loja (não reaproveita vídeo sem capa!)
        $hasCover = !empty($itemRow->image ?? null) || !empty($existingMedia->thumbnail_url);
        if (!$hasCover) {
            $defaultCut['reason'] = 'Vídeo anterior sem capa vinculada — gerando novo corte';
            return $defaultCut;
        }

        // Busca metadados do corte anterior em live_items (auditoria e duração)
        if (array_key_exists('prev_cuts_by_path', $preloaded)) {
            $prevCutRow = $preloaded['prev_cuts_by_path'][$existingRelPath] ?? null;
        } else {
            $prevCutRow = DB::table('live_items')
                ->where('item_id', $itemId)
                ->where('live_id', '!=', $liveId)
                ->where(function ($q) use ($existingRelPath) {
                    $q->where('video_cut_path', $existingRelPath)
                      ->orWhere('video_cut_path', '/' . $existingRelPath);
                })
                ->select('item_id', 'live_id', 'video_cut_path', 'video_cut_duration', 'audit_status', 'cut_start_sec', 'cut_end_sec')
                ->first();
        }

        if ($prevCutRow) {
            if (!$sourceLiveId) {
                $sourceLiveId = (int) $prevCutRow->live_id;
            }
            if (in_array($prevCutRow->audit_status ?? '', ['mismatch', 'rejected'], true)) {
                $defaultCut['reason'] = 'Vídeo anterior reprovado na auditoria — substituindo';
                return $defaultCut;
            }
        }

        // Regra de melhoria 1: vídeo anterior muito curto (< 12s) e novo trecho em faixa boa (15–48s)
        $existingDuration = null;
        if (!empty($meta['duration_sec'])) {
            $existingDuration = (float) $meta['duration_sec'];
        } elseif ($prevCutRow && !empty($prevCutRow->video_cut_duration)) {
            $existingDuration = (float) $prevCutRow->video_cut_duration;
        } elseif ($prevCutRow && $prevCutRow->cut_start_sec !== null && $prevCutRow->cut_end_sec !== null) {
            $existingDuration = max(0.0, (float) $prevCutRow->cut_end_sec - (float) $prevCutRow->cut_start_sec);
        }

        $newDuration = null;
        if (($liveItem->cut_start_sec ?? null) !== null && ($liveItem->cut_end_sec ?? null) !== null) {
            $newDuration = max(0.0, (float) $liveItem->cut_end_sec - (float) $liveItem->cut_start_sec);
        }

        if ($existingDuration !== null && $existingDuration > 0 && $existingDuration < 12.0 && $newDuration !== null && $newDuration >= 15.0 && $newDuration <= 48.0) {
            $defaultCut['reason'] = sprintf('Vídeo anterior curto (%.0fs) — substituindo por trecho melhor (%.0fs)', $existingDuration, $newDuration);
            return $defaultCut;
        }

        // Regra de melhoria 2: preço atual do item mudou desde o vídeo anterior (evita preço desatualizado no vídeo)
        $prevPrice = isset($meta['cut_item_price']) && is_numeric($meta['cut_item_price']) ? (float) $meta['cut_item_price'] : null;
        $currentPrice = (float) ($itemRow->preco ?? 0);
        if ($prevPrice !== null && $prevPrice > 0 && $currentPrice > 0 && abs($prevPrice - $currentPrice) >= 0.50) {
            $defaultCut['reason'] = sprintf('Preço alterado (R$ %.2f → R$ %.2f) — gerando novo vídeo', $prevPrice, $currentPrice);
            return $defaultCut;
        }

        $existingVideoUrl = str_starts_with($existingMedia->url, 'http')
            ? $existingMedia->url
            : Storage::url($existingRelPath);

        return [
            'action' => 'reuse',
            'reason' => $sourceLiveId
                ? "Vídeo válido reaproveitado da Live #{$sourceLiveId}"
                : 'Vídeo válido reaproveitado de live anterior',
            'existing_media' => $existingMedia,
            'existing_live_id' => $sourceLiveId,
            'existing_video_url' => $existingVideoUrl,
            'existing_duration' => $existingDuration,
        ];
    }

    /**
     * Remove fisicamente do disco um corte .mp4 antigo que acabou de ser substituído por um corte novo,
     * evitando acumular vídeos duplicados em storage/app/public/live_cuts.
     */
    private function cleanupSupersededCutFiles(?string $oldVideoPath, string $newVideoPath, ?int $itemId, int $currentLiveItemId): void
    {
        $oldRel = $this->normalizePublicStoragePath($oldVideoPath);
        $newRel = $this->normalizePublicStoragePath($newVideoPath);

        if (!$oldRel || !$newRel || $oldRel === $newRel || !str_starts_with($oldRel, 'live_cuts/')) {
            return;
        }

        // Segurança: nunca apaga se ainda houver qualquer registro em item_media apontando para o arquivo antigo
        if (Schema::hasTable('item_media')) {
            $stillReferenced = ItemMedia::where('media_type', 'video')
                ->where(function ($q) use ($oldRel) {
                    $q->where('url', $oldRel)
                      ->orWhere('url', '/' . $oldRel)
                      ->orWhere('url', '/storage/' . $oldRel)
                      ->orWhere('url', 'like', '%' . $oldRel);
                })
                ->exists();

            if ($stillReferenced) {
                return;
            }
        }

        $oldFullPath = Storage::disk('public')->path($oldRel);
        if (file_exists($oldFullPath) && is_file($oldFullPath)) {
            @unlink($oldFullPath);
            Log::info("[LiveVideoCuts] Corte antigo substituído removido do disco: {$oldRel} (item #{$itemId})");
        }

        // Atualiza linhas antigas de live_items que apontavam para o arquivo removido para não manter links quebrados
        DB::table('live_items')
            ->where('id', '!=', $currentLiveItemId)
            ->where(function ($q) use ($oldRel) {
                $q->where('video_cut_path', $oldRel)
                  ->orWhere('video_cut_path', '/' . $oldRel);
            })
            ->update([
                'video_cut_path' => null,
                'video_cut_url' => null,
                'video_cut_filename' => null,
                'video_cut_status' => 'replaced',
                'updated_at' => now(),
            ]);
    }

    /**
     * Gera o Corte de Vídeo de um Único Item via FFmpeg
     */
    public function generateSingleClip(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $liveItem = DB::table('live_items')
            ->where('id', $liveItemId)
            ->where('live_id', $liveId)
            ->first();

        if (!$liveItem) {
            return response()->json(['success' => false, 'message' => 'Item da live não encontrado.'], 404);
        }

        $previousSameLiveCutPath = $liveItem->video_cut_path ?? null;

        // Modo Inteligente (usado pelo Auto-Processor e Passo 4 em Lote):
        // pula itens com pedido fechado e reaproveita vídeos válidos de lives anteriores (mantendo sacolinhas).
        if ($request->boolean('smart_mode', false) && !$request->boolean('force_cut', false)) {
            $eval = $this->evaluateCutNecessity($liveItem, (int) $liveId, false);
            if ($eval['action'] === 'reuse') {
                DB::table('live_items')
                    ->where('id', $liveItemId)
                    ->where('live_id', $liveId)
                    ->update([
                        'video_cut_status' => 'reused',
                        'updated_at' => now(),
                    ]);

                return response()->json([
                    'success' => true,
                    'skipped' => true,
                    'skip_action' => 'reuse',
                    'video_cut_status' => 'reused',
                    'reused_from_live_id' => $eval['existing_live_id'],
                    'video_url' => $eval['existing_video_url'],
                    'message' => $eval['reason'],
                ]);
            }

            if ($eval['action'] === 'skip_pedido') {
                DB::table('live_items')
                    ->where('id', $liveItemId)
                    ->where('live_id', $liveId)
                    ->update([
                        'video_cut_status' => 'sold_cleaned',
                        'updated_at' => now(),
                    ]);

                return response()->json([
                    'success' => true,
                    'skipped' => true,
                    'skip_action' => 'skip_pedido',
                    'video_cut_status' => 'sold_cleaned',
                    'message' => $eval['reason'],
                ]);
            }
        }

        $startRaw = $request->input('cut_start_sec');
        $endRaw = $request->input('cut_end_sec');

        if ($startRaw !== null || $endRaw !== null) {
            $parsedStart = $this->parseTimeToSeconds($startRaw);
            $parsedEnd = $this->parseTimeToSeconds($endRaw);

            if ($parsedStart !== null && $parsedEnd !== null && $parsedEnd > $parsedStart) {
                $boundaries = $this->extractBoundarySentences($live, $parsedStart, $parsedEnd);

                DB::table('live_items')
                    ->where('id', $liveItemId)
                    ->where('live_id', $liveId)
                    ->update([
                        'cut_start_sec' => round($parsedStart, 2),
                        'cut_end_sec' => round($parsedEnd, 2),
                        'transcription_snippet' => $boundaries['full_text'],
                        'is_reviewed' => true,
                        'review_quality' => 'human_adjusted',
                        'updated_at' => now()
                    ]);

                // Alimenta a memória do Severino (Few-Shot Feedback)
                if (Schema::hasTable('live_cut_feedbacks')) {
                    $itemData = DB::table('live_items')
                        ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
                        ->where('live_items.id', $liveItemId)
                        ->select('live_items.*', 'items.nome_do_produto', 'items.preco')
                        ->first();

                    DB::table('live_cut_feedbacks')->updateOrInsert(
                        ['live_item_id' => $liveItemId],
                        [
                            'live_id' => $liveId,
                            'item_id' => $itemData?->item_id ?? $liveItem->item_id,
                            'codigo_live' => $itemData?->codigo_live ?? $liveItem->codigo_live,
                            'product_name' => $itemData?->nome_do_produto,
                            'product_price' => $itemData?->preco,
                            'cut_start_sec' => round($parsedStart, 2),
                            'cut_end_sec' => round($parsedEnd, 2),
                            'start_sentence_snippet' => $boundaries['start_sentence'],
                            'end_sentence_snippet' => $boundaries['end_sentence'],
                            'full_transcription_snippet' => $boundaries['full_text'],
                            'feedback_type' => 'human_adjusted',
                            'updated_at' => now(),
                            'created_at' => now()
                        ]
                    );
                }

                // Recarrega o registro com os novos tempos atualizados
                $liveItem = DB::table('live_items')
                    ->where('id', $liveItemId)
                    ->where('live_id', $liveId)
                    ->first();
            }
        }

        if (!$liveItem || $liveItem->cut_start_sec === null || $liveItem->cut_end_sec === null) {
            return response()->json(['success' => false, 'message' => 'Defina os tempos de início e fim antes de gerar o corte.'], 400);
        }

        if (!$live->recording_path) {
            return response()->json(['success' => false, 'message' => 'Gravação completa da live não encontrada.'], 400);
        }

        $inputPath = Storage::disk('public')->path($live->recording_path);
        if (!file_exists($inputPath) && file_exists($live->recording_path)) {
            $inputPath = $live->recording_path;
        }

        if (!file_exists($inputPath)) {
            return response()->json(['success' => false, 'message' => 'Arquivo de vídeo original não encontrado no servidor.'], 404);
        }

        // Criar diretório de saída com permissões adequadas
        $outputDir = storage_path('app/public/live_cuts/live_' . $liveId);
        if (!file_exists($outputDir)) {
            @mkdir($outputDir, 0777, true);
            @chmod($outputDir, 0777);
        }

        $codeClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $liveItem->codigo_live ?: 'item_' . $liveItem->item_id);
        $filename = 'corte_' . $codeClean . '_' . time() . '.mp4';
        $outputPath = $outputDir . '/' . $filename;
        $relativeStoragePath = 'live_cuts/live_' . $liveId . '/' . $filename;

        $start = (float) $liveItem->cut_start_sec;
        $duration = max(1, round($liveItem->cut_end_sec - $start, 2));

        // Validação da duração real do arquivo de vídeo para evitar erro no FFmpeg
        $videoDuration = $this->getVideoDuration($inputPath);
        if ($videoDuration !== null) {
            if ($start >= $videoDuration) {
                return response()->json([
                    'success' => false,
                    'message' => sprintf(
                        'Horário de início (%s) está após o término da gravação (%s). Verifique a minutagem.',
                        $this->formatSecondsToTime($start),
                        $this->formatSecondsToTime($videoDuration)
                    ),
                    'error_type' => 'timestamp_beyond_video',
                    'cut_start_sec' => $start,
                    'video_duration_sec' => $videoDuration
                ], 422);
            }
            if (($start + $duration) > $videoDuration) {
                $duration = max(1.0, round($videoDuration - $start, 2));
            }
        }

        $audioOffset = $request->filled('audio_offset_sec') 
            ? (float) $request->input('audio_offset_sec') 
            : (float) ($live->audio_offset_sec ?? 0.0);
        $hasAudioOffset = abs($audioOffset) > 0.01;
        $audioStart = $hasAudioOffset ? max(0.0, round($start + $audioOffset, 2)) : $start;

        $middleStart = isset($liveItem->middle_cut_start_sec) ? (float) $liveItem->middle_cut_start_sec : null;
        $middleEnd = isset($liveItem->middle_cut_end_sec) ? (float) $liveItem->middle_cut_end_sec : null;
        if ($request->filled('middle_cut_start_sec')) {
            $middleStart = (float) $request->input('middle_cut_start_sec');
        }
        if ($request->filled('middle_cut_end_sec')) {
            $middleEnd = (float) $request->input('middle_cut_end_sec');
        }

        $hasMiddleCut = ($middleStart !== null && $middleEnd !== null && $middleStart > $start && $middleEnd < $liveItem->cut_end_sec && $middleStart < $middleEnd);
        $withoutSubtitles = $request->boolean('without_subtitles', false);
        $wasAlreadyEdited = (($liveItem->video_cut_status ?? '') === 'edited');
        $output = [];
        $returnCode = 1;
        $srtFile = null;

        // Se houver corte no meio, corta as 2 partes e concatena diretamente via FFmpeg
        if ($hasMiddleCut) {
            $p1Duration = max(0.5, round($middleStart - $start, 2));
            $p2Duration = max(0.5, round($liveItem->cut_end_sec - $middleEnd, 2));
            $p1Path = $outputDir . '/p1_' . time() . '_' . uniqid() . '.mp4';
            $p2Path = $outputDir . '/p2_' . time() . '_' . uniqid() . '.mp4';
            $listPath = $outputDir . '/concat_' . time() . '_' . uniqid() . '.txt';

            $p1FastSeek = max(0.0, round($start - 2.5, 2));
            $p1AccSeek = round($start - $p1FastSeek, 2);

            $p2FastSeek = max(0.0, round($middleEnd - 2.5, 2));
            $p2AccSeek = round($middleEnd - $p2FastSeek, 2);

            if ($hasAudioOffset) {
                $p1AudioStart = max(0.0, round($start + $audioOffset, 2));
                $p2AudioStart = max(0.0, round($middleEnd + $audioOffset, 2));
                $p1AudioFastSeek = max(0.0, round($p1AudioStart - 2.5, 2));
                $p1AudioAccSeek = round($p1AudioStart - $p1AudioFastSeek, 2);
                $p2AudioFastSeek = max(0.0, round($p2AudioStart - 2.5, 2));
                $p2AudioAccSeek = round($p2AudioStart - $p2AudioFastSeek, 2);

                $cmdP1 = sprintf(
                    'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -map 0:v -map 1:a -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                    escapeshellarg($p1FastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p1AccSeek),
                    escapeshellarg($p1AudioFastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p1AudioAccSeek),
                    escapeshellarg($p1Duration),
                    escapeshellarg($p1Path)
                );
                $cmdP2 = sprintf(
                    'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -map 0:v -map 1:a -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                    escapeshellarg($p2FastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p2AccSeek),
                    escapeshellarg($p2AudioFastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p2AudioAccSeek),
                    escapeshellarg($p2Duration),
                    escapeshellarg($p2Path)
                );
            } else {
                $cmdP1 = sprintf(
                    'ffmpeg -ss %s -i %s -ss %s -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                    escapeshellarg($p1FastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p1AccSeek),
                    escapeshellarg($p1Duration),
                    escapeshellarg($p1Path)
                );
                $cmdP2 = sprintf(
                    'ffmpeg -ss %s -i %s -ss %s -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                    escapeshellarg($p2FastSeek),
                    escapeshellarg($inputPath),
                    escapeshellarg($p2AccSeek),
                    escapeshellarg($p2Duration),
                    escapeshellarg($p2Path)
                );
            }

            exec($cmdP1, $outP1, $retP1);
            exec($cmdP2, $outP2, $retP2);

            if ($retP1 === 0 && $retP2 === 0 && file_exists($p1Path) && file_exists($p2Path)) {
                file_put_contents($listPath, "file '" . $p1Path . "'\nfile '" . $p2Path . "'\n");
                $cmdConcat = sprintf(
                    'ffmpeg -f concat -safe 0 -i %s -c copy -movflags +faststart -y %s 2>&1',
                    escapeshellarg($listPath),
                    escapeshellarg($outputPath)
                );
                exec($cmdConcat, $outConcat, $returnCode);
                if ($returnCode === 0 && file_exists($outputPath) && filesize($outputPath) >= 5000) {
                    $duration = round($p1Duration + $p2Duration, 2);

                    if (!$withoutSubtitles) {
                        $srtMidFile = $this->generateSubtitleFileForClip(
                            $live,
                            $liveItem,
                            $start,
                            $duration,
                            $outputDir,
                            $request->input('transcription_snippet'),
                            $audioOffset,
                            $middleStart,
                            $middleEnd
                        );
                        if ($srtMidFile && file_exists($srtMidFile)) {
                            $escapedSrt = str_replace('\\', '/', $srtMidFile);
                            $escapedSrt = str_replace(':', '\\:', $escapedSrt);
                            $subbedPath = $outputDir . '/subbed_' . time() . '_' . uniqid() . '.mp4';
                            $subtitleFilter = sprintf(
                                "-vf \"subtitles='%s':force_style='FontName=Arial,FontSize=12,Bold=1,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,BorderStyle=1,Outline=2.2,Shadow=1.0,MarginV=42,Alignment=2'\"",
                                $escapedSrt
                            );
                            $cmdSub = sprintf(
                                'ffmpeg -i %s %s -c:v libx264 -preset veryfast -crf 22 -c:a copy -movflags +faststart -y %s 2>&1',
                                escapeshellarg($outputPath),
                                $subtitleFilter,
                                escapeshellarg($subbedPath)
                            );
                            exec($cmdSub, $outSub, $retSub);
                            if ($retSub === 0 && file_exists($subbedPath) && filesize($subbedPath) >= 5000) {
                                @unlink($outputPath);
                                rename($subbedPath, $outputPath);
                            } else {
                                @unlink($subbedPath);
                            }
                            @unlink($srtMidFile);
                        }
                    }
                }
            }

            @unlink($p1Path);
            @unlink($p2Path);
            @unlink($listPath);
        }

        // Processamento padrão contínuo (com ou sem legenda/overlays) se não houver corte no meio ou se a concatenação falhar
        if ($returnCode !== 0 || !file_exists($outputPath) || filesize($outputPath) < 5000) {
            // Two-Stage Seeking: fast-seek até keyframe próximo e decodificação precisa até o milissegundo exato
            // Garante sincronia 1:1 absoluta de áudio e vídeo desde o primeiro frame sem atraso de keyframe
            $fastSeek = max(0.0, round($start - 2.5, 2));
            $accSeek = round($start - $fastSeek, 2);

            // 1. Gera arquivo de legenda SRT para o trecho do corte (se legenda não foi desativada)
            $srtFile = $withoutSubtitles
                ? null
                : $this->generateSubtitleFileForClip($live, $liveItem, $start, $duration, $outputDir, $request->input('transcription_snippet'), $audioOffset);

            $overlayPng = null;
            $hasOverlay = false;

            $output = [];
            $returnCode = 1;
            $hasSrt = ($srtFile && file_exists($srtFile));

            // 3. Monta o pipeline de filtros do FFmpeg
            if ($hasAudioOffset) {
                $audioFastSeek = max(0.0, round($audioStart - 2.5, 2));
                $audioAccSeek = round($audioStart - $audioFastSeek, 2);

                if ($hasOverlay && $hasSrt) {
                    $escapedSrt = str_replace('\\', '/', $srtFile);
                    $escapedSrt = str_replace(':', '\\:', $escapedSrt);
                    $filterComplex = sprintf(
                        "-filter_complex \"[0:v][2:v]overlay=0:0[v1];[v1]subtitles='%s':force_style='FontName=Arial,FontSize=12,Bold=1,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,BorderStyle=1,Outline=2.2,Shadow=1.0,MarginV=42,Alignment=2'[v]\" -map \"[v]\" -map 1:a",
                        $escapedSrt
                    );
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -i %s -t %s %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($audioFastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($audioAccSeek),
                        escapeshellarg($overlayPng),
                        escapeshellarg($duration),
                        $filterComplex,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                } elseif ($hasOverlay && !$hasSrt) {
                    $filterComplex = '-filter_complex "[0:v][2:v]overlay=0:0[v]" -map "[v]" -map 1:a';
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -i %s -t %s %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($audioFastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($audioAccSeek),
                        escapeshellarg($overlayPng),
                        escapeshellarg($duration),
                        $filterComplex,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                } elseif (!$hasOverlay && $hasSrt) {
                    $escapedSrt = str_replace('\\', '/', $srtFile);
                    $escapedSrt = str_replace(':', '\\:', $escapedSrt);
                    $subtitleFilter = sprintf(
                        "-vf \"subtitles='%s':force_style='FontName=Arial,FontSize=12,Bold=1,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,BorderStyle=1,Outline=2.2,Shadow=1.0,MarginV=42,Alignment=2'\"",
                        $escapedSrt
                    );
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -t %s %s -map 0:v -map 1:a -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($audioFastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($audioAccSeek),
                        escapeshellarg($duration),
                        $subtitleFilter,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                }

                // Fallback rápido com offset de áudio se o comando com filtros falhar
                if ($returnCode !== 0 || !file_exists($outputPath) || filesize($outputPath) < 5000) {
                    $outputFallback = [];
                    $cmdFallback = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -ss %s -i %s -ss %s -map 0:v -map 1:a -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($audioFastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($audioAccSeek),
                        escapeshellarg($duration),
                        escapeshellarg($outputPath)
                    );
                    exec($cmdFallback, $outputFallback, $returnCode);
                    if ($returnCode === 0 && file_exists($outputPath) && filesize($outputPath) >= 5000) {
                        $output = $outputFallback;
                    }
                }
            } else {
                // Sem offset: áudio e vídeo no mesmo arquivo com Two-Stage Seeking perfeito
                if ($hasOverlay && $hasSrt) {
                    $escapedSrt = str_replace('\\', '/', $srtFile);
                    $escapedSrt = str_replace(':', '\\:', $escapedSrt);
                    $filterComplex = sprintf(
                        "-filter_complex \"[0:v][1:v]overlay=0:0[v1];[v1]subtitles='%s':force_style='FontName=Arial,FontSize=12,Bold=1,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,BorderStyle=1,Outline=2.2,Shadow=1.0,MarginV=42,Alignment=2'[v]\" -map \"[v]\" -map 0:a?",
                        $escapedSrt
                    );
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -i %s -t %s %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($overlayPng),
                        escapeshellarg($duration),
                        $filterComplex,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                } elseif ($hasOverlay && !$hasSrt) {
                    $filterComplex = '-filter_complex "[0:v][1:v]overlay=0:0[v]" -map "[v]" -map 0:a?';
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -i %s -t %s %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($overlayPng),
                        escapeshellarg($duration),
                        $filterComplex,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                } elseif (!$hasOverlay && $hasSrt) {
                    $escapedSrt = str_replace('\\', '/', $srtFile);
                    $escapedSrt = str_replace(':', '\\:', $escapedSrt);
                    $subtitleFilter = sprintf(
                        "-vf \"subtitles='%s':force_style='FontName=Arial,FontSize=12,Bold=1,PrimaryColour=&H00FFFFFF,OutlineColour=&H00000000,BorderStyle=1,Outline=2.2,Shadow=1.0,MarginV=42,Alignment=2'\"",
                        $escapedSrt
                    );
                    $cmd = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -t %s %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($duration),
                        $subtitleFilter,
                        escapeshellarg($outputPath)
                    );
                    exec($cmd, $output, $returnCode);
                }

                // Fallback rápido sem legenda e sem overlay se o comando com filtros falhar
                if ($returnCode !== 0 || !file_exists($outputPath) || filesize($outputPath) < 5000) {
                    $outputFallback = [];
                    $cmdFallback = sprintf(
                        'ffmpeg -ss %s -i %s -ss %s -t %s -c:v libx264 -preset veryfast -crf 22 -r 30 -c:a aac -b:a 128k -af aresample=async=1:first_pts=0 -movflags +faststart -y %s 2>&1',
                        escapeshellarg($fastSeek),
                        escapeshellarg($inputPath),
                        escapeshellarg($accSeek),
                        escapeshellarg($duration),
                        escapeshellarg($outputPath)
                    );
                    exec($cmdFallback, $outputFallback, $returnCode);
                    if ($returnCode === 0 && file_exists($outputPath) && filesize($outputPath) >= 5000) {
                        $output = $outputFallback;
                    }
                }
            }

            // Limpa arquivos temporários
            if ($srtFile && file_exists($srtFile)) {
                @unlink($srtFile);
            }
            if ($overlayPng && file_exists($overlayPng)) {
                @unlink($overlayPng);
            }
        }

        if ($returnCode !== 0 || !file_exists($outputPath) || filesize($outputPath) < 5000) {
            Log::error("[LiveVideoCuts] Erro no FFmpeg: " . implode("\n", $output));
            return response()->json([
                'success' => false,
                'message' => 'Falha ao processar corte de vídeo via FFmpeg.',
                'debug' => implode("\n", array_slice($output, -10))
            ], 500);
        }

        $videoUrl = Storage::url($relativeStoragePath);

        // 3. Extrai 3 Miniaturas Inteligentes com o filtro de Nitidez / Histograma do FFmpeg
        $smartThumbs = $this->extractSmartThumbnails($inputPath, $outputDir, $liveId, $liveItemId, $codeClean, $start, $duration);
        $candidates = $smartThumbs['candidates'];
        $primary = $smartThumbs['primary'];

        $primaryPath = $primary ? $primary['path'] : null;
        $primaryUrl = $primary ? $primary['url'] : null;

        $updateData = [
            'video_cut_path' => $relativeStoragePath,
            'video_cut_filename' => $filename,
            'video_cut_url' => $videoUrl,
            'video_cut_duration' => round($duration),
            'video_cut_status' => 'recorded',
            'video_cut_finished_at' => now(),
            'updated_at' => now()
        ];

        if (Schema::hasColumn('live_items', 'thumbnail_candidates')) {
            $updateData['thumbnail_candidates'] = json_encode($candidates);
        }

        DB::table('live_items')
            ->where('id', $liveItemId)
            ->update($updateData);

        // Auditoria rápida automática de compatibilidade (código/preço/categoria) antes de publicar na Loja
        $auditResult = null;
        try {
            $auditRow = DB::table('live_items')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->where('live_items.id', $liveItemId)
                ->select([
                    'live_items.*',
                    'items.nome_do_produto as item_nome',
                    'items.descricao as item_descricao',
                    'items.codigo as item_codigo',
                    'items.preco as item_price',
                    'items.image as item_image',
                    'items.marca as item_marca',
                    'items.cor as item_cor',
                    'items.tamanho as item_tamanho',
                ])
                ->first();

            if ($auditRow) {
                $auditService = app(LiveCutAuditService::class);
                $auditResult = $auditService->auditLiveItem($auditRow, $live, false, [
                    'pending_cover_path' => $primaryPath,
                ]);
                $auditService->persistAuditResult((int) $liveItemId, $auditResult);
            }
        } catch (\Throwable $e) {
            Log::warning('[LiveVideoCuts] Falha na auditoria rápida pós-corte: ' . $e->getMessage());
        }

        $isAuditMismatch = ($auditResult['status'] ?? null) === 'mismatch';

        // Vincula a mídia no cadastro do item SOMENTE se tiver thumbnail válida E não houver incompatibilidade grave
        if (!empty($liveItem->item_id) && !$isAuditMismatch && !empty($primaryPath)) {
            $existingVideoMedia = ItemMedia::where('item_id', $liveItem->item_id)
                ->where('media_type', 'video')
                ->first();
            $oldMediaVideoPath = $existingVideoMedia ? $existingVideoMedia->url : null;
            $itemObj = Item::find($liveItem->item_id);

            $mergedMeta = array_merge((array) ($existingVideoMedia->metadata ?? []), [
                'live_id' => (int) $liveId,
                'live_item_id' => (int) $liveItemId,
                'cut_item_price' => (float) ($itemObj->preco ?? 0),
                'duration_sec' => round((float) $duration, 1),
                'updated_at' => now()->toIso8601String(),
            ]);

            ItemMedia::updateOrCreate(
                [
                    'item_id' => $liveItem->item_id,
                    'media_type' => 'video'
                ],
                [
                    'url' => $relativeStoragePath,
                    'thumbnail_url' => $primaryPath,
                    'position' => 99,
                    'is_cover' => false,
                    'alt_text' => 'Vídeo do produto na Live',
                    'metadata' => $mergedMeta,
                ]
            );

            // Remove fisicamente o corte antigo substituído em item_media (evita acúmulo de duplicados no disco)
            if ($oldMediaVideoPath) {
                $this->cleanupSupersededCutFiles($oldMediaVideoPath, $relativeStoragePath, (int) $liveItem->item_id, (int) $liveItemId);
            }

            // Se o item não tiver imagem de capa ou estiver com foto anterior da live, define essa thumbnail como foto principal
            if ($itemObj && (empty($itemObj->image) || str_contains($itemObj->image, 'live_cuts/'))) {
                $itemObj->image = $primaryPath;
                $itemObj->save();
            }

            Cache::forget('loja_popular_sizes_v2');
            Cache::forget('loja_quick_stats_v2');
        }

        // Remove arquivo anterior deste mesmo live_item caso tenha sido refatiado na mesma live
        if (!empty($previousSameLiveCutPath)) {
            $this->cleanupSupersededCutFiles($previousSameLiveCutPath, $relativeStoragePath, $liveItem->item_id ? (int) $liveItem->item_id : null, (int) $liveItemId);
        }

        $finalStatus = 'recorded';
        if ($request->boolean('apply_edition', false)) {
            $editionRes = $this->applyEdition($request, $liveId, $liveItemId);
            $editionData = $editionRes->getData(true);
            if (!empty($editionData['success']) && !empty($editionData['video_url'])) {
                $videoUrl = $editionData['video_url'];
                $finalStatus = 'edited';
            }
        }

        return response()->json([
            'success' => true,
            'message' => $finalStatus === 'edited'
                ? 'Corte com edição visual (Selo & Marca) gerado com sucesso!'
                : 'Corte com legendas dinâmicas e 3 Miniaturas Inteligentes geradas com sucesso!',
            'video_url' => $videoUrl,
            'video_cut_url' => $videoUrl,
            'video_cut_status' => $finalStatus,
            'without_subtitles' => $withoutSubtitles,
            'thumbnail_url' => $primaryUrl,
            'candidates' => $candidates,
            'duration' => $duration
        ]);
    }

    /**
     * Gera arquivo de legendas .srt para o trecho do corte com blocos curtos dinâmicos (estilo TikTok/Reels)
     */
    protected function generateSubtitleFileForClip(
        Live $live,
        $liveItem,
        float $start,
        float $duration,
        string $outputDir,
        ?string $customSnippet = null,
        float $audioOffset = 0.0,
        ?float $middleStart = null,
        ?float $middleEnd = null
    ): ?string {
        $sentences = json_decode($live->transcription_raw, true) ?: [];
        $allSegments = [];
        $hasMid = ($middleStart !== null && $middleEnd !== null && $middleStart > $start && $middleEnd > $middleStart);

        if ($hasMid) {
            $p1Dur = max(0.5, round($middleStart - $start, 2));
            $effP1Start = max(0.0, $start + $audioOffset);
            $effP1End = max(0.0, $middleStart + $audioOffset);
            $effP2Start = max(0.0, $middleEnd + $audioOffset);
            $effP2End = $effP2Start + max(0.5, $duration - $p1Dur);

            foreach ($sentences as $s) {
                $sStart = (float) ($s['start'] ?? 0);
                $sEnd = (float) ($s['end'] ?? 0);
                $text = trim($s['text'] ?? '');
                if (empty($text)) continue;

                if ($sEnd > ($effP1Start + 0.1) && $sStart < ($effP1End - 0.1)) {
                    $relStart = max(0.0, round($sStart - $effP1Start, 2));
                    $relEnd = min($p1Dur, round($sEnd - $effP1Start, 2));
                    if ($relEnd > $relStart) {
                        foreach ($this->chunkTextIntoTimedSegments($relStart, $relEnd, $text) as $c) {
                            $allSegments[] = $c;
                        }
                    }
                } elseif ($sEnd > ($effP2Start + 0.1) && $sStart < ($effP2End - 0.1)) {
                    $relStart = max($p1Dur, round($p1Dur + ($sStart - $effP2Start), 2));
                    $relEnd = min($duration, round($p1Dur + ($sEnd - $effP2Start), 2));
                    if ($relEnd > $relStart) {
                        foreach ($this->chunkTextIntoTimedSegments($relStart, $relEnd, $text) as $c) {
                            $allSegments[] = $c;
                        }
                    }
                }
            }
        } else {
            $effectiveAudioStart = max(0.0, $start + $audioOffset);
            $effectiveAudioEnd = $start + $duration + $audioOffset;

            foreach ($sentences as $s) {
                $sStart = (float) ($s['start'] ?? 0);
                $sEnd = (float) ($s['end'] ?? 0);
                $text = trim($s['text'] ?? '');

                if (empty($text)) continue;

                // Frases que sobrepõem o intervalo do corte de áudio
                if ($sEnd > ($effectiveAudioStart + 0.1) && $sStart < ($effectiveAudioEnd - 0.1)) {
                    $relStart = max(0.0, round($sStart - $effectiveAudioStart, 2));
                    $relEnd = min($duration, round($sEnd - $effectiveAudioStart, 2));

                    if ($relEnd > $relStart) {
                        $chunks = $this->chunkTextIntoTimedSegments($relStart, $relEnd, $text);
                        foreach ($chunks as $c) {
                            $allSegments[] = $c;
                        }
                    }
                }
            }
        }

        // Se o usuário digitou ou editou um texto customizado e não há falas detectadas no trecho
        if (empty($allSegments)) {
            $textSnippet = trim($customSnippet ?: ($liveItem->transcription_snippet ?? ''));
            if (!empty($textSnippet)) {
                $chunks = $this->chunkTextIntoTimedSegments(0.2, min($duration, 6.0), $textSnippet);
                foreach ($chunks as $c) {
                    $allSegments[] = $c;
                }
            }
        }

        if (empty($allSegments)) {
            return null;
        }

        // Cria arquivo .srt temporário
        $srtFile = $outputDir . DIRECTORY_SEPARATOR . 'sub_' . $liveItem->id . '_' . time() . '.srt';
        $srtContent = '';
        foreach ($allSegments as $idx => $cs) {
            $num = $idx + 1;
            $startFormatted = $this->formatSecondsToSrtTime($cs['start']);
            $endFormatted = $this->formatSecondsToSrtTime($cs['end']);
            $text = $cs['text'];
            $srtContent .= "{$num}\n{$startFormatted} --> {$endFormatted}\n{$text}\n\n";
        }

        file_put_contents($srtFile, $srtContent);
        return $srtFile;
    }

    /**
     * Quebra uma fala longa em blocos dinâmicos e curtos (estilo TikTok/Reels/CapCut)
     */
    protected function chunkTextIntoTimedSegments(float $start, float $end, string $text, int $maxWords = 5, int $maxChars = 28): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if (empty($text)) {
            return [];
        }

        $words = explode(' ', $text);
        if (count($words) <= $maxWords && mb_strlen($text) <= $maxChars) {
            return [[
                'start' => $start,
                'end' => $end,
                'text' => $text
            ]];
        }

        $chunks = [];
        $currentChunkWords = [];
        $currentLen = 0;

        foreach ($words as $w) {
            $wLen = mb_strlen($w);
            $projectedLen = $currentLen === 0 ? $wLen : ($currentLen + 1 + $wLen);

            if (!empty($currentChunkWords) && ($projectedLen > $maxChars || count($currentChunkWords) >= $maxWords)) {
                $chunks[] = implode(' ', $currentChunkWords);
                $currentChunkWords = [$w];
                $currentLen = $wLen;
            } else {
                $currentChunkWords[] = $w;
                $currentLen = $projectedLen;
            }
        }

        if (!empty($currentChunkWords)) {
            $chunks[] = implode(' ', $currentChunkWords);
        }

        $totalDuration = max(0.5, $end - $start);
        $totalChars = array_sum(array_map('mb_strlen', $chunks)) ?: 1;

        $timedSegments = [];
        $curStart = $start;

        foreach ($chunks as $chunk) {
            $chunkChars = mb_strlen($chunk);
            $chunkDuration = round(($chunkChars / $totalChars) * $totalDuration, 2);
            $chunkEnd = min($end, round($curStart + $chunkDuration, 2));

            if ($chunkEnd > $curStart) {
                $timedSegments[] = [
                    'start' => $curStart,
                    'end' => $chunkEnd,
                    'text' => $chunk
                ];
            }
            $curStart = $chunkEnd;
        }

        // Garante que o último fecha exatamente no $end
        if (!empty($timedSegments)) {
            $timedSegments[count($timedSegments) - 1]['end'] = $end;
        }

        return $timedSegments;
    }

    /**
     * Formata segundos para o padrão SRT (00:00:00,000)
     */
    protected function formatSecondsToSrtTime(float $seconds): string
    {
        $intSec = (int) floor($seconds);
        $hours = floor($intSec / 3600);
        $minutes = floor(($intSec % 3600) / 60);
        $secs = $intSec % 60;
        $millis = (int) round(($seconds - floor($seconds)) * 1000);

        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $secs, $millis);
    }

    /**
     * Extrai 3 miniaturas estratégicas em alta velocidade (Início, Centro e Fim da peça)
     */
    private function extractSmartThumbnails($inputPath, $outputDir, $liveId, $liveItemId, $codeClean, $start, $duration)
    {
        if (!file_exists($outputDir)) {
            @mkdir($outputDir, 0777, true);
        }

        $candidates = [];
        $timeBase = time();

        $windows = [
            [
                'index' => 1,
                'label' => 'Início (Entrada)',
                'offset' => max(0.2, round($duration * 0.20, 2))
            ],
            [
                'index' => 2,
                'label' => 'Centro (Destaque)',
                'offset' => max(0.5, round($duration * 0.50, 2))
            ],
            [
                'index' => 3,
                'label' => 'Fim (Caimento)',
                'offset' => max(0.8, round($duration * 0.75, 2))
            ],
        ];

        foreach ($windows as $win) {
            $winStart = round($start + $win['offset'], 2);
            $filename = sprintf('thumb_%s_%d_%d.jpg', $codeClean, $timeBase, $win['index']);
            $thumbPath = $outputDir . '/' . $filename;
            $relativeThumbPath = 'live_cuts/live_' . $liveId . '/' . $filename;

            // Extração instantânea por frame seek (50ms)
            $cmd = sprintf(
                'ffmpeg -ss %s -i %s -vframes 1 -q:v 2 -y %s 2>&1',
                escapeshellarg($winStart),
                escapeshellarg($inputPath),
                escapeshellarg($thumbPath)
            );
            exec($cmd);

            if (file_exists($thumbPath) && filesize($thumbPath) > 500) {
                $candidates[] = [
                    'path' => $relativeThumbPath,
                    'url' => Storage::url($relativeThumbPath),
                    'label' => $win['label'],
                    'timestamp' => $winStart,
                    'index' => $win['index']
                ];
            }
        }

        $primary = null;
        if (!empty($candidates)) {
            $primary = $candidates[1] ?? ($candidates[0] ?? null);
        }

        return [
            'candidates' => $candidates,
            'primary' => $primary
        ];
    }

    /**
     * Define uma das miniaturas candidatas como a foto de capa oficial do produto
     */
    public function selectThumbnail(Request $request, $liveId, $liveItemId)
    {
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->where('live_id', $liveId)->first();
        if (!$liveItem) {
            return response()->json(['success' => false, 'message' => 'Item não encontrado.'], 404);
        }

        $thumbnailPath = $request->input('thumbnail_path');
        if (empty($thumbnailPath)) {
            return response()->json(['success' => false, 'message' => 'Caminho da miniatura não fornecido.'], 422);
        }

        // Normaliza o caminho relativo
        $cleanPath = ltrim(parse_url($thumbnailPath, PHP_URL_PATH) ?? '', '/');
        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr($cleanPath, 8);
        }

        if (!empty($liveItem->item_id)) {
            ItemMedia::updateOrCreate(
                [
                    'item_id' => $liveItem->item_id,
                    'media_type' => 'video'
                ],
                [
                    'url' => $liveItem->video_cut_path ?: '',
                    'thumbnail_url' => $cleanPath
                ]
            );

            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj) {
                $itemObj->image = $cleanPath;
                $itemObj->save();
            }
        }

        $fullUrl = Storage::url($cleanPath);

        return response()->json([
            'success' => true,
            'message' => 'Foto de capa atualizada com sucesso!',
            'thumbnail_url' => $fullUrl,
            'thumbnail_path' => $cleanPath
        ]);
    }

    /**
     * Gera sob demanda apenas as 3 miniaturas inteligentes para o item
     */
    public function generateSmartThumbnailsAction(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->where('live_id', $liveId)->first();

        if (!$liveItem || !$live->recording_path) {
            return response()->json(['success' => false, 'message' => 'Item ou gravação não encontrados.'], 404);
        }

        $inputPath = Storage::disk('public')->path($live->recording_path);
        if (!file_exists($inputPath) && file_exists($live->recording_path)) {
            $inputPath = $live->recording_path;
        }

        if (!file_exists($inputPath)) {
            return response()->json(['success' => false, 'message' => 'Arquivo de vídeo original não encontrado no servidor.'], 404);
        }

        $start = (float) $liveItem->cut_start_sec;
        $end = (float) $liveItem->cut_end_sec;
        $duration = max(1, round($end - $start, 2));

        if ($start < 0 || $end <= $start) {
            return response()->json(['success' => false, 'message' => 'Defina o tempo de início e fim antes de gerar as miniaturas.'], 422);
        }

        $outputDir = storage_path('app/public/live_cuts/live_' . $liveId);
        $codeClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $liveItem->codigo_live ?: 'item_' . $liveItem->item_id);

        $result = $this->extractSmartThumbnails($inputPath, $outputDir, $liveId, $liveItemId, $codeClean, $start, $duration);
        $candidates = $result['candidates'];
        $primary = $result['primary'];

        if (empty($candidates)) {
            return response()->json(['success' => false, 'message' => 'Não foi possível extrair os quadros do vídeo.'], 500);
        }

        if (Schema::hasColumn('live_items', 'thumbnail_candidates')) {
            DB::table('live_items')->where('id', $liveItemId)->update([
                'thumbnail_candidates' => json_encode($candidates),
                'updated_at' => now()
            ]);
        }

        if ($primary && !empty($liveItem->item_id)) {
            ItemMedia::updateOrCreate(
                [
                    'item_id' => $liveItem->item_id,
                    'media_type' => 'video'
                ],
                [
                    'url' => $liveItem->video_cut_path ?: '',
                    'thumbnail_url' => $primary['path']
                ]
            );

            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj && (empty($itemObj->image) || str_contains($itemObj->image, 'live_cuts/'))) {
                $itemObj->image = $primary['path'];
                $itemObj->save();
            }
        }

        return response()->json([
            'success' => true,
            'message' => '3 miniaturas inteligentes geradas com sucesso!',
            'candidates' => $candidates,
            'primary_url' => $primary ? $primary['url'] : null
        ]);
    }

    /**
     * Gera e vincula em lote as 3 miniaturas inteligentes para todos os cortes sem capa ou com capa desatualizada.
     */
    public function batchGenerateThumbnails(Request $request, $liveId)
    {
        @set_time_limit(300);

        $live = Live::findOrFail($liveId);
        if (!$live->recording_path) {
            return response()->json(['success' => false, 'message' => 'Gravação da live não encontrada.'], 404);
        }

        $inputPath = Storage::disk('public')->path($live->recording_path);
        if (!file_exists($inputPath) && file_exists($live->recording_path)) {
            $inputPath = $live->recording_path;
        }
        if (!file_exists($inputPath)) {
            return response()->json(['success' => false, 'message' => 'Arquivo de vídeo original não encontrado no servidor.'], 404);
        }

        $mode = $request->input('mode', 'missing_or_stale');
        $startCode = $request->input('start_code');
        $startCodeInt = ($startCode !== null && $startCode !== '') ? (int) $startCode : null;

        $rows = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $liveId)
            ->whereNotNull('live_items.cut_start_sec')
            ->whereNotNull('live_items.cut_end_sec')
            ->select([
                'live_items.*',
                'items.image as item_image',
                'items.nome_do_produto as item_nome',
                'items.descricao as item_descricao',
                'items.codigo as item_codigo',
                'items.preco as item_price',
                'items.marca as item_marca',
                'items.cor as item_cor',
                'items.tamanho as item_tamanho',
            ])
            ->orderBy('live_items.id', 'asc')
            ->get();

        $itemIds = $rows->pluck('item_id')->filter()->unique()->values()->all();
        $itemCoverIds = [];
        if (!empty($itemIds) && Schema::hasTable('item_media')) {
            $itemCoverIds = DB::table('item_media')
                ->whereIn('item_id', $itemIds)
                ->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('media_type', 'image')
                           ->whereNotNull('url')
                           ->where('url', '!=', '');
                    })->orWhere(function ($sq) {
                        $sq->where('media_type', 'video')
                           ->whereNotNull('thumbnail_url')
                           ->where('thumbnail_url', '!=', '');
                    });
                })
                ->pluck('item_id')
                ->flip()
                ->all();
        }

        $auditService = app(LiveCutAuditService::class);
        $outputDir = storage_path('app/public/live_cuts/live_' . $liveId);
        $hasCandCol = Schema::hasColumn('live_items', 'thumbnail_candidates');

        $generated = 0;
        $skipped = 0;
        $failed = 0;
        $pendingRecutCount = 0;

        foreach ($rows as $row) {
            if (($row->video_cut_status ?? '') === 'pending') {
                $pendingRecutCount++;
            }

            if (in_array($row->video_cut_status ?? '', ['sold_cleaned', 'reused', 'replaced'], true)
                || in_array($row->audit_status ?? '', ['rejected'], true)) {
                $skipped++;
                continue;
            }

            $codeNum = (int) preg_replace('/\D+/', '', (string) ($row->codigo_live ?? ''));
            if ($startCodeInt !== null && $codeNum > 0 && $codeNum < $startCodeInt) {
                $skipped++;
                continue;
            }

            $start = (float) $row->cut_start_sec;
            $end = (float) $row->cut_end_sec;
            if ($start < 0 || $end <= $start) {
                $skipped++;
                continue;
            }

            $hasStoreCover = !empty($row->item_image) || isset($itemCoverIds[$row->item_id]);
            $isStale = $auditService->hasStaleThumbnails($row);

            if ($mode !== 'all' && $hasStoreCover && !$isStale) {
                $skipped++;
                continue;
            }

            $duration = max(1, round($end - $start, 2));
            $codeClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $row->codigo_live ?: 'item_' . $row->item_id);
            $result = $this->extractSmartThumbnails($inputPath, $outputDir, $liveId, $row->id, $codeClean, $start, $duration);
            $candidates = $result['candidates'] ?? [];
            $primary = $result['primary'] ?? null;

            if (empty($candidates) || !$primary) {
                $failed++;
                continue;
            }

            if ($hasCandCol) {
                DB::table('live_items')->where('id', $row->id)->update([
                    'thumbnail_candidates' => json_encode($candidates),
                    'updated_at' => now(),
                ]);
                $row->thumbnail_candidates = json_encode($candidates);
            }

            if (!empty($row->item_id)) {
                ItemMedia::updateOrCreate(
                    [
                        'item_id' => $row->item_id,
                        'media_type' => 'video',
                    ],
                    [
                        'url' => $row->video_cut_path ?: '',
                        'thumbnail_url' => $primary['path'],
                        'position' => 99,
                        'is_cover' => false,
                        'alt_text' => 'Vídeo do produto na Live',
                    ]
                );

                $itemObj = Item::find($row->item_id);
                if ($itemObj && (empty($itemObj->image) || str_contains($itemObj->image, 'live_cuts/'))) {
                    $itemObj->image = $primary['path'];
                    $itemObj->save();
                }
                $row->item_image = $primary['path'];
            }

            // Reavalia auditoria determinística do item (preservando aprovados manuais)
            if (!in_array($row->audit_status ?? '', ['approved', 'rejected'], true)) {
                $auditRes = $auditService->auditLiveItem($row, $live, false, ['has_store_cover' => true]);
                $auditService->persistAuditResult((int) $row->id, $auditRes);
            }

            $generated++;
        }

        Cache::forget('loja_popular_sizes_v2');
        Cache::forget('loja_quick_stats_v2');
        Cache::forget('loja_sitemap_xml_v1');

        $msg = $generated > 0
            ? "🖼️ {$generated} capa(s) gerada(s) e vinculada(s) com sucesso!"
            : 'ℹ️ Todos os cortes já possuem capa atualizada.';
        if ($failed > 0) {
            $msg .= " ({$failed} falha(s) ao extrair frame)";
        }
        if ($pendingRecutCount > 0) {
            $msg .= " ⚠️ Atenção: {$pendingRecutCount} item(ns) ainda estão pendentes de re-fatiar o vídeo MP4 no Passo 4.";
        }

        return response()->json([
            'success'             => true,
            'generated_count'     => $generated,
            'skipped_count'       => $skipped,
            'failed_count'        => $failed,
            'pending_recut_count' => $pendingRecutCount,
            'message'             => $msg,
        ]);
    }

    /**
     * Captura um frame específico do vídeo no timestamp fornecido como Thumbnail do Item
     */
    public function captureFrame(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->where('live_id', $liveId)->first();

        if (!$liveItem || !$live->recording_path) {
            return response()->json(['success' => false, 'message' => 'Item ou gravação não encontrados.'], 404);
        }

        $inputPath = Storage::disk('public')->path($live->recording_path);
        if (!file_exists($inputPath) && file_exists($live->recording_path)) {
            $inputPath = $live->recording_path;
        }

        if (!file_exists($inputPath)) {
            return response()->json(['success' => false, 'message' => 'Arquivo de vídeo original não encontrado no servidor.'], 404);
        }

        $timestampRaw = $request->input('timestamp');
        $timestamp = $this->parseTimeToSeconds($timestampRaw);

        if ($timestamp === null || $timestamp < 0) {
            return response()->json(['success' => false, 'message' => 'Tempo do frame inválido.'], 422);
        }

        $outputDir = storage_path('app/public/live_cuts/live_' . $liveId);
        if (!file_exists($outputDir)) {
            @mkdir($outputDir, 0777, true);
        }

        $codeClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', $liveItem->codigo_live ?: 'item_' . $liveItem->item_id);
        $thumbFilename = 'thumb_' . $codeClean . '_manual_' . time() . '.jpg';
        $thumbPath = $outputDir . '/' . $thumbFilename;
        $relativeThumbPath = 'live_cuts/live_' . $liveId . '/' . $thumbFilename;

        $cmd = sprintf(
            'ffmpeg -ss %s -i %s -vframes 1 -q:v 2 -y %s 2>&1',
            escapeshellarg($timestamp),
            escapeshellarg($inputPath),
            escapeshellarg($thumbPath)
        );
        exec($cmd, $output, $returnCode);

        if (!file_exists($thumbPath) || filesize($thumbPath) < 1000) {
            return response()->json(['success' => false, 'message' => 'Falha ao capturar o frame do vídeo.'], 500);
        }

        $thumbUrl = Storage::url($relativeThumbPath);

        // Atualiza a lista de candidatos salvando a captura manual junto
        $existingCandidates = [];
        if (!empty($liveItem->thumbnail_candidates)) {
            $existingCandidates = json_decode($liveItem->thumbnail_candidates, true) ?: [];
        }
        $existingCandidates[] = [
            'path' => $relativeThumbPath,
            'url' => $thumbUrl,
            'label' => '📸 Captura (' . $this->formatSecondsToTime($timestamp) . ')',
            'timestamp' => $timestamp,
            'index' => count($existingCandidates) + 1
        ];

        if (Schema::hasColumn('live_items', 'thumbnail_candidates')) {
            DB::table('live_items')->where('id', $liveItemId)->update([
                'thumbnail_candidates' => json_encode($existingCandidates),
                'updated_at' => now()
            ]);
        }

        if (!empty($liveItem->item_id)) {
            ItemMedia::updateOrCreate(
                [
                    'item_id' => $liveItem->item_id,
                    'media_type' => 'video'
                ],
                [
                    'url' => $liveItem->video_cut_path ?: '',
                    'thumbnail_url' => $relativeThumbPath
                ]
            );

            // Atualiza a imagem principal do item caso esteja vazia ou se solicitado
            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj && (empty($itemObj->image) || $request->boolean('set_as_cover'))) {
                $itemObj->image = $relativeThumbPath;
                $itemObj->save();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Quadro capturado e definido como Capa!',
            'thumbnail_url' => $thumbUrl,
            'thumbnail_path' => $relativeThumbPath,
            'candidates' => $existingCandidates,
            'timestamp' => $timestamp,
            'timestamp_formatted' => $this->formatSecondsToTime($timestamp)
        ]);
    }

    /**
     * Gera Todos os Cortes da Live em Lote
     */
    public function generateBatchClips(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $startCode = $request->input('start_code') ? (int) $request->input('start_code') : null;
        $onlyUnreviewed = (bool) $request->input('only_unreviewed');

        $query = DB::table('live_items')
            ->where('live_id', $liveId)
            ->whereNotNull('cut_start_sec')
            ->whereNotNull('cut_end_sec');

        if ($startCode !== null) {
            $query->where('codigo_live', '>=', $startCode);
        }

        if ($onlyUnreviewed && Schema::hasColumn('live_items', 'is_reviewed')) {
            $query->where('is_reviewed', false);
        }

        $items = $query->orderBy('id', 'asc')->get();

        if ($items->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Nenhum item com minutagem definida para cortar.'], 400);
        }

        $successCount = 0;
        $reusedCount = 0;
        $skippedSoldCount = 0;
        $failedCount = 0;

        $batchParams = [
            'smart_mode' => $request->boolean('smart_mode', true),
        ];
        if ($request->filled('audio_offset_sec')) {
            $batchParams['audio_offset_sec'] = (float) $request->input('audio_offset_sec');
        }

        foreach ($items as $item) {
            $req = new Request($batchParams);
            $res = $this->generateSingleClip($req, $liveId, $item->id);
            $data = $res->getData(true);
            if (!empty($data['success'])) {
                if (($data['skip_action'] ?? null) === 'reuse') {
                    $reusedCount++;
                } elseif (($data['skip_action'] ?? null) === 'skip_pedido') {
                    $skippedSoldCount++;
                } else {
                    $successCount++;
                }
            } else {
                $failedCount++;
            }
        }

        $extras = [];
        if ($reusedCount > 0) $extras[] = "{$reusedCount} reaproveitados";
        if ($skippedSoldCount > 0) $extras[] = "{$skippedSoldCount} pedidos pulados";
        if ($failedCount > 0) $extras[] = "{$failedCount} falhas";

        return response()->json([
            'success' => true,
            'message' => "Processamento concluído: {$successCount} cortes gerados" . (!empty($extras) ? ' (' . implode(', ', $extras) . ')' : '') . '.',
            'success_count' => $successCount,
            'reused_count' => $reusedCount,
            'skipped_sold_count' => $skippedSoldCount,
            'failed_count' => $failedCount
        ]);
    }

    /**
     * Passo 5: Aplica a Edição Visual (Selo, Marca, Preço/Tamanho e Legendas) no corte de vídeo
     */
    public function applyEdition(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $liveItem = DB::table('live_items')
            ->where('id', $liveItemId)
            ->where('live_id', $liveId)
            ->first();

        if (!$liveItem) {
            return response()->json(['success' => false, 'message' => 'Item da live não encontrado.'], 404);
        }

        // Se o vídeo ainda não foi fatiado, fatia primeiro para depois aplicar a edição
        $existingCutPath = $liveItem->video_cut_path ? Storage::disk('public')->path($liveItem->video_cut_path) : null;
        if (!$existingCutPath || !file_exists($existingCutPath)) {
            $req = new Request(['apply_overlays' => true]);
            $res = $this->generateSingleClip($req, $liveId, $liveItemId);
            $data = $res->getData(true);
            if (empty($data['success'])) {
                return $res;
            }
            $liveItem = DB::table('live_items')
                ->where('id', $liveItemId)
                ->where('live_id', $liveId)
                ->first();
            $existingCutPath = ($liveItem && $liveItem->video_cut_path) ? Storage::disk('public')->path($liveItem->video_cut_path) : null;
            if (!$existingCutPath || !file_exists($existingCutPath)) {
                return $res;
            }
        }

        // Mantém backup do corte limpo (sem moldura/selo) para permitir reaplicar edição sem duplicar camadas
        $rawBackupPath = preg_replace('/\.mp4$/i', '_raw.mp4', $existingCutPath);
        if ($rawBackupPath && $rawBackupPath !== $existingCutPath) {
            if (!file_exists($rawBackupPath) && ($liveItem->video_cut_status ?? '') !== 'edited') {
                @copy($existingCutPath, $rawBackupPath);
            } elseif (file_exists($rawBackupPath) && filesize($rawBackupPath) >= 5000) {
                @copy($rawBackupPath, $existingCutPath);
            }
        }

        // O vídeo já foi fatiado: aplica os motions e carimbo diretamente no corte em MP4
        $outputDir = dirname($existingCutPath);
        $productItem = DB::table('items')->where('id', $liveItem->item_id)->first();
        $editionStyle = $request->input('edition_style', 'fullscreen'); // 'fullscreen' (default sem moldura) ou 'reel_canvas'
        $tempFiles = [];

        $motionStampPath = LiveClipOverlayService::getMotionStampPath($productItem?->estado ?? null);
        $staticStampPath = LiveClipOverlayService::getStampPath($productItem?->estado ?? null);
        $stampPath = ($motionStampPath && file_exists($motionStampPath)) ? $motionStampPath : $staticStampPath;
        $stampFileExists = file_exists($stampPath);
        $isMotion = ($stampFileExists && $stampPath === $motionStampPath);

        $editedFilename = 'edited_' . time() . '_' . basename($existingCutPath);
        $editedPath = $outputDir . '/' . $editedFilename;

        if ($editionStyle === 'fullscreen') {
            // Estilo Fullscreen (Tela cheia 100% compatível com a resolução real do vídeo, sem moldura preta)
            [$vidW, $vidH] = $this->getVideoDimensions($existingCutPath);
            $vidW = max(360, $vidW);
            $vidH = max(640, $vidH);

            $cardW = (int) round($vidW * 0.52);
            $cardH = (int) round($cardW * 0.33);
            $cardY = (int) round($vidH * 0.74);
            $stampW = (int) round($vidW * 0.30);
            $stampX = (int) round($vidW - $stampW - ($vidW * 0.04));
            $stampY = (int) round($vidH * 0.055);

            $cardPath = $outputDir . '/card_float_' . uniqid() . '.png';
            $tempFiles[] = $cardPath;
            LiveClipOverlayService::generateGlassmorphicCard($productItem, $cardW, $cardH, $cardPath);

            if ($stampFileExists) {
                $stampInputArg = $isMotion ? ('-stream_loop -1 -i ' . escapeshellarg($stampPath)) : ('-i ' . escapeshellarg($stampPath));
                $shortestArg = $isMotion ? ':shortest=1' : '';
                $filterComplex = sprintf(
                    '[1:v]format=rgba[card]; [2:v]scale=%d:-1,format=rgba[stamp]; [0:v][card]overlay=x=\'if(lt(t,0.8), -450, if(lt(t,1.2), -450 + 478*(1 - pow(1 - (t - 0.8)/0.4, 3)), 28))\':y=%d[v1]; [v1][stamp]overlay=x=%d:y=%d%s[v]',
                    $stampW,
                    $cardY,
                    $stampX,
                    $stampY,
                    $shortestArg
                );
                $cmd = sprintf(
                    'ffmpeg -i %s -i %s %s -filter_complex %s -map "[v]" -map 0:a? -c:v libx264 -preset veryfast -crf 22 -c:a copy -movflags +faststart -y %s 2>&1',
                    escapeshellarg($existingCutPath),
                    escapeshellarg($cardPath),
                    $stampInputArg,
                    escapeshellarg($filterComplex),
                    escapeshellarg($editedPath)
                );
            } else {
                $filterComplex = sprintf(
                    '[1:v]format=rgba[card]; [0:v][card]overlay=x=\'if(lt(t,0.8), -450, if(lt(t,1.2), -450 + 478*(1 - pow(1 - (t - 0.8)/0.4, 3)), 28))\':y=%d[v]',
                    $cardY
                );
                $cmd = sprintf(
                    'ffmpeg -i %s -i %s -filter_complex %s -map "[v]" -map 0:a? -c:v libx264 -preset veryfast -crf 22 -c:a copy -movflags +faststart -y %s 2>&1',
                    escapeshellarg($existingCutPath),
                    escapeshellarg($cardPath),
                    escapeshellarg($filterComplex),
                    escapeshellarg($editedPath)
                );
            }
        } else {
            // Estilo Reel Canvas 2027 (inspirado no formato trending do Instagram)
            $canvasW = 720;
            $canvasH = 1280;
            $frameW = 580;
            $frameH = 940;

            $canvasBgPath = $outputDir . '/canvas_bg_' . uniqid() . '.png';
            $tempFiles[] = $canvasBgPath;
            LiveClipOverlayService::generateCanvasBackground($canvasW, $canvasH, $frameW, $frameH, $canvasBgPath);

            $cardPath = $outputDir . '/card_dock_' . uniqid() . '.png';
            $tempFiles[] = $cardPath;
            LiveClipOverlayService::generateGlassmorphicCard($productItem, $frameW, 126, $cardPath);

            $maskPath = LiveClipOverlayService::getRoundedMaskPath($frameW, $frameH, 28);

            if ($stampFileExists) {
                $stampInputArg = $isMotion ? ('-stream_loop -1 -i ' . escapeshellarg($stampPath)) : ('-i ' . escapeshellarg($stampPath));
                $shortestArg = $isMotion ? ':shortest=1' : '';
                $filterComplex = sprintf(
                    '[0:v]scale=%d:%d,format=rgba[scaled_v]; [scaled_v][4:v]alphamerge[rounded_v]; [2:v]scale=215:-1,format=rgba[stamp]; [1:v][rounded_v]overlay=x=70:y=145[v1]; [v1][3:v]overlay=x=\'if(lt(t,0.7), -600, if(lt(t,1.1), -600 + 670*(1 - pow(1 - (t - 0.7)/0.4, 3)), 70))\':y=1100[v2]; [v2][stamp]overlay=x=420:y=160%s[v]',
                    $frameW,
                    $frameH,
                    $shortestArg
                );
                $cmd = sprintf(
                    'ffmpeg -i %s -i %s %s -i %s -i %s -filter_complex %s -map "[v]" -map 0:a? -c:v libx264 -preset veryfast -crf 22 -c:a copy -movflags +faststart -y %s 2>&1',
                    escapeshellarg($existingCutPath),
                    escapeshellarg($canvasBgPath),
                    $stampInputArg,
                    escapeshellarg($cardPath),
                    escapeshellarg($maskPath),
                    escapeshellarg($filterComplex),
                    escapeshellarg($editedPath)
                );
            } else {
                $filterComplex = sprintf(
                    '[0:v]scale=%d:%d,format=rgba[scaled_v]; [scaled_v][3:v]alphamerge[rounded_v]; [1:v][rounded_v]overlay=x=70:y=145[v1]; [v1][2:v]overlay=x=\'if(lt(t,0.7), -600, if(lt(t,1.1), -600 + 670*(1 - pow(1 - (t - 0.7)/0.4, 3)), 70))\':y=1100[v]',
                    $frameW,
                    $frameH
                );
                $cmd = sprintf(
                    'ffmpeg -i %s -i %s -i %s -i %s -filter_complex %s -map "[v]" -map 0:a? -c:v libx264 -preset veryfast -crf 22 -c:a copy -movflags +faststart -y %s 2>&1',
                    escapeshellarg($existingCutPath),
                    escapeshellarg($canvasBgPath),
                    escapeshellarg($cardPath),
                    escapeshellarg($maskPath),
                    escapeshellarg($filterComplex),
                    escapeshellarg($editedPath)
                );
            }
        }

        $output = [];
        $returnCode = 1;
        exec($cmd, $output, $returnCode);

        foreach ($tempFiles as $tf) {
            if (file_exists($tf)) @unlink($tf);
        }

        if ($returnCode === 0 && file_exists($editedPath) && filesize($editedPath) >= 5000) {
            @unlink($existingCutPath);
            rename($editedPath, $existingCutPath);

            $editedVideoUrl = Storage::url($liveItem->video_cut_path) . '?v=' . time();

            DB::table('live_items')
                ->where('id', $liveItemId)
                ->update([
                    'video_cut_status' => 'edited',
                    'video_cut_url' => $editedVideoUrl,
                    'updated_at' => now()
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Edição visual (Selo & Marca) aplicada com sucesso!',
                'video_url' => $editedVideoUrl
            ]);
        }

        if (file_exists($editedPath)) {
            @unlink($editedPath);
        }

        Log::error("[LiveVideoCuts] Erro ao aplicar edição: " . implode("\n", $output));
        return response()->json([
            'success' => false,
            'message' => 'Falha ao aplicar edição no vídeo via FFmpeg.',
            'debug' => implode("\n", array_slice($output, -10))
        ], 500);
    }

    /**
     * Passo 5: Retorna itens para edição em lote
     */
    public function batchApplyEdition(Request $request, $liveId)
    {
        $live = Live::findOrFail($liveId);
        $forceAll = (bool) $request->input('force_all', false);

        $query = DB::table('live_items')
            ->where('live_id', $liveId)
            ->whereNotNull('cut_start_sec')
            ->whereNotNull('cut_end_sec');

        if (!$forceAll) {
            $query->where(function($q) {
                $q->whereNull('video_cut_status')
                  ->orWhere('video_cut_status', '!=', 'edited');
            });
        }

        $items = $query->orderBy('id', 'asc')->get();

        return response()->json([
            'success' => true,
            'items' => $items->map(function ($i) {
                return [
                    'id' => $i->id,
                    'code' => $i->codigo_live ?: $i->item_id,
                    'is_rendered' => in_array($i->video_cut_status, ['recorded', 'edited']) && !empty($i->video_cut_path),
                    'is_edited' => $i->video_cut_status === 'edited'
                ];
            })
        ]);
    }

    /**
     * Helper para formatar segundos em HH:MM:SS ou MM:SS
     */
    private function formatSecondsToTime($seconds)
    {
        $sec = (int) $seconds;
        $hours = floor($sec / 3600);
        $minutes = floor(($sec % 3600) / 60);
        $remainingSeconds = $sec % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds);
        }
        return sprintf('%02d:%02d', $minutes, $remainingSeconds);
    }

    /**
     * Retorna a duração real em segundos de um arquivo de vídeo usando ffprobe
     */
    protected function getVideoDuration(?string $inputPath): ?float
    {
        if (empty($inputPath) || !file_exists($inputPath)) {
            return null;
        }

        $cmd = sprintf('ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>&1', escapeshellarg($inputPath));
        $output = trim(shell_exec($cmd) ?? '');

        if (is_numeric($output) && (float) $output > 0) {
            return round((float) $output, 2);
        }

        return null;
    }

    /**
     * Retorna a resolução [largura, altura] do arquivo de vídeo usando ffprobe
     */
    protected function getVideoDimensions(?string $inputPath): array
    {
        if (empty($inputPath) || !file_exists($inputPath)) {
            return [720, 1280];
        }

        $cmd = sprintf('ffprobe -v error -select_streams v:0 -show_entries stream=width,height -of csv=s=x:p=0 %s 2>&1', escapeshellarg($inputPath));
        $output = trim(shell_exec($cmd) ?? '');

        if (preg_match('/^(\d+)x(\d+)$/', $output, $matches)) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        return [720, 1280];
    }

    // =========================================================================
    // AUDITORIA DE COMPATIBILIDADE CORTE x ITEM (PREVENÇÃO DE DESCOMPASSO)
    // =========================================================================

    /**
     * Audita todos os cortes da live (ou a partir de um código) — Modo Rápido (regras) ou Visão IA (Gemini).
     */
    public function auditBatchCuts(Request $request, $liveId)
    {
        set_time_limit(300);

        $live = Live::findOrFail($liveId);
        $useVision = $request->boolean('use_vision', false);
        $onlySuspicious = $request->boolean('only_suspicious', false);
        $preserveApproved = $request->boolean('preserve_approved', true);
        $startCodeRaw = $request->input('start_code');
        $startCode = ($startCodeRaw !== null && $startCodeRaw !== '' && is_numeric($startCodeRaw)) ? (int) $startCodeRaw : null;

        $auditService = app(LiveCutAuditService::class);

        $rows = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $liveId)
            ->select([
                'live_items.*',
                'items.nome_do_produto as item_nome',
                'items.descricao as item_descricao',
                'items.codigo as item_codigo',
                'items.preco as item_price',
                'items.image as item_image',
                'items.marca as item_marca',
                'items.cor as item_cor',
                'items.tamanho as item_tamanho',
            ])
            ->orderBy('live_items.id', 'asc')
            ->get();

        $batchContext = $auditService->buildBatchContext($rows);
        $results = [];
        $auditedCount = 0;
        $visionAnalyzed = 0;
        $changedCount = 0;
        $remainingForVision = 0;

        if ($useVision) {
            // Modo Visão IA em lotes de 5 imagens por chamada:
            // Prioriza itens 'warning' (Conferir) e 'mismatch' NÃO duplicados que ainda não passaram por Visão IA!
            $candidates = [];
            foreach ($rows as $row) {
                $codeNum = (int) preg_replace('/\D+/', '', (string) ($row->codigo_live ?? ''));
                if ($startCode !== null && $codeNum > 0 && $codeNum < $startCode) {
                    continue;
                }

                $st = $row->audit_status ?? null;
                $method = $row->audit_method ?? null;
                $dupCount = (int) ($batchContext[$row->id]['duplicate_count'] ?? 1);

                // Pula aprovados/reprovados manualmente, cortes duplicados óbvios e os que já passaram pela Visão IA
                if (in_array($st, ['approved', 'rejected'], true) || $dupCount >= 2 || $method === 'ai_vision') {
                    continue;
                }

                if ($onlySuspicious && $st === 'ok') {
                    continue;
                }

                $priority = match ($st) {
                    'warning' => 1,
                    'mismatch' => 2,
                    default => 3,
                };
                $candidates[] = ['priority' => $priority, 'row' => $row];
            }

            usort($candidates, fn($a, $b) => $a['priority'] <=> $b['priority']);

            $maxPerClick = 40;
            $toProcess = array_slice($candidates, 0, $maxPerClick);
            $remainingForVision = max(0, count($candidates) - count($toProcess));

            // Envia em blocos de 5 fotos por requisição Gemini (rápido e econômico em cota!)
            foreach (array_chunk($toProcess, 5) as $chunk) {
                $chunkRows = array_map(fn($c) => $c['row'], $chunk);
                $chunkResults = $auditService->auditChunkWithGeminiVision($chunkRows, $live, $batchContext);

                foreach ($chunkRows as $row) {
                    $prevSt = $row->audit_status ?? null;
                    if (isset($chunkResults[$row->id])) {
                        $res = $chunkResults[$row->id];
                        $auditService->persistAuditResult((int) $row->id, $res);
                        $results[$row->id] = $res;
                        $auditedCount++;
                        $visionAnalyzed++;
                        if ($res['status'] !== $prevSt) {
                            $changedCount++;
                        }
                    }
                }

                // Se todos os modelos Gemini falharam por cota neste lote, interrompe sem perder tempo
                if (empty($chunkResults) && !empty($auditService->lastVisionError)) {
                    break;
                }

                usleep(300000);
            }
        } else {
            foreach ($rows as $row) {
                $codeNum = (int) preg_replace('/\D+/', '', (string) ($row->codigo_live ?? ''));
                if ($startCode !== null && $codeNum > 0 && $codeNum < $startCode) {
                    continue;
                }

                if ($preserveApproved && in_array($row->audit_status ?? null, ['approved', 'rejected'], true)) {
                    $results[$row->id] = [
                        'status'        => $row->audit_status,
                        'score'         => (int) ($row->audit_score ?? ($row->audit_status === 'approved' ? 100 : 0)),
                        'reason'        => $row->audit_reason ?? 'Decisão manual preservada.',
                        'detected_code' => $row->audit_detected_code,
                        'method'        => $row->audit_method ?? 'human',
                    ];
                    continue;
                }

                $res = $auditService->auditLiveItem($row, $live, false, $batchContext[$row->id] ?? []);
                $auditService->persistAuditResult((int) $row->id, $res);
                $results[$row->id] = $res;
                $auditedCount++;
            }
        }

        // Recarrega todos para detectar descompasso em cascata na live inteira
        $allAfter = DB::table('live_items')
            ->where('live_id', $liveId)
            ->select(['id', 'codigo_live', 'audit_status', 'audit_score', 'audit_reason', 'audit_detected_code'])
            ->get();

        $drift = $auditService->detectCascadeDrift($allAfter);

        Cache::forget('loja_popular_sizes_v2');
        Cache::forget('loja_quick_stats_v2');

        if ($useVision) {
            if ($visionAnalyzed === 0 && !empty($auditService->lastVisionError)) {
                $msg = '⚠️ Visão IA não conseguiu analisar os itens: ' . $auditService->lastVisionError;
            } elseif ($visionAnalyzed === 0) {
                $msg = 'ℹ️ Nenhum item suspeito pendente de análise por Visão IA (cortes duplicados/já revisados foram pulados).';
            } else {
                $modelTag = $auditService->lastVisionModel ? " ({$auditService->lastVisionModel})" : '';
                $moreTag = $remainingForVision > 0 ? " Restam {$remainingForVision} suspeitos — clique novamente para continuar." : '';
                $msg = "👁️ Visão IA{$modelTag} analisou {$visionAnalyzed} foto(s) ({$changedCount} mudaram de status).{$moreTag}";
            }
        } else {
            $msg = $drift['has_cascade_drift']
                ? ('🚨 ' . $drift['summary'])
                : "Auditoria rápida concluída em {$auditedCount} item(ns): {$drift['ok_count']} OK, {$drift['warning_count']} conferir, {$drift['mismatch_count']} errado(s).";
        }

        return response()->json([
            'success'              => true,
            'audited_count'        => $auditedCount,
            'vision_analyzed'      => $visionAnalyzed,
            'changed_count'        => $changedCount,
            'remaining_for_vision' => $remainingForVision,
            'vision_model'         => $auditService->lastVisionModel,
            'vision_error'         => $auditService->lastVisionError,
            'used_vision'          => $useVision,
            'drift'                => $drift,
            'results'              => $results,
            'message'              => $msg,
        ]);
    }

    /**
     * Audita um único item usando Visão IA (Gemini olha a thumbnail + transcrição vs cadastro).
     */
    public function auditSingleCut(Request $request, $liveId, $liveItemId)
    {
        $live = Live::findOrFail($liveId);
        $useVision = $request->boolean('use_vision', true);

        $row = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.id', $liveItemId)
            ->where('live_items.live_id', $liveId)
            ->select([
                'live_items.*',
                'items.nome_do_produto as item_nome',
                'items.descricao as item_descricao',
                'items.codigo as item_codigo',
                'items.preco as item_price',
                'items.image as item_image',
                'items.marca as item_marca',
                'items.cor as item_cor',
                'items.tamanho as item_tamanho',
            ])
            ->first();

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Item da live não encontrado.'], 404);
        }

        $auditService = app(LiveCutAuditService::class);
        $res = $auditService->auditLiveItem($row, $live, $useVision);

        if ($useVision && !empty($auditService->lastVisionError) && ($res['method'] ?? '') === 'rules') {
            return response()->json([
                'success'      => false,
                'live_item_id' => (int) $liveItemId,
                'vision_error' => $auditService->lastVisionError,
                'message'      => '⚠️ Visão IA não conseguiu analisar a foto: ' . $auditService->lastVisionError,
            ]);
        }

        $auditService->persistAuditResult((int) $liveItemId, $res);

        return response()->json([
            'success'      => true,
            'live_item_id' => (int) $liveItemId,
            'audit'        => $res,
            'vision_model' => $auditService->lastVisionModel,
            'message'      => $useVision
                ? ('👁️ Foto analisada pela Visão IA' . ($auditService->lastVisionModel ? " ({$auditService->lastVisionModel})" : '') . '.')
                : 'Item auditado com sucesso.',
        ]);
    }

    /**
     * Aprova ou reprova manualmente um corte. Reprovar remove o vídeo/thumbnail da live do item na Loja.
     */
    public function saveAuditDecision(Request $request, $liveId, $liveItemId)
    {
        $validated = $request->validate([
            'decision' => 'required|in:approve,reject',
            'reason'   => 'nullable|string|max:500',
        ]);

        $exists = DB::table('live_items')
            ->where('id', $liveItemId)
            ->where('live_id', $liveId)
            ->exists();

        if (!$exists) {
            return response()->json(['success' => false, 'message' => 'Item não encontrado nesta live.'], 404);
        }

        $auditService = app(LiveCutAuditService::class);

        if ($validated['decision'] === 'approve') {
            $res = $auditService->approveCutForStore((int) $liveItemId);
            return response()->json([
                'success'       => true,
                'audit_status'  => 'approved',
                'audit_score'   => 100,
                'has_thumbnail' => $res['has_thumbnail'] ?? false,
                'message'       => 'Corte aprovado e liberado para a Loja!',
            ]);
        }

        $reason = !empty($validated['reason'])
            ? $validated['reason']
            : 'Corte excluído manualmente (vídeo errado) — item deixado sem vídeo e removido da Loja.';
        $res = $auditService->unlinkCutMediaFromItem((int) $liveItemId, $reason, true);

        return response()->json([
            'success'             => true,
            'audit_status'        => 'rejected',
            'audit_score'         => 0,
            'cut_deleted'         => true,
            'removed_media_count' => $res['removed_media_count'] ?? 0,
            'deleted_files_count' => $res['deleted_files_count'] ?? 0,
            'cleared_image'       => $res['cleared_image'] ?? false,
            'item_image'          => $res['item_image'] ?? null,
            'message'             => '🗑️ Corte excluído! Item deixado sem vídeo e removido da Loja.',
        ]);
    }

    /**
     * Ação em lote: desvincular vídeos/thumbnails da live da Loja (ex: a partir do #311 ou todos os incompatíveis).
     */
    public function unlinkCutsFromStore(Request $request, $liveId)
    {
        $validated = $request->validate([
            'mode'       => 'required|in:from_code,mismatches',
            'start_code' => 'nullable|integer|min:1',
        ]);

        $auditService = app(LiveCutAuditService::class);
        $rows = DB::table('live_items')
            ->where('live_id', $liveId)
            ->orderBy('id', 'asc')
            ->get();

        $affected = 0;
        $startCode = $validated['start_code'] ?? null;

        foreach ($rows as $row) {
            $shouldUnlink = false;
            $reason = null;

            if ($validated['mode'] === 'from_code' && $startCode !== null) {
                $codeNum = (int) preg_replace('/\D+/', '', (string) ($row->codigo_live ?? ''));
                if ($codeNum >= $startCode) {
                    $shouldUnlink = true;
                    $reason = "Desvinculado da Loja em lote (descompasso a partir do código #{$startCode}).";
                }
            } elseif ($validated['mode'] === 'mismatches') {
                if (in_array($row->audit_status ?? null, ['mismatch', 'rejected'], true)) {
                    $shouldUnlink = true;
                    $reason = $row->audit_reason ?: 'Desvinculado da Loja por incompatibilidade detectada na auditoria.';
                }
            }

            if ($shouldUnlink) {
                $auditService->unlinkCutMediaFromItem((int) $row->id, $reason);
                $affected++;
            }
        }

        return response()->json([
            'success'  => true,
            'affected' => $affected,
            'message'  => $affected > 0
                ? "{$affected} item(ns) tiveram os vídeos/capas da live removidos da Loja com segurança!"
                : 'Nenhum item elegível encontrado para desvincular.',
        ]);
    }

    /**
     * Refaz o corte exclusivo de UM único item:
     * 1) Localiza automaticamente o trecho correto da peça na transcrição (usando vizinhos + código + Gemini IA)
     * 2) Re-fatia o vídeo com FFmpeg + gera 3 novas Miniaturas Inteligentes
     * 3) Confirma visualmente o novo corte com Gemini Vision e sincroniza com a Loja Online
     */
    public function redoSingleCut(Request $request, $liveId, $liveItemId)
    {
        set_time_limit(180);

        if (auth()->check() && method_exists(auth()->user(), 'isBrechoParceiro') && auth()->user()->isBrechoParceiro()) {
            abort(403, 'Funcionalidade exclusiva da Matriz (Minha Mania).');
        }

        $live = Live::findOrFail($liveId);
        $row = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.id', $liveItemId)
            ->where('live_items.live_id', $liveId)
            ->select([
                'live_items.*',
                'items.nome_do_produto as item_nome',
                'items.descricao as item_descricao',
                'items.codigo as item_codigo',
                'items.preco as item_price',
                'items.image as item_image',
                'items.marca as item_marca',
                'items.cor as item_cor',
                'items.tamanho as item_tamanho',
            ])
            ->first();

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Item da live não encontrado.'], 404);
        }

        $inputPath = $this->getLocalVideoPath($live);
        if (!$inputPath || !file_exists($inputPath)) {
            return response()->json(['success' => false, 'message' => 'Gravação original da live não encontrada no servidor para refazer o corte.'], 400);
        }
        $videoDuration = $this->getVideoDuration($inputPath);

        $auditService = app(LiveCutAuditService::class);
        $locatorReason = '';

        // Se o usuário enviou horários manuais, usa direto; senão localiza automaticamente na transcrição
        $manualStart = $request->filled('cut_start_sec') ? $this->parseTimeToSeconds($request->input('cut_start_sec')) : null;
        $manualEnd = $request->filled('cut_end_sec') ? $this->parseTimeToSeconds($request->input('cut_end_sec')) : null;

        if ($manualStart !== null && $manualEnd !== null && $manualEnd > $manualStart) {
            $newStart = round($manualStart, 2);
            $newEnd = round($manualEnd, 2);
            $locatorReason = 'Horário informado manualmente.';
        } else {
            $rawSentences = json_decode($live->transcription_raw ?? '[]', true) ?: [];
            if (empty($rawSentences)) {
                return response()->json([
                    'success'   => false,
                    'not_found' => true,
                    'message'   => 'Esta live não possui transcrição salva para localizar o item automaticamente. Use o botão "Manual" para ajustar no player.',
                ]);
            }

            $sentences = $this->normalizeTranscriptSentences($rawSentences);

            // Busca âncoras dos itens vizinhos confirmados (ignorando cortes duplicados/errados)
            $allLiveItems = DB::table('live_items')
                ->where('live_id', $liveId)
                ->select(['id', 'codigo_live', 'cut_start_sec', 'cut_end_sec', 'audit_status'])
                ->orderBy('id', 'asc')
                ->get();

            $batchCtx = $auditService->buildBatchContext($allLiveItems);
            $targetCodeNum = (int) preg_replace('/\D+/', '', (string) ($row->codigo_live ?? ''));

            $prevNeighbor = null;
            $nextNeighbor = null;
            foreach ($allLiveItems as $other) {
                if ((int) $other->id === (int) $liveItemId) {
                    continue;
                }
                if ($other->cut_start_sec === null || $other->cut_end_sec === null) {
                    continue;
                }
                if (!in_array($other->audit_status ?? null, ['ok', 'approved'], true)) {
                    continue;
                }
                if (($batchCtx[$other->id]['duplicate_count'] ?? 1) >= 2) {
                    continue;
                }
                $oNum = (int) preg_replace('/\D+/', '', (string) ($other->codigo_live ?? ''));
                if ($oNum <= 0 || $targetCodeNum <= 0) {
                    continue;
                }
                if ($oNum < $targetCodeNum) {
                    if ($prevNeighbor === null || $oNum > $prevNeighbor['code_num']) {
                        $prevNeighbor = ['code_num' => $oNum, 'code' => $other->codigo_live, 'end' => (float) $other->cut_end_sec];
                    }
                } elseif ($oNum > $targetCodeNum) {
                    if ($nextNeighbor === null || $oNum < $nextNeighbor['code_num']) {
                        $nextNeighbor = ['code_num' => $oNum, 'code' => $other->codigo_live, 'start' => (float) $other->cut_start_sec];
                    }
                }
            }

            $located = $auditService->locateSingleItemInTranscript($row, $sentences, [
                'prev_code'      => $prevNeighbor['code'] ?? null,
                'prev_end'       => $prevNeighbor['end'] ?? null,
                'next_code'      => $nextNeighbor['code'] ?? null,
                'next_start'     => $nextNeighbor['start'] ?? null,
                'video_duration' => $videoDuration,
            ]);

            if (empty($located['found'])) {
                return response()->json([
                    'success'            => false,
                    'not_found'          => true,
                    'suggested_seek_sec' => $prevNeighbor['end'] ?? ($row->cut_start_sec ? (float) $row->cut_start_sec : 0),
                    'message'            => '⚠️ ' . ($located['reason'] ?? 'Item não encontrado automaticamente na transcrição.') . ' Clique em "Manual" para buscar na fala/player.',
                ]);
            }

            $newStart = (float) $located['start_sec'];
            $newEnd = (float) $located['end_sec'];
            $locatorReason = (string) ($located['reason'] ?? 'Trecho localizado pela IA.');
        }

        // Atualiza timestamps, limpa eventual corte-no-meio antigo e extrai novo trecho falado
        $boundaries = $this->extractBoundarySentences($live, $newStart, $newEnd);
        $updateTimes = [
            'cut_start_sec'         => $newStart,
            'cut_end_sec'           => $newEnd,
            'transcription_snippet' => $boundaries['full_text'],
            'updated_at'            => now(),
        ];
        if (Schema::hasColumn('live_items', 'middle_cut_start_sec')) {
            $updateTimes['middle_cut_start_sec'] = null;
            $updateTimes['middle_cut_end_sec'] = null;
        }
        DB::table('live_items')
            ->where('id', $liveItemId)
            ->where('live_id', $liveId)
            ->update($updateTimes);

        // Executa o fatiamento oficial (FFmpeg + legendas + 3 Miniaturas Inteligentes)
        $genReq = new Request([
            'without_subtitles' => $request->boolean('without_subtitles', false),
        ]);
        $genResp = $this->generateSingleClip($genReq, $liveId, $liveItemId);
        $genData = $genResp->getData(true);

        if (empty($genData['success'])) {
            return response()->json([
                'success' => false,
                'message' => $genData['message'] ?? 'Falha ao gerar o novo corte via FFmpeg.',
            ], 500);
        }

        // Recarrega o item já com novo vídeo e novas 3 miniaturas para conferência visual imediata com Gemini Vision
        $freshRow = DB::table('live_items')
            ->join('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.id', $liveItemId)
            ->where('live_items.live_id', $liveId)
            ->select([
                'live_items.*',
                'items.nome_do_produto as item_nome',
                'items.descricao as item_descricao',
                'items.codigo as item_codigo',
                'items.preco as item_price',
                'items.image as item_image',
                'items.marca as item_marca',
                'items.cor as item_cor',
                'items.tamanho as item_tamanho',
            ])
            ->first();

        $auditRes = $auditService->auditLiveItem($freshRow, $live, true);
        $auditService->persistAuditResult((int) $liveItemId, $auditRes);
        $auditService->syncItemStoreMediaForCut((int) $liveItemId, $auditRes['status'] ?? 'warning');

        $startFmt = $this->formatSecondsToTime($newStart);
        $endFmt = $this->formatSecondsToTime($newEnd);
        $stLabel = match ($auditRes['status'] ?? '') {
            'ok'       => '✅ Visão IA confirmou OK (' . ($auditRes['score'] ?? 90) . '%) e liberou na Loja!',
            'mismatch' => '⚠️ Novo corte gerado, mas a Visão IA ainda suspeita de incompatibilidade — confira ou use "Manual".',
            default    => '⚠️ Novo corte gerado (' . ($auditRes['score'] ?? 55) . '%) — confira a capa.',
        };

        return response()->json([
            'success'               => true,
            'live_item_id'          => (int) $liveItemId,
            'codigo_live'           => $row->codigo_live,
            'cut_start_sec'         => $newStart,
            'cut_end_sec'           => $newEnd,
            'cut_start_formatted'   => $startFmt,
            'cut_end_formatted'     => $endFmt,
            'transcription_snippet' => $boundaries['full_text'],
            'video_cut_url'         => $genData['video_cut_url'] ?? $genData['video_url'] ?? null,
            'thumbnail_url'         => $genData['thumbnail_url'] ?? null,
            'thumbnail_candidates'  => $genData['candidates'] ?? [],
            'audit'                 => $auditRes,
            'locator_reason'        => $locatorReason,
            'message'               => "✂️ Corte #{$row->codigo_live} refeito ({$startFmt} ➔ {$endFmt})! {$stLabel}",
        ]);
    }
}
