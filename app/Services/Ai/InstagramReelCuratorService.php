<?php

namespace App\Services\Ai;

use App\Http\Controllers\LojaController;
use App\Models\Item;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Avaliador inteligente de cortes de live (Exclusivo Matriz — Minha Mania).
 * Seleciona os melhores cortes não vendidos (Top 3) combinando:
 * 1) Pontuação objetiva de negócio (duração ideal, marcas campeãs, tamanhos de giro, faixa de preço, auditoria e diversidade);
 * 2) Camada opcional de análise visual com Gemini (enquadramento, apelo visual da thumbnail e gancho de Reels).
 * E agenda diretamente na fila do Severino Cliper (`severino_cliper_posts`) para publicação automática em horários de pico.
 */
class InstagramReelCuratorService
{
    public const PREMIUM_BRANDS = [
        'MELISSA', 'FARM', 'ZARA', 'ANIMALE', 'SCHUTZ', 'AREZZO', 'COACH',
        'SHOULDER', 'LE LIS', 'LE LIS BLANC', 'COLCCI', 'NIKE', 'ADIDAS',
        'CALVIN KLEIN', 'TOMMY HILFIGER', 'GUESS', 'VANS', 'KIPLING',
        'VICTOR HUGO', 'SANTA LOLLA', 'LUZ DA LUA', 'CAPODARTE', 'LACOSTE',
        'LANCA PERFUME', 'LANÇA PERFUME', 'MOREANA ROSA', 'MORENA ROSA',
        'CANTAO', 'CANTÃO', 'DRESS TO', 'MARIA FILO', 'MARIA FILÓ', 'OSKLEN',
        'RESERVA', 'HERING', 'RENNER', 'RIACHUELO', 'FOREVER 21', 'H&M',
        'MICHAEL KORS', 'RALPH LAUREN', 'CARTERS', "CARTER'S", 'GAP', 'LEVIS', "LEVI'S",
    ];

    public const HIGH_DEMAND_SIZES = ['P', 'M', 'G', 'GG', '36', '37', '38', '39', '40'];

    /**
     * Avalia os cortes disponíveis de uma live (ou das lives mais recentes) e devolve o ranking Top N + finalistas.
     */
    public function evaluateTopCuts(?int $liveId = null, int $topLimit = 3, bool $useGeminiVision = true): array
    {
        $resolvedLiveId = $liveId ?: $this->resolveDefaultLiveIdWithCuts();
        $candidates = $this->fetchEligibleCutCandidates($resolvedLiveId);

        // Se a live específica tem menos de 3 cortes elegíveis e o usuário não forçou liveId, busca nas últimas 6 lives
        if ($candidates->count() < $topLimit && !$liveId) {
            $candidates = $this->fetchEligibleCutCandidates(null);
        }

        if ($candidates->isEmpty()) {
            return [
                'live_id'        => $resolvedLiveId,
                'used_ai'        => false,
                'total_analyzed' => 0,
                'winners'        => [],
                'runners_up'     => [],
            ];
        }

        $topSellingBrands = $this->getTopSellingBrands();

        // Camada 1: Pontuação objetiva de negócio (0 a 80 pontos)
        $scored = $candidates->map(function ($row) use ($topSellingBrands, $resolvedLiveId) {
            return $this->scoreCandidateObjective($row, $topSellingBrands, $resolvedLiveId);
        })->sortByDesc('objective_score')->values();

        // Seleciona até 8 finalistas diversos para a camada visual com Gemini
        $finalists = $this->pickDiverseSlice($scored->all(), 8, 2);

        $usedAi = false;
        $aiScores = [];
        if ($useGeminiVision && count($finalists) > 0) {
            $aiScores = $this->evaluateFinalistsWithGemini($finalists);
            $usedAi = !empty($aiScores);
        }

        $enrichedFinalists = [];
        foreach ($finalists as $cand) {
            $liId = (int) $cand['live_item_id'];
            $ai = $aiScores[$liId] ?? null;

            if ($ai) {
                $visualScore = max(0, min(20, (int) ($ai['visual_score'] ?? 12)));
                $cand['visual_score'] = $visualScore;
                $cand['total_score'] = min(100, (int) $cand['objective_score'] + $visualScore);
                $cand['hook'] = trim((string) ($ai['hook'] ?? '')) ?: $this->buildFallbackHook($cand);
                if (!empty($ai['reason'])) {
                    $cand['reasons'][] = 'IA Visual: ' . trim((string) $ai['reason']);
                }
            } else {
                // Sem IA visual: normaliza os 80 pts para escala 0-100 mantendo ordenação fiel
                $cand['visual_score'] = null;
                $cand['total_score'] = min(100, (int) round(($cand['objective_score'] / 80) * 95));
                $cand['hook'] = $this->buildFallbackHook($cand);
            }

            $cand['reels_caption'] = $this->buildReelsCaption($cand);
            $enrichedFinalists[] = $cand;
        }

        usort($enrichedFinalists, fn($a, $b) => $b['total_score'] <=> $a['total_score']);

        // Garante diversidade no Top N (evita 3 peças da mesma marca quando há alternativas fortes)
        $winners = $this->pickDiverseSlice($enrichedFinalists, $topLimit, 1);
        $winnerIds = array_column($winners, 'live_item_id');
        $runnersUp = array_values(array_filter(
            $enrichedFinalists,
            fn($c) => !in_array($c['live_item_id'], $winnerIds, true)
        ));

        return [
            'live_id'        => $resolvedLiveId,
            'used_ai'        => $usedAi,
            'total_analyzed' => $candidates->count(),
            'winners'        => $winners,
            'runners_up'     => array_slice($runnersUp, 0, 5),
        ];
    }

