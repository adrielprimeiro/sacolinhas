<?php

namespace App\Services\Whatsapp;

use App\Http\Controllers\PortalClienteController;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Régua Inteligente de 24h Pós-Live (Exclusivo Matriz — Meta Cloud API).
 *
 * Regras:
 * - Janela de silêncio absoluta (horário de Brasília): NUNCA dispara entre 21:00 e 09:00.
 * - 5 Travas anti-falso-devedor verificadas em tempo real antes de cada toque:
 *   1. Sem peças abertas da live na sacolinha
 *   2. Clube Mania ativo sem pendências
 *   3. Pagamento/crédito na conta_corrente ou pedido pago após a live
 *   4. Mídia/comprovante enviado pela cliente após a live
 *   5. Atendimento humano / clique em Falar com Equipe / pedido de ajuste ou link de cartão
 * - Grupo A (não abriu resumo / janela 24h fechada): 1 único template Utility na manhã seguinte.
 * - Grupo B (abriu resumo / janela 24h aberta = R$ 0,00):
 *   - Toque 1 (~10h+ após abrir, respeitando 09:00–20:30): lembrete leve + botões [Já paguei | Falar com Equipe | Não vou ficar]
 *   - Toque 2 (2h antes de fechar a janela 24h, antecipado p/ 19:00–20:50 se cair na noite): última chamada + mesmos 3 botões
 * - Expiradas (> 24h): não cancela peças cegamente; consolida em 1 aviso ntfy no horário comercial para a equipe.
 */
class LiveClosingFollowupService
{
    public const PIX_KEY_MATRIZ = LiveClosingFiveFlowsService::PIX_KEY_MATRIZ;

    protected MetaWhatsappCloudService $cloud;

    public function __construct(MetaWhatsappCloudService $cloud)
    {
        $this->cloud = $cloud;
    }

