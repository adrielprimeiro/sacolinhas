<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MelissaCatalogItem;
use App\Models\MelissaGradeBatch;
use App\Models\MelissaGradeBatchItem;
use App\Services\MelissaGradeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MelissaGradeController extends Controller
{
    public function __construct(protected MelissaGradeService $service)
    {
    }

    protected function ensureMatrizOnly(): void
    {
        $user = auth()->user();
        if (!$user || $user->isBrechoParceiro()) {
            abort(403, 'Acesso restrito à Minha Mania (Matriz).');
        }
    }

    public function index()
    {
        $this->ensureMatrizOnly();

        $catalogTotal = MelissaCatalogItem::where('is_memory', false)->count();
        $memoryTotal = MelissaCatalogItem::where('is_memory', true)->count();
        $lastSync = MelissaCatalogItem::where('is_memory', false)->max('last_synced_at');
        $lensConfigured = $this->service->isLensConfigured();

        $batches = MelissaGradeBatch::withCount([
            'items',
            'items as confirmados_count' => fn ($q) => $q->where('confirmado', true),
            'items as divergencias_count' => fn ($q) => $q->where('grade_divergencia', true),
        ])->orderByDesc('created_at')->limit(20)->get();

        $defaultSheetUrl = MelissaGradeBatch::whereNotNull('google_sheet_url')
            ->latest('id')
            ->value('google_sheet_url')
            ?: 'https://docs.google.com/spreadsheets/d/1mgvw3hQDPMqqK_afI-AIGu6OMfif6nJ0fql-9bbrrh8/edit?gid=0#gid=0';

        return view('admin.melissa-grade.index', compact(
            'catalogTotal',
            'memoryTotal',
            'lastSync',
            'lensConfigured',
            'batches',
            'defaultSheetUrl'
        ));
    }

    public function syncCatalog(Request $request)
    {
        $this->ensureMatrizOnly();
        set_time_limit(600);

        try {
            $summary = $this->service->syncCatalog($request->boolean('force'));
            return response()->json([
                'success' => true,
                'summary' => $summary,
                'message' => sprintf(
                    'Catálogo atualizado em %.1fs (%d modelos no índice, %d na memória visual).',
                    $summary['elapsed_seconds'] ?? 0,
                    $summary['index_total'] ?? 0,
                    $summary['memory_total'] ?? 0
                ),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function uploadBatch(Request $request)
    {
        $this->ensureMatrizOnly();
        set_time_limit(300);

        $request->validate([
            'titulo'           => 'nullable|string|max:200',
            'google_sheet_url' => 'nullable|string|max:500',
            'images'           => 'required|array|min:1|max:120',
            'images.*'         => 'required|file|mimes:jpg,jpeg,png,webp|max:10240',
        ], [
            'images.required' => 'Selecione pelo menos um print de grade para processar.',
        ]);

        try {
            $batch = $this->service->processUploadedBatch(
                $request->file('images'),
                $request->input('titulo') ?: ('Lote Continente ' . now()->format('d/m/Y H:i')),
                auth()->id(),
                $request->input('google_sheet_url')
            );

            return redirect()
                ->route('admin.melissa-grade.show', $batch)
                ->with('success', "Lote processado! Confira os {$batch->total_imagens} itens abaixo ({$batch->total_pares} pares).");
        } catch (\Throwable $e) {
            return redirect()
                ->route('admin.melissa-grade.index')
                ->with('error', 'Erro ao processar lote: ' . $e->getMessage());
        }
    }

    public function show(MelissaGradeBatch $batch)
    {
        $this->ensureMatrizOnly();

        $batch->load('items');
        $sizeCols = $this->service->collectSizeColumns($batch->items);
        $lensConfigured = $this->service->isLensConfigured();
        $catalogTotal = MelissaCatalogItem::count();
        $memoryTotal = MelissaCatalogItem::where('is_memory', true)->count();

        $defaultSheetUrl = $batch->google_sheet_url
            ?: (MelissaGradeBatch::whereNotNull('google_sheet_url')->latest('id')->value('google_sheet_url')
                ?: 'https://docs.google.com/spreadsheets/d/1mgvw3hQDPMqqK_afI-AIGu6OMfif6nJ0fql-9bbrrh8/edit?gid=0#gid=0');

        return view('admin.melissa-grade.show', compact(
            'batch',
            'sizeCols',
            'lensConfigured',
            'catalogTotal',
            'memoryTotal',
            'defaultSheetUrl'
        ));
    }

    public function updateItem(Request $request, MelissaGradeBatchItem $item)
    {
        $this->ensureMatrizOnly();

        $data = $request->validate([
            'catalog_item_id'   => 'nullable|integer|exists:melissa_catalog_items,id',
            'modelo'            => 'nullable|string|max:255',
            'codigo_ref'        => 'nullable|string|max:24',
            'cor'               => 'nullable|string|max:150',
            'preco_site'        => 'nullable|numeric|min:0',
            'product_url'       => 'nullable|string|max:600',
            'matched_image_url' => 'nullable|string|max:600',
            'match_source'      => 'nullable|string|max:30',
            'match_confidence'  => 'nullable|numeric|min:0|max:100',
            'grade_json'        => 'nullable|array',
            'confirmado'        => 'nullable|boolean',
        ]);

        if (isset($data['grade_json']) && is_array($data['grade_json'])) {
            $cleanGrade = [];
            foreach ($data['grade_json'] as $sz => $qty) {
                $cleanGrade[trim((string) $sz)] = max(0, (int) $qty);
            }
            $calc = array_sum($cleanGrade);
            $data['grade_json'] = $cleanGrade;
            $data['grade_total_calculado'] = $calc;
            $data['grade_divergencia'] = ($item->grade_total_lido > 0 && $calc !== $item->grade_total_lido);
        }

        $item->update($data);
        $item->batch->recalculateTotals();
        $item->batch->refresh();

        return response()->json([
            'success'               => true,
            'item'                  => $item->fresh(),
            'batch_total_pares'     => $item->batch->total_pares,
            'batch_valor_total_ref' => $item->batch->valor_total_ref,
        ]);
    }

    public function searchCatalog(Request $request)
    {
        $this->ensureMatrizOnly();

        $q = trim((string) $request->input('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['items' => []]);
        }

        $items = MelissaCatalogItem::query()
            ->where(function ($sub) use ($q) {
                $sub->where('codigo_ref', 'like', "%{$q}%")
                    ->orWhere('modelo', 'like', "%{$q}%")
                    ->orWhere('cor', 'like', "%{$q}%")
                    ->orWhere('nome_completo', 'like', "%{$q}%");
            })
            ->orderByDesc('is_memory')
            ->orderByDesc('times_matched')
            ->limit(25)
            ->get()
            ->map(fn ($c) => [
                'id'                => $c->id,
                'codigo_ref'        => $c->codigo_ref,
                'modelo'            => $c->modelo,
                'cor'               => $c->cor,
                'preco_site'        => $c->preco_site,
                'product_url'       => $c->product_url,
                'display_image_url' => $c->display_image_url,
                'is_memory'         => $c->is_memory,
            ]);

        return response()->json(['items' => $items]);
    }

    public function searchLens(MelissaGradeBatchItem $item)
    {
        $this->ensureMatrizOnly();

        $result = $this->service->searchLensForItem($item);
        return response()->json($result, !empty($result['ok']) ? 200 : 422);
    }

    public function memorizeBatch(MelissaGradeBatch $batch)
    {
        $this->ensureMatrizOnly();
        set_time_limit(180);

        try {
            $items = $batch->items()->whereNotNull('modelo')->where('modelo', '!=', '')->get();
            $res = $this->service->memorizeItems($items);

            return response()->json([
                'success' => true,
                'result'  => $res,
                'message' => sprintf(
                    '%d modelos memorizados na base visual! Na próxima semana o reconhecimento será instantâneo.',
                    $res['memorized'] ?? 0
                ),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function exportXlsx(MelissaGradeBatch $batch)
    {
        $this->ensureMatrizOnly();

        $path = $this->service->exportBatchToXlsx($batch);
        $downloadName = 'grade_melissa_lote_' . $batch->id . '_' . now()->format('Ymd') . '.xlsx';

        return response()->download($path, $downloadName)->deleteFileAfterSend(true);
    }

    public function exportCsv(MelissaGradeBatch $batch): StreamedResponse
    {
        $this->ensureMatrizOnly();

        $items = $batch->items()->get();
        $sizeCols = $this->service->collectSizeColumns($items);
        $filename = 'grade_melissa_lote_' . $batch->id . '_' . now()->format('Ymd') . '.csv';

        return response()->streamDownload(function () use ($items, $sizeCols) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_merge(
                ['#', 'Arquivo Imagem', 'Modelo Oficial', 'Código Ref.', 'Cor', 'Preço Site (R$)'],
                $sizeCols,
                ['Total Pares', 'Valor Total Ref. (R$)', 'Link Oficial']
            ), ';');

            foreach ($items as $it) {
                $grade = $it->grade_json ?? [];
                $preco = (float) ($it->preco_site ?? 0);
                $row = [
                    $it->ordem,
                    $it->original_filename,
                    $it->modelo ?: 'NÃO IDENTIFICADO',
                    $it->codigo_ref ?: '',
                    $it->cor ?: '',
                    number_format($preco, 2, ',', ''),
                ];
                foreach ($sizeCols as $sz) {
                    $row[] = (int) ($grade[$sz] ?? 0);
                }
                $row[] = $it->grade_total_calculado;
                $row[] = number_format($preco * $it->grade_total_calculado, 2, ',', '');
                $row[] = $it->product_url ?: '';
                fputcsv($out, $row, ';');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportGoogleSheets(Request $request, MelissaGradeBatch $batch)
    {
        $this->ensureMatrizOnly();

        $request->validate([
            'google_sheet_url' => 'required|string|max:500',
            'tab_name'         => 'nullable|string|max:100',
        ]);

        try {
            $res = $this->service->exportBatchToGoogleSheets(
                $batch,
                $request->input('google_sheet_url'),
                $request->input('tab_name') ?: 'Página1'
            );

            return response()->json([
                'success' => true,
                'result'  => $res,
                'message' => "Enviado para o Google Sheets ({$res['range']}) com sucesso!",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function destroyBatch(MelissaGradeBatch $batch)
    {
        $this->ensureMatrizOnly();

        Storage::disk('public')->deleteDirectory("melissa-grades/{$batch->id}");
        $batch->delete();

        return redirect()
            ->route('admin.melissa-grade.index')
            ->with('success', 'Lote removido com sucesso.');
    }
}