    /**
     * Agenda os cortes escolhidos (Reels e/ou Stories) na fila do Severino Cliper (`severino_cliper_posts`)
     * nos horários de pico (12:00, 18:30, 21:00) e ativa o Piloto Automático.
     */
    public function scheduleCuratedInstagram(
        array $reelLiveItemIds,
        array $storyLiveItemIds = [],
        ?int $liveId = null,
        array $customCaptions = []
    ): array {
        if (!Schema::hasTable('severino_cliper_posts')) {
            return ['success' => false, 'message' => 'Tabela severino_cliper_posts não encontrada.'];
        }

        $reelIds = array_values(array_unique(array_filter(array_map('intval', $reelLiveItemIds))));
        $storyIds = array_values(array_unique(array_filter(array_map('intval', $storyLiveItemIds))));

        if (empty($reelIds) && empty($storyIds)) {
            return ['success' => false, 'message' => 'Selecione ao menos 1 corte para agendar.'];
        }

        $allIds = array_values(array_unique(array_merge($reelIds, $storyIds)));
        $rows = DB::table('live_items as li')
            ->join('items as i', 'i.id', '=', 'li.item_id')
            ->whereIn('li.id', $allIds)
            ->select([
                'li.id as live_item_id',
                'li.live_id',
                'li.codigo_live',
                'li.transcription_snippet',
                'i.id as item_id',
                'i.nome_do_produto',
                'i.marca',
                'i.tamanho',
                'i.estado',
                'i.preco',
            ])
            ->get()
            ->keyBy('live_item_id');

        $peakSlotsReels = $this->computeUpcomingPeakSlots(count($reelIds), ['12:00', '18:30', '21:00']);
        $peakSlotsStories = $this->computeUpcomingPeakSlots(count($storyIds), ['11:30', '17:30', '20:30']);

        $scheduledReels = 0;
        $scheduledStories = 0;
        $skipped = 0;

        foreach ($reelIds as $idx => $liId) {
            $row = $rows->get($liId);
            if (!$row) {
                $skipped++;
                continue;
            }

            $already = DB::table('severino_cliper_posts')
                ->where('live_item_id', $liId)
                ->where('channel', 'instagram_reels')
                ->whereIn('status', ['queued', 'publishing', 'published'])
                ->exists();

            if ($already) {
                $skipped++;
                continue;
            }

            $candData = [
                'live_item_id' => $liId,
                'item_id'      => (int) $row->item_id,
                'codigo_live'  => $row->codigo_live ?: $row->item_id,
                'nome'         => (string) $row->nome_do_produto,
                'marca'        => (string) ($row->marca ?? ''),
                'tamanho'      => (string) ($row->tamanho ?? ''),
                'estado'       => (string) ($row->estado ?? ''),
                'preco'        => (float) ($row->preco ?? 0),
                'hook'         => '',
            ];
            $candData['hook'] = $this->buildFallbackHook($candData);

            $caption = trim((string) ($customCaptions[$liId] ?? '')) ?: $this->buildReelsCaption($candData);
            $title = mb_substr(trim($candData['nome']) . ($candData['tamanho'] ? " Tam {$candData['tamanho']}" : ''), 0, 140);

            DB::table('severino_cliper_posts')->insert([
                'live_item_id'   => $liId,
                'channel'        => 'instagram_reels',
                'scheduled_at'   => $peakSlotsReels[$idx],
                'published_at'   => null,
                'status'         => 'queued',
                'title'          => $title,
                'caption'        => $caption,
                'hashtags'       => '#minhamania #brechoonline #garimpo #achadinhos #modasustentavel',
                'call_to_action' => 'Comente QUERO ou o seu tamanho para receber o link no Direct!',
                'metadata'       => json_encode([
                    'curated_top3' => true,
                    'live_id'      => (int) $row->live_id,
                    'item_id'      => (int) $row->item_id,
                ], JSON_UNESCAPED_UNICODE),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
            $scheduledReels++;
        }

        foreach ($storyIds as $idx => $liId) {
            $row = $rows->get($liId);
            if (!$row) {
                $skipped++;
                continue;
            }

            $already = DB::table('severino_cliper_posts')
                ->where('live_item_id', $liId)
                ->where('channel', 'instagram_stories')
                ->whereIn('status', ['queued', 'publishing', 'published'])
                ->exists();

            if ($already) {
                $skipped++;
                continue;
            }

            $precoFmt = number_format((float) ($row->preco ?? 0), 2, ',', '.');
            $title = mb_substr(trim((string) $row->nome_do_produto) . ($row->tamanho ? " Tam {$row->tamanho}" : ''), 0, 140);
            $caption = "✨ {$row->nome_do_produto} • Tam {$row->tamanho} • R$ {$precoFmt} — Disponível em minhamania.net!";

            DB::table('severino_cliper_posts')->insert([
                'live_item_id'   => $liId,
                'channel'        => 'instagram_stories',
                'scheduled_at'   => $peakSlotsStories[$idx],
                'published_at'   => null,
                'status'         => 'queued',
                'title'          => $title,
                'caption'        => $caption,
                'hashtags'       => '#minhamania #brechoonline',
                'call_to_action' => 'Disponível em minhamania.net',
                'metadata'       => json_encode([
                    'curated_top3'        => true,
                    'story_stamp_enabled' => true,
                    'story_stamp_style'   => 'fullscreen',
                    'live_id'             => (int) $row->live_id,
                    'item_id'             => (int) $row->item_id,
                ], JSON_UNESCAPED_UNICODE),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
            $scheduledStories++;
        }

        // Garante que o piloto automático do Severino Cliper vai publicar os slots agendados
        if (($scheduledReels + $scheduledStories) > 0 && Schema::hasTable('severino_cliper_settings')) {
            $this->upsertCliperSetting('autopilot_enabled', '1');
            $this->upsertCliperSetting('campaign_status', 'running');
            if ($liveId) {
                $this->upsertCliperSetting('campaign_live_id', (string) $liveId);
            }
        }

        return [
            'success'           => ($scheduledReels + $scheduledStories) > 0,
            'scheduled_reels'   => $scheduledReels,
            'scheduled_stories' => $scheduledStories,
            'skipped'           => $skipped,
            'first_reel_at'     => isset($peakSlotsReels[0]) ? $peakSlotsReels[0]->format('d/m H:i') : null,
            'message'           => ($scheduledReels + $scheduledStories) > 0
                ? "Agendados com sucesso no Severino Cliper: {$scheduledReels} Reels + {$scheduledStories} Stories nos horários de pico!"
                : 'Todos os cortes selecionados já estavam na fila ou já foram publicados no Instagram.',
        ];
    }

    /**
     * Lista as últimas lives da Matriz que possuem sobras em vídeo elegíveis para avaliação.
     */
    public function getRecentLivesWithCuts(int $limit = 12): array
    {
        if (!Schema::hasTable('lives') || !Schema::hasTable('live_items')) {
            return [];
        }

        $lives = DB::table('lives')
            ->where(function ($q) {
                $q->whereNull('brecho_id')->orWhere('brecho_id', 1);
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'data', 'created_at']);

        $result = [];
        foreach ($lives as $lv) {
            $cnt = $this->baseEligibleLiveItemsQuery((int) $lv->id)->count();
            if ($cnt > 0) {
                $result[] = [
                    'id'       => (int) $lv->id,
                    'titulo'   => "Live #{$lv->id}",
                    'date_fmt' => !empty($lv->data)
                        ? Carbon::parse($lv->data)->format('d/m')
                        : (!empty($lv->created_at) ? Carbon::parse($lv->created_at)->format('d/m') : ''),
                    'eligible_cuts' => $cnt,
                ];
                if (count($result) >= $limit) {
                    break;
                }
            }
        }

        return $result;
    }

    protected function resolveDefaultLiveIdWithCuts(): ?int
    {
        $lives = $this->getRecentLivesWithCuts(3);
        foreach ($lives as $lv) {
            if ($lv['eligible_cuts'] >= 3) {
                return $lv['id'];
            }
        }
        return $lives[0]['id'] ?? null;
    }

    protected function baseEligibleLiveItemsQuery(?int $liveId)
    {
        $eligibleItemIdsSub = LojaController::applyEligibleScope(Item::query())->select('items.id');

        $alreadyReelsSub = Schema::hasTable('severino_cliper_posts')
            ? DB::table('severino_cliper_posts')
                ->where('channel', 'instagram_reels')
                ->whereIn('status', ['queued', 'publishing', 'published'])
                ->select('live_item_id')
            : null;

        $q = DB::table('live_items as li')
            ->join('items as i', 'i.id', '=', 'li.item_id')
            ->join('lives as l', 'l.id', '=', 'li.live_id')
            ->whereIn('i.id', $eligibleItemIdsSub)
            ->where(function ($sub) {
                $sub->whereNull('l.brecho_id')->orWhere('l.brecho_id', 1);
            })
            ->whereNull('li.user_id')
            ->where(function ($sub) {
                $sub->whereNull('li.buyer_name')
                    ->orWhere('li.buyer_name', '')
                    ->orWhere('li.buyer_name', '0');
            })
            ->where(function ($sub) {
                $sub->whereNotNull('li.video_cut_path')
                    ->orWhereNotNull('li.video_cut_url');
            })
            ->where(function ($sub) {
                $sub->whereNull('li.audit_status')
                    ->orWhereNotIn('li.audit_status', ['mismatch', 'rejected']);
            });

        if ($liveId) {
            $q->where('li.live_id', $liveId);
        } else {
            $recentLiveIds = DB::table('lives')
                ->where(function ($sub) {
                    $sub->whereNull('brecho_id')->orWhere('brecho_id', 1);
                })
                ->orderByDesc('id')
                ->limit(6)
                ->pluck('id')
                ->all();
            if (!empty($recentLiveIds)) {
                $q->whereIn('li.live_id', $recentLiveIds);
            }
        }

        if ($alreadyReelsSub) {
            $q->whereNotIn('li.id', $alreadyReelsSub);
        }

        return $q;
    }

    protected function fetchEligibleCutCandidates(?int $liveId)
    {
        $rows = $this->baseEligibleLiveItemsQuery($liveId)
            ->select([
                'li.id as live_item_id',
                'li.live_id',
                'li.codigo_live',
                'li.video_cut_path',
                'li.video_cut_url',
                'li.video_cut_duration',
                'li.audit_status',
                'li.audit_score',
                'li.transcription_snippet',
                'i.id as item_id',
                'i.nome_do_produto',
                'i.marca',
                'i.tamanho',
                'i.cor',
                'i.estado',
                'i.preco',
                'i.image',
            ])
            ->orderByDesc('li.live_id')
            ->orderByDesc('li.id')
            ->limit(120)
            ->get();

        // Carrega thumbnails e URLs de vídeo em lote (sem N+1)
        $itemIds = $rows->pluck('item_id')->unique()->all();
        $mediasByItem = DB::table('item_media')
            ->whereIn('item_id', $itemIds)
            ->orderByDesc('is_cover')
            ->orderBy('position')
            ->get(['item_id', 'media_type', 'url', 'thumbnail_url'])
            ->groupBy('item_id');

        return $rows->map(function ($r) use ($mediasByItem) {
            $medias = $mediasByItem->get($r->item_id, collect());
            $vidMedia = $medias->first(fn($m) => $m->media_type === 'video' && !empty($m->thumbnail_url));
            $imgMedia = $medias->first(fn($m) => $m->media_type === 'image' && !empty($m->url));

            $thumbRaw = $vidMedia->thumbnail_url ?? ($imgMedia->url ?? ($r->image ?? ''));
            $videoRaw = $r->video_cut_url ?: ($vidMedia->url ?? ($r->video_cut_path ?? ''));

            $r->resolved_thumb_url = $this->toPublicUrl($thumbRaw);
            $r->resolved_thumb_path = $this->toLocalStoragePath($thumbRaw);
            $r->resolved_video_url = $this->toPublicUrl($videoRaw);

            return $r;
        })->filter(fn($r) => !empty($r->resolved_video_url))->values();
    }

    protected function scoreCandidateObjective(object $row, array $topSellingBrands, ?int $primaryLiveId): array
    {
        $score = 0;
        $reasons = [];

        // 1. Duração ideal para Reels (8s–28s = 22 pts)
        $dur = (float) ($row->video_cut_duration ?? 0);
        if ($dur >= 8 && $dur <= 28) {
            $score += 22;
            $reasons[] = sprintf('Duração ideal de Reels (%ds)', (int) round($dur));
        } elseif (($dur >= 5 && $dur < 8) || ($dur > 28 && $dur <= 42)) {
            $score += 14;
            $reasons[] = sprintf('Boa duração (%ds)', (int) round($dur));
        } elseif ($dur > 42 && $dur <= 65) {
            $score += 6;
        } else {
            $score += 8; // Quando duração não foi gravada, dá nota neutra
        }

        // 2. Marca desejada / campeã de vendas no histórico (até 20 pts)
        $marcaRaw = trim((string) ($row->marca ?? ''));
        $marcaUp = mb_strtoupper($marcaRaw, 'UTF-8');
        $genericBrands = ['', 'OUTRAS', 'OUTROS', 'SEM MARCA', 'N/A', '-', 'DIVERSAS'];

        if (!in_array($marcaUp, $genericBrands, true)) {
            $isPremium = in_array($marcaUp, self::PREMIUM_BRANDS, true) || in_array($marcaUp, $topSellingBrands, true);
            if ($isPremium) {
                $score += 20;
                $reasons[] = "Marca campeã ({$marcaRaw})";
            } else {
                $score += 10;
                $reasons[] = "Marca identificada ({$marcaRaw})";
            }
        }

        // 3. Tamanho de alto giro (até 14 pts)
        $tam = strtoupper(trim((string) ($row->tamanho ?? '')));
        if (in_array($tam, self::HIGH_DEMAND_SIZES, true)) {
            $score += 14;
            $reasons[] = "Tamanho de alto giro (Tam {$tam})";
        } elseif ($tam !== '' && !in_array($tam, ['U', 'UNICO', 'ÚNICO', 'N/A', '-'], true)) {
            $score += 8;
        } else {
            $score += 4;
        }

        // 4. Faixa de preço "efeito achado" (até 12 pts)
        $preco = (float) ($row->preco ?? 0);
        if ($preco >= 29 && $preco <= 139) {
            $score += 12;
            $reasons[] = 'Preço atrativo (R$ ' . number_format($preco, 2, ',', '.') . ')';
        } elseif (($preco >= 15 && $preco < 29) || ($preco > 139 && $preco <= 249)) {
            $score += 8;
        } else {
            $score += 4;
        }

        // 5. Qualidade técnica / estado / recência (até 12 pts)
        $auditStatus = strtolower((string) ($row->audit_status ?? ''));
        if (in_array($auditStatus, ['ok', 'approved', 'match', 'verified'], true)) {
            $score += 5;
        }
        $estado = mb_strtolower(trim((string) ($row->estado ?? '')), 'UTF-8');
        if (str_contains($estado, 'novo') || str_contains($estado, 'etiqueta')) {
            $score += 4;
            $reasons[] = 'Estado ' . ucfirst($estado);
        }
        if ($primaryLiveId && (int) $row->live_id === $primaryLiveId) {
            $score += 3;
        }

        return [
            'live_item_id'          => (int) $row->live_item_id,
            'live_id'               => (int) $row->live_id,
            'item_id'               => (int) $row->item_id,
            'codigo_live'           => (string) ($row->codigo_live ?: $row->item_id),
            'nome'                  => trim((string) ($row->nome_do_produto ?: 'Peça exclusiva')),
            'marca'                 => $marcaRaw,
            'tamanho'               => $tam,
            'cor'                   => trim((string) ($row->cor ?? '')),
            'estado'                => trim((string) ($row->estado ?? '')),
            'preco'                 => $preco,
            'preco_fmt'             => number_format($preco, 2, ',', '.'),
            'duration'              => (int) round($dur),
            'transcription_snippet' => mb_substr(trim((string) ($row->transcription_snippet ?? '')), 0, 180),
            'thumb_url'             => $row->resolved_thumb_url,
            'thumb_path'            => $row->resolved_thumb_path,
            'video_url'             => $row->resolved_video_url,
            'store_url'             => rtrim((string) config('app.url', 'https://minhamania.net'), '/') . '/loja/produtos/' . $row->item_id,
            'objective_score'       => min(80, $score),
            'reasons'               => $reasons,
        ];
    }

    /**
     * Camada 2: Chama Gemini Flash em um único batch leve com as miniaturas dos finalistas para avaliar
     * enquadramento, visibilidade da peça e gerar um gancho forte de Reels.
     */
    protected function evaluateFinalistsWithGemini(array $finalists): array
    {
        $apiKey = trim((string) (config('services.gemini.paid_api_key') ?: config('services.gemini.api_key')));
        if ($apiKey === '') {
            return [];
        }

        try {
            $parts = [];
            $catalogLines = [];

            foreach ($finalists as $idx => $f) {
                $num = $idx + 1;
                $catalogLines[] = sprintf(
                    '[%d] live_item_id=%d | Nome: %s | Marca: %s | Tam: %s | Preço: R$ %s | Duração: %ds | Fala: %s',
                    $num,
                    $f['live_item_id'],
                    $f['nome'],
                    $f['marca'] ?: 'Sem marca',
                    $f['tamanho'] ?: '-',
                    $f['preco_fmt'],
                    $f['duration'],
                    $f['transcription_snippet'] ?: '-'
                );

                if (!empty($f['thumb_path']) && is_file($f['thumb_path']) && filesize($f['thumb_path']) <= 2_500_000) {
                    $mime = mime_content_type($f['thumb_path']) ?: 'image/jpeg';
                    if (str_starts_with($mime, 'image/')) {
                        $parts[] = ['text' => "Miniatura do item [{$num}] (live_item_id={$f['live_item_id']}):"];
                        $parts[] = [
                            'inline_data' => [
                                'mime_type' => $mime,
                                'data'      => base64_encode((string) file_get_contents($f['thumb_path'])),
                            ],
                        ];
                    }
                }
            }

            $prompt = "Você é curador de Instagram Reels de um brechó feminino de alta conversão (Minha Mania).\n"
                . "Avalie os itens abaixo (e suas miniaturas) pensando no potencial de PARAR O SCROLL no Reels e gerar comentários de 'QUERO' / tamanho.\n"
                . "Dê uma nota `visual_score` de 0 a 20 para cada `live_item_id` considerando:\n"
                . "- Peça bem visível, iluminada, enquadrada e com apelo fashion (não borrada ou cortada);\n"
                . "- Potencial de desejo imediato (marca, cor, caimento, preço de achado).\n"
                . "Também crie um `hook` curtíssimo em português (máx 70 caracteres, sem aspas) para abrir a legenda do Reels e uma `reason` de até 90 caracteres.\n\n"
                . "Candidatos:\n" . implode("\n", $catalogLines) . "\n\n"
                . "Retorne APENAS JSON válido no formato:\n"
                . '{"evaluations":[{"live_item_id":123,"visual_score":18,"hook":"...","reason":"..."}]}';

            array_unshift($parts, ['text' => $prompt]);

            $resp = null;
            foreach (['gemini-2.5-flash', 'gemini-2.0-flash'] as $modelName) {
                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$modelName}:generateContent?key={$apiKey}";
                $resp = Http::timeout(25)->post($endpoint, [
                    'contents' => [['parts' => $parts]],
                    'generationConfig' => [
                        'temperature'      => 0.3,
                        'responseMimeType' => 'application/json',
                    ],
                ]);
                if ($resp->successful()) {
                    break;
                }
                Log::info("InstagramReelCuratorService Gemini ({$modelName}) retornou HTTP " . $resp->status() . ', tentando fallback.');
            }

            if (!$resp || !$resp->successful()) {
                return [];
            }

            $text = (string) ($resp->json('candidates.0.content.parts.0.text') ?? '');
            $decoded = json_decode($text, true);
            $evals = $decoded['evaluations'] ?? (is_array($decoded) && isset($decoded[0]['live_item_id']) ? $decoded : []);

            $map = [];
            foreach ($evals as $ev) {
                if (!empty($ev['live_item_id'])) {
                    $map[(int) $ev['live_item_id']] = $ev;
                }
            }

            return $map;
        } catch (\Throwable $e) {
            Log::info('InstagramReelCuratorService Gemini exceção (fallback objetivo): ' . $e->getMessage());
            return [];
        }
    }

    protected function getTopSellingBrands(): array
    {
        return Cache::remember('curator_top_brands_180d_v1', now()->addHours(6), function () {
            try {
                return DB::table('items_pedido as ip')
                    ->join('pedidos as p', 'p.id', '=', 'ip.pedido_id')
                    ->join('items as i', 'i.id', '=', 'ip.item_id')
                    ->where(function ($q) {
                        $q->whereNull('p.brecho_id')->orWhere('p.brecho_id', 1);
                    })
                    ->where('p.status_pedido', '!=', 'cancelado')
                    ->where('p.created_at', '>=', now()->subDays(180))
                    ->whereNotNull('i.marca')
                    ->where('i.marca', '!=', '')
                    ->whereRaw("UPPER(TRIM(i.marca)) NOT IN ('OUTRAS', 'OUTROS', 'SEM MARCA', 'N/A', '-')")
                    ->selectRaw('UPPER(TRIM(i.marca)) as marca, COUNT(*) as total')
                    ->groupBy('marca')
                    ->orderByDesc('total')
                    ->limit(25)
                    ->pluck('marca')
                    ->all();
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    protected function pickDiverseSlice(array $items, int $limit, int $maxPerBrand = 1): array
    {
        $selected = [];
        $brandCounts = [];
        $overflow = [];

        foreach ($items as $item) {
            $brandKey = mb_strtoupper(trim((string) ($item['marca'] ?? '')), 'UTF-8');
            if ($brandKey === '' || in_array($brandKey, ['OUTRAS', 'OUTROS', 'SEM MARCA'], true)) {
                $brandKey = '__NONE_' . $item['live_item_id'];
            }

            if (($brandCounts[$brandKey] ?? 0) < $maxPerBrand) {
                $selected[] = $item;
                $brandCounts[$brandKey] = ($brandCounts[$brandKey] ?? 0) + 1;
                if (count($selected) >= $limit) {
                    return $selected;
                }
            } else {
                $overflow[] = $item;
            }
        }

        foreach ($overflow as $item) {
            $selected[] = $item;
            if (count($selected) >= $limit) {
                break;
            }
        }

        return $selected;
    }

    protected function buildFallbackHook(array $cand): string
    {
        $marca = $cand['marca'] && !in_array(mb_strtoupper($cand['marca']), ['OUTRAS', 'OUTROS', 'SEM MARCA'], true)
            ? $cand['marca']
            : '';
        $tam = $cand['tamanho'] ? "Tam {$cand['tamanho']}" : '';
        $preco = 'R$ ' . number_format((float) ($cand['preco'] ?? 0), 2, ',', '.');

        if ($marca !== '') {
            return trim("Olha esse garimpo {$marca} {$tam} por {$preco}!");
        }
        return trim("Achado exclusivo {$tam} por apenas {$preco}!");
    }

    protected function buildReelsCaption(array $cand): string
    {
        $hook = $cand['hook'] ?: $this->buildFallbackHook($cand);
        $marcaPart = !empty($cand['marca']) && !in_array(mb_strtoupper($cand['marca']), ['OUTRAS', 'OUTROS', 'SEM MARCA'], true)
            ? " • {$cand['marca']}"
            : '';
        $tamPart = !empty($cand['tamanho']) ? " • Tam {$cand['tamanho']}" : '';
        $precoFmt = number_format((float) ($cand['preco'] ?? 0), 2, ',', '.');
        $codigo = $cand['codigo_live'] ?? $cand['item_id'];

        return "✨ {$hook}\n\n"
            . "👗 Peça #{$codigo}: {$cand['nome']}{$marcaPart}{$tamPart} — R$ {$precoFmt}\n\n"
            . "💬 Comenta QUERO ou o seu tamanho (P, M, G, GG, 36, 38...) que eu te mando o link direto no Direct!\n"
            . "🛍️ Peça única • Quem já está com sacolinha aberta aproveita o mesmo frete!\n\n"
            . "#minhamania #brechoonline #garimpo #achadinhos #modasustentavel";
    }

    protected function computeUpcomingPeakSlots(int $count, array $times): array
    {
        if ($count <= 0) {
            return [];
        }

        $slots = [];
        $now = Carbon::now('America/Sao_Paulo');
        $dayOffset = 0;

        while (count($slots) < $count && $dayOffset < 14) {
            $day = $now->copy()->addDays($dayOffset);
            foreach ($times as $t) {
                [$h, $m] = array_map('intval', explode(':', $t));
                $candidate = $day->copy()->setTime($h, $m, 0);
                if ($candidate->gt($now->copy()->addMinutes(5))) {
                    $slots[] = $candidate;
                    if (count($slots) >= $count) {
                        break;
                    }
                }
            }
            $dayOffset++;
        }

        return $slots;
    }

    protected function upsertCliperSetting(string $key, string $value): void
    {
        $exists = DB::table('severino_cliper_settings')->where('key', $key)->exists();
        if ($exists) {
            DB::table('severino_cliper_settings')->where('key', $key)->update([
                'value'      => $value,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('severino_cliper_settings')->insert([
                'key'        => $key,
                'value'      => $value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function toPublicUrl(?string $raw): ?string
    {
        $val = trim((string) $raw);
        if ($val === '') {
            return null;
        }
        if (str_starts_with($val, 'http://') || str_starts_with($val, 'https://')) {
            return $val;
        }
        $clean = ltrim($val, '/');
        if (str_starts_with($clean, 'storage/')) {
            return asset($clean);
        }
        if (str_starts_with($clean, 'public/')) {
            return asset('storage/' . substr($clean, 7));
        }
        return asset('storage/' . $clean);
    }

    protected function toLocalStoragePath(?string $raw): ?string
    {
        $val = trim((string) $raw);
        if ($val === '') {
            return null;
        }
        if (str_starts_with($val, 'http://') || str_starts_with($val, 'https://')) {
            $path = (string) parse_url($val, PHP_URL_PATH);
            $val = ltrim($path, '/');
        }
        $clean = ltrim($val, '/');
        if (str_starts_with($clean, 'storage/')) {
            $candidate = storage_path('app/public/' . substr($clean, 8));
            return is_file($candidate) ? $candidate : null;
        }
        if (str_starts_with($clean, 'public/')) {
            $candidate = storage_path('app/' . $clean);
            return is_file($candidate) ? $candidate : null;
        }
        $candidate = storage_path('app/public/' . $clean);
        return is_file($candidate) ? $candidate : null;
    }
}
