<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\EvolutionMessageSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SyncEvolutionMessagesCommand extends Command
{
    protected $signature = 'evolution:sync-messages
                            {--days=14 : Quantidade de dias retroativos para sincronizar}
                            {--since= : Data/hora inicial explícita (ex: 2026-11-20 00:00:00)}
                            {--max-pages=30 : Máximo de páginas (100 msgs/página) a consultar na Evolution API}
                            {--dry-run : Apenas simular sem gravar no banco}';

    protected $description = 'Sincroniza mensagens faltantes e status do WhatsApp real (Evolution API) para o Chat Evolution do sistema.';

    public function handle(EvolutionMessageSyncService $syncService): int
    {
        $tz = config('app.timezone', 'America/Sao_Paulo');
        $sinceOpt = $this->option('since');
        $days = max(1, (int) $this->option('days'));
        $maxPages = max(1, (int) $this->option('max-pages'));
        $dryRun = (bool) $this->option('dry-run');

        $since = $sinceOpt
            ? Carbon::parse((string) $sinceOpt, $tz)
            : now($tz)->subDays($days);

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . "Sincronizando mensagens da Evolution API desde {$since->format('d/m/Y H:i:s')}...");

        $result = $syncService->sync($since, $maxPages, $dryRun);

        if (empty($result['success'])) {
            $this->error('Erro na sincronização: ' . ($result['error'] ?? 'Desconhecido'));
            return Command::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return Command::SUCCESS;
    }
}
