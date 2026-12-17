<?php

namespace App\Observers;

use App\Models\Pedido;
use App\Models\Lancamento;
use App\Models\Pessoa;
use Illuminate\Support\Facades\Log;

class PedidoObserver
{
    /**
     * Handle the Pedido "saved" event.
     */
    public function saved(Pedido $pedido): void
    {
        // Pedidos de brechós parceiros (Taco Balaio, etc.) não geram lançamentos no financeiro da Mania,
        // não debitam nem creditam carteira de clientes da Mania e não pontuam no clube da Melissa.
        if ($pedido->brecho_id && (int) $pedido->brecho_id > 1) {
            return;
        }

        // Disparo automático de WhatsApp com código e link do Melhor Rastreio (exclusivo Matriz)
        // Executado antes da checagem de valor > 0 para contemplar pedidos quitados 100% com crédito/carteira.
        $this->maybeNotifyOrderShipped($pedido);

        // O valor_total do pedido no banco já representa o valor bruto total (itens + frete - descontos)
        // recalculado pelo trigger após inserção dos itens_pedido.
        $valorBruto = (float) $pedido->valor_total_original;

        // valor_saldo_utilizado:
        //   > 0 → saldo positivo abatido do pedido (reduz valor a pagar)
        //   <= 0 → sem saldo envolvido (legacy negative debt is ignored here to prevent ledger/revenue inflation)
        $saldoUtilizado = max(0.00, (float) $pedido->valor_saldo_utilizado);

        // Valor líquido que entra no caixa da empresa (exclui o saldo de carteira usado)
        $valorLiquido = max(0.00, $valorBruto - $saldoUtilizado);

        // Valor a debitar na carteira do cliente (o que ele deve ao total)
        // Quando há dívida embutida, valor_total já inclui ela; usamos valor_total como débito.
        $valorDebitoCarteira = $valorBruto; // valor_total já é o bruto dos itens após trigger

        // Só gera registros se houver valor faturado
        if ($valorDebitoCarteira <= 0) {
            return;
        }

        try {
            $user = $pedido->user;
            if (!$user) return;

            // 1. Garantir que o usuário tenha um perfil financeiro (Pessoa)
            $pessoa = $user->perfilFinanceiro;
            if (!$pessoa) {
                $pessoa = Pessoa::create([
                    'user_id'   => $user->id,
                    'nome'      => $user->name,
                    'documento' => $user->cpf ?? $user->whatsapp ?? $user->phone,
                    'tipo'      => 'cliente_circular',
                ]);
            }

            // Buscar a classificação financeira com base na origem do pedido (Portal/Site -> Venda no Site, senão Venda na Live)
            if (in_array($pedido->origem_pedido, ['portal', 'site'])) {
                $classificacao = \App\Models\ClassificacaoFinanceira::where('nome', 'Venda no Site')
                    ->orWhere('nome', 'Venda Site')
                    ->first();
                $classificacaoId = $classificacao ? $classificacao->id : 17; // Fallback para Venda no Site
            } else {
                $classificacao = \App\Models\ClassificacaoFinanceira::where('nome', 'Venda na Live')
                    ->orWhere('nome', 'Venda Live')
                    ->first();
                $classificacaoId = $classificacao ? $classificacao->id : 15; // Fallback para Venda na Live
            }

            // 2. Criar ou atualizar o lançamento de receita com o valor bruto do pedido
            $isCancelado = $pedido->status_pedido === 'cancelado';
            if ($valorBruto > 0 && !$isCancelado) {
                $lancamento = Lancamento::where('referencia_tipo', 'pedido')
                    ->where('referencia_id', $pedido->id)
                    ->first();

                $dadosLancamento = [
                    'tipo'                        => 'receita',
                    'status'                      => $pedido->status_pagamento === 'aprovado' ? 'pago' : 'pendente',
                    'description'                 => "Pedido " . $pedido->numero_pedido,
                    'pessoa_id'                   => $pessoa->id,
                    'classificacao_financeira_id' => $classificacaoId,
                    'data_emissao'                => $pedido->data_pedido ?? $pedido->created_at,
                    'data_vencimento'             => $pedido->data_pedido ?? $pedido->created_at,
                    'valor_total'                 => $valorBruto, // Valor bruto do pedido
                    'descricao'                   => "Pedido " . $pedido->numero_pedido,
                    'referencia_tipo'             => 'pedido',
                    'referencia_id'               => $pedido->id,
                ];

                if ($lancamento) {
                    $lancamento->update($dadosLancamento);
                } else {
                    $lancamento = Lancamento::create($dadosLancamento);
                }

                if ($saldoUtilizado > 0) {
                    $contaCarteira = \App\Models\ContaBancaria::where('nome', 'like', '%carteira%')->first();
                    $contaBancariaId = $contaCarteira ? $contaCarteira->id : 3;

                    \App\Models\Movimentacao::updateOrCreate(
                        [
                            'lancamento_id' => $lancamento->id,
                            'forma_pagamento' => 'saldo_carteira',
                        ],
                        [
                            'conta_bancaria_id' => $contaBancariaId,
                            'data_pagamento' => $pedido->data_pedido ?? $pedido->created_at,
                            'valor_pago' => $saldoUtilizado,
                        ]
                    );
                } else {
                    \App\Models\Movimentacao::where('lancamento_id', $lancamento->id)
                        ->where('forma_pagamento', 'saldo_carteira')
                        ->delete();
                }
            } else {
                $lancamento = Lancamento::where('referencia_tipo', 'pedido')
                    ->where('referencia_id', $pedido->id)
                    ->first();
                if ($lancamento) {
                    $lancamento->movimentacoes()->delete();
                    $lancamento->delete();
                }
            }

            // Sincronizar Débito e Crédito da Compra na Conta Corrente do Cliente (Ledger)
            if ($pessoa->user_id) {
                if (!str_starts_with($pedido->numero_pedido, 'REC-')) {
                    
                    if ($isCancelado) {
                        \App\Models\ContaCorrente::whereIn('referencia_tipo', ['pedido', 'desconto', 'tolerancia'])
                            ->where('referencia_id', $pedido->id)
                            ->delete();
                    } else {
                        $valorNetDebito = max(0.00, $valorBruto - $saldoUtilizado);

                        // 1. Débito da compra pelo valor LÍQUIDO do pedido (apenas se for maior que 0)
                        if ($valorNetDebito > 0) {
                            \App\Models\ContaCorrente::updateOrCreate(
                                [
                                    'referencia_tipo' => 'pedido',
                                    'referencia_id' => $pedido->id,
                                    'tipo_movimentacao' => 'debito',
                                ],
                                [
                                    'user_id' => $pessoa->user_id,
                                    'valor' => $valorNetDebito,
                                    'descricao' => "Compra: Pedido {$pedido->numero_pedido}",
                                    'classificacao_id' => $classificacaoId,
                                    'data_movimentacao' => $pedido->data_pedido ?? $pedido->created_at,
                                ]
                            );
                        } else {
                            \App\Models\ContaCorrente::where('referencia_tipo', 'pedido')
                                ->where('referencia_id', $pedido->id)
                                ->where('tipo_movimentacao', 'debito')
                                ->delete();
                        }

                        // 2. Se houver saldo utilizado (desconto), cria/atualiza o lançamento correspondente
                        if ($saldoUtilizado > 0) {
                            \App\Models\ContaCorrente::updateOrCreate(
                                [
                                    'referencia_tipo' => 'desconto',
                                    'referencia_id' => $pedido->id,
                                ],
                                [
                                    'user_id' => $pessoa->user_id,
                                    'tipo_movimentacao' => 'debito',
                                    'valor' => $saldoUtilizado,
                                    'descricao' => "Desconto Carteira: Pedido {$pedido->numero_pedido}",
                                    'classificacao_id' => $classificacaoId,
                                    'data_movimentacao' => $pedido->data_pedido ?? $pedido->created_at,
                                ]
                            );
                        } else {
                            \App\Models\ContaCorrente::where('referencia_tipo', 'desconto')
                                ->where('referencia_id', $pedido->id)
                                ->delete();
                        }
                    }

                    // Limpar qualquer registro antigo de crédito de uso de saldo para este pedido na ContaCorrente (preservando devoluções!)
                    \App\Models\ContaCorrente::where('referencia_tipo', 'pedido')
                        ->where('referencia_id', $pedido->id)
                        ->where('tipo_movimentacao', 'credito')
                        ->where('classificacao_id', '!=', 81)
                        ->where('descricao', 'not like', '%devolu%')
                        ->delete();

                    // Disparar recálculo de saldo da carteira da cliente
                    if (class_exists(\App\Jobs\RecalcularSaldosJob::class)) {
                        $dataParaRecalculo = $pedido->data_pedido ? \Carbon\Carbon::parse($pedido->data_pedido) : $pedido->created_at;
                        \App\Jobs\RecalcularSaldosJob::dispatch($pessoa->user_id, $dataParaRecalculo->toDateString());
                    }
                }
            }

            // 3. Sincronizar pontos do jogo de Melissa (1 ponto a cada R$10,00 nos itens do pedido)
            // Os pontos são creditados quando o pagamento do pedido estiver aprovado.
            $isPagamentoAprovado = $pedido->status_pagamento === 'aprovado';

            if ($isPagamentoAprovado && !$pedido->pontos_creditados) {
                // Calcular pontos a ganhar (contabiliza itens ativos e devolvidos)
                $valorItens = \DB::table('items_pedido')
                    ->where('pedido_id', $pedido->id)
                    ->whereIn('status_item', ['ativo', 'devolvido'])
                    ->sum(\DB::raw('preco_unitario * quantidade'));

                $pontosGanhar = ceil($valorItens / 10);

                if ($pontosGanhar > 0) {
                    \App\Services\PontuacoesService::updateItemPoints($pedido->user_id, $pontosGanhar);
                    
                    // Atualiza a coluna diretamente no banco de dados para evitar re-gatilho do observer
                    \DB::table('pedidos')->where('id', $pedido->id)->update(['pontos_creditados' => true]);
                    $pedido->setAttribute('pontos_creditados', true);

                    Log::info("✅ Pontos do jogo creditados para o usuário {$pedido->user_id}: {$pontosGanhar} pontos para o Pedido #{$pedido->id} (R$ {$valorItens} em itens)");
                }
            } elseif (!$isPagamentoAprovado && $pedido->pontos_creditados) {
                // Se o pagamento deixou de ser aprovado, removemos os pontos (contabiliza itens ativos e devolvidos)
                $valorItens = \DB::table('items_pedido')
                    ->where('pedido_id', $pedido->id)
                    ->whereIn('status_item', ['ativo', 'devolvido'])
                    ->sum(\DB::raw('preco_unitario * quantidade'));

                $pontosDeduzir = ceil($valorItens / 10);

                if ($pontosDeduzir > 0) {
                    \App\Services\PontuacoesService::updateItemPoints($pedido->user_id, -$pontosDeduzir);
                    
                    \DB::table('pedidos')->where('id', $pedido->id)->update(['pontos_creditados' => false]);
                    $pedido->setAttribute('pontos_creditados', false);

                    Log::info("⚠️ Pontos do jogo removidos para o usuário {$pedido->user_id}: -{$pontosDeduzir} pontos pois o Pedido #{$pedido->id} mudou o status de pagamento para '{$pedido->status_pagamento}'");
                }
            }

        } catch (\Throwable $e) {
            Log::error("Erro no PedidoObserver ao processar lançamento/carteira/pontos: " . $e->getMessage());
        }
    }

