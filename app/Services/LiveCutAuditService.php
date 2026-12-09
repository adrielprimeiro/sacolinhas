<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemMedia;
use App\Models\Live;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class LiveCutAuditService
{
    /**
     * Modelos Gemini multimodais ativos (em ordem de custo-benefício / cota disponível).
     */
    protected array $visionModels = [
        'gemini-3.5-flash-lite',
        'gemini-3.1-flash-lite',
        'gemini-3.5-flash',
        'gemini-3.8-flash',
        'gemini-2.5-flash',
    ];

    protected array $disabledModels = [];
    public ?string $lastVisionError = null;
    public ?string $lastVisionModel = null;

    /**
     * Grupos semânticos de categorias de vestuário para detectar troca de peça no áudio.
     */
    protected array $categoryGroups = [
        'vestido' => ['vestido', 'chemise', 'tubinho'],
        'calca'   => ['calca', 'jeans', 'pantalona', 'pantacourt', 'legging', 'jogger', 'flare', 'wide leg', 'mom jeans'],
        'blusa'   => ['blusa', 'camisa', 'camiseta', 't-shirt', 'tshirt', 'regata', 'cropped', 'top', 'body', 'trico', 'tricot', 'sueter', 'bata', 'polo'],
        'saia'    => ['saia', 'minissaia'],
        'short'   => ['short', 'shorts', 'bermuda'],
        'casaco'  => ['casaco', 'jaqueta', 'blazer', 'cardigan', 'cardiga', 'moletom', 'colete', 'sobretudo', 'parka', 'trench'],
        'macacao' => ['macacao', 'macaquinho', 'jardineira'],
        'calcado' => ['melissa', 'tenis', 'sandalia', 'bota', 'sapato', 'chinelo', 'rasteira', 'rasteirinha', 'scarpin', 'tamanco', 'mocassim', 'sapatilha', 'coturno', 'mule', 'papete', 'plataforma', 'salto'],
        'bolsa'   => ['bolsa', 'mochila', 'carteira', 'pochete', 'clutch', 'necessaire'],
        'praia'   => ['biquini', 'maio', 'saida de praia'],
        'conjunto'=> ['conjunto', 'conjuntinho'],
    ];

    /**
     * Audita um único item da live (regras determinísticas + opcionalmente Visão IA / Texto IA).
     * $batchContext opcional pode conter ['duplicate_count' => int, 'duplicate_time_label' => string, 'out_of_order_msg' => string]
     */
    public function auditLiveItem(object $row, ?Live $live = null, bool $useVision = false, array $batchContext = []): array
    {
        $expectedCode = $this->extractNumericCode($row->codigo_live ?? $row->item_codigo ?? '');
        $itemName = trim((string) ($row->item_nome ?? $row->nome_do_produto ?? ''));
        $itemDesc = trim((string) ($row->item_descricao ?? $row->descricao ?? ''));
        $itemBrand = trim((string) ($row->item_marca ?? $row->marca ?? ''));
        $itemColor = trim((string) ($row->item_cor ?? $row->cor ?? ''));
        $itemSize = trim((string) ($row->item_tamanho ?? $row->tamanho ?? ''));
        $itemPrice = (float) ($row->item_price ?? $row->preco ?? 0);

        $snippet = trim((string) ($row->transcription_snippet ?? ''));
        if ($snippet === '' && $live && !empty($live->transcription_raw) && $row->cut_start_sec !== null && $row->cut_end_sec !== null) {
            $snippet = $this->extractSnippetFromRaw($live->transcription_raw, (float) $row->cut_start_sec, (float) $row->cut_end_sec);
        }

        // 0) Checagem estrutural de corte duplicado (ex.: 68 itens com o mesmo trecho de despedida da live!)
        $duplicateCount = (int) ($batchContext['duplicate_count'] ?? 1);
        if ($duplicateCount >= 2) {
            $timeLabel = $batchContext['duplicate_time_label'] ?? gmdate('H:i:s', max(0, (int) round((float) ($row->cut_start_sec ?? 0))));
            return [
                'status'        => 'mismatch',
                'score'         => 0,
                'reason'        => "Corte duplicado! Mesmo trecho ({$timeLabel}) repetido em {$duplicateCount} itens diferentes.",
                'detected_code' => null,
                'method'        => 'rules',
            ];
        }

        // 1) Checagem determinística rápida (código falado inclusive soletrado "1, 1, 6", preço, tipo de peça, marca, tamanho)
        $ruleResult = $this->runDeterministicAudit([
            'expected_code' => $expectedCode,
            'name'          => $itemName,
            'description'   => $itemDesc,
            'brand'         => $itemBrand,
            'color'         => $itemColor,
            'size'          => $itemSize,
            'price'         => $itemPrice,
            'snippet'       => $snippet,
            'has_cut'       => !empty($row->video_cut_path) || !empty($row->video_cut_url) || ($row->cut_start_sec !== null && $row->cut_end_sec !== null),
        ]);

        // Se o horário saltou muito fora de ordem em relação aos códigos vizinhos e o código não foi confirmado
        if (!empty($batchContext['out_of_order_msg']) && $ruleResult['status'] !== 'ok') {
            $ruleResult['status'] = 'mismatch';
            $ruleResult['score'] = min($ruleResult['score'], 20);
            $ruleResult['reason'] = $batchContext['out_of_order_msg'] . ' • ' . $ruleResult['reason'];
        }

        // 2) Se solicitado modo IA (Visão na thumbnail + transcrição), executa análise multimodal com Gemini
        if ($useVision) {
            $thumbAbsolutePath = $this->resolveThumbnailAbsolutePath($row);
            $aiResult = $this->runGeminiAudit([
                'expected_code' => $expectedCode,
                'name'          => $itemName,
                'description'   => $itemDesc,
                'brand'         => $itemBrand,
                'color'         => $itemColor,
                'size'          => $itemSize,
                'price'         => $itemPrice,
                'snippet'       => $snippet,
                'thumb_path'    => $thumbAbsolutePath,
            ]);

            if ($aiResult !== null) {
                // Combina sinal forte de código falado errado com o julgamento visual do Gemini
                $finalStatus = $aiResult['status'];
                $finalScore = $aiResult['score'];
                $reasons = [];

                if (!empty($aiResult['reason'])) {
                    $reasons[] = $aiResult['reason'];
                }
                if (!empty($aiResult['visual_description'])) {
                    $reasons[] = 'Imagem: ' . $aiResult['visual_description'];
                }

                // Se a regra determinística detectou código explicitamente trocado e a IA não percebeu, rebaixa
                if ($ruleResult['status'] === 'mismatch' && !empty($ruleResult['detected_code']) && $finalStatus === 'ok') {
                    $finalStatus = 'warning';
                    $finalScore = min($finalScore, 55);
                    $reasons[] = $ruleResult['reason'];
                }

                $finalRes = [
                    'status'        => $finalStatus,
                    'score'         => max(0, min(100, (int) $finalScore)),
                    'reason'        => implode(' | ', array_filter($reasons)),
                    'detected_code' => $aiResult['detected_code'] ?: $ruleResult['detected_code'],
                    'method'        => $thumbAbsolutePath ? 'ai_vision' : 'ai_text',
                ];

                return $this->applyMediaIntegrityChecks($finalRes, $row, $batchContext);
            }
        }

        return $this->applyMediaIntegrityChecks($ruleResult, $row, $batchContext);
    }

    /**
     * Verifica se o item possui capa real elegível na Loja Online (items.image ou item_media).
     */
    public function hasStoreCover(object $row, array $batchContext = []): bool
    {
        if (!empty($batchContext['pending_cover_path'])) {
            return true;
        }
        if (array_key_exists('has_store_cover', $batchContext)) {
            return (bool) $batchContext['has_store_cover'];
        }
        if (!empty($row->item_image)) {
            return true;
        }
        if (!empty($row->item_id) && Schema::hasTable('item_media')) {
            return DB::table('item_media')
                ->where('item_id', $row->item_id)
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
                ->exists();
        }
        return false;
    }

    /**
     * Verifica se as miniaturas candidatas pertencem a outro trecho da live (ex: após re-minutagem).
     */
    public function hasStaleThumbnails(object $row): bool
    {
        if ($row->cut_start_sec === null || $row->cut_end_sec === null || empty($row->thumbnail_candidates)) {
            return false;
        }
        $cands = is_string($row->thumbnail_candidates)
            ? json_decode($row->thumbnail_candidates, true)
            : $row->thumbnail_candidates;
        if (!is_array($cands) || empty($cands)) {
            return false;
        }
        $start = (float) $row->cut_start_sec;
        $end = (float) $row->cut_end_sec;
        foreach ($cands as $c) {
            if (is_array($c) && isset($c['timestamp']) && is_numeric($c['timestamp'])) {
                $ts = (float) $c['timestamp'];
                if ($ts < ($start - 45.0) || $ts > ($end + 45.0)) {
                    return true;
                }
                return false;
            }
        }
        return false;
    }

    /**
     * Garante que a auditoria SEMPRE avise quando o corte estiver pendente de re-fatiar (Passo 4),
     * sem capa vinculada (fora da Loja) ou com miniaturas antigas de outro horário.
     */
    protected function applyMediaIntegrityChecks(array $result, object $row, array $batchContext = []): array
    {
        $hasCutTimes = ($row->cut_start_sec !== null && $row->cut_end_sec !== null);
        if (!$hasCutTimes) {
            return $result;
        }

        $cutStatus = (string) ($row->video_cut_status ?? '');
        $warnings = [];

        if ($cutStatus === 'pending') {
            $warnings[] = 'Minutagem alterada — vídeo e capa antigos ainda precisam ser re-fatiados no Passo 4 (Fatiar Pendentes)';
        }

        if (!in_array($cutStatus, ['sold_cleaned', 'reused', 'replaced'], true) && !$this->hasStoreCover($row, $batchContext)) {
            $warnings[] = 'Sem capa vinculada ao produto (fora da Loja Online) — rode o Passo 4 ou clique em Gerar Capas Faltantes';
        } elseif (!in_array($cutStatus, ['pending', 'sold_cleaned', 'reused', 'replaced'], true) && $this->hasStaleThumbnails($row)) {
            $warnings[] = 'Miniaturas antigas de outro trecho da live — gere novas Miniaturas IA ou re-fatie no Passo 4';
        }

        if (empty($warnings)) {
            return $result;
        }

        if (($result['status'] ?? '') === 'ok') {
            $result['status'] = 'warning';
            $result['score'] = min((int) ($result['score'] ?? 55), 55);
        }

        $prefix = implode(' • ', $warnings);
        $existing = trim((string) ($result['reason'] ?? ''));
        $result['reason'] = $existing !== '' ? ($prefix . ' • ' . $existing) : $prefix;

        return $result;
    }

    /**
     * Salva o resultado da auditoria em live_items (sem sobrescrever itens aprovados manualmente se preserveApproved=true).
     */
    public function persistAuditResult(int $liveItemId, array $result): void
    {
        if (!Schema::hasColumn('live_items', 'audit_status')) {
            return;
        }

        DB::table('live_items')
            ->where('id', $liveItemId)
            ->update([
                'audit_status'        => $result['status'] ?? 'warning',
                'audit_score'         => (int) ($result['score'] ?? 50),
                'audit_reason'        => mb_substr((string) ($result['reason'] ?? ''), 0, 1000),
                'audit_detected_code' => $result['detected_code'] ? mb_substr((string) $result['detected_code'], 0, 32) : null,
                'audit_method'        => $result['method'] ?? 'rules',
                'audited_at'          => now(),
                'updated_at'          => now(),
            ]);
    }

    /**
     * Calcula contexto estrutural de lote (cortes com timestamps duplicados/repetidos na mesma live).
     */
    public function buildBatchContext(Collection $rows): array
    {
        $bucketCounts = [];
        $rowBuckets = [];

        foreach ($rows as $row) {
            if ($row->cut_start_sec === null || $row->cut_end_sec === null) {
                continue;
            }
            $s = (float) $row->cut_start_sec;
            $e = (float) $row->cut_end_sec;
            // Agrupa em janelas de 5s para pegar duplicatas exatas ou quase idênticas (ex: 12126s e 12136s no fim da live)
            $key = (int) round($s / 15) . '_' . (int) round($e / 15);
            $bucketCounts[$key] = ($bucketCounts[$key] ?? 0) + 1;
            $rowBuckets[$row->id] = [
                'key'        => $key,
                'time_label' => gmdate('H:i:s', max(0, (int) round($s))),
            ];
        }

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

        $contextById = [];
        foreach ($rows as $row) {
            $dupCount = 1;
            $timeLabel = null;
            if (isset($rowBuckets[$row->id])) {
                $bKey = $rowBuckets[$row->id]['key'];
                $dupCount = (int) ($bucketCounts[$bKey] ?? 1);
                $timeLabel = $rowBuckets[$row->id]['time_label'];
            }
            $contextById[$row->id] = [
                'duplicate_count'      => $dupCount,
                'duplicate_time_label' => $timeLabel,
                'out_of_order_msg'     => null,
                'has_store_cover'      => !empty($row->item_image) || isset($itemCoverIds[$row->item_id]),
            ];
        }

        return $contextById;
    }

    /**
     * Detecta descompasso em cascata (efeito dominó — exige >= 4 falhas consecutivas para evitar falsos alarmes).
     * Prioriza o maior bloco contínuo de falhas/descompasso na live.
     */
    public function detectCascadeDrift(Collection $items): array
    {
        $ordered = $items->sortBy(function ($item) {
            $code = is_array($item) ? ($item['codigo_live'] ?? '') : ($item->codigo_live ?? '');
            $num = (int) preg_replace('/\D+/', '', (string) $code);
            return $num > 0 ? $num : 999999;
        })->values();

        $mismatchCount = 0;
        $warningCount = 0;
        $okCount = 0;
        $approvedCount = 0;
        $pendingCount = 0;

        $bestRunStartCode = null;
        $bestRunLen = 0;

        $curRunStartCode = null;
        $curRunLen = 0;

        foreach ($ordered as $item) {
            $status = is_array($item) ? ($item['audit_status'] ?? null) : ($item->audit_status ?? null);
            $code = is_array($item) ? ($item['codigo_live'] ?? '') : ($item->codigo_live ?? '');

            if (in_array($status, ['mismatch', 'rejected'], true)) {
                $mismatchCount++;
                if ($curRunLen === 0) {
                    $curRunStartCode = $code;
                }
                $curRunLen++;
                if ($curRunLen > $bestRunLen) {
                    $bestRunLen = $curRunLen;
                    $bestRunStartCode = $curRunStartCode;
                }
            } else {
                $curRunLen = 0;
                $curRunStartCode = null;
                if ($status === 'warning') {
                    $warningCount++;
                } elseif ($status === 'approved') {
                    $approvedCount++;
                } elseif ($status === 'ok') {
                    $okCount++;
                } else {
                    $pendingCount++;
                }
            }
        }

        $firstCascadeCode = ($bestRunLen >= 4) ? $bestRunStartCode : null;

        $affectedFromCascade = 0;
        if ($firstCascadeCode !== null) {
            $firstNum = (int) preg_replace('/\D+/', '', (string) $firstCascadeCode);
            $affectedFromCascade = $ordered->filter(function ($item) use ($firstNum) {
                $code = is_array($item) ? ($item['codigo_live'] ?? '') : ($item->codigo_live ?? '');
                $status = is_array($item) ? ($item['audit_status'] ?? null) : ($item->audit_status ?? null);
                $num = (int) preg_replace('/\D+/', '', (string) $code);
                return $num >= $firstNum && in_array($status, ['mismatch', 'rejected', 'warning'], true);
            })->count();
        }

        return [
            'has_cascade_drift'     => $firstCascadeCode !== null,
            'first_bad_code'        => $firstCascadeCode,
            'affected_from_cascade' => $affectedFromCascade,
            'mismatch_count'        => $mismatchCount,
            'warning_count'         => $warningCount,
            'ok_count'              => $okCount,
            'approved_count'        => $approvedCount,
            'pending_count'         => $pendingCount,
            'summary'               => $firstCascadeCode !== null
                ? "Descompasso em cascata detectado a partir do código #{$firstCascadeCode} ({$affectedFromCascade} itens afetados)."
                : ($mismatchCount > 0
                    ? "{$mismatchCount} corte(s) incompatível(is) detectado(s) para revisão."
                    : 'Nenhum descompasso em cascata detectado.'),
        ];
    }

    /**
     * Reprova um corte e remove vídeo/thumbnail de live_cuts/ do cadastro do item para não aparecer errado na loja.
     * Quando $deleteCutFiles = true (botão "Corte Errado"), exclui também os arquivos de corte (.mp4/miniaturas)
     * e limpa as colunas de vídeo/minutagem em live_items, deixando aquele item completamente sem vídeo.
     * Preserva fotos reais de estúdio se o item já tinha fotos próprias.
     */
    public function unlinkCutMediaFromItem(int $liveItemId, ?string $reason = null, bool $deleteCutFiles = false): array
    {
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->first();
        if (!$liveItem) {
            return ['success' => false, 'message' => 'Item da live não encontrado.'];
        }

        $removedMediaCount = 0;
        $clearedImage = false;
        $deletedFilesCount = 0;
        $updatedItemImageUrl = null;

        // Coleta caminhos de arquivos de corte antes de limpar o banco (para exclusão segura em disco)
        $pathsToDelete = [];
        if ($deleteCutFiles) {
            if (!empty($liveItem->video_cut_path)) {
                $pathsToDelete[] = (string) $liveItem->video_cut_path;
            }
            if (!empty($liveItem->thumbnail_candidates)) {
                $cands = is_string($liveItem->thumbnail_candidates)
                    ? json_decode($liveItem->thumbnail_candidates, true)
                    : $liveItem->thumbnail_candidates;
                if (is_array($cands)) {
                    foreach ($cands as $c) {
                        $p = is_array($c) ? ($c['path'] ?? null) : (is_string($c) ? $c : null);
                        if (!empty($p)) {
                            $pathsToDelete[] = (string) $p;
                        }
                    }
                }
            }
        }

        if (!empty($liveItem->item_id)) {
            // Coleta eventuais thumbnails de vídeo em item_media antes de apagar o vínculo
            if ($deleteCutFiles) {
                $videoMedias = ItemMedia::where('item_id', $liveItem->item_id)
                    ->where('media_type', 'video')
                    ->where(function ($q) use ($liveItem) {
                        $q->where('url', 'like', '%live_cuts/%');
                        if (!empty($liveItem->video_cut_path)) {
                            $q->orWhere('url', $liveItem->video_cut_path);
                        }
                    })
                    ->get();
                foreach ($videoMedias as $vm) {
                    if (!empty($vm->url)) {
                        $pathsToDelete[] = (string) $vm->url;
                    }
                    if (!empty($vm->thumbnail_url)) {
                        $pathsToDelete[] = (string) $vm->thumbnail_url;
                    }
                }
            }

            // Remove apenas vídeos vinculados da live (preserva fotos reais do produto!)
            $removedMediaCount = ItemMedia::where('item_id', $liveItem->item_id)
                ->where('media_type', 'video')
                ->where(function ($q) use ($liveItem) {
                    $q->where('url', 'like', '%live_cuts/%');
                    if (!empty($liveItem->video_cut_path)) {
                        $q->orWhere('url', $liveItem->video_cut_path);
                    }
                })
                ->delete();

            // Se a capa principal do item apontava para live_cuts/, limpa ou restaura a 1ª foto de estúdio real
            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj) {
                if (!empty($itemObj->image) && str_contains($itemObj->image, 'live_cuts/')) {
                    if ($deleteCutFiles) {
                        $pathsToDelete[] = (string) $itemObj->image;
                    }
                    $studioPhoto = ItemMedia::where('item_id', $itemObj->id)
                        ->where('media_type', 'image')
                        ->where('url', 'not like', '%live_cuts/%')
                        ->orderByDesc('is_cover')
                        ->orderBy('position')
                        ->orderBy('id')
                        ->first();

                    $itemObj->image = $studioPhoto ? ($studioPhoto->thumbnail_url ?: $studioPhoto->url) : null;
                    $itemObj->save();
                    $clearedImage = true;
                }

                if (!empty($itemObj->image)) {
                    $updatedItemImageUrl = str_starts_with($itemObj->image, 'http')
                        ? $itemObj->image
                        : Storage::url(ltrim(str_replace('/storage/', '', $itemObj->image), '/'));
                }
            }
        }

        $update = [
            'updated_at' => now(),
        ];

        if ($deleteCutFiles) {
            $update['video_cut_path'] = null;
            $update['video_cut_filename'] = null;
            $update['video_cut_url'] = null;
            $update['video_cut_duration'] = null;
            $update['video_cut_status'] = 'none';
            $update['video_cut_finished_at'] = null;
            $update['cut_start_sec'] = null;
            $update['cut_end_sec'] = null;
            $update['transcription_snippet'] = null;
            if (Schema::hasColumn('live_items', 'thumbnail_candidates')) {
                $update['thumbnail_candidates'] = null;
            }
            if (Schema::hasColumn('live_items', 'middle_cut_start_sec')) {
                $update['middle_cut_start_sec'] = null;
                $update['middle_cut_end_sec'] = null;
            }
        }

        if (Schema::hasColumn('live_items', 'is_reviewed')) {
            $update['is_reviewed'] = false;
        }
        if (Schema::hasColumn('live_items', 'audit_status')) {
            $update['audit_status'] = 'rejected';
            $update['audit_score'] = 0;
            $update['audit_method'] = 'human';
            $update['audited_at'] = now();
            if ($reason) {
                $update['audit_reason'] = mb_substr($reason, 0, 1000);
            }
        }
        DB::table('live_items')->where('id', $liveItemId)->update($update);

        // Exclui fisicamente do disco apenas arquivos exclusivos dentro de live_cuts/ não usados por outros registros
        if ($deleteCutFiles && !empty($pathsToDelete)) {
            $uniqueRelPaths = [];
            foreach ($pathsToDelete as $rawPath) {
                $rel = ltrim(str_replace(['\\', '/storage/'], ['/', ''], $rawPath), '/');
                if (str_starts_with($rel, 'live_cuts/') && !str_contains($rel, '..')) {
                    $uniqueRelPaths[$rel] = true;
                }
            }

            foreach (array_keys($uniqueRelPaths) as $rel) {
                $stillUsedByLiveItem = DB::table('live_items')
                    ->where('id', '!=', $liveItemId)
                    ->where(function ($q) use ($rel) {
                        $q->where('video_cut_path', $rel);
                        if (Schema::hasColumn('live_items', 'thumbnail_candidates')) {
                            $q->orWhere('thumbnail_candidates', 'like', '%' . $rel . '%');
                        }
                    })
                    ->exists();

                if ($stillUsedByLiveItem) {
                    continue;
                }

                $stillUsedByMedia = ItemMedia::where('url', $rel)
                    ->orWhere('thumbnail_url', $rel)
                    ->exists();

                if ($stillUsedByMedia) {
                    continue;
                }

                try {
                    if (Storage::disk('public')->exists($rel)) {
                        Storage::disk('public')->delete($rel);
                        $deletedFilesCount++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("[LiveCutAudit] Falha ao remover arquivo {$rel}: " . $e->getMessage());
                }
            }
        }

        Cache::forget('loja_popular_sizes_v2');
        Cache::forget('loja_quick_stats_v2');
        Cache::forget('loja_sitemap_xml_v1');

        return [
            'success'             => true,
            'removed_media_count' => $removedMediaCount,
            'cleared_image'       => $clearedImage,
            'deleted_files_count' => $deletedFilesCount,
            'cut_deleted'         => $deleteCutFiles,
            'item_image'          => $updatedItemImageUrl,
        ];
    }

    /**
     * Aprova manualmente um corte e garante que vídeo + thumbnail estejam vinculados ao item para a loja.
     */
    public function approveCutForStore(int $liveItemId): array
    {
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->first();
        if (!$liveItem) {
            return ['success' => false, 'message' => 'Item da live não encontrado.'];
        }

        $primaryThumbPath = $this->resolveThumbnailRelativePath($liveItem);

        // Garante que o vídeo e a thumbnail estejam vinculados no ItemMedia se o corte já existir
        if (!empty($liveItem->item_id) && !empty($liveItem->video_cut_path)) {
            ItemMedia::updateOrCreate(
                [
                    'item_id'    => $liveItem->item_id,
                    'media_type' => 'video',
                ],
                [
                    'url'           => $liveItem->video_cut_path,
                    'thumbnail_url' => $primaryThumbPath,
                    'position'      => 99,
                    'is_cover'      => false,
                    'alt_text'      => 'Vídeo do produto na Live',
                ]
            );

            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj && empty($itemObj->image) && $primaryThumbPath) {
                $itemObj->image = $primaryThumbPath;
                $itemObj->save();
            }
        }

        $update = [
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('live_items', 'is_reviewed')) {
            $update['is_reviewed'] = true;
        }
        if (Schema::hasColumn('live_items', 'audit_status')) {
            $update['audit_status'] = 'approved';
            $update['audit_score'] = 100;
            $update['audit_reason'] = 'Conferido e aprovado manualmente para a Loja.';
            $update['audit_method'] = 'human';
            $update['audited_at'] = now();
        }
        DB::table('live_items')->where('id', $liveItemId)->update($update);

        Cache::forget('loja_popular_sizes_v2');
        Cache::forget('loja_quick_stats_v2');
        Cache::forget('loja_sitemap_xml_v1');

        return [
            'success'         => true,
            'has_thumbnail'   => !empty($primaryThumbPath),
        ];
    }

    /**
     * Auditoria determinística de texto (código falado, preço, categoria de roupa, marca, tamanho).
     */
    protected function runDeterministicAudit(array $ctx): array
    {
        if (empty($ctx['has_cut'])) {
            return [
                'status'        => 'warning',
                'score'         => 0,
                'reason'        => 'Item ainda não possui minutagem ou corte de vídeo gerado.',
                'detected_code' => null,
                'method'        => 'rules',
            ];
        }

        $snippetRaw = (string) ($ctx['snippet'] ?? '');
        if (trim($snippetRaw) === '') {
            return [
                'status'        => 'warning',
                'score'         => 45,
                'reason'        => 'Sem trecho de transcrição neste corte — confira visualmente a thumbnail.',
                'detected_code' => null,
                'method'        => 'rules',
            ];
        }

        $normSnippet = $this->normalizeText($snippetRaw);
        $expectedCode = $ctx['expected_code'];
        $itemPrice = (float) ($ctx['price'] ?? 0);
        $itemSize = $this->normalizeText((string) ($ctx['size'] ?? ''));
        $itemBrand = $this->normalizeText((string) ($ctx['brand'] ?? ''));
        $itemFullText = $this->normalizeText(trim(($ctx['name'] ?? '') . ' ' . ($ctx['description'] ?? '')));

        $score = 50;
        $positiveReasons = [];
        $issues = [];
        $detectedWrongCode = null;
        $hardMismatch = false;

        // 1) Código explicitamente mencionado no áudio
        $spokenCodes = $this->extractSpokenCodes($normSnippet, $itemPrice, $itemSize);
        $expectedCodeFound = false;

        if ($expectedCode !== '') {
            $expectedInt = (int) $expectedCode;
            if (in_array($expectedInt, $spokenCodes['explicit'], true)
                || in_array($expectedInt, $spokenCodes['any_number'], true)
                || $this->containsSpokenNumber($normSnippet, $expectedInt)) {
                $expectedCodeFound = true;
                $score += 35;
                $positiveReasons[] = "Código #{$expectedCode} confirmado na fala";
            } elseif (!empty($spokenCodes['explicit'])) {
                // Apresentadora falou explicitamente "código X" e NÃO falou o código esperado!
                $wrong = $spokenCodes['explicit'][0];
                $detectedWrongCode = (string) $wrong;
                $hardMismatch = true;
                $score -= 45;
                $issues[] = "Código falado na live foi #{$wrong}, mas o item cadastrado é #{$expectedCode}";
            } else {
                // Nenhum código explícito detectado — verifica se aparece número muito próximo (ex: ±25, fora preço/tamanho)
                $nearOther = null;
                foreach ($spokenCodes['any_number'] as $n) {
                    if ($n !== $expectedInt && $n >= 10 && abs($n - $expectedInt) <= 30 && abs($n - $expectedInt) >= 1) {
                        if ($itemPrice > 0 && abs($n - round($itemPrice)) <= 1) {
                            continue;
                        }
                        if ($itemSize !== '' && is_numeric($itemSize) && (int) $itemSize === $n) {
                            continue;
                        }
                        $nearOther = $n;
                        break;
                    }
                }
                if ($nearOther !== null) {
                    $detectedWrongCode = (string) $nearOther;
                    $score -= 25;
                    $issues[] = "Fala cita número #{$nearOther} sem citar #{$expectedCode}";
                } else {
                    $score -= 10;
                    $issues[] = "Código #{$expectedCode} não apareceu na transcrição deste trecho";
                }
            }
        }

        // 2) Preço falado vs Preço cadastrado
        if ($itemPrice > 0) {
            $spokenPrices = $this->extractSpokenPrices($normSnippet);
            if (!empty($spokenPrices)) {
                $priceMatched = false;
                foreach ($spokenPrices as $sp) {
                    if (abs($sp - $itemPrice) <= 1.5) {
                        $priceMatched = true;
                        break;
                    }
                }
                if ($priceMatched) {
                    $score += 15;
                    $positiveReasons[] = 'Preço bate (R$ ' . number_format($itemPrice, 2, ',', '.') . ')';
                } else {
                    $firstSpoken = $spokenPrices[0];
                    $score -= 22;
                    $issues[] = 'Preço falado (R$ ' . number_format($firstSpoken, 2, ',', '.') . ') difere do cadastro (R$ ' . number_format($itemPrice, 2, ',', '.') . ')';
                }
            }
        }

        // 3) Grupo de categoria da peça (vestido vs calça vs calçado etc.)
        $expectedGroups = $this->detectCategoryGroups($itemFullText);
        $spokenGroups = $this->detectCategoryGroups($normSnippet);

        if (!empty($expectedGroups) && !empty($spokenGroups)) {
            $overlap = array_intersect($expectedGroups, $spokenGroups);
            if (!empty($overlap)) {
                $score += 15;
                $positiveReasons[] = 'Tipo de peça compatível (' . implode('/', $overlap) . ')';
            } else {
                $score -= 32;
                $hardMismatch = $hardMismatch || !$expectedCodeFound;
                $issues[] = 'Peça falada (' . implode('/', $spokenGroups) . ') difere do cadastro (' . implode('/', $expectedGroups) . ')';
            }
        }

        // 4) Marca mencionada na fala
        if (strlen($itemBrand) >= 3 && str_contains($normSnippet, $itemBrand)) {
            $score += 15;
            $positiveReasons[] = 'Marca confirmada na fala';
        }

        // 5) Tamanho mencionado na fala
        if ($itemSize !== '' && preg_match('/\b' . preg_quote($itemSize, '/') . '\b/u', $normSnippet)) {
            $score += 10;
            $positiveReasons[] = 'Tamanho confirmado';
        }

        $score = max(0, min(100, $score));

        if ($hardMismatch || $score < 40) {
            $status = 'mismatch';
        } elseif ($score >= 75 && empty($issues)) {
            $status = 'ok';
        } elseif ($score >= 70 && $expectedCodeFound) {
            $status = 'ok';
        } else {
            $status = 'warning';
        }

        $reasonParts = !empty($issues) ? $issues : $positiveReasons;
        if (empty($reasonParts)) {
            $reasonParts[] = 'Transcrição inconclusiva — recomendamos conferência visual.';
        }

        return [
            'status'        => $status,
            'score'         => $score,
            'reason'        => implode(' • ', $reasonParts),
            'detected_code' => $detectedWrongCode ?: ($expectedCodeFound ? $expectedCode : null),
            'method'        => 'rules',
        ];
    }

    /**
     * Audita um lote (até 5 itens) em UMA ÚNICA chamada multimodal do Gemini Vision.
     * Muito mais rápido e econômico em cota de RPM/RPD do que 1 chamada por foto.
     *
     * @param array<int, object> $rows
     * @return array<int, array> Mapa [live_item_id => resultado_auditoria]
     */
    public function auditChunkWithGeminiVision(array $rows, ?Live $live = null, array $batchContext = []): array
    {
        $this->lastVisionError = null;
        if (empty($rows)) {
            return [];
        }

        $geminiKey = config('services.gemini.paid_api_key') ?: (config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        if (empty($geminiKey)) {
            $this->lastVisionError = 'Chave GEMINI_API_KEY não configurada no servidor.';
            return [];
        }

        $parts = [[
            'text' => "Você é um auditor visual de qualidade do brechó online Minha Mania.\n"
                . "Abaixo você receberá " . count($rows) . " item(ns) de uma live. Para cada item, compare:\n"
                . "- Os dados do ITEM CADASTRADO (código, produto, marca, cor, tamanho, preço)\n"
                . "- A IMAGEM (thumbnail capturada do vídeo da live) enviada logo abaixo do texto de cada item\n"
                . "- O TRECHO FALADO na live\n\n"
                . "OBJETIVO: identificar se o corte de vídeo/thumbnail realmente mostra a peça cadastrada ou se houve descompasso de minutagem (vídeo de outra peça).\n\n"
                . "REGRAS DE JULGAMENTO:\n"
                . "1. 'mismatch' (score 0..30): a imagem mostra claramente outro tipo de peça ou cor totalmente diferente do cadastro (ex: cadastro diz 'Vestido Preto' e a foto mostra uma calça jeans, bolsa ou calçado), OU na fala a apresentadora anuncia claramente outro código/produto/preço.\n"
                . "2. 'ok' (score 78..98): a peça segurada/vestida pela apresentadora na imagem combina com o produto/cor/estilo do cadastro (mesmo que a transcrição seja curta ou vaga), OU imagem + fala confirmam o item.\n"
                . "3. 'warning' (score 45..65): use APENAS quando a imagem estiver borrada/em transição sem mostrar a peça direito E a fala também for vaga.\n"
                . "4. Foque na peça em destaque na mão ou no corpo da apresentadora (ignore roupas ao fundo na arara).\n\n"
                . "Responda SOMENTE em JSON válido no formato exato abaixo, contendo UM objeto por item com o mesmo 'id' informado:\n"
                . '{"items":[{"id":123,"status":"ok|warning|mismatch","score":85,"detected_code":null,"visual_description":"descrição curta da peça vista na foto","reason":"explicação objetiva em português de até 140 caracteres"}]}',
        ]];

        $rowById = [];
        $rowByCode = [];
        $hasImageById = [];

        foreach ($rows as $idx => $row) {
            $rowId = (int) $row->id;
            $expectedCode = $this->extractNumericCode($row->codigo_live ?? $row->item_codigo ?? '');
            $itemName = trim((string) ($row->item_nome ?? $row->nome_do_produto ?? ''));
            $itemDesc = trim((string) ($row->item_descricao ?? $row->descricao ?? ''));
            $itemBrand = trim((string) ($row->item_marca ?? $row->marca ?? ''));
            $itemColor = trim((string) ($row->item_cor ?? $row->cor ?? ''));
            $itemSize = trim((string) ($row->item_tamanho ?? $row->tamanho ?? ''));
            $itemPrice = (float) ($row->item_price ?? $row->preco ?? 0);
            $priceFmt = $itemPrice > 0 ? ('R$ ' . number_format($itemPrice, 2, ',', '.')) : 'Não informado';

            $snippet = trim((string) ($row->transcription_snippet ?? ''));
            if ($snippet === '' && $live && !empty($live->transcription_raw) && $row->cut_start_sec !== null && $row->cut_end_sec !== null) {
                $snippet = $this->extractSnippetFromRaw($live->transcription_raw, (float) $row->cut_start_sec, (float) $row->cut_end_sec);
            }
            $snippetShort = $snippet !== '' ? mb_substr($snippet, 0, 260) : '(Sem transcrição — julgue pela imagem)';

            $thumbPath = $this->resolveThumbnailAbsolutePath($row);
            $encodedImg = $thumbPath ? $this->encodeImageForVision($thumbPath) : null;
            $hasImageById[$rowId] = ($encodedImg !== null);

            $rowById[$rowId] = $row;
            if ($expectedCode !== '') {
                $rowByCode[$expectedCode] = $rowId;
            }

            $itemNum = $idx + 1;
            $parts[] = [
                'text' => "\n--- ITEM {$itemNum} (id={$rowId}) ---\n"
                    . "Código Live: #{$expectedCode}\n"
                    . "Produto: {$itemName}\n"
                    . "Marca: " . ($itemBrand ?: 'N/I') . " | Cor: " . ($itemColor ?: 'N/I') . " | Tam: " . ($itemSize ?: 'N/I') . " | Preço: {$priceFmt}\n"
                    . ($itemDesc !== '' ? ("Descrição: " . mb_substr($itemDesc, 0, 160) . "\n") : '')
                    . "Fala no corte: {$snippetShort}\n"
                    . ($encodedImg ? "Imagem do item id={$rowId} a seguir:" : "Imagem do item id={$rowId}: (sem thumbnail disponível)"),
            ];

            if ($encodedImg) {
                $parts[] = ['inline_data' => $encodedImg];
            }
        }

        $parsed = $this->callGeminiMultimodalJson($geminiKey, $parts, 45);
        if (!is_array($parsed)) {
            return [];
        }

        $entries = [];
        if (isset($parsed['items']) && is_array($parsed['items'])) {
            $entries = $parsed['items'];
        } elseif (array_is_list($parsed)) {
            $entries = $parsed;
        } elseif (isset($parsed['id']) || isset($parsed['status'])) {
            $entries = [$parsed];
        }

        $results = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryId = isset($entry['id']) ? (int) $entry['id'] : 0;
            if (!isset($rowById[$entryId]) && !empty($entry['expected_code'])) {
                $codeKey = preg_replace('/\D+/', '', (string) $entry['expected_code']);
                if (isset($rowByCode[$codeKey])) {
                    $entryId = $rowByCode[$codeKey];
                }
            }
            if (!isset($rowById[$entryId])) {
                continue;
            }

            $st = in_array($entry['status'] ?? '', ['ok', 'warning', 'mismatch'], true) ? $entry['status'] : 'warning';
            $score = max(0, min(100, (int) ($entry['score'] ?? ($st === 'ok' ? 88 : ($st === 'mismatch' ? 15 : 55)))));
            $visDesc = trim((string) ($entry['visual_description'] ?? ''));
            $reason = trim((string) ($entry['reason'] ?? ''));
            $combinedReason = implode(' | ', array_filter([
                $reason !== '' ? $reason : null,
                $visDesc !== '' ? ('Imagem: ' . $visDesc) : null,
            ]));
            if ($combinedReason === '') {
                $combinedReason = $st === 'ok'
                    ? 'Peça confirmada pela Visão IA.'
                    : ($st === 'mismatch' ? 'Peça incompatível segundo Visão IA.' : 'Imagem inconclusiva na Visão IA.');
            }

            $detectedCode = !empty($entry['detected_code']) ? preg_replace('/\D+/', '', (string) $entry['detected_code']) : null;
            if ($detectedCode === '') {
                $detectedCode = null;
            }

            $results[$entryId] = $this->applyMediaIntegrityChecks([
                'status'        => $st,
                'score'         => $score,
                'reason'        => $combinedReason,
                'detected_code' => $detectedCode,
                'method'        => !empty($hasImageById[$entryId]) ? 'ai_vision' : 'ai_text',
            ], $rowById[$entryId], $batchContext[$entryId] ?? []);
        }

        return $results;
    }

    /**
     * Chama Gemini Multimodal para um único item (Foto da thumbnail + Transcrição vs Cadastro do item).
     */
    protected function runGeminiAudit(array $ctx): ?array
    {
        $this->lastVisionError = null;
        $geminiKey = config('services.gemini.paid_api_key') ?: (config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        if (empty($geminiKey)) {
            $this->lastVisionError = 'Chave GEMINI_API_KEY não configurada no servidor.';
            return null;
        }

        $priceFmt = $ctx['price'] > 0 ? ('R$ ' . number_format((float) $ctx['price'], 2, ',', '.')) : 'Não informado';
        $prompt = "Você é um auditor de qualidade de brechó online (Minha Mania).\n"
            . "Compare o ITEM CADASTRADO abaixo com a IMAGEM (thumbnail do vídeo da live) e o TRECHO FALADO na live.\n"
            . "Seu objetivo é descobrir se o vídeo/foto realmente corresponde ao item cadastrado ou se houve descompasso de minutagem (vídeo de outra peça).\n\n"
            . "=== ITEM CADASTRADO ===\n"
            . "- Código da Live: #{$ctx['expected_code']}\n"
            . "- Produto: {$ctx['name']}\n"
            . "- Marca: " . ($ctx['brand'] ?: 'Não informada') . "\n"
            . "- Cor: " . ($ctx['color'] ?: 'Não informada') . "\n"
            . "- Tamanho: " . ($ctx['size'] ?: 'Não informado') . "\n"
            . "- Preço: {$priceFmt}\n"
            . ($ctx['description'] ? "- Descrição: " . mb_substr($ctx['description'], 0, 220) . "\n" : '')
            . "\n=== TRECHO FALADO NO CORTE ===\n"
            . ($ctx['snippet'] ? $ctx['snippet'] : '(Sem transcrição disponível — julgue pela imagem)') . "\n\n"
            . "REGRAS DE JULGAMENTO:\n"
            . "1. Se a imagem mostra um tipo de peça/cor totalmente diferente do cadastro (ex: cadastro diz 'Vestido Preto' e a foto mostra uma calça jeans ou sapato) -> status='mismatch'.\n"
            . "2. Se no texto falado a apresentadora anuncia claramente OUTRO código (ex: 'código 314' quando o item é #311) ou outro produto/preço -> status='mismatch'.\n"
            . "3. Se a peça em destaque na imagem combina com o item cadastrado (mesmo com fala vaga) -> status='ok'.\n"
            . "4. Se a imagem estiver borrada/sem mostrar a peça direito e o texto for vago -> status='warning'.\n\n"
            . "Responda SOMENTE em JSON válido neste formato exato:\n"
            . '{"status":"ok|warning|mismatch","score":0,"detected_code":null,"visual_description":"descrição curta da peça vista na foto","reason":"explicação direta em português de até 140 caracteres"}';

        $parts = [['text' => $prompt]];

        $thumbPath = $ctx['thumb_path'] ?? null;
        if ($thumbPath) {
            $encoded = $this->encodeImageForVision($thumbPath);
            if ($encoded) {
                $parts[] = ['inline_data' => $encoded];
            }
        }

        $parsed = $this->callGeminiMultimodalJson($geminiKey, $parts, 30);
        if (is_array($parsed) && isset($parsed['status'])) {
            $st = in_array($parsed['status'], ['ok', 'warning', 'mismatch'], true) ? $parsed['status'] : 'warning';
            $detected = !empty($parsed['detected_code']) ? preg_replace('/\D+/', '', (string) $parsed['detected_code']) : null;
            return [
                'status'             => $st,
                'score'              => max(0, min(100, (int) ($parsed['score'] ?? ($st === 'ok' ? 90 : ($st === 'mismatch' ? 15 : 55))))),
                'detected_code'      => $detected !== '' ? $detected : null,
                'visual_description' => trim((string) ($parsed['visual_description'] ?? '')),
                'reason'             => trim((string) ($parsed['reason'] ?? '')),
            ];
        }

        return null;
    }

    /**
     * Executa chamada JSON multimodal no Gemini testando a lista de modelos ativos com fallback automático.
     */
    protected function callGeminiMultimodalJson(string $geminiKey, array $parts, int $timeout = 35): ?array
    {
        $errors = [];

        foreach ($this->visionModels as $model) {
            if (!empty($this->disabledModels[$model])) {
                continue;
            }

            try {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$geminiKey}";
                $resp = Http::timeout($timeout)->post($url, [
                    'contents' => [
                        ['role' => 'user', 'parts' => $parts],
                    ],
                    'generationConfig' => [
                        'temperature'      => 0.1,
                        'responseMimeType' => 'application/json',
                    ],
                ]);

                if (!$resp->successful()) {
                    $status = $resp->status();
                    $apiMsg = (string) ($resp->json('error.message') ?? mb_substr($resp->body(), 0, 200));
                    Log::warning("[LiveCutAudit] Gemini {$model} falhou ({$status}): {$apiMsg}");
                    if (in_array($status, [403, 404, 429], true)) {
                        $this->disabledModels[$model] = true;
                    }
                    $errors[] = "{$model}: HTTP {$status}";
                    continue;
                }

                $raw = $resp->json('candidates.0.content.parts.0.text');
                if (!$raw) {
                    $errors[] = "{$model}: resposta vazia";
                    continue;
                }

                $clean = trim($raw);
                if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $clean, $m)) {
                    $clean = trim($m[1]);
                }

                $parsed = json_decode($clean, true);
                if (is_array($parsed)) {
                    $this->lastVisionModel = $model;
                    $this->lastVisionError = null;
                    return $parsed;
                }

                Log::warning("[LiveCutAudit] Gemini {$model} retornou JSON inválido: " . mb_substr($clean, 0, 200));
                $errors[] = "{$model}: JSON inválido";
            } catch (\Throwable $e) {
                Log::warning("[LiveCutAudit] Exceção Gemini {$model}: " . $e->getMessage());
                $errors[] = "{$model}: erro de rede/timeout";
            }
        }

        $this->lastVisionError = !empty($errors)
            ? ('Falha na API Gemini (' . implode(', ', array_slice($errors, 0, 3)) . ').')
            : 'Todos os modelos Gemini estão sem cota ou indisponíveis no momento.';

        return null;
    }

    /**
     * Redimensiona a thumbnail para no máximo 512px JPEG (~25-45KB) para envio rápido e econômico ao Gemini Vision.
     */
    protected function encodeImageForVision(string $thumbPath): ?array
    {
        if (!file_exists($thumbPath) || !is_readable($thumbPath)) {
            return null;
        }
        $size = @filesize($thumbPath);
        if (!$size || $size < 500 || $size > 8 * 1024 * 1024) {
            return null;
        }

        $raw = @file_get_contents($thumbPath);
        if ($raw === false || $raw === '') {
            return null;
        }

        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $src = @imagecreatefromstring($raw);
            if ($src !== false) {
                $w = imagesx($src);
                $h = imagesy($src);
                $maxDim = 512;
                if ($w > 0 && $h > 0) {
                    $scale = min(1.0, $maxDim / max($w, $h));
                    $nw = max(1, (int) round($w * $scale));
                    $nh = max(1, (int) round($h * $scale));
                    $dst = imagecreatetruecolor($nw, $nh);
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                    ob_start();
                    imagejpeg($dst, null, 78);
                    $jpegBytes = ob_get_clean();
                    imagedestroy($dst);
                    imagedestroy($src);
                    if (is_string($jpegBytes) && strlen($jpegBytes) > 200) {
                        return [
                            'mime_type' => 'image/jpeg',
                            'data'      => base64_encode($jpegBytes),
                        ];
                    }
                } else {
                    imagedestroy($src);
                }
            }
        }

        if ($size >= 4 * 1024 * 1024) {
            return null;
        }

        $ext = strtolower(pathinfo($thumbPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png'  => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return [
            'mime_type' => $mime,
            'data'      => base64_encode($raw),
        ];
    }

    /**
     * Resolve o caminho relativo da thumbnail de um live_item (preferindo candidatas do corte).
     */
    public function resolveThumbnailRelativePath(object $row): ?string
    {
        if (!empty($row->thumbnail_candidates)) {
            $cands = is_string($row->thumbnail_candidates) ? json_decode($row->thumbnail_candidates, true) : $row->thumbnail_candidates;
            if (is_array($cands) && !empty($cands)) {
                $chosen = $cands[1] ?? $cands[0];
                $path = is_array($chosen) ? ($chosen['path'] ?? null) : (is_string($chosen) ? $chosen : null);
                if (!empty($path)) {
                    return ltrim(str_replace('/storage/', '', $path), '/');
                }
            }
        }

        if (!empty($row->item_id)) {
            $videoMedia = ItemMedia::where('item_id', $row->item_id)
                ->where('media_type', 'video')
                ->whereNotNull('thumbnail_url')
                ->where('thumbnail_url', '!=', '')
                ->first();
            if ($videoMedia && !empty($videoMedia->thumbnail_url)) {
                return ltrim(str_replace('/storage/', '', $videoMedia->thumbnail_url), '/');
            }
        }

        $rawImg = $row->item_image ?? $row->image ?? null;
        if (!empty($rawImg) && !str_starts_with($rawImg, 'http')) {
            return ltrim(str_replace('/storage/', '', $rawImg), '/');
        }

        return null;
    }

    protected function resolveThumbnailAbsolutePath(object $row): ?string
    {
        $rel = $this->resolveThumbnailRelativePath($row);
        if (!$rel) {
            return null;
        }
        $abs = Storage::disk('public')->path($rel);
        return file_exists($abs) ? $abs : null;
    }

    protected function extractSnippetFromRaw(string $rawJson, float $start, float $end): string
    {
        $sentences = json_decode($rawJson, true);
        if (!is_array($sentences)) {
            return '';
        }
        $parts = [];
        foreach ($sentences as $s) {
            $sStart = (float) ($s['start'] ?? 0);
            $sEnd = (float) ($s['end'] ?? $sStart);
            if ($sEnd >= ($start - 0.5) && $sStart <= ($end + 0.5)) {
                $txt = trim((string) ($s['text'] ?? ''));
                if ($txt !== '') {
                    $parts[] = $txt;
                }
            }
        }
        return implode(' ', $parts);
    }

    protected function extractNumericCode(string $raw): string
    {
        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    protected function normalizeText(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $map = [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ];
        $text = strtr($text, $map);
        return preg_replace('/\s+/', ' ', trim($text));
    }

    protected function extractSpokenCodes(string $normSnippet, float $itemPrice, string $itemSize): array
    {
        $explicit = [];
        $anyNumber = [];

        // Padrões explícitos incluindo dígitos soletrados pelo Whisper: "código 1, 1, 6", "código 3, 0, 5", "código 310"
        if (preg_match_all('/(?:codigo|cod\.?|numero|num\.?|peca|#)\s*[:\-]?\s*(\d{1,4}(?:[\s,.\-]+\d{1,2}){0,3})/u', $normSnippet, $m)) {
            foreach ($m[1] as $rawSeq) {
                $joined = preg_replace('/\D+/', '', $rawSeq);
                if ($joined !== '' && strlen($joined) <= 4) {
                    $explicit[] = (int) $joined;
                } elseif (strlen($joined) > 4) {
                    // Ex: "código 2, 5, 3, 5, 4" (fala corrigindo 254 -> 354): extrai os últimos 3 dígitos também
                    $explicit[] = (int) substr($joined, -3);
                }
            }
        }

        if (preg_match_all('/\b(\d{1,4})\b/u', $normSnippet, $all)) {
            foreach ($all[1] as $num) {
                $anyNumber[] = (int) $num;
            }
        }

        return [
            'explicit'   => array_values(array_unique($explicit)),
            'any_number' => array_values(array_unique($anyNumber)),
        ];
    }

    protected function extractSpokenPrices(string $normSnippet): array
    {
        $prices = [];
        if (preg_match_all('/(?:r\$\s*|por\s+|apenas\s+)?(\d{1,4})(?:[.,](\d{2}))?\s*(?:reais|real)\b/u', $normSnippet, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $val = (float) ($match[1] . '.' . ($match[2] ?? '00'));
                if ($val >= 5 && $val <= 2000) {
                    $prices[] = $val;
                }
            }
        }
        return array_values(array_unique($prices));
    }

    protected function containsSpokenNumber(string $normSnippet, int $num): bool
    {
        if (preg_match('/\b' . $num . '\b/', $normSnippet)) {
            return true;
        }
        // Reconhece dígitos soletrados com espaços/vírgulas/pontos/hífens (ex: 116 -> "1, 1, 6" ou "1 16")
        $digits = str_split((string) $num);
        if (count($digits) >= 2) {
            $spelledRegex = '/\b' . implode('[\s,.\-]*', $digits) . '\b/';
            if (preg_match($spelledRegex, $normSnippet)) {
                return true;
            }
        }
        // Também reconhece dezenas/centenas faladas por extenso (ex: 311 -> "trezentos e onze")
        $words = $this->intToPortugueseWords($num);
        if ($words && str_contains($normSnippet, $words)) {
            return true;
        }
        return false;
    }

    protected function intToPortugueseWords(int $num): ?string
    {
        if ($num <= 0 || $num > 999) {
            return null;
        }
        $units = ['', 'um', 'dois', 'tres', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove', 'dez', 'onze', 'doze', 'treze', 'quatorze', 'quinze', 'dezesseis', 'dezessete', 'dezoito', 'dezenove'];
        $tens = ['', '', 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];
        $hundreds = ['', 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos', 'setecentos', 'oitocentos', 'novecentos'];

        if ($num === 100) {
            return 'cem';
        }
        $parts = [];
        $h = intdiv($num, 100);
        $rem = $num % 100;
        if ($h > 0) {
            $parts[] = $hundreds[$h];
        }
        if ($rem > 0) {
            if ($rem < 20) {
                $parts[] = $units[$rem];
            } else {
                $t = intdiv($rem, 10);
                $u = $rem % 10;
                $parts[] = $tens[$t];
                if ($u > 0) {
                    $parts[] = $units[$u];
                }
            }
        }
        return implode(' e ', $parts);
    }

    /**
     * Localiza automaticamente na transcrição o trecho REAL de um único item (para refazer um corte errado).
     * Usa janela cronológica dos vizinhos já confirmados + menções explícitas do código (inclusive soletrado) + Gemini IA.
     */
    public function locateSingleItemInTranscript(object $row, array $sentences, array $anchors = []): array
    {
        if (empty($sentences)) {
            return ['found' => false, 'reason' => 'Live sem transcrição disponível.'];
        }

        $expectedCode = $this->extractNumericCode($row->codigo_live ?? $row->item_codigo ?? '');
        $codeInt = (int) $expectedCode;
        $itemName = trim((string) ($row->item_nome ?? $row->nome_do_produto ?? ''));
        $itemDesc = trim((string) ($row->item_descricao ?? $row->descricao ?? ''));
        $itemBrand = trim((string) ($row->item_marca ?? $row->marca ?? ''));
        $itemColor = trim((string) ($row->item_cor ?? $row->cor ?? ''));
        $itemSize = trim((string) ($row->item_tamanho ?? $row->tamanho ?? ''));
        $itemPrice = (float) ($row->item_price ?? $row->preco ?? 0);

        $oldStart = $row->cut_start_sec !== null ? (float) $row->cut_start_sec : null;
        $oldEnd = $row->cut_end_sec !== null ? (float) $row->cut_end_sec : null;

        $prevEnd = isset($anchors['prev_end']) && $anchors['prev_end'] !== null ? (float) $anchors['prev_end'] : null;
        $nextStart = isset($anchors['next_start']) && $anchors['next_start'] !== null ? (float) $anchors['next_start'] : null;
        $prevCode = $anchors['prev_code'] ?? null;
        $nextCode = $anchors['next_code'] ?? null;
        $videoDuration = isset($anchors['video_duration']) && $anchors['video_duration'] !== null ? (float) $anchors['video_duration'] : null;

        // Valida coerência dos vizinhos
        if ($prevEnd !== null && $nextStart !== null && $nextStart <= $prevEnd) {
            $nextStart = null;
            $nextCode = null;
        }

        // Define janela cronológica principal com base nos vizinhos confirmados
        $winStart = null;
        $winEnd = null;
        if ($prevEnd !== null && $nextStart !== null && ($nextStart - $prevEnd) <= 900) {
            $winStart = max(0.0, $prevEnd - 25.0);
            $winEnd = $nextStart + 25.0;
        } elseif ($prevEnd !== null) {
            $winStart = max(0.0, $prevEnd - 20.0);
            $winEnd = $prevEnd + 360.0;
        } elseif ($nextStart !== null) {
            $winStart = max(0.0, $nextStart - 360.0);
            $winEnd = $nextStart + 20.0;
        }

        $winnerRegex = '/(?:saiu\s+pra|saiu\s+para|ficou\s+pra|ficou\s+para|fila\s+pro|fila\s+para|quem\s+levou|quem\s+pediu|ganhadora|foi\s+pra)/iu';
        $codeKeywordRegex = '/\b(?:codigo|c[oó]digo|peca|pe[cç]a|numero|n[uú]mero|item|c)\b/iu';

        $codeMentions = [];
        $windowIndices = [];

        // 1) Coleta frases da janela dos vizinhos e menções explícitas do código em TODA a live
        foreach ($sentences as $idx => $s) {
            $sStart = (float) ($s['start'] ?? 0);
            $sEnd = (float) ($s['end'] ?? $sStart);
            $text = trim((string) ($s['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $inWin = ($winStart !== null && $winEnd !== null && $sEnd >= $winStart && $sStart <= $winEnd);
            if ($inWin) {
                $windowIndices[$idx] = true;
            }

            if ($codeInt > 0) {
                $normText = $this->normalizeText($text);
                if ($this->containsSpokenNumber($normText, $codeInt)) {
                    $isWinner = (bool) preg_match($winnerRegex, $text);
                    $hasCodeKw = (bool) preg_match($codeKeywordRegex, $text);
                    $overlapsOld = ($oldStart !== null && $oldEnd !== null && $sStart >= ($oldStart - 5) && $sStart <= ($oldEnd + 5));

                    if (!$isWinner) {
                        $codeMentions[] = [
                            'idx'          => $idx,
                            'start'        => $sStart,
                            'end'          => $sEnd,
                            'text'         => $text,
                            'has_code_kw'  => $hasCodeKw,
                            'in_win'       => $inWin,
                            'overlaps_old' => $overlapsOld,
                        ];
                    }
                }
            }
        }

        // Ordena menções de código por relevância (palavra-chave "código" + dentro da janela dos vizinhos + diferente do corte antigo)
        if (!empty($codeMentions)) {
            usort($codeMentions, function ($a, $b) {
                $scoreA = ($a['has_code_kw'] ? 6 : 0) + ($a['in_win'] ? 4 : 0) + (!$a['overlaps_old'] ? 2 : 0);
                $scoreB = ($b['has_code_kw'] ? 6 : 0) + ($b['in_win'] ? 4 : 0) + (!$b['overlaps_old'] ? 2 : 0);
                return $scoreB <=> $scoreA;
            });
        }

        // 2) Monta conjunto enxuto e focado de frases candidatas para o Gemini (sem poluir com 15 minutos de outras peças!)
        $selectedIndices = [];
        if (!empty($codeMentions)) {
            // Se achamos menções explícitas do código, focamos cirurgicamente em ±8 frases ao redor das top 3 menções
            foreach (array_slice($codeMentions, 0, 3) as $cm) {
                for ($k = max(0, $cm['idx'] - 8); $k <= min(count($sentences) - 1, $cm['idx'] + 2); $k++) {
                    $selectedIndices[$k] = true;
                }
            }
        } else {
            // Sem menção explícita de código: usa a janela dos vizinhos (limitada a 70 frases)
            foreach (array_slice(array_keys($windowIndices), 0, 70) as $wi) {
                $selectedIndices[$wi] = true;
            }
        }

        // Se ainda temos poucas frases candidatas, busca por palavras do produto/marca/preço em toda a live
        if (count($selectedIndices) < 15) {
            $expectedGroups = $this->detectCategoryGroups($this->normalizeText($itemName . ' ' . $itemDesc));
            $normBrand = $this->normalizeText($itemBrand);
            $extraScored = [];

            foreach ($sentences as $idx => $s) {
                $text = trim((string) ($s['text'] ?? ''));
                if ($text === '' || preg_match($winnerRegex, $text)) {
                    continue;
                }
                $norm = $this->normalizeText($text);
                $sc = 0;
                if (strlen($normBrand) >= 3 && str_contains($norm, $normBrand)) {
                    $sc += 4;
                }
                if (!empty($expectedGroups)) {
                    $spGroups = $this->detectCategoryGroups($norm);
                    if (!empty(array_intersect($expectedGroups, $spGroups))) {
                        $sc += 3;
                    }
                }
                if ($itemPrice > 0) {
                    foreach ($this->extractSpokenPrices($norm) as $p) {
                        if (abs($p - $itemPrice) <= 1.0) {
                            $sc += 2;
                            break;
                        }
                    }
                }
                if ($sc >= 3) {
                    $extraScored[] = ['idx' => $idx, 'score' => $sc];
                }
            }

            usort($extraScored, fn($a, $b) => $b['score'] <=> $a['score']);
            foreach (array_slice($extraScored, 0, 5) as $es) {
                $cIdx = $es['idx'];
                for ($k = max(0, $cIdx - 5); $k <= min(count($sentences) - 1, $cIdx + 3); $k++) {
                    $selectedIndices[$k] = true;
                }
            }
        }

        ksort($selectedIndices);
        $candidateIndices = array_slice(array_keys($selectedIndices), 0, 80);

        // 3) Localização de alta precisão com Gemini (entende português falado, números soletrados e limites naturais)
        $geminiKey = config('services.gemini.paid_api_key') ?: (config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        if (!empty($geminiKey) && !empty($candidateIndices)) {
            $linesText = [];
            $lastIdx = null;
            foreach ($candidateIndices as $ci) {
                if ($lastIdx !== null && ($ci - $lastIdx) > 1) {
                    $linesText[] = '... (salto na gravação) ...';
                }
                $s = $sentences[$ci];
                $st = round((float) ($s['start'] ?? 0), 1);
                $en = round((float) ($s['end'] ?? $st), 1);
                $hhmmss = gmdate('H:i:s', max(0, (int) round($st)));
                $linesText[] = "[{$st}s - {$en}s | {$hhmmss}] " . trim((string) ($s['text'] ?? ''));
                $lastIdx = $ci;
            }

            $priceFmt = $itemPrice > 0 ? ('R$ ' . number_format($itemPrice, 2, ',', '.')) : 'Não informado';
            $oldRangeTxt = ($oldStart !== null && $oldEnd !== null)
                ? sprintf('%s a %s (%.1fs a %.1fs) — ATENÇÃO: ESTE CORTE ANTERIOR FOI MARCADO COMO ERRADO!', gmdate('H:i:s', (int) round($oldStart)), gmdate('H:i:s', (int) round($oldEnd)), $oldStart, $oldEnd)
                : 'Nenhum corte anterior.';

            $anchorsTxt = [];
            if ($prevEnd !== null) {
                $anchorsTxt[] = sprintf('Item anterior #%s terminou em %s (%.1fs)', $prevCode ?: '?', gmdate('H:i:s', (int) round($prevEnd)), $prevEnd);
            }
            if ($nextStart !== null) {
                $anchorsTxt[] = sprintf('Próximo item #%s começou em %s (%.1fs)', $nextCode ?: '?', gmdate('H:i:s', (int) round($nextStart)), $nextStart);
            }

            $prompt = "Você é o especialista em minutagem de vídeos da live de brechó Minha Mania.\n"
                . "Precisamos REFAZER o corte de UM ÚNICO item porque o corte anterior estava errado.\n"
                . "Localize nos trechos transcritos abaixo o EXATO intervalo [start_sec, end_sec] em que a apresentadora apresenta ESTA peça específica.\n\n"
                . "=== ITEM PARA LOCALIZAR ===\n"
                . "- Código da Live OBRIGATÓRIO: #{$expectedCode}\n"
                . "- Produto: {$itemName}\n"
                . "- Marca: " . ($itemBrand ?: 'N/I') . " | Cor: " . ($itemColor ?: 'N/I') . " | Tamanho: " . ($itemSize ?: 'N/I') . " | Preço: {$priceFmt}\n"
                . ($itemDesc !== '' ? ("- Descrição: " . mb_substr($itemDesc, 0, 200) . "\n") : '')
                . "- Corte anterior (ERRADO): {$oldRangeTxt}\n"
                . (!empty($anchorsTxt) ? ("- Referência dos itens vizinhos confirmados: " . implode(' | ', $anchorsTxt) . "\n") : '')
                . "\n=== TRECHOS DA TRANSCRIÇÃO ===\n"
                . implode("\n", $linesText) . "\n\n"
                . "REGRAS RIGOROSAS:\n"
                . "1. NUNCA selecione um trecho em que a apresentadora anuncia explicitamente OUTRO número de código diferente de #{$expectedCode} (ex: nunca pegue código 149 se estamos procurando #{$expectedCode}).\n"
                . "2. O Whisper frequentemente soletra códigos com vírgulas/espaços (ex: 'código 1, 4, 3' ou '1 4 3' significa #143).\n"
                . "3. 'start_sec' deve ser o início da fala em que ela pega/apresenta ESTA peça (NÃO inclua a fala do código da peça anterior!).\n"
                . "4. 'end_sec' deve ser logo após ela terminar de falar o preço/código #{$expectedCode} (NÃO invada a fala da próxima peça; duração típica: 12s a 60s).\n"
                . "5. Ignore falas de 'saiu pra fulana / fila pro código X' — queremos o momento em que a peça é MOSTRADA para venda.\n"
                . "6. Se esta peça definitivamente NÃO aparece nos trechos, retorne found=false.\n\n"
                . "Responda SOMENTE em JSON válido:\n"
                . '{"found":true,"start_sec":0,"end_sec":0,"confidence":90,"reason":"explicação curta em português"}';

            $parsed = $this->callGeminiMultimodalJson($geminiKey, [['text' => $prompt]], 30);
            if (is_array($parsed)) {
                $found = !empty($parsed['found']);
                $s = isset($parsed['start_sec']) ? (float) $parsed['start_sec'] : 0.0;
                $e = isset($parsed['end_sec']) ? (float) $parsed['end_sec'] : 0.0;
                $conf = max(0, min(100, (int) ($parsed['confidence'] ?? 0)));
                $reason = trim((string) ($parsed['reason'] ?? ''));

                if ($found && $e > ($s + 4.0) && $s >= 0) {
                    $s = max(0.0, round($s, 2));
                    $e = round($e, 2);
                    if (($e - $s) < 10.0) {
                        $e = round($s + 14.0, 2);
                    }
                    if (($e - $s) > 85.0) {
                        $e = round($s + 60.0, 2);
                    }
                    if ($videoDuration !== null) {
                        if ($s >= $videoDuration - 2.0) {
                            $found = false;
                        } else {
                            $e = min(round($videoDuration, 2), $e);
                        }
                    }

                    // Validação rígida anti-código-trocado: confere o que está realmente falado em [s, e]
                    if ($found && $codeInt > 0) {
                        $candParts = [];
                        foreach ($sentences as $sent) {
                            $st = (float) ($sent['start'] ?? 0);
                            $en = (float) ($sent['end'] ?? $st);
                            if ($en >= ($s + 0.5) && $st <= ($e - 0.5)) {
                                $candParts[] = trim((string) ($sent['text'] ?? ''));
                            }
                        }
                        $candNorm = $this->normalizeText(implode(' ', $candParts));
                        $spokenCodes = $this->extractSpokenCodes($candNorm, $itemPrice, $itemSize);
                        $hasExpected = $this->containsSpokenNumber($candNorm, $codeInt);
                        if (!$hasExpected && !empty($spokenCodes['explicit']) && !in_array($codeInt, $spokenCodes['explicit'], true)) {
                            Log::warning("[LiveCutAudit] AI locator descartado para #{$expectedCode}: trecho [{$s}..{$e}] citou outro código (" . implode(',', $spokenCodes['explicit']) . ").");
                            $found = false;
                        }
                    }

                    if ($found && $e > ($s + 3.0)) {
                        return [
                            'found'      => true,
                            'start_sec'  => $s,
                            'end_sec'    => $e,
                            'confidence' => $conf,
                            'source'     => 'ai_locator',
                            'model'      => $this->lastVisionModel,
                            'reason'     => $reason ?: 'Trecho localizado automaticamente pela IA na transcrição.',
                        ];
                    }
                } elseif (!$found && $reason !== '' && empty($codeMentions)) {
                    return [
                        'found'  => false,
                        'reason' => $reason,
                    ];
                }
            }
        }

        // 4) Fallback determinístico por menção de código na transcrição
        if (!empty($codeMentions)) {
            $best = $codeMentions[0];
            $mIdx = $best['idx'];
            $mStart = $best['start'];
            $startSec = $mStart;

            // Recua até o início da apresentação da peça (máx 35s) sem invadir outro código nem silêncio > 10s
            for ($i = $mIdx - 1; $i >= max(0, $mIdx - 7); $i--) {
                $sStart = (float) ($sentences[$i]['start'] ?? 0);
                $sEnd = (float) ($sentences[$i]['end'] ?? $sStart);
                if (($mStart - $sStart) > 35.0) {
                    break;
                }
                if ($prevEnd !== null && $best['in_win'] && $sStart < ($prevEnd - 1.0)) {
                    break;
                }
                $nextSStart = (float) ($sentences[$i + 1]['start'] ?? $sEnd);
                if (($nextSStart - $sEnd) > 10.0) {
                    break;
                }
                $sText = (string) ($sentences[$i]['text'] ?? '');
                if (preg_match('/\b(?:c[oó]digo|pe[cç]a|n[uú]mero|c)\s*(?:dela\s+|dele\s+)?(?:[eé]\s+(?:o\s+)?)?\d+/iu', $sText)) {
                    break;
                }
                $startSec = $sStart;
            }

            // Fim exato logo após anunciar o código, sem invadir a próxima peça
            $endSec = (float) ($best['end'] ?? ($mStart + 8.0));
            if (isset($sentences[$mIdx + 1])) {
                $nextSStart = (float) ($sentences[$mIdx + 1]['start'] ?? $endSec);
                if ($nextSStart > $endSec) {
                    $endSec = min($nextSStart - 0.3, $endSec + 2.5);
                }
            }
            if (($endSec - $startSec) < 10.0) {
                $endSec = $startSec + 16.0;
            }
            if (($endSec - $startSec) > 70.0) {
                $endSec = $startSec + 55.0;
            }
            if ($videoDuration !== null) {
                $endSec = min($videoDuration, $endSec);
            }

            if ($endSec > ($startSec + 3.0)) {
                return [
                    'found'      => true,
                    'start_sec'  => round(max(0.0, $startSec), 2),
                    'end_sec'    => round($endSec, 2),
                    'confidence' => 85,
                    'source'     => 'regex_locator',
                    'reason'     => 'Código #' . $expectedCode . ' localizado diretamente na transcrição.',
                ];
            }
        }

        // 5) Fallback final: lacuna limpa entre o item anterior e o próximo item confirmados
        if ($prevEnd !== null && $nextStart !== null) {
            $gap = $nextStart - $prevEnd;
            $sameAsOld = ($oldStart !== null && $oldEnd !== null && abs($oldStart - $prevEnd) < 6 && abs($oldEnd - $nextStart) < 6);
            if ($gap >= 12.0 && $gap <= 120.0 && !$sameAsOld) {
                return [
                    'found'      => true,
                    'start_sec'  => round($prevEnd, 2),
                    'end_sec'    => round(min($nextStart, $prevEnd + 65.0), 2),
                    'confidence' => 60,
                    'source'     => 'neighbor_gap',
                    'reason'     => "Intervalo livre entre os itens vizinhos confirmados (#{$prevCode} e #{$nextCode}).",
                ];
            }
        }

        return [
            'found'  => false,
            'reason' => "Não foi possível localizar o código #{$expectedCode} na transcrição automaticamente (pode estar fora da gravação ou sem menção falada).",
        ];
    }

    /**
     * Vincula ou desvincula a mídia de vídeo da live na Loja Online de acordo com o resultado final da auditoria
     * (sem alterar o audit_status já gravado).
     */
    public function syncItemStoreMediaForCut(int $liveItemId, string $auditStatus): void
    {
        $liveItem = DB::table('live_items')->where('id', $liveItemId)->first();
        if (!$liveItem || empty($liveItem->item_id)) {
            return;
        }

        if (in_array($auditStatus, ['mismatch', 'rejected'], true)) {
            ItemMedia::where('item_id', $liveItem->item_id)
                ->where('media_type', 'video')
                ->where(function ($q) use ($liveItem) {
                    $q->where('url', 'like', '%live_cuts/%');
                    if (!empty($liveItem->video_cut_path)) {
                        $q->orWhere('url', $liveItem->video_cut_path);
                    }
                })
                ->delete();

            $itemObj = Item::find($liveItem->item_id);
            if ($itemObj && !empty($itemObj->image) && str_contains($itemObj->image, 'live_cuts/')) {
                $studioPhoto = ItemMedia::where('item_id', $itemObj->id)
                    ->where('media_type', 'image')
                    ->where('url', 'not like', '%live_cuts/%')
                    ->orderByDesc('is_cover')
                    ->orderBy('position')
                    ->orderBy('id')
                    ->first();

                $itemObj->image = $studioPhoto ? ($studioPhoto->thumbnail_url ?: $studioPhoto->url) : null;
                $itemObj->save();
            }
        } elseif (!empty($liveItem->video_cut_path)) {
            $primaryThumbPath = $this->resolveThumbnailRelativePath($liveItem);
            if ($primaryThumbPath) {
                ItemMedia::updateOrCreate(
                    [
                        'item_id'    => $liveItem->item_id,
                        'media_type' => 'video',
                    ],
                    [
                        'url'           => $liveItem->video_cut_path,
                        'thumbnail_url' => $primaryThumbPath,
                        'position'      => 99,
                        'is_cover'      => false,
                        'alt_text'      => 'Vídeo do produto na Live',
                    ]
                );

                $itemObj = Item::find($liveItem->item_id);
                if ($itemObj && (empty($itemObj->image) || str_contains($itemObj->image, 'live_cuts/'))) {
                    $itemObj->image = $primaryThumbPath;
                    $itemObj->save();
                }
            }
        }

        Cache::forget('loja_popular_sizes_v2');
        Cache::forget('loja_quick_stats_v2');
        Cache::forget('loja_sitemap_xml_v1');
    }

    protected function detectCategoryGroups(string $normText): array
    {
        $found = [];
        foreach ($this->categoryGroups as $group => $keywords) {
            foreach ($keywords as $kw) {
                if (preg_match('/\b' . preg_quote($kw, '/') . 's?\b/u', $normText)) {
                    $found[] = $group;
                    break;
                }
            }
        }
        return array_values(array_unique($found));
    }
}
