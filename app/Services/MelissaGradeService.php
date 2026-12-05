<?php

namespace App\Services;

use App\Models\MelissaCatalogItem;
use App\Models\MelissaGradeBatch;
use App\Models\MelissaGradeBatchItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MelissaGradeService
{
    public const STANDARD_SIZES = ['33/34', '35', '36', '37', '38', '39/40', '41', '42'];

    protected function pythonBin(): string
    {
        $default = PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
        return env('PYTHON_BIN', $default);
    }

    protected function scriptPath(): string
    {
        return base_path('scripts/melissa_grade_engine.py');
    }

    public function isLensConfigured(): bool
    {
        return !empty(env('SERPAPI_KEY'))
            || !empty(env('SERPAPI_API_KEY'))
            || !empty(env('SEARCHAPI_KEY'))
            || !empty(env('SEARCHAPI_API_KEY'));
    }

    /**
     * Sincroniza catálogo Melissa (Menina Shoes VTEX) + atualiza embeddings + upsert no MySQL.
     */
    public function syncCatalog(bool $forceReembed = false): array
    {
        $cmd = [$this->pythonBin(), $this->scriptPath(), 'sync-catalog'];
        if ($forceReembed) {
            $cmd[] = '--force-reembed';
        }

        $result = Process::timeout(600)->run($cmd);
        if (!$result->successful()) {
            Log::error('Melissa sync-catalog falhou', [
                'exit'   => $result->exitCode(),
                'stderr' => $result->errorOutput(),
                'stdout' => $result->output(),
            ]);
            throw new \RuntimeException('Falha ao sincronizar catálogo: ' . trim($result->errorOutput() ?: $result->output()));
        }

        $summary = $this->decodeLastJsonLine($result->output());
        if (!$summary || empty($summary['ok'])) {
            throw new \RuntimeException('Retorno inválido do motor de catálogo: ' . $result->output());
        }

        $imported = $this->importManifestToDatabase($summary['manifest_path'] ?? storage_path('app/melissa_catalog/last_sync_manifest.json'));
        $summary['db_upserted'] = $imported;
        $summary['db_total'] = MelissaCatalogItem::count();
        $summary['db_memory_total'] = MelissaCatalogItem::where('is_memory', true)->count();

        return $summary;
    }

    /**
     * Importa o JSON de manifesto gerado pelo Python para melissa_catalog_items (cumulativo: nunca apaga antigos).
     */
    public function importManifestToDatabase(string $manifestPath): int
    {
        if (!file_exists($manifestPath)) {
            return 0;
        }

        $items = json_decode(file_get_contents($manifestPath), true);
        if (!is_array($items)) {
            return 0;
        }

        $now = now();
        $count = 0;

        foreach (array_chunk($items, 200) as $chunk) {
            $rows = [];
            foreach ($chunk as $it) {
                if (empty($it['external_id']) || empty($it['modelo'])) {
                    continue;
                }
                $rows[] = [
                    'source'           => $it['source'] ?? 'meninashoes',
                    'external_id'      => $it['external_id'],
                    'codigo_ref'       => $it['codigo_ref'] ?: null,
                    'modelo'           => Str::limit($it['modelo'], 255, ''),
                    'cor'              => !empty($it['cor']) ? Str::limit($it['cor'], 150, '') : null,
                    'cor_codigo'       => $it['cor_codigo'] ?: null,
                    'nome_completo'    => !empty($it['nome_completo']) ? Str::limit($it['nome_completo'], 255, '') : null,
                    'preco_site'       => $it['preco_site'] ?? null,
                    'product_url'      => $it['product_url'] ?: null,
                    'image_url'        => $it['image_url'] ?: null,
                    'local_image_path' => $it['local_image_path'] ?: null,
                    'has_embedding'    => true,
                    'is_memory'        => false,
                    'last_synced_at'   => $now,
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ];
            }

            if ($rows) {
                MelissaCatalogItem::upsert(
                    $rows,
                    ['external_id'],
                    ['codigo_ref', 'modelo', 'cor', 'cor_codigo', 'nome_completo', 'preco_site', 'product_url', 'image_url', 'local_image_path', 'has_embedding', 'last_synced_at', 'updated_at']
                );
                $count += count($rows);
            }
        }

        return $count;
    }

    /**
     * Cria um lote a partir de arquivos enviados pelo formulário (ou caminhos locais) e executa o motor híbrido.
     *
     * @param UploadedFile[] $uploadedFiles
     */
    public function processUploadedBatch(array $uploadedFiles, string $titulo, ?int $userId = null, ?string $googleSheetUrl = null): MelissaGradeBatch
    {
        $batch = MelissaGradeBatch::create([
            'user_id'          => $userId,
            'titulo'           => $titulo ?: ('Lote Melissa Continente ' . now()->format('d/m/Y H:i')),
            'parceiro'         => 'Clube Melissa Continente',
            'status'           => 'processando',
            'total_imagens'    => count($uploadedFiles),
            'google_sheet_url' => $googleSheetUrl,
        ]);

        // Ordena por nome original (mantém ordem cronológica dos prints do WhatsApp)
        usort($uploadedFiles, fn ($a, $b) => strcmp($a->getClientOriginalName(), $b->getClientOriginalName()));

        $filesSpec = [];
        $dirRel = "melissa-grades/{$batch->id}";
        Storage::disk('public')->makeDirectory($dirRel);

        foreach ($uploadedFiles as $idx => $file) {
            $origName = $file->getClientOriginalName();
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpeg');
            $storedName = sprintf('print_%03d.%s', $idx + 1, $ext);
            $relPath = $file->storeAs($dirRel, $storedName, 'public');
            $absPath = Storage::disk('public')->path($relPath);

            $filesSpec[] = [
                'original_filename' => $origName,
                'rel_path'          => $relPath,
                'abs_path'          => $absPath,
            ];
        }

        return $this->runEngineOnBatch($batch, $filesSpec);
    }

    /**
     * Cria e processa um lote direto de uma pasta local (útil para testes/CLI).
     */
    public function processLocalDirectory(string $dirPath, string $titulo, ?int $userId = null, ?string $googleSheetUrl = null): MelissaGradeBatch
    {
        $paths = glob(rtrim($dirPath, '/\\') . DIRECTORY_SEPARATOR . '*.{jpg,jpeg,png,webp,JPG,JPEG,PNG}', GLOB_BRACE);
        sort($paths);

        if (empty($paths)) {
            throw new \RuntimeException("Nenhuma imagem encontrada em: {$dirPath}");
        }

        $batch = MelissaGradeBatch::create([
            'user_id'          => $userId,
            'titulo'           => $titulo ?: ('Lote Local ' . now()->format('d/m/Y H:i')),
            'parceiro'         => 'Clube Melissa Continente',
            'status'           => 'processando',
            'total_imagens'    => count($paths),
            'google_sheet_url' => $googleSheetUrl,
        ]);

        $dirRel = "melissa-grades/{$batch->id}";
        Storage::disk('public')->makeDirectory($dirRel);

        $filesSpec = [];
        foreach ($paths as $idx => $srcPath) {
            $origName = basename($srcPath);
            $ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION) ?: 'jpeg');
            $storedName = sprintf('print_%03d.%s', $idx + 1, $ext);
            $relPath = "{$dirRel}/{$storedName}";
            $absPath = Storage::disk('public')->path($relPath);
            copy($srcPath, $absPath);

            $filesSpec[] = [
                'original_filename' => $origName,
                'rel_path'          => $relPath,
                'abs_path'          => $absPath,
            ];
        }

        return $this->runEngineOnBatch($batch, $filesSpec);
    }

    protected function runEngineOnBatch(MelissaGradeBatch $batch, array $filesSpec): MelissaGradeBatch
    {
        $cropOutDir = Storage::disk('public')->path("melissa-grades/{$batch->id}/crops");
        $specPath = storage_path("app/melissa_catalog/batch_{$batch->id}_input.json");
        @mkdir(dirname($specPath), 0775, true);

        file_put_contents($specPath, json_encode([
            'files'             => $filesSpec,
            'crop_out_dir'      => $cropOutDir,
            'lens_threshold'    => 82.0,
            'use_lens_fallback' => true,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $result = Process::timeout(300)->run([
            $this->pythonBin(),
            $this->scriptPath(),
            'process-batch',
            '--input-json',
            $specPath,
        ]);

        if (!$result->successful()) {
            $batch->update([
                'status'     => 'erro',
                'log_resumo' => trim($result->errorOutput() ?: $result->output()),
            ]);
            throw new \RuntimeException('Erro ao processar lote: ' . trim($result->errorOutput() ?: $result->output()));
        }

        $parsed = $this->decodeLastJsonLine($result->output());
        if (!$parsed || empty($parsed['ok'])) {
            $batch->update(['status' => 'erro', 'log_resumo' => $result->output()]);
            throw new \RuntimeException('Retorno inválido do motor de lote.');
        }

        // Lookup catalog_item_id by external_id in bulk
        $extIds = [];
        foreach ($parsed['items'] as $it) {
            foreach (($it['candidates'] ?? []) as $c) {
                if (!empty($c['external_id'])) {
                    $extIds[] = $c['external_id'];
                }
            }
        }
        $catMap = MelissaCatalogItem::whereIn('external_id', array_unique($extIds))
            ->get()
            ->keyBy('external_id');

        foreach ($parsed['items'] as $it) {
            $best = $it['best_match'] ?? null;
            $catItem = ($best && !empty($best['external_id'])) ? ($catMap[$best['external_id']] ?? null) : null;

            $candsEnriched = [];
            foreach (($it['candidates'] ?? []) as $c) {
                $cDb = !empty($c['external_id']) ? ($catMap[$c['external_id']] ?? null) : null;
                $c['catalog_item_id'] = $cDb?->id ?? ($c['catalog_item_id'] ?? null);
                $c['display_image_url'] = !empty($c['local_image_path'])
                    ? asset('storage/' . ltrim($c['local_image_path'], '/'))
                    : ($c['image_url'] ?? null);
                $candsEnriched[] = $c;
            }

            $grade = $it['grade'] ?? [];
            $tamanhos = $grade['tamanhos'] ?? [];
            $totalCalc = (int) ($grade['total_calculado'] ?? array_sum($tamanhos));
            $totalLido = (int) ($grade['total_lido'] ?? $totalCalc);

            $matchedImg = null;
            if ($best) {
                $matchedImg = !empty($best['local_image_path'])
                    ? asset('storage/' . ltrim($best['local_image_path'], '/'))
                    : ($best['image_url'] ?? null);
            }

            MelissaGradeBatchItem::create([
                'batch_id'              => $batch->id,
                'ordem'                 => (int) $it['ordem'],
                'original_filename'     => $it['original_filename'],
                'print_image_path'      => $it['print_image_path'],
                'crop_image_path'       => $it['crop_image_path'] ?? null,
                'catalog_item_id'       => $catItem?->id,
                'modelo'                => $best['modelo'] ?? null,
                'codigo_ref'            => $best['codigo_ref'] ?? null,
                'cor'                   => $best['cor'] ?? null,
                'preco_site'            => $best['preco_site'] ?? null,
                'product_url'           => $best['product_url'] ?? null,
                'matched_image_url'     => $matchedImg,
                'match_source'          => $it['match_source'] ?? 'unmatched',
                'match_confidence'      => (float) ($it['match_confidence'] ?? 0),
                'candidates_json'       => $candsEnriched,
                'grade_json'            => $tamanhos,
                'grade_total_lido'      => $totalLido,
                'grade_total_calculado' => $totalCalc,
                'grade_divergencia'     => (bool) ($grade['divergencia'] ?? ($totalCalc !== $totalLido)),
                'confirmado'            => ($it['match_confidence'] ?? 0) >= 92 && !($grade['divergencia'] ?? false),
                'memorizado'            => false,
            ]);

            if ($catItem) {
                $catItem->increment('times_matched');
            }
        }

        $batch->status = 'revisao';
        $batch->log_resumo = sprintf(
            'Processado em %.1fs | Índice local: %d itens | Lens API: %s',
            $parsed['elapsed_seconds'] ?? 0,
            $parsed['catalog_index_size'] ?? 0,
            !empty($parsed['lens_configured']) ? 'Ativa' : 'Não configurada'
        );
        $batch->save();
        $batch->recalculateTotals();

        return $batch->fresh(['items']);
    }

    /**
     * Memoriza os recortes F11 confirmados na base visual cumulativa (melissa_catalog_items + index.npz).
     */
    public function memorizeItems(iterable $batchItems): array
    {
        $entries = [];
        $memCatalogItems = [];

        foreach ($batchItems as $bi) {
            if (empty($bi->modelo) || empty($bi->crop_image_path)) {
                continue;
            }
            $cropAbs = Storage::disk('public')->path($bi->crop_image_path);
            if (!file_exists($cropAbs)) {
                continue;
            }

            // Copy crop permanently into melissa-catalog/memory/
            $slug = Str::slug(($bi->codigo_ref ?: 'noref') . '-' . $bi->modelo . '-' . ($bi->cor ?: 'cor'));
            $memKey = 'mem_' . substr(md5($slug . '_' . $bi->id), 0, 14);
            $memRel = "melissa-catalog/memory/{$memKey}.png";
            $memAbs = Storage::disk('public')->path($memRel);
            @mkdir(dirname($memAbs), 0775, true);
            copy($cropAbs, $memAbs);

            $cat = MelissaCatalogItem::updateOrCreate(
                ['external_id' => $memKey],
                [
                    'source'           => 'manual_memory',
                    'codigo_ref'       => $bi->codigo_ref ?: null,
                    'modelo'           => $bi->modelo,
                    'cor'              => $bi->cor ?: null,
                    'nome_completo'    => trim($bi->modelo . ' ' . ($bi->cor ?? '') . ' ' . ($bi->codigo_ref ?? '')),
                    'preco_site'       => $bi->preco_site,
                    'product_url'      => $bi->product_url,
                    'image_url'        => $bi->matched_image_url,
                    'local_image_path' => $memRel,
                    'has_embedding'    => true,
                    'is_memory'        => true,
                    'last_synced_at'   => now(),
                ]
            );

            $memCatalogItems[$bi->id] = $cat;
            $entries[] = [
                'key'              => $memKey,
                'catalog_item_id'  => $cat->id,
                'crop_abs_path'    => $memAbs,
                'local_image_path' => $memRel,
                'codigo_ref'       => $bi->codigo_ref,
                'modelo'           => $bi->modelo,
                'cor'              => $bi->cor,
                'preco_site'       => $bi->preco_site,
                'product_url'      => $bi->product_url,
                'image_url'        => $bi->matched_image_url,
            ];
        }

        if (empty($entries)) {
            return ['ok' => true, 'memorized' => 0];
        }

        $jsonPath = storage_path('app/melissa_catalog/learn_' . time() . '_' . Str::random(5) . '.json');
        @mkdir(dirname($jsonPath), 0775, true);
        file_put_contents($jsonPath, json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $result = Process::timeout(120)->run([
            $this->pythonBin(),
            $this->scriptPath(),
            'learn-memory',
            '--input-json',
            $jsonPath,
        ]);
        @unlink($jsonPath);

        if (!$result->successful()) {
            throw new \RuntimeException('Falha ao atualizar índice visual: ' . trim($result->errorOutput() ?: $result->output()));
        }

        foreach ($batchItems as $bi) {
            if (isset($memCatalogItems[$bi->id])) {
                $bi->update(['memorizado' => true, 'confirmado' => true]);
            }
        }

        return $this->decodeLastJsonLine($result->output()) ?? ['ok' => true, 'memorized' => count($entries)];
    }

    /**
     * Busca reversa sob demanda via Google Lens API (SerpApi / SearchApi) para 1 item.
     */
    public function searchLensForItem(MelissaGradeBatchItem $item): array
    {
        if (!$item->crop_image_path) {
            return ['ok' => false, 'configured' => $this->isLensConfigured(), 'error' => 'Recorte da foto não encontrado.'];
        }
        $cropAbs = Storage::disk('public')->path($item->crop_image_path);
        $result = Process::timeout(45)->run([
            $this->pythonBin(),
            $this->scriptPath(),
            'search-lens',
            '--image',
            $cropAbs,
        ]);

        $decoded = $this->decodeLastJsonLine($result->output());
        return $decoded ?: ['ok' => false, 'configured' => $this->isLensConfigured(), 'error' => trim($result->errorOutput() ?: $result->output())];
    }

    /**
     * Gera arquivo Excel (.xlsx) do lote e retorna o caminho absoluto.
     */
    public function exportBatchToXlsx(MelissaGradeBatch $batch): string
    {
        $items = $batch->items()->get();
        $sizeCols = $this->collectSizeColumns($items);

        $payload = [
            'titulo'    => $batch->titulo,
            'size_cols' => $sizeCols,
            'items'     => $items->map(fn ($it) => [
                'ordem'             => $it->ordem,
                'original_filename' => $it->original_filename,
                'modelo'            => $it->modelo,
                'codigo_ref'        => $it->codigo_ref,
                'cor'               => $it->cor,
                'preco_site'        => $it->preco_site ?? 0,
                'product_url'       => $it->product_url,
                'grade'             => $it->grade_json ?? [],
            ])->values()->all(),
        ];

        $inPath = storage_path("app/melissa_catalog/export_{$batch->id}.json");
        $outPath = storage_path("app/melissa_catalog/grade_melissa_lote_{$batch->id}.xlsx");
        @mkdir(dirname($inPath), 0775, true);
        file_put_contents($inPath, json_encode($payload, JSON_UNESCAPED_UNICODE));

        $result = Process::timeout(60)->run([
            $this->pythonBin(),
            $this->scriptPath(),
            'export-xlsx',
            '--input-json',
            $inPath,
            '--output',
            $outPath,
        ]);
        @unlink($inPath);

        if (!$result->successful() || !file_exists($outPath)) {
            throw new \RuntimeException('Falha ao gerar Excel: ' . trim($result->errorOutput() ?: $result->output()));
        }

        return $outPath;
    }

    /**
     * Envia o lote diretamente para uma planilha do Google Sheets (via CLI gsheets ou Google Service Account).
     */
    public function exportBatchToGoogleSheets(MelissaGradeBatch $batch, string $sheetUrl, string $tabName = 'Página1'): array
    {
        if (!preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $sheetUrl, $m)) {
            throw new \InvalidArgumentException('URL do Google Sheets inválida. Cole o link completo da planilha.');
        }
        $spreadsheetId = $m[1];
        $items = $batch->items()->get();
        $sizeCols = $this->collectSizeColumns($items);

        $header = array_merge(
            ['#', 'Arquivo Imagem', 'Modelo Oficial', 'Código Ref.', 'Cor', 'Preço Site (R$)'],
            $sizeCols,
            ['Total Pares', 'Valor Total Ref. (R$)', 'Link Oficial']
        );

        $firstSizeCol = $this->colLetter(7);
        $lastSizeCol = $this->colLetter(6 + count($sizeCols));
        $totalCol = $this->colLetter(7 + count($sizeCols));
        $valorCol = $this->colLetter(8 + count($sizeCols));
        $lastCol = $this->colLetter(9 + count($sizeCols));

        $data = [$header];
        foreach ($items as $idx => $it) {
            $rowNum = $idx + 2;
            $grade = $it->grade_json ?? [];
            $row = [
                $it->ordem,
                $it->original_filename,
                $it->modelo ?: 'NÃO IDENTIFICADO',
                $it->codigo_ref ?: '',
                $it->cor ?: '',
                (float) ($it->preco_site ?? 0),
            ];
            foreach ($sizeCols as $sz) {
                $row[] = (int) ($grade[$sz] ?? 0);
            }
            $row[] = "=SUM({$firstSizeCol}{$rowNum}:{$lastSizeCol}{$rowNum})";
            $row[] = "=F{$rowNum}*{$totalCol}{$rowNum}";
            $row[] = $it->product_url ?: '';
            $data[] = $row;
        }

        $lastDataRow = count($items) + 1;
        $totRow = ['', 'TOTAL GERAL', count($items) . ' variações', '', '', ''];
        for ($c = 0; $c < count($sizeCols); $c++) {
            $cl = $this->colLetter(7 + $c);
            $totRow[] = "=SUM({$cl}2:{$cl}{$lastDataRow})";
        }
        $totRow[] = "=SUM({$totalCol}2:{$totalCol}{$lastDataRow})";
        $totRow[] = "=SUM({$valorCol}2:{$valorCol}{$lastDataRow})";
        $totRow[] = '';
        $data[] = $totRow;

        $totalRows = count($data);
        $range = "{$tabName}!A1:{$lastCol}{$totalRows}";

        // 1) Tenta via Google Service Account se configurada (produção / Docker)
        $saPath = storage_path('app/google/service-account.json');
        if (file_exists($saPath) && class_exists(\Google\Client::class)) {
            $client = new \Google\Client();
            $client->setAuthConfig($saPath);
            $client->addScope(\Google\Service\Sheets::SPREADSHEETS);
            $service = new \Google\Service\Sheets($client);

            $body = new \Google\Service\Sheets\ValueRange(['values' => $data]);
            $service->spreadsheets_values->update($spreadsheetId, $range, $body, ['valueInputOption' => 'USER_ENTERED']);

            $batch->update(['google_sheet_url' => $sheetUrl, 'exported_at' => now(), 'status' => 'concluido']);
            return ['ok' => true, 'method' => 'service_account', 'range' => $range, 'rows' => $totalRows];
        }

        // 2) Fallback: CLI gsheets (ambiente local autenticado)
        $gsheetsBin = env('GSHEETS_BIN', 'gsheets');
        $batchFile = storage_path("app/melissa_catalog/gsheets_export_{$batch->id}.json");
        @mkdir(dirname($batchFile), 0775, true);
        file_put_contents($batchFile, json_encode([
            ['op' => 'write', 'range' => $range, 'data' => $data],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $res = Process::timeout(60)->run([$gsheetsBin, 'mutate', 'batch', $spreadsheetId, '-f', $batchFile]);
        @unlink($batchFile);

        if (!$res->successful()) {
            throw new \RuntimeException(
                'Não foi possível gravar direto no Google Sheets (verifique se storage/app/google/service-account.json ou a CLI gsheets está configurada). Detalhe: '
                . trim($res->errorOutput() ?: $res->output())
            );
        }

        $batch->update(['google_sheet_url' => $sheetUrl, 'exported_at' => now(), 'status' => 'concluido']);
        return ['ok' => true, 'method' => 'gsheets_cli', 'range' => $range, 'rows' => $totalRows];
    }

    public function collectSizeColumns($items): array
    {
        $extra = [];
        foreach ($items as $it) {
            foreach (array_keys($it->grade_json ?? []) as $sz) {
                $szStr = trim((string) $sz);
                if ($szStr === '') {
                    continue;
                }
                if (!in_array($szStr, self::STANDARD_SIZES, true) && !in_array($szStr, $extra, true)) {
                    $extra[] = $szStr;
                }
            }
        }
        return array_values(array_unique(array_merge(self::STANDARD_SIZES, $extra)));
    }

    protected function colLetter(int $colNum): string
    {
        $letter = '';
        while ($colNum > 0) {
            $mod = ($colNum - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $colNum = intdiv($colNum - $mod, 26);
        }
        return $letter;
    }

    protected function decodeLastJsonLine(string $output): ?array
    {
        $lines = array_filter(array_map('trim', explode("\n", $output)));
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $decoded = json_decode($lines[$i], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
}
