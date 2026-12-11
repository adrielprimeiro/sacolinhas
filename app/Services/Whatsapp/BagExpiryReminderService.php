<?php

namespace App\Services\Whatsapp;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Régua Inteligente de Avisos da Sacolinha (Prazo de 30 dias — Exclusivo Matriz).
 *
 * Marcos:
 * - day_25 (25 a 28 dias): convite leve — faltam poucos dias (pode fechar envio ou juntar mais peças).
 * - day_29 (29 a 30 dias): aviso objetivo — vence amanhã/hoje, convida a calcular o frete Jadlog .Package.
 * - day_31 (31 a 45 dias): 1 único aviso final — prazo de 30 dias concluído, convida a fechar o envio.
 *
 * Travas de segurança:
 * - Exclusivo Matriz (brecho_id NULL ou 1).
 * - Ignora admins, brechós parceiros e Clube Mania ativo (sem trava de 30 dias).
 * - Ignora sacolinhas > 45 dias (evita disparo surpresa para registros históricos muito antigos).
 * - Nunca dispara 2 marcos com menos de 48h de intervalo para a mesma cliente.
 * - Ignora quem tem pedido pendente recente (<= 3 dias) ou atendimento humano no chat nas últimas 48h.
 * - Aproveita janela gratuita de 24h da Meta (R$ 0,00) quando aberta; fora dela, usa Template UTILITY.
 */
class BagExpiryReminderService
{
    protected MetaWhatsappCloudService $cloud;

    public function __construct(MetaWhatsappCloudService $cloud)
    {
        $this->cloud = $cloud;
    }

    public function processReminders(bool $dryRun = false, ?Carbon $nowOverride = null): array
    {
        $now = ($nowOverride ? $nowOverride->copy() : now())->timezone('America/Sao_Paulo');
        $summary = [
            'enabled'         => (bool) config('services.whatsapp_cloud.bag_30d_reminders_enabled', true),
            'dry_run'         => $dryRun,
            'now_brt'         => $now->format('Y-m-d H:i:s'),
            'checked'         => 0,
            'skipped'         => 0,
            'sent_day_25'     => 0,
            'sent_day_29'     => 0,
            'sent_day_31'     => 0,
            'failed'          => 0,
            'details'         => [],
        ];

        if (!$summary['enabled'] && !$dryRun) {
            return $summary;
        }

        if (!$dryRun && !$this->cloud->isConfigured()) {
            return array_merge($summary, ['error' => 'Meta Cloud API não configurada']);
        }

        // Busca todas as sacolinhas abertas da Matriz
        $bags = DB::table('sacolinhas as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.status', '!=', 'pedido')
            ->where(function ($q) {
                $q->whereNull('s.brecho_id')->orWhere('s.brecho_id', 1);
            })
            ->whereNotNull('s.add_at')
            ->groupBy('s.user_id', 'u.name', 'u.is_admin', 'u.role', 'u.brecho_id')
            ->selectRaw('s.user_id, u.name, u.is_admin, u.role, u.brecho_id, MIN(s.add_at) as oldest_add_at, SUM(COALESCE(s.quantity, 1)) as qty, SUM(COALESCE(s.quantity, 1) * COALESCE(s.price, 0)) as total')
            ->get();

        $clubeUserIds = DB::table('clube_assinaturas')
            ->where('status', 'ativa')
            ->pluck('user_id')
            ->flip();

        foreach ($bags as $bag) {
            $userId = (int) $bag->user_id;
            $openedAt = Carbon::parse($bag->oldest_add_at)->timezone('America/Sao_Paulo');
            $ageDays = (int) $openedAt->copy()->startOfDay()->diffInDays($now->copy()->startOfDay(), false);

            // Só considera sacolinhas entre 25 e 45 dias (evita spam para registros históricos > 45d)
            if ($ageDays < 25 || $ageDays > 45) {
                continue;
            }

            $summary['checked']++;

            // Trava 1: Ignora admins, contas de teste e brechós parceiros
            $lowerName = mb_strtolower(trim((string) $bag->name));
            if (
                (int) $bag->is_admin === 1
                || in_array((string) $bag->role, ['admin', 'admin_master', 'brecho_admin'], true)
                || (!empty($bag->brecho_id) && (int) $bag->brecho_id > 1)
                || str_contains($lowerName, 'taco balaio')
                || str_contains($lowerName, 'cliente123')
            ) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Conta interna/parceira',
                ];
                continue;
            }