    /**
     * Registra o início do acompanhamento quando o Template 1 (Etapa 1) é disparado em produção.
     */
    public function registerStage1Sent(int $userId, int $liveId, int $itemsCount, float $liveTotal): void
    {
        if (!$this->isMatrizLive($liveId)) {
            return;
        }

        try {
            $resolved = PortalClienteController::resolveUserWelcomeFlow($userId, $liveId);
            $flow = (string) ($resolved['flow'] ?? 'regular');
            $isClubeExempt = ($flow === 'clube');

            $now = now();
            $existing = DB::table('live_closing_followups')
                ->where('live_id', $liveId)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                DB::table('live_closing_followups')
                    ->where('id', $existing->id)
                    ->update([
                        'flow'           => $flow,
                        'items_count'    => $itemsCount,
                        'live_total'     => round($liveTotal, 2),
                        'stage1_sent_at' => $existing->stage1_sent_at ?: $now,
                        'status'         => $isClubeExempt ? 'clube_exempt' : ($existing->status ?: 'active'),
                        'pause_reason'   => $isClubeExempt ? 'Clube Mania ativo sem pendências' : $existing->pause_reason,
                        'updated_at'     => $now,
                    ]);
                return;
            }

            DB::table('live_closing_followups')->insert([
                'live_id'        => $liveId,
                'user_id'        => $userId,
                'flow'           => $flow,
                'status'         => $isClubeExempt ? 'clube_exempt' : 'active',
                'pause_reason'   => $isClubeExempt ? 'Clube Mania ativo sem pendências' : null,
                'items_count'    => $itemsCount,
                'live_total'     => round($liveTotal, 2),
                'stage1_sent_at' => $now,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFollowupService::registerStage1Sent erro: ' . $e->getMessage(), [
                'user_id' => $userId,
                'live_id' => $liveId,
            ]);
        }
    }

    /**
     * Registra abertura do resumo (Etapa 2) e início da janela gratuita de 24h.
     */
    public function markStage2Opened(int $userId, int $liveId, string $flow): void
    {
        if (!$this->isMatrizLive($liveId)) {
            return;
        }

        try {
            $now = now();
            $isClubeExempt = ($flow === 'clube');

            $existing = DB::table('live_closing_followups')
                ->where('live_id', $liveId)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                $update = [
                    'flow'             => $flow,
                    'stage2_opened_at' => $existing->stage2_opened_at ?: $now,
                    'last_inbound_at'  => $now,
                    'updated_at'       => $now,
                ];
                if ($isClubeExempt && $existing->status === 'active') {
                    $update['status'] = 'clube_exempt';
                    $update['pause_reason'] = 'Clube Mania ativo sem pendências';
                }
                DB::table('live_closing_followups')->where('id', $existing->id)->update($update);
                return;
            }

            // Fallback caso a Etapa 2 tenha ocorrido sem registro prévio da Etapa 1
            $dadosLive = DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('live_id', $liveId)
                ->selectRaw('SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
                ->first();

            DB::table('live_closing_followups')->insert([
                'live_id'          => $liveId,
                'user_id'          => $userId,
                'flow'             => $flow,
                'status'           => $isClubeExempt ? 'clube_exempt' : 'active',
                'pause_reason'     => $isClubeExempt ? 'Clube Mania ativo sem pendências' : null,
                'items_count'      => (int) ($dadosLive?->num_items ?? 0),
                'live_total'       => round((float) ($dadosLive?->valor_total ?? 0), 2),
                'stage1_sent_at'   => $now,
                'stage2_opened_at' => $now,
                'last_inbound_at'  => $now,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFollowupService::markStage2Opened erro: ' . $e->getMessage());
        }
    }

    /**
     * Atualiza o relógio da janela gratuita de 24h sempre que a cliente interage via Meta Cloud API.
     */
    public function recordInboundActivity(int $userId, ?int $liveId = null): void
    {
        try {
            $q = DB::table('live_closing_followups')
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->where('stage1_sent_at', '>=', now()->subDays(3));

            if ($liveId) {
                $q->where('live_id', $liveId);
            }

            $q->update([
                'last_inbound_at' => now(),
                'updated_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFollowupService::recordInboundActivity erro: ' . $e->getMessage());
        }
    }

    /**
     * Pausa/encerra imediatamente followups ativos da cliente (comprovante, equipe, desistência, etc.).
     */
    public function markPaused(int $userId, ?int $liveId, string $status, string $reason): void
    {
        try {
            $q = DB::table('live_closing_followups')
                ->where('user_id', $userId)
                ->where('status', 'active');

            if ($liveId) {
                $q->where('live_id', $liveId);
            } else {
                $q->where('stage1_sent_at', '>=', now()->subDays(3));
            }

            $q->update([
                'status'       => $status,
                'pause_reason' => mb_substr($reason, 0, 250),
                'updated_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFollowupService::markPaused erro: ' . $e->getMessage());
        }
    }

    /**
     * Atribui automaticamente a conversa no /admin/chat para a Samira
     * retirar fisicamente os itens da sacolinha quando houver cancelamento/desistência/vencimento.
     */
    public function assignConversationToSamira(int $userId, ?int $liveId = null, string $reason = 'Retirada física de itens cancelados'): bool
    {
        try {
            $samiraId = (int) config('services.whatsapp_cloud.samira_admin_id', 227);
            $exists = $samiraId > 0 && DB::table('users')
                ->where('id', $samiraId)
                ->where(function ($q) {
                    $q->where('is_admin', 1)->orWhereIn('role', ['admin', 'admin_master']);
                })
                ->exists();

            if (!$exists) {
                $samiraId = (int) (DB::table('users')
                    ->where('name', 'like', '%Samira%')
                    ->where(function ($q) {
                        $q->where('is_admin', 1)->orWhereIn('role', ['admin', 'admin_master']);
                    })
                    ->value('id') ?? 0);
            }

            if ($samiraId <= 0) {
                Log::warning('LiveClosingFollowupService: usuária Samira não encontrada para atribuição automática.', [
                    'user_id' => $userId,
                    'reason'  => $reason,
                ]);
                return false;
            }

            $lastInboundAt = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('direction', 'inbound')
                ->max('created_at');

            $expiresAt = $lastInboundAt ? Carbon::parse($lastInboundAt)->addHours(24) : null;
            $now = now();

            DB::table('chat_assignments')->updateOrInsert(
                ['user_id' => $userId],
                [
                    'assigned_admin_id'    => $samiraId,
                    'assigned_by_admin_id' => $samiraId,
                    'assigned_at'          => $now,
                    'expires_at'           => $expiresAt,
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]
            );

            Log::info('LiveClosingFollowupService: conversa atribuída automaticamente à Samira para retirada física.', [
                'user_id'           => $userId,
                'live_id'           => $liveId,
                'assigned_admin_id' => $samiraId,
                'reason'            => $reason,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('LiveClosingFollowupService::assignConversationToSamira erro: ' . $e->getMessage(), [
                'user_id' => $userId,
            ]);
            return false;
        }
    }

    /**
     * Avalia as 5 travas anti-falso-devedor em tempo real.
     * Retorna null se a cliente REALMENTE segue elegível para lembrete, ou ['status' => ..., 'reason' => ...] caso deva pausar.
     */
    public function evaluateAntiFalseDebtorGuards(object $followup): ?array
    {
        $userId = (int) $followup->user_id;
        $liveId = (int) $followup->live_id;
        $since = $followup->stage1_sent_at
            ? Carbon::parse($followup->stage1_sent_at)
            : now()->subHours(24);

        // TRAVA 1 — Cliente não tem mais peças abertas daquela live na sacolinha
        $liveSacola = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as rows_cnt, COALESCE(SUM(COALESCE(quantity, 1)), 0) as qty, COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as total')
            ->first();

        $openLiveQty = (int) ($liveSacola?->qty ?? 0);
        $openLiveTotal = (float) ($liveSacola?->total ?? 0);
        if ($openLiveQty <= 0) {
            return [
                'status' => 'paid',
                'reason' => 'Sem peças pendentes desta live na sacolinha (já virou pedido ou foi removida)',
            ];
        }

        // TRAVA 2 — Clube Mania ativo sem pendências bloqueantes
        $isClubeAtivo = DB::table('clube_assinaturas')
            ->where('user_id', $userId)
            ->where('status', 'ativa')
            ->exists();

        $saldoAtual = (float) (DB::table('conta_corrente')
            ->where('user_id', $userId)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0);

        if ($isClubeAtivo && ($followup->flow ?? '') !== 'pendencies') {
            return [
                'status' => 'clube_exempt',
                'reason' => 'Clube Mania ativo (itens entram sem trava de 24h)',
            ];
        }

        // TRAVA 3 — Pagamento / crédito detectado na conta_corrente ou pedido aprovado após a live
        $sacolaAbertaTotal = (float) (DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as total')
            ->value('total') ?? $openLiveTotal);

        if ($sacolaAbertaTotal > 0 && $saldoAtual >= ($sacolaAbertaTotal - 0.50)) {
            return [
                'status' => 'paid',
                'reason' => 'Saldo em carteira (R$ ' . number_format($saldoAtual, 2, ',', '.') . ') já cobre toda a sacolinha aberta',
            ];
        }

        $creditoPosLive = (float) (DB::table('conta_corrente')
            ->where('user_id', $userId)
            ->where('tipo_movimentacao', 'credito')
            ->where('created_at', '>=', $since->copy()->subMinutes(15))
            ->sum('valor') ?? 0);

        if ($openLiveTotal > 0 && $creditoPosLive >= ($openLiveTotal * 0.90)) {
            return [
                'status' => 'paid',
                'reason' => 'Crédito de R$ ' . number_format($creditoPosLive, 2, ',', '.') . ' registrado na conta corrente após a live',
            ];
        }

        $pedidoPagoPosLive = DB::table('pedidos')
            ->where('user_id', $userId)
            ->where('created_at', '>=', $since)
            ->whereIn('status_pagamento', ['aprovado', 'pago'])
            ->exists();

        if ($pedidoPagoPosLive) {
            return [
                'status' => 'paid',
                'reason' => 'Pedido pago registrado após o fechamento da live',
            ];
        }

        // TRAVA 4 — Comprovante / mídia (imagem ou PDF) enviado pela cliente após o disparo da live
        $sentMedia = DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $since)
            ->where(function ($q) {
                $q->where('num_media', '>', 0)
                  ->orWhere(function ($q2) {
                      $q2->whereNotNull('media_url')->where('media_url', '!=', '');
                  })
                  ->orWhereIn('body', ['[image]', '[document]']);
            })
            ->exists();

        if ($sentMedia) {
            return [
                'status' => 'receipt_sent',
                'reason' => 'Cliente enviou imagem/PDF (possível comprovante) após a live',
            ];
        }

        // TRAVA 5 — Atendimento humano, clique em Falar com Equipe/Cartão, desistência ou mensagem de ajuste
        $humanReplied = DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('direction', 'outbound')
            ->whereNotNull('admin_id')
            ->where('created_at', '>=', $since)
            ->exists();

        if ($humanReplied) {
            return [
                'status' => 'human_support',
                'reason' => 'Atendente humana já respondeu a cliente no chat após a live',
            ];
        }

        $inboundAfter = DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('direction', 'inbound')
            ->where('created_at', '>=', $since)
            ->get(['message_type', 'button_payload', 'button_text', 'body']);

        $pauseKeywords = [
            'paguei', 'pago', 'comprovante', 'pix feito', 'feito', 'transferi',
            'cartão', 'cartao', 'link', 'parcel', 'retirar', 'tirar', 'cancelar',
            'não comprei', 'nao comprei', 'não pedi', 'nao pedi', 'erro',
            'amanhã', 'amanha', 'já fiz', 'ja fiz', 'aguardando',
        ];

        foreach ($inboundAfter as $m) {
            $payload = mb_strtolower(trim((string) ($m->button_payload ?? '')));
            if (str_starts_with($payload, 'confirmar_desistencia')) {
                return [
                    'status' => 'declined',
                    'reason' => 'Cliente confirmou Não vou ficar',
                ];
            }
            if (str_starts_with($payload, 'falar_equipe') || str_starts_with($payload, 'pagar_cartao')) {
                return [
                    'status' => 'human_support',
                    'reason' => 'Cliente clicou em Falar com Equipe / Cartão',
                ];
            }

            if (($m->message_type ?? '') === 'chat') {
                $txt = mb_strtolower(trim((string) ($m->body ?? '')));
                if ($txt === '' || $txt === '[reaction]') {
                    continue;
                }
                foreach ($pauseKeywords as $kw) {
                    if (str_contains($txt, $kw)) {
                        return [
                            'status' => 'human_support',
                            'reason' => "Cliente enviou mensagem de pagamento/ajuste ('{$kw}')",
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Processa todas as clientes elegíveis na régua inteligente de 24h pós-live.
     */
    public function processPendingFollowups(bool $dryRun = false, ?Carbon $nowOverride = null): array
    {
        $summary = [
            'enabled'            => (bool) config('services.whatsapp_cloud.followup_24h_enabled', true),
            'dry_run'            => $dryRun,
            'in_quiet_hours'     => false,
            'checked'            => 0,
            'paused_by_guard'    => 0,
            'unopened_sent'      => 0,
            'touch1_sent'        => 0,
            'touch2_sent'        => 0,
            'marked_expired'     => 0,
            'assigned_samira'    => 0,
            'details'            => [],
        ];

        if (!$summary['enabled'] && !$dryRun) {
            return $summary;
        }

        if (!$dryRun && !$this->cloud->isConfigured()) {
            return array_merge($summary, ['error' => 'Meta Cloud API não configurada']);
        }

        $now = ($nowOverride ? $nowOverride->copy() : now())->timezone('America/Sao_Paulo');
        $hourFloat = (int) $now->format('G') + ((int) $now->format('i') / 60.0);
        // Janela permitida para envio à cliente: 09:00 até 20:55 (horário de Brasília)
        $inQuietHours = ($hourFloat < 9.0 || $hourFloat >= 20.92);
        $summary['in_quiet_hours'] = $inQuietHours;
        $summary['now_brt'] = $now->format('Y-m-d H:i:s');

        $rows = DB::table('live_closing_followups as f')
            ->join('lives as l', 'l.id', '=', 'f.live_id')
            ->where('f.status', 'active')
            ->where('f.stage1_sent_at', '>=', $now->copy()->subDays(3))
            ->where(function ($q) {
                $q->whereNull('l.brecho_id')->orWhere('l.brecho_id', 1);
            })
            ->select('f.*')
            ->orderBy('f.id')
            ->get();

        foreach ($rows as $row) {
            $summary['checked']++;
            $user = User::find($row->user_id);
            if (!$user) {
                continue;
            }

            // 1) Roda as 5 travas anti-falso-devedor SEMPRE (mesmo no horário de silêncio)
            $guard = $this->evaluateAntiFalseDebtorGuards($row);
            if ($guard !== null) {
                $summary['paused_by_guard']++;
                $summary['details'][] = [
                    'followup_id' => $row->id,
                    'live_id'     => $row->live_id,
                    'user_id'     => $row->user_id,
                    'user_name'   => $user->name,
                    'action'      => 'paused:' . $guard['status'],
                    'reason'      => $guard['reason'],
                ];
                if (!$dryRun) {
                    DB::table('live_closing_followups')
                        ->where('id', $row->id)
                        ->update([
                            'status'       => $guard['status'],
                            'pause_reason' => mb_substr($guard['reason'], 0, 250),
                            'updated_at'   => now(),
                        ]);
                }
                continue;
            }

            $stage1At = Carbon::parse($row->stage1_sent_at)->timezone('America/Sao_Paulo');
            $hoursSinceStage1 = $stage1At->diffInMinutes($now, false) / 60.0;
            $toPhone = $this->resolveRecipientPhone($user);

            if ($toPhone === '') {
                continue;
            }

            // Recalcula dados atuais da live (caso alguma peça tenha sido editada)
            $liveStats = DB::table('sacolinhas')
                ->where('user_id', $row->user_id)
                ->where('live_id', $row->live_id)
                ->where('status', '!=', 'pedido')
                ->selectRaw('COALESCE(SUM(COALESCE(quantity, 1)), 0) as qty, COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as total')
                ->first();
            $qtdLive = (int) ($liveStats?->qty ?: $row->items_count);
            $valLive = (float) ($liveStats?->total ?: $row->live_total);

            // =================================================================
            // GRUPO A — Cliente NÃO abriu o resumo (janela 24h FECHADA)
            // =================================================================
            if (empty($row->stage2_opened_at)) {
                // Expirou após 25h (tendo recebido lembrete) ou 30h (fallback se template estava PENDING)
                if (
                    (!empty($row->unopened_reminder_sent_at) && $hoursSinceStage1 >= 25.0)
                    || $hoursSinceStage1 >= 30.0
                ) {
                    $summary['marked_expired']++;
                    $summary['details'][] = [
                        'followup_id' => $row->id,
                        'live_id'     => $row->live_id,
                        'user_id'     => $row->user_id,
                        'user_name'   => $user->name,
                        'action'      => 'expired_unopened',
                        'reason'      => 'Não abriu o resumo no prazo de 24h',
                    ];
                    if (!$dryRun) {
                        DB::table('live_closing_followups')
                            ->where('id', $row->id)
                            ->update([
                                'status'              => 'expired',
                                'pause_reason'        => 'Não abriu o resumo no prazo de 24h',
                                'expired_notified_at' => now(),
                                'updated_at'          => now(),
                            ]);
                        if ($this->assignConversationToSamira((int) $row->user_id, (int) $row->live_id, 'Prazo 24h vencido (não abriu resumo) — retirar itens')) {
                            $summary['assigned_samira']++;
                        }
                    }
                    continue;
                }

                // 1 único lembrete via Template Utility >= 10h após Stage 1 (ex: manhã seguinte às 09h)
                if (empty($row->unopened_reminder_sent_at) && !$inQuietHours && $hoursSinceStage1 >= 10.0) {
                    $summary['details'][] = [
                        'followup_id' => $row->id,
                        'live_id'     => $row->live_id,
                        'user_id'     => $row->user_id,
                        'user_name'   => $user->name,
                        'action'      => 'send_unopened_template',
                        'hours_s1'    => round($hoursSinceStage1, 1),
                    ];

                    if (!$dryRun) {
                        $res = $this->sendUnopenedReminderTemplate($user, (int) $row->live_id, $toPhone, $qtdLive, $valLive);
                        if (!empty($res['success'])) {
                            $summary['unopened_sent']++;
                            DB::table('live_closing_followups')
                                ->where('id', $row->id)
                                ->update([
                                    'unopened_reminder_sent_at' => now(),
                                    'updated_at'                => now(),
                                ]);
                        }
                    } else {
                        $summary['unopened_sent']++;
                    }
                }
                continue;
            }

            // =================================================================
            // GRUPO B — Cliente ABRIU o resumo (janela gratuita 24h ABERTA)
            // =================================================================
            $stage2At = Carbon::parse($row->stage2_opened_at)->timezone('America/Sao_Paulo');
            $lastInboundAt = !empty($row->last_inbound_at)
                ? Carbon::parse($row->last_inbound_at)->timezone('America/Sao_Paulo')
                : $stage2At;

            $hoursSinceStage2 = $stage2At->diffInMinutes($now, false) / 60.0;
            $hoursSinceInbound = $lastInboundAt->diffInMinutes($now, false) / 60.0;

            // Se a janela de 24h da Meta já fechou (>= 23h50 do último inbound) -> marca expirada sem erro 131047
            if ($hoursSinceInbound >= 23.83) {
                $summary['marked_expired']++;
                $summary['details'][] = [
                    'followup_id' => $row->id,
                    'live_id'     => $row->live_id,
                    'user_id'     => $row->user_id,
                    'user_name'   => $user->name,
                    'action'      => 'expired_opened',
                    'reason'      => 'Prazo de 24h encerrado sem confirmação de pagamento',
                ];
                if (!$dryRun) {
                    DB::table('live_closing_followups')
                        ->where('id', $row->id)
                        ->update([
                            'status'              => 'expired',
                            'pause_reason'        => 'Prazo de 24h encerrado sem confirmação de pagamento',
                            'expired_notified_at' => now(),
                            'updated_at'          => now(),
                        ]);
                    if ($this->assignConversationToSamira((int) $row->user_id, (int) $row->live_id, 'Prazo 24h vencido sem pagamento — retirar itens')) {
                        $summary['assigned_samira']++;
                    }
                }
                continue;
            }

            // Respeita janela de silêncio e não interrompe conversa ativa (< 2h da última msg da cliente)
            if ($inQuietHours || $hoursSinceInbound < 2.0) {
                continue;
            }

            // TOQUE 1 — Lembrete leve (grátis na janela 24h)
            // >= 10h desde Stage 2 (ou >= 10h desde Stage 1 para quem abriu na noite da live) e antes das 20:30
            if (
                empty($row->touch1_sent_at)
                && $hourFloat <= 20.5
                && ($hoursSinceStage2 >= 10.0 || ($hoursSinceStage1 >= 10.0 && $hoursSinceStage2 >= 6.0))
            ) {
                $summary['details'][] = [
                    'followup_id' => $row->id,
                    'live_id'     => $row->live_id,
                    'user_id'     => $row->user_id,
                    'user_name'   => $user->name,
                    'action'      => 'send_touch1',
                    'hours_in'    => round($hoursSinceInbound, 1),
                ];

                if (!$dryRun) {
                    $res = $this->sendTouch1Interactive($user, (int) $row->live_id, $toPhone, $qtdLive, $valLive, (string) ($row->flow ?? ''));
                    if (!empty($res['success'])) {
                        $summary['touch1_sent']++;
                        DB::table('live_closing_followups')
                            ->where('id', $row->id)
                            ->update([
                                'touch1_sent_at' => now(),
                                'updated_at'     => now(),
                            ]);
                    }
                } else {
                    $summary['touch1_sent']++;
                }
                continue;
            }

            // TOQUE 2 — Última chamada (grátis na janela 24h, 2h antes de fechar OU antecipado p/ 19:00–20:50 se cair de madrugada)
            if (!empty($row->touch1_sent_at) && empty($row->touch2_sent_at)) {
                $touch1At = Carbon::parse($row->touch1_sent_at)->timezone('America/Sao_Paulo');
                $hoursSinceTouch1 = $touch1At->diffInMinutes($now, false) / 60.0;

                if ($hoursSinceTouch1 < 4.0) {
                    continue;
                }

                $windowClosesAt = $lastInboundAt->copy()->addHours(24);
                $closeHourFloat = (int) $windowClosesAt->format('G') + ((int) $windowClosesAt->format('i') / 60.0);
                $closesInQuietHours = ($closeHourFloat >= 21.0 || $closeHourFloat < 9.5);

                $isNearWindowClose = ($hoursSinceInbound >= 21.5 && $hoursSinceInbound < 23.83);
                $isEveningPreempt = ($closesInQuietHours && $hourFloat >= 19.0 && $hourFloat <= 20.85 && $hoursSinceStage1 >= 18.0);

                if ($isNearWindowClose || $isEveningPreempt) {
                    $summary['details'][] = [
                        'followup_id' => $row->id,
                        'live_id'     => $row->live_id,
                        'user_id'     => $row->user_id,
                        'user_name'   => $user->name,
                        'action'      => 'send_touch2',
                        'reason'      => $isNearWindowClose ? 'near_24h_close' : 'preempt_before_21h',
                        'hours_in'    => round($hoursSinceInbound, 1),
                    ];

                    if (!$dryRun) {
                        $res = $this->sendTouch2Interactive($user, (int) $row->live_id, $toPhone, $qtdLive, $valLive, (string) ($row->flow ?? ''));
                        if (!empty($res['success'])) {
                            $summary['touch2_sent']++;
                            DB::table('live_closing_followups')
                                ->where('id', $row->id)
                                ->update([
                                    'touch2_sent_at' => now(),
                                    'updated_at'     => now(),
                                ]);
                        }
                    } else {
                        $summary['touch2_sent']++;
                    }
                }
            }
        }

        return $summary;
    }

    /**
     * Simula a avaliação das 5 travas anti-falso-devedor sobre uma live passada (apenas leitura, nunca envia nada).
     */
    public function simulateLiveAudit(int $liveId): array
    {
        $stage1Msgs = DB::table('whatsapp_messages')
            ->where('account_sid', 'meta_cloud')
            ->where('live_id', $liveId)
            ->where('direction', 'outbound')
            ->where('message_type', 'first')
            ->orderBy('id')
            ->get(['user_id', 'created_at']);

        $report = [];
        foreach ($stage1Msgs as $m) {
            $user = User::find($m->user_id);
            if (!$user) {
                continue;
            }
            $resolved = PortalClienteController::resolveUserWelcomeFlow((int) $m->user_id, $liveId);
            $stage2At = DB::table('whatsapp_messages')
                ->where('account_sid', 'meta_cloud')
                ->where('live_id', $liveId)
                ->where('user_id', $m->user_id)
                ->where('direction', 'outbound')
                ->where('message_type', 'second')
                ->min('created_at');

            $fakeRow = (object) [
                'user_id'          => $m->user_id,
                'live_id'          => $liveId,
                'flow'             => $resolved['flow'] ?? 'regular',
                'stage1_sent_at'   => $m->created_at,
                'stage2_opened_at' => $stage2At,
            ];

            $guard = $this->evaluateAntiFalseDebtorGuards($fakeRow);
            $report[] = [
                'user_id'      => $m->user_id,
                'name'         => $user->name,
                'flow'         => $resolved['flow'] ?? 'regular',
                'opened'       => !empty($stage2At),
                'would_send'   => ($guard === null),
                'guard_status' => $guard['status'] ?? 'ELIGIBLE',
                'guard_reason' => $guard['reason'] ?? ($stage2At ? 'Elegível para Toque 1/2 gratuito' : 'Elegível para Template lembrete'),
            ];
        }

        return $report;
    }

    protected function sendUnopenedReminderTemplate(User $user, int $liveId, string $toPhone, int $qtdLive, float $valLive): array
    {
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $valFmt = number_format($valLive, 2, ',', '.');
        $templateName = (string) config('services.whatsapp_cloud.reminder_template', 'lembrete_resumo_live');
        $lang = (string) config('services.whatsapp_cloud.closing_lang', 'pt_BR');

        $res = $this->cloud->sendTemplate(
            $toPhone,
            $templateName,
            [$primeiroNome, (string) $liveId, (string) $qtdLive, $valFmt],
            $lang
        );

        if (empty($res['success'])) {
            Log::info('LiveClosingFollowupService: template lembrete não enviado (pode ainda estar PENDING).', [
                'user_id' => $user->id,
                'live_id' => $liveId,
                'error'   => $res['error'] ?? null,
            ]);
            return $res;
        }

        $body = "Oi {$primeiroNome}! Passando para avisar que o resumo das suas {$qtdLive} peça(s) da Live #{$liveId} (R$ {$valFmt}) ainda está disponível.\n\n"
            . "Toque abaixo para receber seu PDF e confirmar sua sacolinha ou envio.";

        $waUi = [
            'kind'          => 'template',
            'template_name' => $templateName,
            'header'        => null,
            'footer'        => null,
            'buttons'       => [
                ['type' => 'reply', 'title' => 'Ver meu resumo'],
                ['type' => 'reply', 'title' => 'Não vou ficar'],
            ],
        ];

        $this->logFollowupOutbound($user->id, $liveId, $toPhone, $body, 'followup_unopened', $res, $waUi);

        return $res;
    }

    protected function sendTouch1Interactive(User $user, int $liveId, string $toPhone, int $qtdLive, float $valLive, string $flow): array
    {
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $pecasTxt = $qtdLive === 1 ? '1 peça' : "{$qtdLive} peças";
        $valFmt = number_format($valLive, 2, ',', '.');
        $pix = self::PIX_KEY_MATRIZ;

        $header = "⏰ Lembrete da sua Live #{$liveId}";
        $body = "Oi, *{$primeiroNome}*! 💛\n\n"
            . "Passando só para lembrar de garantir suas peças da *Live #{$liveId}* ({$pecasTxt} — *R$ {$valFmt}*).\n\n"
            . "• *PIX:* {$pix} (pode mandar o comprovante aqui mesmo!)\n"
            . "• *Cartão de crédito:* me avisa aqui que te envio o link\n\n"
            . "Se já fez o pagamento ou não for ficar com as peças, é só tocar abaixo:";

        $buttons = [
            ['id' => "ja_paguei:{$liveId}",     'title' => 'Já paguei'],
            ['id' => "falar_equipe:{$liveId}",  'title' => 'Falar com Equipe'],
            ['id' => "nao_vou_ficar:{$liveId}", 'title' => 'Não vou ficar'],
        ];
        $footer = 'Garanta suas peças dentro do prazo de 24h • Minha Mania';

        $res = $this->cloud->sendInteractiveButtons($toPhone, $body, $buttons, $header, $footer);

        $waUi = [
            'kind'    => 'interactive_buttons',
            'header'  => $header,
            'footer'  => $footer,
            'buttons' => array_map(fn($b) => ['type' => 'reply', 'title' => $b['title']], $buttons),
        ];

        $this->logFollowupOutbound($user->id, $liveId, $toPhone, $body, 'followup_touch1', $res, $waUi);

        return $res;
    }

    protected function sendTouch2Interactive(User $user, int $liveId, string $toPhone, int $qtdLive, float $valLive, string $flow): array
    {
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $pecasTxt = $qtdLive === 1 ? '1 peça' : "{$qtdLive} peças";
        $valFmt = number_format($valLive, 2, ',', '.');
        $pix = self::PIX_KEY_MATRIZ;

        $header = "⏳ Últimas horas • Live #{$liveId}";
        $body = "Oi, *{$primeiroNome}*!\n\n"
            . "Logo vence o prazo de 24h para garantir suas peças da *Live #{$liveId}* ({$pecasTxt} — *R$ {$valFmt}*). "
            . "Você ainda consegue confirmar direitinho por aqui:\n\n"
            . "• *PIX:* {$pix} (envie o comprovante aqui)\n"
            . "• *Cartão:* me pede o link por aqui\n\n"
            . "Se preferir não ficar com as peças, pode tocar em *Não vou ficar* sem problema nenhum!";

        $buttons = [
            ['id' => "ja_paguei:{$liveId}",     'title' => 'Já paguei'],
            ['id' => "falar_equipe:{$liveId}",  'title' => 'Falar com Equipe'],
            ['id' => "nao_vou_ficar:{$liveId}", 'title' => 'Não vou ficar'],
        ];
        $footer = 'Sem retorno, as peças voltam ao estoque • Minha Mania';

        $res = $this->cloud->sendInteractiveButtons($toPhone, $body, $buttons, $header, $footer);

        $waUi = [
            'kind'    => 'interactive_buttons',
            'header'  => $header,
            'footer'  => $footer,
            'buttons' => array_map(fn($b) => ['type' => 'reply', 'title' => $b['title']], $buttons),
        ];

        $this->logFollowupOutbound($user->id, $liveId, $toPhone, $body, 'followup_touch2', $res, $waUi);

        return $res;
    }

    protected function notifyTeamExpiredBatch(bool $dryRun): int
    {
        $topic = trim((string) config('services.whatsapp_cloud.ntfy_topic', ''));
        $expired = DB::table('live_closing_followups as f')
            ->join('users as u', 'u.id', '=', 'f.user_id')
            ->where('f.status', 'expired')
            ->whereNull('f.expired_notified_at')
            ->select('f.id', 'f.live_id', 'f.user_id', 'f.items_count', 'f.live_total', 'f.pause_reason', 'u.name')
            ->orderBy('f.live_id')
            ->get();

        if ($expired->isEmpty()) {
            return 0;
        }

        if ($dryRun || $topic === '') {
            return $expired->count();
        }

        $grouped = $expired->groupBy('live_id');
        $notified = 0;

        foreach ($grouped as $liveId => $items) {
            $lines = ["Prazo de 24h encerrado na Live #{$liveId} ({$items->count()} cliente(s)):"];
            foreach ($items as $it) {
                $valFmt = number_format((float) $it->live_total, 2, ',', '.');
                $lines[] = "• {$it->name} — {$it->items_count} peça(s) (R$ {$valFmt})";
            }
            $lines[] = "\nConfira no painel antes de liberar as peças ao estoque.";

            try {
                Http::withHeaders([
                    'Title'    => "Prazos 24h vencidos - Live #{$liveId}",
                    'Priority' => '4',
                    'Tags'     => 'hourglass,shopping_bags',
                    'Click'    => "https://minhamania.net/admin/sacolinhas/live?live_id={$liveId}",
                ])->withBody(implode("\n", $lines), 'text/plain; charset=utf-8')
                  ->timeout(10)
                  ->post('https://ntfy.sh/' . rawurlencode($topic));
            } catch (\Throwable $e) {
                Log::warning('LiveClosingFollowupService ntfy vencidas erro: ' . $e->getMessage());
            }

            $ids = $items->pluck('id')->all();
            DB::table('live_closing_followups')
                ->whereIn('id', $ids)
                ->update(['expired_notified_at' => now(), 'updated_at' => now()]);
            $notified += count($ids);
        }

        return $notified;
    }

    protected function resolveRecipientPhone(User $user): string
    {
        $lastWaId = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->where('account_sid', 'meta_cloud')
            ->whereNotNull('wa_id')
            ->where('wa_id', '!=', '')
            ->orderByDesc('id')
            ->value('wa_id');

        if ($lastWaId) {
            return preg_replace('/\D+/', '', (string) $lastWaId);
        }

        $raw = (string) ($user->whatsapp ?: ($user->phone ?: ($user->telefone_principal ?: $user->telefone_2)));
        $digits = MetaWhatsappCloudService::normalizeBrazilPhone($raw);
        return strlen($digits) >= 10 ? $digits : '';
    }

    protected function isMatrizLive(int $liveId): bool
    {
        $brechoId = DB::table('lives')->where('id', $liveId)->value('brecho_id');
        return empty($brechoId) || (int) $brechoId === 1;
    }

    protected function logFollowupOutbound(
        int $userId,
        int $liveId,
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
                'live_id'           => $liveId,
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
                'failed_reason'     => $status === 'failed' ? mb_substr((string) ($res['error'] ?? 'Falha Meta followup'), 0, 250) : null,
                'raw_payload'       => json_encode($rawPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at' => now(),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('LiveClosingFollowupService logFollowupOutbound erro: ' . $e->getMessage());
        }
    }
}
