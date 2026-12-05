<?php

namespace App\Console\Commands;

use App\Services\MelissaGradeService;
use Illuminate\Console\Command;

class SyncMelissaCatalogCommand extends Command
{
    protected $signature = 'melissa:sync-catalog {--force : Recomputa todos os embeddings visuais do zero} {--import-only : Apenas importa o último manifesto JSON para o MySQL}';

    protected $description = 'Sincroniza o catálogo oficial de produtos Melissa e atualiza o índice visual (embeddings)';

    public function handle(MelissaGradeService $service): int
    {
        if ($this->option('import-only')) {
            $path = storage_path('app/melissa_catalog/last_sync_manifest.json');
            $count = $service->importManifestToDatabase($path);
            $this->info("Manifesto importado com sucesso: {$count} SKUs sincronizados no MySQL.");
            return self::SUCCESS;
        }

        $this->info('Sincronizando catálogo Melissa e gerando embeddings visuais...');
        $summary = $service->syncCatalog((bool) $this->option('force'));

        $this->info(sprintf(
            'Concluído em %.1fs | Coletados: %d | Novos embeddings: %d | Total no índice: %d (Memória: %d) | Banco: %d',
            $summary['elapsed_seconds'] ?? 0,
            $summary['fetched_total'] ?? 0,
            $summary['newly_embedded'] ?? 0,
            $summary['index_total'] ?? 0,
            $summary['memory_total'] ?? 0,
            $summary['db_total'] ?? 0
        ));

        return self::SUCCESS;
    }
}
