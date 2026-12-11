<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\BagExpiryReminderService;
use Illuminate\Console\Command;

class ProcessBagExpiryRemindersCommand extends Command
{
    protected $signature = 'whatsapp:process-bag-reminders
        {--dry-run : Apenas simula sem enviar mensagens nem gravar histórico}';

    protected $description = 'Envia avisos automáticos de prazo de 30 dias da sacolinha (Dia 25, Dia 29 e Dia 31+) via Meta Cloud API (Exclusivo Matriz).';

    public function handle(BagExpiryReminderService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $summary = $service->processReminders($dryRun);

        $this->info(sprintf(
            'Avisos Sacolinha 30d (%s | %s): checadas=%d | dia25=%d | dia29=%d | dia31=%d | puladas=%d | falhas=%d',
            $dryRun ? 'DRY-RUN' : 'LIVE',
            $summary['now_brt'] ?? now()->format('H:i'),
            $summary['checked'] ?? 0,
            $summary['sent_day_25'] ?? 0,
            $summary['sent_day_29'] ?? 0,
            $summary['sent_day_31'] ?? 0,
            $summary['skipped'] ?? 0,
            $summary['failed'] ?? 0
        ));

        foreach (($summary['details'] ?? []) as $d) {
            if (($d['action'] ?? '') === 'skip') {
                $this->line(sprintf(
                    '  [PULA] #%d %s (%dd) => %s',
                    $d['user_id'],
                    $d['name'],
                    $d['days'],
                    $d['reason'] ?? ''
                ));
            } else {
                $this->line(sprintf(
                    '  [%s] #%d %s (%dd desde %s | %dp R$ %s) => %s (%s)',
                    strtoupper($d['action'] ?? 'SEND'),
                    $d['user_id'],
                    $d['name'],
                    $d['days'],
                    $d['opened_at'] ?? '-',
                    $d['qty'] ?? 0,
                    number_format((float) ($d['total'] ?? 0), 2, ',', '.'),
                    $d['milestone'] ?? '-',
                    $d['mode'] ?? '-'
                ));
            }
        }

        return self::SUCCESS;
    }
}