    /**
     * Handle the Pedido "deleting" event.
     */
    public function deleting(Pedido $pedido): void
    {
        if ($pedido->brecho_id && (int) $pedido->brecho_id > 1) {
            return;
        }

        try {
            // Remover pontos do jogo se o pedido deletado tinha pontos creditados
            if ($pedido->pontos_creditados) {
                // Contabiliza itens ativos e devolvidos ao remover pontos por exclusão do pedido
                $valorItens = \DB::table('items_pedido')
                    ->where('pedido_id', $pedido->id)
                    ->whereIn('status_item', ['ativo', 'devolvido'])
                    ->sum(\DB::raw('preco_unitario * quantidade'));

                $pontosDeduzir = ceil($valorItens / 10);

                if ($pontosDeduzir > 0) {
                    \App\Services\PontuacoesService::updateItemPoints($pedido->user_id, -$pontosDeduzir);
                    Log::info("⚠️ Pontos do jogo removidos para o usuário {$pedido->user_id}: -{$pontosDeduzir} pontos porque o Pedido #{$pedido->id} está sendo excluído");
                }
            }
        } catch (\Throwable $e) {
            Log::error("Erro no PedidoObserver ao processar deleting: " . $e->getMessage());
        }
    }

    /**
     * Handle the Pedido "deleted" event.
     */
    public function deleted(Pedido $pedido): void
    {
        if ($pedido->brecho_id && (int) $pedido->brecho_id > 1) {
            return;
        }

        try {
            $lancamento = Lancamento::where('referencia_tipo', 'pedido')
                ->where('referencia_id', $pedido->id)
                ->first();
            if ($lancamento) {
                $lancamento->movimentacoes()->delete();
                $lancamento->delete();
            }

            \App\Models\ContaCorrente::whereIn('referencia_tipo', ['pedido', 'desconto', 'tolerancia'])
                ->where('referencia_id', $pedido->id)
                ->delete();

            if ($pedido->user_id && class_exists(\App\Jobs\RecalcularSaldosJob::class)) {
                $dataParaRecalculo = $pedido->data_pedido ? \Carbon\Carbon::parse($pedido->data_pedido) : $pedido->created_at;
                \App\Jobs\RecalcularSaldosJob::dispatch($pedido->user_id, $dataParaRecalculo->toDateString());
            }
        } catch (\Throwable $e) {
            Log::error("Erro no PedidoObserver ao deletar registros: " . $e->getMessage());
        }
    }

