<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Live;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class CleanOldLiveRecordingsCommand extends Command
{
    protected $signature = 'lives:clean-old-recordings 
                            {--days=2 : Idade minima em dias para limpar gravacoes brutas de lives (padrao 2 dias, pois o YouTube mantem arquivado)} 
                            {--clean-duplicate-cuts : Limpar cortes orfaos e cortes antigos ja substituidos por uma live mais recente} 
                            {--clean-sold-cuts : Limpar cortes de video de itens com pedido ativo ou status definitivo (mantem sacolinhas!)}
                            {--clean-orphan-thumbs : Limpar miniaturas JPG orfas em live_cuts que nao sao usadas por nenhum item ou corte ativo}
                            {--dry-run : Apenas simular a limpeza sem remover arquivos ou alterar banco}';

    protected $description = 'Limpa gravacoes brutas antigas (> 2 dias), cortes duplicados/substituidos, cortes de pecas ja em pedido e miniaturas orfas, preservando itens em sacolinha.';

    private function normalizePublicPath(?string $path): ?string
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

    public function handle()
    {
        $days = (int) ($this->option('days') ?? 2);
        $cleanDuplicateCuts = (bool) $this->option('clean-duplicate-cuts');
        $cleanSoldCuts = (bool) $this->option('clean-sold-cuts');
        $cleanOrphanThumbs = (bool) $this->option('clean-orphan-thumbs');
        $dryRun = (bool) $this->option('dry-run');

        $cutoffDate = Carbon::now()->subDays($days)->startOfDay();
        $this->info("Iniciando limpeza de gravacoes anteriores a: {$cutoffDate->format('Y-m-d')} (retencao: {$days} dias)");
        if ($dryRun) {
            $this->warn("MODO SIMULACAO (DRY RUN) ATIVO - Nenhum arquivo sera excluido.");
        }

        $totalBytesFreed = 0;
        $totalFilesDeleted = 0;
        $processedPaths = [];

        // 1. Gravacoes brutas registradas em lives encerradas anteriores ao cutoff
        $lives = Live::whereNotNull('recording_path')
            ->where('recording_path', '!=', '')
            ->where(function ($q) {
                $q->where('ativo', 0)->orWhereNull('ativo');
            })
            ->whereRaw('COALESCE(data, DATE(created_at)) <= ?', [$cutoffDate->toDateString()])
            ->get();

        $this->info("Encontradas {$lives->count()} lives com gravacoes brutas a serem limpas.");

        foreach ($lives as $live) {
            $recordingPath = $this->normalizePublicPath($live->recording_path);
            if (!$recordingPath) {
                continue;
            }
            $fullPath = Storage::disk('public')->path($recordingPath);

            if (File::exists($fullPath)) {
                $fileSize = File::size($fullPath);
                $this->line("Live #{$live->id} ({$live->data}): " . $this->formatBytes($fileSize) . " - {$recordingPath}");
                if (!$dryRun) {
                    File::delete($fullPath);
                }
                $totalBytesFreed += $fileSize;
                $totalFilesDeleted++;
                $processedPaths[$fullPath] = true;
            } else {
                $this->comment("Live #{$live->id} ({$live->data}): Arquivo fisico ja nao existia ({$recordingPath})");
            }

            if (!$dryRun) {
                $live->update([
                    'recording_path' => null,
                    'recording_filename' => null,
                ]);
            }
        }

        // 2. Arquivos orfaos, temporarios antigos (.part/.ytdl > 6h) ou pastas chunks_* antigas em live_recordings
        $recordingsDir = Storage::disk('public')->path('live_recordings');
        if (File::isDirectory($recordingsDir)) {
            $activeRecordingFilenames = Live::whereNotNull('recording_path')
                ->where('recording_path', '!=', '')
                ->pluck('recording_path')
                ->map(fn($p) => basename($p))
                ->toArray();

            $files = File::files($recordingsDir);
            foreach ($files as $file) {
                $pathname = $file->getPathname();
                if (isset($processedPaths[$pathname])) {
                    continue;
                }

                $filename = $file->getFilename();
                $extension = strtolower($file->getExtension());
                $mtime = Carbon::createFromTimestamp($file->getMTime());

                // Nunca remover downloads em andamento (modificados nas ultimas 6 horas)
                if ($mtime->gt(Carbon::now()->subHours(6))) {
                    continue;
                }

                $isTempDownload = str_ends_with($filename, '.part')
                    || str_ends_with($filename, '.ytdl')
                    || in_array($extension, ['part', 'ytdl'], true)
                    || (bool) preg_match('/\.f\d+\.(mp4|m4a|webm)$/i', $filename);
                $isOlderThanCutoff = $mtime->lte($cutoffDate);
                $isOrphan = !in_array($filename, $activeRecordingFilenames, true) && $mtime->lt(Carbon::now()->subHours(12));

                if ($isTempDownload || $isOlderThanCutoff || $isOrphan) {
                    $size = $file->getSize();
                    $reason = $isTempDownload ? 'Temporario yt-dlp (>6h)' : ($isOlderThanCutoff ? "Mais antigo que {$days} dias" : 'Arquivo nao referenciado no banco');
                    $this->line("Removendo em live_recordings: {$filename} (" . $this->formatBytes($size) . ") - Motivo: {$reason}");
                    if (!$dryRun) {
                        File::delete($pathname);
                    }
                    $totalBytesFreed += $size;
                    $totalFilesDeleted++;
                    $processedPaths[$pathname] = true;
                }
            }

            // Limpa subpastas temporarias chunks_* mais antigas que 6h
            foreach (File::directories($recordingsDir) as $dirPath) {
                $dirName = basename($dirPath);
                if (!str_starts_with($dirName, 'chunks_')) {
                    continue;
                }
                $dirMtime = Carbon::createFromTimestamp(filemtime($dirPath));
                if ($dirMtime->lt(Carbon::now()->subHours(6))) {
                    $dirSize = 0;
                    foreach (File::allFiles($dirPath) as $cf) {
                        $dirSize += $cf->getSize();
                    }
                    $this->line("Removendo pasta temporaria: {$dirName} (" . $this->formatBytes($dirSize) . ")");
                    if (!$dryRun) {
                        File::deleteDirectory($dirPath);
                    }
                    $totalBytesFreed += $dirSize;
                }
            }
        }

        // 3. Cortes duplicados (substituidos por live mais recente) e cortes .mp4 orfaos
        if ($cleanDuplicateCuts) {
            $cutsDir = Storage::disk('public')->path('live_cuts');
            if (File::isDirectory($cutsDir)) {
                // 3A. Cortes antigos em live_items que JA foram substituidos em item_media por outro corte valido em disco
                $this->info("Verificando cortes antigos ja substituidos em item_media...");
                $activeMediaVideoByItem = [];
                $allActiveMediaPaths = [];

                if (\Illuminate\Support\Facades\Schema::hasTable('item_media')) {
                    $mediaRows = DB::table('item_media')
                        ->where('media_type', 'video')
                        ->whereNotNull('url')
                        ->where('url', '!=', '')
                        ->select('item_id', 'url')
                        ->get();

                    foreach ($mediaRows as $mr) {
                        $norm = $this->normalizePublicPath($mr->url);
                        if (!$norm) {
                            continue;
                        }
                        $allActiveMediaPaths[$norm] = true;
                        $diskCheck = Storage::disk('public')->path($norm);
                        if (File::exists($diskCheck) && File::size($diskCheck) >= 5000) {
                            $activeMediaVideoByItem[$mr->item_id] = $norm;
                        }
                    }
                }

                $supersededDeleted = 0;
                $supersededBytes = 0;

                if (!empty($activeMediaVideoByItem)) {
                    $candidateRows = DB::table('live_items')
                        ->join('lives', 'live_items.live_id', '=', 'lives.id')
                        ->whereIn('live_items.item_id', array_keys($activeMediaVideoByItem))
                        ->whereNotNull('live_items.video_cut_path')
                        ->where('live_items.video_cut_path', '!=', '')
                        ->where(function ($q) {
                            $q->where('lives.ativo', 0)->orWhereNull('lives.ativo');
                        })
                        ->select('live_items.id', 'live_items.item_id', 'live_items.live_id', 'live_items.video_cut_path')
                        ->get();

                    foreach ($candidateRows as $cr) {
                        $rel = $this->normalizePublicPath($cr->video_cut_path);
                        $official = $activeMediaVideoByItem[$cr->item_id] ?? null;

                        if (!$rel || !$official || $rel === $official || isset($allActiveMediaPaths[$rel])) {
                            continue;
                        }

                        $fullPath = Storage::disk('public')->path($rel);
                        if (File::exists($fullPath)) {
                            $mtime = Carbon::createFromTimestamp(filemtime($fullPath));
                            if ($mtime->gt(Carbon::now()->subHours(24))) {
                                continue;
                            }
                            $sz = File::size($fullPath);
                            if (!$dryRun) {
                                File::delete($fullPath);
                            }
                            $supersededBytes += $sz;
                            $supersededDeleted++;
                            $processedPaths[$fullPath] = true;
                        }

                        if (!$dryRun) {
                            DB::table('live_items')
                                ->where('id', $cr->id)
                                ->update([
                                    'video_cut_path' => null,
                                    'video_cut_url' => null,
                                    'video_cut_filename' => null,
                                    'video_cut_status' => 'replaced',
                                    'updated_at' => Carbon::now(),
                                ]);
                        }
                    }
                }

                $this->info("Cortes antigos substituidos removidos: {$supersededDeleted} (" . $this->formatBytes($supersededBytes) . ")");
                $totalBytesFreed += $supersededBytes;
                $totalFilesDeleted += $supersededDeleted;

                // 3B. Arquivos .mp4 orfaos em live_cuts nao referenciados nem em live_items nem em item_media (> 24h)
                $this->info("Verificando cortes .mp4 orfaos em {$cutsDir}...");

                $activeCutPaths = DB::table('live_items')
                    ->whereNotNull('video_cut_path')
                    ->where('video_cut_path', '!=', '')
                    ->pluck('video_cut_path')
                    ->map(fn($p) => $this->normalizePublicPath($p))
                    ->filter()
                    ->flip()
                    ->toArray();

                $allCutFiles = File::allFiles($cutsDir);
                $this->info("Total de arquivos em live_cuts: " . count($allCutFiles));

                $orphanedCutsCount = 0;
                $orphanedCutsBytes = 0;

                foreach ($allCutFiles as $cutFile) {
                    if (strtolower($cutFile->getExtension()) !== 'mp4') {
                        continue;
                    }
                    if (isset($processedPaths[$cutFile->getPathname()])) {
                        continue;
                    }

                    $relative = 'live_cuts/' . str_replace('\\', '/', $cutFile->getRelativePathname());
                    $mtime = Carbon::createFromTimestamp($cutFile->getMTime());

                    // Ignorar arquivos criados nas ultimas 24 horas
                    if ($mtime->gt(Carbon::now()->subHours(24))) {
                        continue;
                    }

                    if (!isset($activeCutPaths[$relative]) && !isset($allActiveMediaPaths[$relative])) {
                        $size = $cutFile->getSize();
                        if (!$dryRun) {
                            File::delete($cutFile->getPathname());
                        }
                        $orphanedCutsCount++;
                        $orphanedCutsBytes += $size;
                        $processedPaths[$cutFile->getPathname()] = true;
                    }
                }

                $this->info("Cortes .mp4 orfaos removidos: {$orphanedCutsCount} (" . $this->formatBytes($orphanedCutsBytes) . ")");
                $totalBytesFreed += $orphanedCutsBytes;
                $totalFilesDeleted += $orphanedCutsCount;
            }
        }

        // 4. Cortes de itens com PEDIDO ativo ou status definitivo (PRESERVA 100% itens em sacolinha!)
        if ($cleanSoldCuts) {
            $this->info("Verificando cortes de itens com pedido ativo ou status definitivo (preservando sacolinhas)...");

            // 4A. Itens em pedido ativo
            $soldByPedido = DB::table('live_items')
                ->join('lives', 'live_items.live_id', '=', 'lives.id')
                ->join('items_pedido', function ($join) {
                    $join->on('live_items.item_id', '=', 'items_pedido.item_id')
                         ->where('items_pedido.status_item', '=', 'ativo');
                })
                ->join('pedidos', function ($join) {
                    $join->on('items_pedido.pedido_id', '=', 'pedidos.id')
                         ->where('pedidos.status_pedido', '!=', 'cancelado');
                })
                ->whereNotNull('live_items.video_cut_path')
                ->where('live_items.video_cut_path', '!=', '')
                ->where(function ($q) {
                    $q->where('lives.ativo', 0)->orWhereNull('lives.ativo');
                })
                ->select('live_items.id', 'live_items.item_id', 'live_items.video_cut_path', 'live_items.live_id')
                ->distinct()
                ->get();

            // 4B. Itens com status definitivo (vendido, devolvido, indisponivel) sem sacolinha aberta
            $soldByStatus = DB::table('live_items')
                ->join('lives', 'live_items.live_id', '=', 'lives.id')
                ->join('items', 'live_items.item_id', '=', 'items.id')
                ->whereIn('items.status', ['vendido', 'devolvido', 'indisponivel'])
                ->whereNotExists(function ($sq) {
                    $sq->select(DB::raw(1))
                       ->from('sacolinhas')
                       ->whereColumn('sacolinhas.item_id', 'live_items.item_id')
                       ->whereIn('sacolinhas.status', ['aberta', 'live', 'sacolinha']);
                })
                ->whereNotNull('live_items.video_cut_path')
                ->where('live_items.video_cut_path', '!=', '')
                ->where(function ($q) {
                    $q->where('lives.ativo', 0)->orWhereNull('lives.ativo');
                })
                ->select('live_items.id', 'live_items.item_id', 'live_items.video_cut_path', 'live_items.live_id')
                ->distinct()
                ->get();

            $soldItems = $soldByPedido->concat($soldByStatus)->unique('id')->values();
            $this->info("Encontrados {$soldItems->count()} cortes elegiveis para limpeza (pedidos: {$soldByPedido->count()}, status definitivo: {$soldByStatus->count()}).");

            $soldCutsDeleted = 0;
            $soldCutsBytes = 0;

            foreach ($soldItems as $item) {
                $relative = $this->normalizePublicPath($item->video_cut_path);
                if (!$relative) {
                    continue;
                }
                $fullPath = Storage::disk('public')->path($relative);

                if (File::exists($fullPath) && !isset($processedPaths[$fullPath])) {
                    $fileSize = File::size($fullPath);
                    if (!$dryRun) {
                        File::delete($fullPath);
                    }
                    $soldCutsBytes += $fileSize;
                    $soldCutsDeleted++;
                    $processedPaths[$fullPath] = true;
                }

                if (!$dryRun) {
                    DB::table('live_items')
                        ->where('id', $item->id)
                        ->update([
                            'video_cut_path' => null,
                            'video_cut_url' => null,
                            'video_cut_filename' => null,
                            'video_cut_status' => 'sold_cleaned',
                            'updated_at' => Carbon::now(),
                        ]);

                    // Limpa apenas a URL de video em item_media (mantendo thumbnail_url para historico/capa)
                    if (\Illuminate\Support\Facades\Schema::hasTable('item_media')) {
                        DB::table('item_media')
                            ->where('item_id', $item->item_id)
                            ->where('media_type', 'video')
                            ->where(function ($q) use ($relative) {
                                $q->where('url', $relative)
                                  ->orWhere('url', '/' . $relative)
                                  ->orWhere('url', '/storage/' . $relative);
                            })
                            ->update([
                                'url' => '',
                                'updated_at' => Carbon::now(),
                            ]);
                    }
                }
            }

            $this->info("Cortes de itens com pedido/vendidos removidos: {$soldCutsDeleted} (" . $this->formatBytes($soldCutsBytes) . ")");
            $totalBytesFreed += $soldCutsBytes;
            $totalFilesDeleted += $soldCutsDeleted;
        }

        // 5. Miniaturas/thumbnails JPG orfas em live_cuts (> 48h e nao referenciadas em lugar nenhum)
        if ($cleanOrphanThumbs) {
            $cutsDir = Storage::disk('public')->path('live_cuts');
            if (File::isDirectory($cutsDir)) {
                $this->info("Verificando miniaturas/imagens orfas em {$cutsDir}...");

                $protectedImages = [];

                // 5A. Todas as capas em items.image (inclui loja, sacolinha e pedidos!)
                DB::table('items')
                    ->whereNotNull('image')
                    ->where('image', 'like', '%live_cuts/%')
                    ->pluck('image')
                    ->each(function ($p) use (&$protectedImages) {
                        $norm = $this->normalizePublicPath($p);
                        if ($norm) $protectedImages[$norm] = true;
                    });

                // 5B. Todas as URLs e thumbnails em item_media
                if (\Illuminate\Support\Facades\Schema::hasTable('item_media')) {
                    DB::table('item_media')
                        ->where(function ($q) {
                            $q->where('thumbnail_url', 'like', '%live_cuts/%')
                              ->orWhere('url', 'like', '%live_cuts/%');
                        })
                        ->select('url', 'thumbnail_url')
                        ->get()
                        ->each(function ($m) use (&$protectedImages) {
                            $n1 = $this->normalizePublicPath($m->url);
                            $n2 = $this->normalizePublicPath($m->thumbnail_url);
                            if ($n1) $protectedImages[$n1] = true;
                            if ($n2) $protectedImages[$n2] = true;
                        });
                }

                // 5C. Todas as thumbnail_candidates de cortes ainda ativos ou lives recentes (ultimos 14 dias)
                if (\Illuminate\Support\Facades\Schema::hasColumn('live_items', 'thumbnail_candidates')) {
                    $recentCutoff = Carbon::now()->subDays(14);
                    DB::table('live_items')
                        ->whereNotNull('thumbnail_candidates')
                        ->where('thumbnail_candidates', '!=', '')
                        ->where(function ($q) use ($recentCutoff) {
                            $q->where(function ($sq) {
                                $sq->whereNotNull('video_cut_path')
                                   ->where('video_cut_path', '!=', '');
                            })->orWhere('updated_at', '>=', $recentCutoff);
                        })
                        ->pluck('thumbnail_candidates')
                        ->each(function ($json) use (&$protectedImages) {
                            $arr = json_decode($json, true);
                            if (!is_array($arr)) return;
                            foreach ($arr as $c) {
                                $raw = is_array($c) ? ($c['path'] ?? ($c['url'] ?? null)) : (is_string($c) ? $c : null);
                                $norm = $this->normalizePublicPath($raw);
                                if ($norm) $protectedImages[$norm] = true;
                            }
                        });
                }

                $orphanThumbsDeleted = 0;
                $orphanThumbsBytes = 0;

                foreach (File::allFiles($cutsDir) as $file) {
                    $ext = strtolower($file->getExtension());
                    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        continue;
                    }
                    $mtime = Carbon::createFromTimestamp($file->getMTime());
                    if ($mtime->gt(Carbon::now()->subHours(48))) {
                        continue;
                    }

                    $relative = 'live_cuts/' . str_replace('\\', '/', $file->getRelativePathname());
                    if (!isset($protectedImages[$relative])) {
                        $sz = $file->getSize();
                        if (!$dryRun) {
                            File::delete($file->getPathname());
                        }
                        $orphanThumbsBytes += $sz;
                        $orphanThumbsDeleted++;
                    }
                }

                $this->info("Miniaturas orfas removidas: {$orphanThumbsDeleted} (" . $this->formatBytes($orphanThumbsBytes) . ")");
                $totalBytesFreed += $orphanThumbsBytes;
                $totalFilesDeleted += $orphanThumbsDeleted;
            }
        }

        $this->info("Limpeza finalizada com sucesso!");
        $this->info("Total de arquivos removidos: {$totalFilesDeleted}");
        $this->info("Espaco total liberado: " . $this->formatBytes($totalBytesFreed));

        return Command::SUCCESS;
    }

    private function formatBytes($bytes, $precision = 2)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
