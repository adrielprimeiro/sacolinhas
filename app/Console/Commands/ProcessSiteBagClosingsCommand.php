<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\LiveClosingFiveFlowsService;
use App\Services\Whatsapp\MetaWhatsappCloudService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessSiteBagClosingsCommand extends Command
{
    protected $signature = 'whatsapp:process-site-bag-closings
        {--dry-run : Apenas simula sem enviar mensagens}';

    protected $description = 'Dispara automaticamente o fechamento no WhatsApp (template resumo_sacolinha_site_v2) 15 min após a cliente separar peças no site (Exclusivo Matriz).';

    public function handle(LiveClosingFiveFlowsService $flows): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $nowBrt = now('America/Sao_Paulo');
        $horaMin = (int) $nowBrt->format('Hi');

        // Horário comercial respeitoso: 08:00 às 21:30 BRT
        if (!$dryRun && ($horaMin < 800 || $horaMin > 2130)) {
            $this->info("Fora do horário comercial ({$nowBrt->format('H:i')} BRT). Aguardando 08:00.");
            return self::SUCCESS;
        }

        // Busca clientes Matriz com itens abertos adicionados pelo SITE (live_id = 1)
        // cujo último item do site foi adicionado entre 15 minutos e 48 horas atrás
        $cutoffRecent = now()->subMinutes(15);
        $cutoffOld = now()->subHours(48);

        $candidates = DB::table('sacolinhas as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.status', '!=', 'pedido')
            ->where('s.live_id', 1)
            ->where(function ($q) {
                $q->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            })
            ->where(function ($q) {
                $q->where('u.brecho_id', 1)->orWhereNull('u.brecho_id');
            })
            ->groupBy('s.user_id', 'u.name', 'u.whatsapp', 'u.phone', 'u.telefone_principal', 'u.telefone_2')
            ->havingRaw('MAX(s.add_at) <= ?', [$cutoffRecent])
            ->havingRaw('MAX(s.add_at) >= ?', [$cutoffOld])
            ->selectRaw('
                s.user_id,
                u.name,
                u.whatsapp,
                u.phone,
                u.telefone_principal,
                u.telefone_2,
                MAX(s.add_at) as last_site_add_at,
                SUM(COALESCE(s.quantity, 1)) as site_qtd
            ')
            ->get();

        $checked = 0;
        $sent = 0;
        $skipped = 0;

        foreach ($candidates as $c) {
            $checked++;
            $userId = (int) $c->user_id;
            $lastSiteAdd = Carbon::parse($c->last_site_add_at);

            $rawPhone = $c->whatsapp ?: ($c->phone ?: ($c->telefone_principal ?: $c->telefone_2));
            $phoneDigits = MetaWhatsappCloudService::normalizeBrazilPhone((string) $rawPhone);
            if (strlen($phoneDigits) < 10) {
                $skipped++;
                $this->line("  [SKIP] #{$userId} {$c->name} — sem telefone válido");
                continue;
            }

            // 1) Calcula total da sacolinha aberta + saldo em carteira (pula se já estiver 100% paga)
            $totalSacola = (float) (DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('status', '!=', 'pedido')
                ->where(function ($q) {
                    $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                })
                ->selectRaw('COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as total')
                ->value('total') ?? 0);

            $saldoCarteira = (float) (DB::table('conta_corrente')
                ->where('user_id', $userId)
                ->orderByDesc('data_movimentacao')
                ->orderByDesc('id')
                ->value('saldo_atual') ?? 0);

            if ($totalSacola <= 0.01 || $saldoCarteira >= ($totalSacola - 0.01)) {
                $skipped++;
                $this->line("  [SKIP] #{$userId} {$c->name} — sacolinha já quitada (total={$totalSacola}, saldo={$saldoCarteira})");
                continue;
            }

            // 2) Evita duplicidade: pula se já recebeu mensagem de fechamento/confirmação do site após o último item
            //    OU já recebeu template de fechamento do site nas últimas 24h
            $alreadyNotified = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('account_sid', 'meta_cloud')
                ->where('direction', 'outbound')
                ->where('status', '!=', 'failed')
                ->where(function ($q) use ($lastSiteAdd) {
                    $q->where(function ($q1) use ($lastSiteAdd) {
                        $q1->whereIn('message_type', ['first', 'second', 'site_item_added'])
                           ->where('created_at', '>=', $lastSiteAdd);
                    })->orWhere(function ($q2) {
                        $q2->where('message_type', 'first')
                           ->whereNull('live_id')
                           ->where('created_at', '>=', now()->subHours(24));
                    });
                })
                ->exists();

            if ($alreadyNotified) {
                $skipped++;
                $this->line("  [SKIP] #{$userId} {$c->name} — já notificada após o último item do site");
                continue;
            }

            if ($dryRun) {
                $sent++;
                $this->line(sprintf(
                    '  [DRY-RUN ENVIA] #%d %s (%s) — %d peça(s) site | total sacola R$ %s | último item %s',
                    $userId,
                    $c->name,
                    $phoneDigits,
                    (int) $c->site_qtd,
                    number_format($totalSacola, 2, ',', '.'),
                    $lastSiteAdd->format('d/m H:i')
                ));
                continue;
            }

            $res = $flows->sendSiteBagClosing($userId);
            if (!empty($res['success'])) {
                $sent++;
                $this->line("  [ENVIADO] #{$userId} {$c->name} (mode=" . ($res['mode'] ?? '?') . ')');
                Log::info('ProcessSiteBagClosings: fechamento automático enviado.', [
                    'user_id' => $userId,
                    'mode'    => $res['mode'] ?? null,
                ]);
            } else {
                $skipped++;
                $this->warn("  [ERRO] #{$userId} {$c->name}: " . ($res['error'] ?? 'Falha desconhecida'));
            }
        }

        $this->info(sprintf(
            'Site Bag Closings (%s | %s BRT): checadas=%d | enviadas=%d | puladas=%d',
            $dryRun ? 'DRY-RUN' : 'LIVE',
            $nowBrt->format('H:i'),
            $checked,
            $sent,
            $skipped
        ));

        return self::SUCCESS;
    }
}