    /**
     * Dispara automaticamente o WhatsApp oficial (Meta Cloud API) quando um pedido da Matriz
     * entra em status `enviado` com código de rastreamento preenchido (idempotente e sem spam retroativo).
     */
    protected function maybeNotifyOrderShipped(Pedido $pedido): void
    {
        try {
            if (!config('services.whatsapp_cloud.order_shipped_enabled', true)) {
                return;
            }

            $statusLower = strtolower((string) $pedido->status_pedido);
            $isPostedInTransit = !empty($pedido->data_envio)
                && empty($pedido->data_entrega_realizada)
                && $statusLower !== 'cancelado';

            // Aceita tanto status 'enviado' quanto pedidos marcados manualmente como 'entregue' na expedição
            // que acabaram de receber confirmação real de postagem (data_envio preenchida e ainda não entregues no destino)
            if ($statusLower !== 'enviado' && !$isPostedInTransit) {
                return;
            }

            $trackingCode = trim((string) ($pedido->codigo_rastreamento ?? ''));
            if ($trackingCode === '') {
                return;
            }

            if (!empty($pedido->rastreio_notificado_em)) {
                return;
            }

            // Dispara quando status, rastreio ou data_envio mudarem (ou na criação já com rastreio)
            if (
                !$pedido->wasRecentlyCreated
                && !$pedido->wasChanged('status_pedido')
                && !$pedido->wasChanged('codigo_rastreamento')
                && !$pedido->wasChanged('data_envio')
            ) {
                return;
            }

            // Proteção contra spam retroativo (ex: sincronização de um pedido antigo postado há semanas)
            if (!empty($pedido->data_envio)) {
                try {
                    $dataEnvio = \Carbon\Carbon::parse($pedido->data_envio);
                    if ($dataEnvio->lt(now()->subDays(7))) {
                        Log::info('PedidoObserver: envio antigo (>7 dias) ignorado no disparo automático de rastreio.', [
                            'pedido_id'  => $pedido->id,
                            'data_envio' => $dataEnvio->toDateTimeString(),
                        ]);
                        return;
                    }
                } catch (\Throwable $ignore) {
                }
            }

            static $hasTrackingNotifiedColumn = null;
            if ($hasTrackingNotifiedColumn === null) {
                $hasTrackingNotifiedColumn = \Illuminate\Support\Facades\Schema::hasColumn('pedidos', 'rastreio_notificado_em');
            }
            if (!$hasTrackingNotifiedColumn) {
                return;
            }

            // Lock atômico no banco para impedir duplicidade entre webhook + cron + salvamento simultâneo
            $claimed = \Illuminate\Support\Facades\DB::table('pedidos')
                ->where('id', $pedido->id)
                ->whereNull('rastreio_notificado_em')
                ->update(['rastreio_notificado_em' => now()]);

            if ($claimed === 1) {
                $pedido->setAttribute('rastreio_notificado_em', now());
                \App\Jobs\SendOrderShippedWhatsappJob::dispatch((int) $pedido->id)
                    ->onQueue('whatsapp')
                    ->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::error("PedidoObserver::maybeNotifyOrderShipped erro no pedido {$pedido->id}: " . $e->getMessage());
        }
    }
}
