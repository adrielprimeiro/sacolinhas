<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\LiveClosingFollowupService;
use Illuminate\Console\Command;

class ProcessMetaLiveFollowupsCommand extends Command
{
    protected $signature = 'whatsapp:process-live-followups
        {--dry-run : Apenas simula sem enviar mensagens nem atualizar o banco}
        {--audit-live= : Simula as 5 travas anti-falso-devedor sobre uma live específica (somente leitura)}';

    protected $description = 'Executa a régua inteligente de 24h pós-live via Meta WhatsApp Cloud API (Exclusivo Matriz).';

    public function handle(LiveClosingFollowupService $service): int
    {
        $auditLive = $this->option('audit-live');
        if ($auditLive !== null && is_numeric($auditLive)) {
            $rows = $service->simulateLiveAudit((int) $auditLive);
            $this->info("Auditoria das 5 travas anti-falso-devedor — Live #{$auditLive} (" . count($rows) . " cliente(s)):");
            $eligible = 0;
            $paused = 0;
            foreach ($rows as $r) {
                $flag = $r['would_send'] ? 'ENVIA' : 'PAUSA';
                if ($r['would_send']) {
                    $eligible++;
                } else {
                    $paused++;
                }
                $openedTxt = $r['opened'] ? 'abriu' : 'nao_abriu';
                $this->line(sprintf(
                    "  [%s] #%d %s (%s | %s) => %s — %s",
                    $flag,
                    $r['user_id'],
                    $r['name'],
                    $r['flow'],
                    $openedTxt,
                    $r['guard_status'],
                    $r['guard_reason']
                ));
            }
            $this->info("Resumo: {$eligible} elegível(is) para lembrete | {$paused} protegida(s) pelas travas.");
            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $summary = $service->processPendingFollowups($dryRun);

        $this->info(sprintf(
            'Régua 24h (%s | %s): checadas=%d | pausadas_trava=%d | tpl_nao_abriu=%d | toque1=%d | toque2=%d | vencidas=%d | atrib_samira=%d',
            $dryRun ? 'DRY-RUN' : 'LIVE',
            $summary['now_brt'] ?? now()->format('H:i'),
            $summary['checked'] ?? 0,
            $summary['paused_by_guard'] ?? 0,
            $summary['unopened_sent'] ?? 0,
            $summary['touch1_sent'] ?? 0,
            $summary['touch2_sent'] ?? 0,
            $summary['marked_expired'] ?? 0,
            $summary['assigned_samira'] ?? 0
        ));

        foreach (($summary['details'] ?? []) as $d) {
            $this->line("  • Live #{$d['live_id']} | #{$d['user_id']} {$d['user_name']} => {$d['action']}" . (!empty($d['reason']) ? " ({$d['reason']})" : ''));
        }

        return self::SUCCESS;
    }
}