            // Trava 2: Clube Mania ativo não entra na cobrança de vencimento de 30 dias
            if (isset($clubeUserIds[$userId])) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Clube Mania ativo (isento da trava de 30 dias)',
                ];
                continue;
            }

            // Define marco exato
            if ($ageDays >= 25 && $ageDays <= 28) {
                $milestone = 'day_25';
            } elseif ($ageDays >= 29 && $ageDays <= 30) {
                $milestone = 'day_29';
            } else {
                $milestone = 'day_31';
            }

            $bagOpenedDate = $openedAt->format('Y-m-d');

            // Trava 3: Já recebeu este marco para esta sacolinha?
            $alreadySent = DB::table('sacolinha_expiry_reminders')
                ->where('user_id', $userId)
                ->where('bag_opened_at', $bagOpenedDate)
                ->where('milestone', $milestone)
                ->where('status', 'sent')
                ->exists();

            if ($alreadySent) {
                $summary['skipped']++;
                continue;
            }

            // Trava 4: Já recebeu QUALQUER lembrete de sacolinha nas últimas 48h?
            $recentReminder = DB::table('sacolinha_expiry_reminders')
                ->where('user_id', $userId)
                ->where('status', 'sent')
                ->where('sent_at', '>=', $now->copy()->subHours(48))
                ->exists();

            if ($recentReminder) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Já recebeu aviso de sacolinha nas últimas 48h',
                ];
                continue;
            }

            // Trava 5: Tem pedido pendente/aberto criado nos últimos 3 dias?
            $recentPendingOrder = DB::table('pedidos')
                ->where('user_id', $userId)
                ->where('created_at', '>=', $now->copy()->subDays(3))
                ->whereNotIn('status_pedido', ['cancelado'])
                ->exists();

            if ($recentPendingOrder) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Pedido recente já em andamento',
                ];
                continue;
            }

            // Trava 6: Atendente humana já conversou com a cliente nas últimas 48h?
            $recentHumanChat = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('direction', 'outbound')
                ->whereNotNull('admin_id')
                ->where('created_at', '>=', $now->copy()->subHours(48))
                ->exists();

            if ($recentHumanChat) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Atendente humana já falou com a cliente nas últimas 48h',
                ];
                continue;
            }

            $user = User::find($userId);
            if (!$user) {
                continue;
            }

            [$toPhone, $windowOpen] = $this->resolveRecipientAndWindow($user, $now);
            if ($toPhone === '') {
                $summary['skipped']++;
                $summary['details'][] = [
                    'user_id' => $userId, 'name' => $bag->name, 'days' => $ageDays,
                    'action' => 'skip', 'reason' => 'Sem telefone WhatsApp válido',
                ];
                continue;
            }

            $qty = (int) $bag->qty;
            $total = round((float) $bag->total, 2);
            $openedFmt = $openedAt->format('d/m/Y');

            $summary['details'][] = [
                'user_id'    => $userId,
                'name'       => $user->name,
                'days'       => $ageDays,
                'opened_at'  => $openedFmt,
                'qty'        => $qty,
                'total'      => $total,
                'milestone'  => $milestone,
                'mode'       => $windowOpen ? 'free_24h' : 'template',
                'action'     => $dryRun ? 'would_send' : 'send',
            ];

            if ($dryRun) {
                $summary["sent_{$milestone}"]++;
                continue;
            }

            $res = $windowOpen
                ? $this->sendFree24hInteractive($user, $toPhone, $milestone, $openedFmt, $qty, $total, $ageDays)
                : $this->sendUtilityTemplate($user, $toPhone, $milestone, $openedFmt, $qty, $total, $ageDays);

            $ok = !empty($res['success']);
            if ($ok) {
                $summary["sent_{$milestone}"]++;
                DB::table('sacolinha_expiry_reminders')->updateOrInsert(
                    [
                        'user_id'       => $userId,
                        'bag_opened_at' => $bagOpenedDate,
                        'milestone'     => $milestone,
                    ],
                    [
                        'items_count'  => $qty,
                        'bag_total'    => $total,
                        'channel_mode' => $windowOpen ? 'free_24h' : 'template',
                        'status'       => 'sent',
                        'message_sid'  => $res['message_id'] ?? null,
                        'sent_at'      => now(),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]
                );
            } else {
                $summary['failed']++;
                Log::info('BagExpiryReminderService: envio não concluído.', [
                    'user_id'   => $userId,
                    'milestone' => $milestone,
                    'mode'      => $windowOpen ? 'free_24h' : 'template',
                    'error'     => $res['error'] ?? null,
                ]);
            }
        }

        return $summary;
    }

    protected function sendFree24hInteractive(
        User $user,
        string $toPhone,
        string $milestone,
        string $openedFmt,
        int $qty,
        float $total,
        int $ageDays
    ): array {
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $pecasTxt = $qty === 1 ? '1 peça' : "{$qty} peças";
        $totalFmt = number_format($total, 2, ',', '.');
        $diasFaltam = max(1, 30 - $ageDays);

        if ($milestone === 'day_25') {
            $header = "🛍️ Sua Sacolinha completa 30 dias em breve";
            $body = "Oi, *{$primeiroNome}*! 💖\n\n"
                . "Sua sacolinha aberta em *{$openedFmt}* já está com *{$pecasTxt}* (*R$ {$totalFmt}*) e faltam *{$diasFaltam} dia(s)* para completar 30 dias.\n\n"
                . "Quer já calcular o frete (Jadlog .Package) para envio ou aproveitar as próximas lives para completar sua caixinha?";
            $buttons = [
                ['id' => 'quero_envio:0',     'title' => 'Cotar Frete/Envio'],
                ['id' => 'vou_juntar_mais:0', 'title' => 'Vou juntar mais'],
                ['id' => 'falar_equipe:0',    'title' => 'Falar com Equipe'],
            ];
            $footer = 'Prazo da sacolinha: 30 dias • Minha Mania';
        } elseif ($milestone === 'day_29') {
            $venceTxt = $ageDays >= 30 ? 'vence hoje' : 'vence amanhã';
            $header = "⏳ Sua Sacolinha {$venceTxt}!";
            $body = "Oi, *{$primeiroNome}*!\n\n"
                . "Passando para avisar que o prazo de 30 dias da sua sacolinha aberta em *{$openedFmt}* ({$pecasTxt} — *R$ {$totalFmt}*) *{$venceTxt}*.\n\n"
                . "Toque abaixo para já calcularmos o frete (Jadlog .Package) e deixar sua caixinha pronta para envio!";
            $buttons = [
                ['id' => 'quero_envio:0',  'title' => 'Cotar Frete/Envio'],
                ['id' => 'falar_equipe:0', 'title' => 'Falar com Equipe'],
            ];
            $footer = 'Minha Mania Brechó 💖';
        } else {
            $header = "📦 Prazo de 30 dias da Sacolinha concluído";
            $body = "Oi, *{$primeiroNome}*!\n\n"
                . "O prazo de 30 dias da sua sacolinha aberta em *{$openedFmt}* (*{$pecasTxt}* — *R$ {$totalFmt}*) foi concluído.\n\n"
                . "Toque abaixo para calcularmos o frete e fechar o envio da sua caixinha para liberar suas próximas compras nas lives!";
            $buttons = [
                ['id' => 'quero_envio:0',  'title' => 'Cotar Frete/Envio'],
                ['id' => 'falar_equipe:0', 'title' => 'Falar com Equipe'],
            ];
            $footer = 'Minha Mania Brechó 💖';
        }

        $res = $this->cloud->sendInteractiveButtons($toPhone, $body, $buttons, $header, $footer);

        $waUi = [
            'kind'    => 'interactive_buttons',
            'header'  => $header,
            'footer'  => $footer,
            'buttons' => array_map(fn($b) => ['type' => 'reply', 'title' => $b['title']], $buttons),
        ];

        $this->logBagReminderOutbound($user->id, $toPhone, $body, "bag_{$milestone}", $res, $waUi);

        return $res;
    }

    protected function sendUtilityTemplate(
        User $user,
        string $toPhone,
        string $milestone,
        string $openedFmt,
        int $qty,
        float $total,
        int $ageDays
    ): array {
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $totalFmt = number_format($total, 2, ',', '.');
        $templateName = (string) config('services.whatsapp_cloud.bag_reminder_template', 'aviso_sacolinha_prazo');
        $lang = (string) config('services.whatsapp_cloud.closing_lang', 'pt_BR');

        $diasFaltam = max(1, 30 - $ageDays);
        if ($milestone === 'day_25') {
            $statusMsg = "faltam {$diasFaltam} dia(s) para completar o prazo de 30 dias — você já pode fechar o envio ou aproveitar as próximas lives para completar sua caixinha";
        } elseif ($milestone === 'day_29') {
            $venceTxt = $ageDays >= 30 ? 'vence hoje' : 'vence amanhã';
            $statusMsg = "o prazo de 30 dias {$venceTxt} — já podemos calcular o frete para preparar sua caixinha";
        } else {
            $statusMsg = "o prazo de 30 dias foi concluído — precisamos fechar o envio da sua caixinha para liberar suas próximas compras";
        }

        $res = $this->cloud->sendTemplate(
            $toPhone,
            $templateName,
            [$primeiroNome, $openedFmt, (string) $qty, $totalFmt, $statusMsg],
            $lang
        );

        if (empty($res['success'])) {
            return $res;
        }

        $body = "Oi {$primeiroNome}! Atualização da sua sacolinha aberta em {$openedFmt} ({$qty} peça(s) — R$ {$totalFmt}): {$statusMsg}.\n\n"
            . "Toque abaixo para calcular o frete de envio ou falar com nossa equipe.";

        $waUi = [
            'kind'          => 'template',
            'template_name' => $templateName,
            'header'        => null,
            'footer'        => null,
            'buttons'       => [
                ['type' => 'reply', 'title' => 'Cotar Frete/Envio'],
                ['type' => 'reply', 'title' => 'Falar com Equipe'],
            ],
        ];

        $this->logBagReminderOutbound($user->id, $toPhone, $body, "bag_{$milestone}", $res, $waUi);

        return $res;
    }

    /**
     * Retorna [toPhoneDigits, window24hOpen].
     */
    protected function resolveRecipientAndWindow(User $user, Carbon $now): array
    {
        $lastInbound = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->where('account_sid', 'meta_cloud')
            ->where('direction', 'inbound')
            ->whereNotNull('wa_id')
            ->where('wa_id', '!=', '')
            ->orderByDesc('id')
            ->first(['wa_id', 'created_at']);

        if ($lastInbound && !empty($lastInbound->wa_id)) {
            $digits = preg_replace('/\D+/', '', (string) $lastInbound->wa_id);
            $windowOpen = !empty($lastInbound->created_at)
                && Carbon::parse($lastInbound->created_at)->diffInHours($now, true) < 23;
            return [$digits, $windowOpen];
        }

        $raw = (string) ($user->whatsapp ?: ($user->phone ?: ($user->telefone_principal ?: $user->telefone_2)));
        $digits = MetaWhatsappCloudService::normalizeBrazilPhone($raw);
        return [strlen($digits) >= 10 ? $digits : '', false];
    }

    protected function logBagReminderOutbound(
        int $userId,
        string $toPhone,
        string $body,
        string $messageType,
        array $res,
        array $waUi
    ): void {
        try {
            $status = !empty($res['success']) ? 'sent' : 'failed';
            $rawPayload = $res['raw'] ?? $res;
            if (!is_array($rawPayload)) {
                $rawPayload = ['meta' => $rawPayload];
            }
            $rawPayload['wa_ui'] = $waUi;

            DB::table('whatsapp_messages')->insert([
                'user_id'           => $userId,
                'live_id'           => null,
                'direction'         => 'outbound',
                'status'            => $status,
                'error_code'        => $res['error_code'] ?? null,
                'message_sid'       => $res['message_id'] ?? null,
                'account_sid'       => 'meta_cloud',
                'from'              => 'meta:' . $this->cloud->getPhoneNumberId(),
                'to'                => 'whatsapp:+' . MetaWhatsappCloudService::normalizeBrazilPhone($toPhone),
                'body'              => $body,
                'num_media'         => 0,
                'message_type'      => $messageType,
                'wa_id'             => MetaWhatsappCloudService::normalizeBrazilPhone($toPhone),
                'failed_reason'     => $status === 'failed' ? mb_substr((string) ($res['error'] ?? 'Falha Meta aviso sacolinha'), 0, 250) : null,
                'raw_payload'       => json_encode($rawPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at' => now(),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('BagExpiryReminderService logBagReminderOutbound erro: ' . $e->getMessage());
        }
    }
}
