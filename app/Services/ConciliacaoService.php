<?php

namespace App\Services;

use App\Models\TransacaoExtrato;
use App\Models\Lancamento;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\UploadedFile;
use Carbon\Carbon;

class ConciliacaoService
{
    /**
     * Importar transações de um arquivo OFX
     */
    public function importarOfx(UploadedFile $file, ?int $contaBancariaId = null)
    {
        $content = file_get_contents($file->getRealPath());
        
        // Regex para capturar blocos de transação <STMTTRN>
        preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/s', $content, $matches);
        
        $count = 0;
        $seenFitids = [];
        foreach ($matches[1] as $trn) {
            $data = $this->parseOfxTransaction($trn);
            
            if ($data) {
                $baseFitid = $data['fitid'];
                if (!isset($seenFitids[$baseFitid])) {
                    $seenFitids[$baseFitid] = 0;
                    $fitid = $baseFitid;
                } else {
                    $seenFitids[$baseFitid]++;
                    $fitid = $baseFitid . '_' . $seenFitids[$baseFitid];
                }

                TransacaoExtrato::updateOrCreate(
                    ['fitid' => $fitid],
                    [
                        'data' => $data['data'],
                        'descricao' => $data['descricao'],
                        'valor' => abs($data['valor']),
                        'tipo' => $data['valor'] >= 0 ? 'entrada' : 'saida',
                        'origem' => 'banco',
                        'conta_bancaria_id' => $contaBancariaId,
                        'payload_original' => $data['raw']
                    ]
                );
                $count++;
            }
        }
        
        try {
            $this->autoConciliarTransacoesPendentes($contaBancariaId);
        } catch (\Exception $e) {
            Log::error("Erro na auto-conciliação pós-OFX: " . $e->getMessage());
        }
        
        return $count;
    }

    /**
     * Importar transações de um arquivo CSV do Mercado Pago enviado manualmente
     */
    public function importarCsvMercadoPago(UploadedFile $file): int
    {
        $content = file_get_contents($file->getRealPath());
        return $this->processarCsvRelatorio($content);
    }

    /**
     * Sincronizar transações do Mercado Pago via API
     */
    public function sincronizarMercadoPago(string $startDate, string $endDate)
    {
        $accessToken = config('services.mercadopago.access_token');
        
        // Format date properly for MP API (ISO 8601 with timezone)
        $beginDate = Carbon::parse($startDate)->startOfDay()->format('Y-m-d\TH:i:s.000P');
        $endDate = Carbon::parse($endDate)->endOfDay()->format('Y-m-d\TH:i:s.000P');
        
        // Added sort=date_created and criteria=desc to get latest first
        $url = "https://api.mercadopago.com/v1/payments/search?range=date_created&begin_date={$beginDate}&end_date={$endDate}&sort=date_created&criteria=desc&limit=100&offset=0";
        
        Log::info('Mercado Pago attempt', [
            'url' => $url,
            'token_prefix' => substr($accessToken, 0, 8) . '...'
        ]);

        $response = Http::withoutVerifying()->withToken($accessToken)->get($url);

        Log::info('Mercado Pago response', [
            'status' => $response->status(),
            'body_preview' => substr($response->body(), 0, 200)
        ]);

        if (!$response->successful()) {
            Log::error('Mercado Pago API error', [
                'status' => $response->status(),
                'response' => $response->body()
            ]);
            throw new \Exception("Erro ao buscar dados do Mercado Pago (Status {$response->status()}): " . $response->body());
        }

        $data = $response->json();
        $results = $data['results'] ?? [];
        
        Log::info('Mercado Pago sync details', [
            'total_found_in_range' => $data['paging']['total'] ?? 0,
            'count_this_page' => count($results)
        ]);
        
        $count = $this->processarPayments($results, $accessToken);

        // Sincronizar relatórios de extrato completo (bank_report: entradas/tarifas)
        $countReports = $this->sincronizarRelatoriosMercadoPago($startDate, $endDate);

        // Sincronizar Account Money Report (settlement_report: saídas, compras ML, transferências)
        $countMoney = $this->sincronizarAccountMoneyReport($startDate, $endDate);

        Log::info('Mercado Pago full sync completed', [
            'payments'       => $count,
            'bank_reports'   => $countReports,
            'money_reports'  => $countMoney,
        ]);
        
        try {
            $this->autoConciliarTransacoesPendentes();
        } catch (\Exception $e) {
            Log::error("Erro na auto-conciliação pós-sincronização MP: " . $e->getMessage());
        }
        
        return $count + $countReports + $countMoney;
    }
    
    private function getMercadoPagoUserId(string $accessToken): ?int
    {
        return \Illuminate\Support\Facades\Cache::remember('mercadopago_user_id', 86400 * 7, function () use ($accessToken) {
            try {
                $response = Http::withoutVerifying()->withToken($accessToken)->get('https://api.mercadopago.com/users/me');
                if ($response->successful()) {
                    return (int) $response->json('id');
                }
            } catch (\Exception $e) {
                Log::error('Erro ao obter user_id do Mercado Pago: ' . $e->getMessage());
            }
            return 3338711472; // Fallback para a conta do usuário
        });
    }

    private function processarPayments(array $payments, string $accessToken = ''): int
    {
        $count = 0;
        $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
        $contaBancariaId = $contaMp ? $contaMp->id : 2;

        $myUserId = !empty($accessToken) ? $this->getMercadoPagoUserId($accessToken) : 3338711472;

        foreach ($payments as $payment) {
            $status        = $payment['status'] ?? '';
            $paymentType   = $payment['payment_type_id'] ?? '';
            $operationType = $payment['operation_type'] ?? '';
            $collectorId   = $payment['collector_id'] ?? ($payment['collector']['id'] ?? null);
            $payerId       = $payment['payer']['id'] ?? ($payment['payer_id'] ?? null);

            /*
             * Distinção crucial entre ENTRADA e SAÍDA:
             * 1. Pagamentos feitos PELO usuário/empresa (compras no ML, pagamentos em lojas/padarias):
             *    - Identificados quando o usuário é o pagador ($payerId == $myUserId) OU o recebedor é outra pessoa ($collectorId != $myUserId).
             *    - Se pago com cartão de crédito (ex: Master): VAI PARA A FATURA DO CARTÃO, não debita da conta bancária (saldo em conta). DEVE SER IGNORADO para não inflar ou corromper o saldo da conta corrente!
             *    - Se pago com saldo em conta (account_money): é uma SAÍDA da conta bancária (status: authorized, approved, accredited).
             * 2. Pagamentos RECEBIDOS de clientes (vendas do site, transferências Pix recebidas):
             *    - Identificados quando o recebedor é o próprio usuário ($collectorId == $myUserId).
             *    - Se status for approved ou accredited: é uma ENTRADA.
             */
            $isPayer = false;
            if ($myUserId) {
                if ($collectorId && (int)$collectorId !== (int)$myUserId) {
                    $isPayer = true;
                } elseif ($payerId && (int)$payerId === (int)$myUserId) {
                    $isPayer = true;
                }
            }

            if ($isPayer) {
                // Compras com cartão de crédito não afetam o saldo em conta bancária (ContaBancaria)
                if ($paymentType === 'credit_card') {
                    continue;
                }

                // Saída usando saldo da conta
                $isSaida = in_array($status, ['authorized', 'approved', 'accredited']) && $paymentType === 'account_money';
                if (!$isSaida) {
                    continue;
                }
                $isEntrada = false;
            } else {
                $isEntrada = in_array($status, ['approved', 'accredited']);
                $isSaida   = false;

                if (!$isEntrada) {
                    continue;
                }
            }

            $tipo        = $isSaida ? 'saida' : 'entrada';
            $valorBruto  = (float) $payment['transaction_amount'];
            $valorTaxa   = 0;

            if (isset($payment['transaction_details']['net_received_amount']) && (float)$payment['transaction_details']['net_received_amount'] > 0 && !$isSaida) {
                $netReceived = (float)$payment['transaction_details']['net_received_amount'];
                $valorTaxa = round(max(0, $valorBruto - $netReceived), 2);
            } else {
                if (isset($payment['fee_details']) && is_array($payment['fee_details'])) {
                    foreach ($payment['fee_details'] as $fee) {
                        $valorTaxa += (float) ($fee['amount'] ?? 0);
                    }
                }
                if (isset($payment['charges_details']) && is_array($payment['charges_details'])) {
                    foreach ($payment['charges_details'] as $charge) {
                        if (($charge['type'] ?? '') === 'fee' && !empty($charge['amounts']['original'])) {
                            // Se já não tiver somado pelo fee_details
                            $chargeAmount = (float) $charge['amounts']['original'];
                            if ($valorTaxa < $chargeAmount) {
                                $valorTaxa += $chargeAmount;
                            }
                        }
                    }
                }
            }

            $valorLiquido = $valorBruto - $valorTaxa;

            // Descrição: usa o nome do estabelecimento / beneficiário / banco quando disponível
            $descricao = $this->extrairDescricaoMercadoPago($payment, $isSaida)
                ?? ($isSaida ? 'Pagamento via Mercado Pago' : 'Recebimento Mercado Pago');

            $transacao = TransacaoExtrato::updateOrCreate(
                ['fitid' => (string) $payment['id']],
                [
                    'data'             => Carbon::parse($payment['date_created'])->toDateString(),
                    'descricao'        => $descricao,
                    'valor'            => $valorBruto,
                    'valor_bruto'      => $valorBruto,
                    'valor_taxa'       => $valorTaxa,
                    'valor_liquido'    => $valorLiquido,
                    'tipo'             => $tipo,
                    'origem'           => 'mercadopago',
                    'conta_bancaria_id'=> $contaBancariaId,
                    'payload_original' => $payment,
                ]
            );

            // Auto-conciliação apenas para entradas com external_reference de pedido
            if ($isEntrada) {
                $pedidoId = $payment['external_reference'] ?? null;
                if ($pedidoId && is_numeric($pedidoId)) {
                    $pedido = \App\Models\Pedido::find($pedidoId);
                    if ($pedido && ($transacao->status === 'pendente' || empty($transacao->status) || $transacao->wasRecentlyCreated)) {
                        if ($pedido->status_pagamento !== 'aprovado') {
                            $pedido->status_pagamento = 'aprovado';
                            $pedido->status_pedido    = 'pago';
                            $pedido->save();
                        }
                        $this->autoConciliarPedido($transacao, $pedido);
                    }
                }
            }

            $count++;
        }

        return $count;
    }


    /**
     * Tenta conciliar automaticamente uma transação com um pedido já aprovado
     */
    private function autoConciliarPedido(TransacaoExtrato $transacao, \App\Models\Pedido $pedido)
    {
        try {
            \DB::transaction(function () use ($transacao, $pedido) {
                // Bloqueia a linha da transação para evitar conciliação concorrente
                $transacaoLock = TransacaoExtrato::lockForUpdate()->find($transacao->id);
                if (!$transacaoLock || $transacaoLock->status === 'conciliado') {
                    return;
                }

                // 1. Localizar o Lançamento do pedido
                $lancamento = \App\Models\Lancamento::where('referencia_tipo', 'pedido')
                    ->where('referencia_id', $pedido->id)
                    ->first();

                if (!$lancamento) return;

                $movimentacao = $lancamento->movimentacoes()
                    ->where('valor_pago', $transacaoLock->valor_bruto ?? $transacaoLock->valor)
                    ->whereDoesntHave('transacaoExtrato') // Que ainda não esteja vinculada
                    ->first();

                if (!$movimentacao) {
                    // Buscar conta da própria transação ou dinamicamente a conta Mercado Pago
                    $contaBancariaId = $transacaoLock->conta_bancaria_id;
                    if (!$contaBancariaId) {
                        $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
                        $contaBancariaId = $contaMp ? $contaMp->id : 2;
                    }

                    // Se não existe a movimentação (baixa), criamos uma agora
                    $movimentacao = \App\Models\Movimentacao::create([
                        'lancamento_id' => $lancamento->id,
                        'conta_bancaria_id' => $contaBancariaId, 
                        'data_pagamento' => $transacaoLock->data,
                        'valor_pago' => $transacaoLock->valor_bruto ?? $transacaoLock->valor,
                        'forma_pagamento' => ($transacaoLock->origem === 'mercadopago') ? 'mercadopago' : 'pix',
                    ]);
                }

                // 3. Vincular a transação do extrato à movimentação
                $transacaoLock->update([
                    'status' => 'conciliado',
                    'movimentacao_id' => $movimentacao->id
                ]);

                // Atualizar o estado da transação na memória para evitar processamento em loops externos
                $transacao->status = 'conciliado';
                $transacao->movimentacao_id = $movimentacao->id;

                // 4. Registrar a Despesa da Taxa (se houver)
                if ($transacaoLock->valor_taxa > 0) {
                    $this->registrarTaxaMercadoPago($transacaoLock);
                }
            });

            Log::info("Auto-conciliação realizada: Pedido #{$pedido->id} -> Transação {$transacao->fitid}");

        } catch (\Exception $e) {
            Log::error("Erro na auto-conciliação do Pedido #{$pedido->id}: " . $e->getMessage());
        }
    }

    public function vincular(int $transacaoId, int $lancamentoId, string $formaPagamento = 'transferencia')
    {
        return \DB::transaction(function () use ($transacaoId, $lancamentoId, $formaPagamento) {
            // Bloqueia a linha da transação para evitar conciliação concorrente
            $transacao = TransacaoExtrato::lockForUpdate()->findOrFail($transacaoId);
            if ($transacao->status === 'conciliado') {
                throw new \Exception("Esta transação já foi conciliada.");
            }

            $lancamento = Lancamento::findOrFail($lancamentoId);

            $defaultContaId = 1;
            if ($transacao->origem === 'mercadopago') {
                $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
                $defaultContaId = $contaMp ? $contaMp->id : 2;
            }

            $valorDesejado = $transacao->valor_bruto ?? $transacao->valor;

            // 1. Procurar Movimentação (Baixa) existente para o mesmo valor que ainda não esteja vinculada
            $movimentacao = $lancamento->movimentacoes()
                ->where('valor_pago', $valorDesejado)
                ->whereDoesntHave('transacaoExtrato')
                ->first();

            if (!$movimentacao) {
                // Criar nova movimentação apenas se não existir uma correspondente
                $movimentacao = \App\Models\Movimentacao::create([
                    'lancamento_id' => $lancamento->id,
                    'conta_bancaria_id' => $transacao->conta_bancaria_id ?? $defaultContaId, 
                    'data_pagamento' => $transacao->data,
                    'valor_pago' => $valorDesejado,
                    'forma_pagamento' => $this->mapFormaPagamento($transacao->origem, $formaPagamento),
                    'transacao_extrato_id' => $transacao->id,
                ]);
            } else {
                // Se já existe, vincula a transação do extrato a ela
                $movimentacao->update([
                    'transacao_extrato_id' => $transacao->id,
                    'conta_bancaria_id' => $transacao->conta_bancaria_id ?? $defaultContaId,
                ]);
            }

            // 2. Atualizar Status do Lançamento
            $valorTotalPago = $lancamento->movimentacoes()->sum('valor_pago');
            if ($valorTotalPago >= $lancamento->valor_total) {
                $lancamento->update(['status' => 'pago']);
            } else {
                $lancamento->update(['status' => 'pago_parcial']);
            }

            // 3. Atualizar Status da Transação do Extrato
            $transacao->update([
                'status' => 'conciliado',
                'movimentacao_id' => $movimentacao->id
            ]);

            // 4. Registrar a Despesa da Taxa (se houver)
            if ($transacao->valor_taxa > 0) {
                $this->registrarTaxaMercadoPago($transacao);
            }

            return $movimentacao;
        });
    }

    /**
     * Vincular uma transação do extrato a múltiplos lançamentos com valores específicos
     */
    public function vincularMultiplos(int $transacaoId, array $lancamentosDados, string $formaPagamento = 'transferencia')
    {
        return \DB::transaction(function () use ($transacaoId, $lancamentosDados, $formaPagamento) {
            // Bloqueia a linha da transação para evitar conciliação concorrente
            $transacao = TransacaoExtrato::lockForUpdate()->findOrFail($transacaoId);
            if ($transacao->status === 'conciliado') {
                throw new \Exception("Esta transação já foi conciliada.");
            }

            $defaultContaId = 1;
            if ($transacao->origem === 'mercadopago') {
                $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
                $defaultContaId = $contaMp ? $contaMp->id : 2;
            }

            $movimentacoesCriadas = [];
            $totalVinculado = 0;

            foreach ($lancamentosDados as $dado) {
                $lancamentoId = $dado['lancamento_id'];
                $valorVinculo = (float) $dado['valor_vinculo'];

                if ($valorVinculo <= 0) {
                    continue;
                }

                $lancamento = Lancamento::findOrFail($lancamentoId);

                // 1. Criar a Movimentação (Baixa) com o valor específico do vínculo
                $movimentacao = \App\Models\Movimentacao::create([
                    'lancamento_id' => $lancamento->id,
                    'conta_bancaria_id' => $transacao->conta_bancaria_id ?? $defaultContaId, 
                    'data_pagamento' => $transacao->data,
                    'valor_pago' => $valorVinculo,
                    'forma_pagamento' => $this->mapFormaPagamento($transacao->origem, $formaPagamento),
                    'transacao_extrato_id' => $transacao->id,
                ]);

                // 2. Atualizar Status do Lançamento
                $valorTotalPago = $lancamento->movimentacoes()->sum('valor_pago');
                if ($valorTotalPago >= $lancamento->valor_total) {
                    $lancamento->update(['status' => 'pago']);
                } else {
                    $lancamento->update(['status' => 'pago_parcial']);
                }

                $movimentacoesCriadas[] = $movimentacao;
                $totalVinculado += $valorVinculo;
            }

            // 3. Atualizar Status da Transação do Extrato
            // Nota: Para manter compatibilidade com o banco, salvamos o ID da primeira movimentação
            $primeiraMovId = count($movimentacoesCriadas) > 0 ? $movimentacoesCriadas[0]->id : null;
            $transacao->update([
                'status' => 'conciliado',
                'movimentacao_id' => $primeiraMovId
            ]);

            // 4. Registrar a Despesa da Taxa (se houver e origem for MP)
            if ($transacao->valor_taxa > 0) {
                $this->registrarTaxaMercadoPago($transacao);
            }

            return $movimentacoesCriadas;
        });
    }

    /**
     * Registra automaticamente uma despesa referente à taxa do Mercado Pago
     */
    private function registrarTaxaMercadoPago(TransacaoExtrato $transacao)
    {
        // Tenta encontrar uma classificação financeira para taxas (Despesas Financeiras analítica)
        $classificacao = \App\Models\ClassificacaoFinanceira::where(function ($query) {
                $query->where('nome', 'like', '%Taxa%')
                      ->orWhere('nome', 'like', '%Tarifa%')
                      ->orWhere('nome', 'like', '%Despesas Financeiras%');
            })
            ->where('tipo_natureza', 'despesa')
            ->where('nivel', 'analitico')
            ->first();

        // Se não encontrar, cria uma padrão com todos os campos obrigatórios
        if (!$classificacao) {
            $userId = \Illuminate\Support\Facades\Auth::id() ?? 2;
            
            // Tenta encontrar a despesa financeira sintética para ser o pai
            $pai = \App\Models\ClassificacaoFinanceira::where('nome', 'like', '%Despesas Financeiras%')
                ->where('nivel', 'sintetico')
                ->first();
                
            $idPai = $pai ? $pai->id : 12; // fallback para 12
            $codigoPai = $pai ? $pai->codigo_contabil : '2.06';
            
            // Acha o maior código filho atual
            $ultimoFilho = \App\Models\ClassificacaoFinanceira::where('id_pai', $idPai)
                ->orderBy('codigo_contabil', 'desc')
                ->first();
                
            if ($ultimoFilho) {
                $partes = explode('.', $ultimoFilho->codigo_contabil);
                $ultimaParte = (int) end($partes);
                $novaParte = str_pad($ultimaParte + 1, 2, '0', STR_PAD_LEFT);
                $novoCodigo = $codigoPai . '.' . $novaParte;
            } else {
                $novoCodigo = $codigoPai . '.01';
            }

            $classificacao = \App\Models\ClassificacaoFinanceira::create([
                'user_id' => $userId,
                'nome' => 'Taxas e Tarifas Bancárias',
                'codigo_contabil' => $novoCodigo,
                'tipo_natureza' => 'despesa',
                'nivel' => 'analitico',
                'id_pai' => $idPai,
                'descricao' => 'Taxas cobradas por processadores de pagamento como Mercado Pago'
            ]);
        }

        // Criar o Lançamento de Despesa para a Taxa
        $lancamentoTaxa = \App\Models\Lancamento::create([
            'tipo' => 'despesa',
            'status' => 'pago',
            'pessoa_id' => 1, // Pode ser o Mercado Pago se houver um cadastro específico
            'classificacao_financeira_id' => $classificacao->id,
            'data_emissao' => $transacao->data,
            'data_vencimento' => $transacao->data,
            'valor_total' => $transacao->valor_taxa,
            'descricao' => 'Taxa Mercado Pago - Ref. Transação ' . $transacao->fitid,
        ]);

        $defaultContaId = 1;
        if ($transacao->origem === 'mercadopago') {
            $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
            $defaultContaId = $contaMp ? $contaMp->id : 2;
        }

        // Criar a Movimentação (Baixa) da Taxa
        \App\Models\Movimentacao::create([
            'lancamento_id' => $lancamentoTaxa->id,
            'conta_bancaria_id' => $transacao->conta_bancaria_id ?? $defaultContaId,
            'data_pagamento' => $transacao->data,
            'valor_pago' => $transacao->valor_taxa,
            'forma_pagamento' => 'pix',
        ]);
    }

    /**
     * Criar um lançamento rápido e já vincular à transação
     */
    public function vincularNovoLancamento(int $transacaoId, int $classificacaoId, ?int $pessoaId = null, ?int $contaBancariaId = null, ?string $observacoes = null)
    {
        return \DB::transaction(function () use ($transacaoId, $classificacaoId, $pessoaId, $contaBancariaId, $observacoes) {
            // Bloqueia a linha da transação para evitar conciliação concorrente
            $transacao = TransacaoExtrato::lockForUpdate()->findOrFail($transacaoId);
            if ($transacao->status === 'conciliado') {
                throw new \Exception("Esta transação já foi conciliada.");
            }

            // Atualizar conta bancária se fornecida
            if ($contaBancariaId) {
                $transacao->update(['conta_bancaria_id' => $contaBancariaId]);
            }

            // Buscar cliente do pedido se existir
            $pessoaIdFinal = $pessoaId;
            if (!$pessoaIdFinal && $transacao->origem === 'mercadopago') {
                $pedidoId = $transacao->getPedidoId();
                if ($pedidoId) {
                    $pedido = \App\Models\Pedido::find($pedidoId);
                    if ($pedido && $pedido->cliente_id) {
                        $pessoaIdFinal = $pedido->cliente_id;
                        // Atualizar descrição com info do pedido
                        $transacao->descricao = 'Pedido #' . $pedido->id . ' - ' . ($pedido->cliente?->nome ?? $transacao->descricao);
                        $transacao->save();
                    }
                }
            }

            // Criar o Lançamento
            $lancamento = Lancamento::create([
                'tipo' => $transacao->tipo === 'entrada' ? 'receita' : 'despesa',
                'status' => 'pendente',
                'pessoa_id' => $pessoaIdFinal,
                'classificacao_financeira_id' => $classificacaoId,
                'data_emissao' => $transacao->data,
                'data_vencimento' => $transacao->data,
                'valor_total' => $transacao->valor,
                'descricao' => $transacao->descricao,
                'observacoes' => $observacoes,
            ]);

            return $this->vincular($transacao->id, $lancamento->id);
        });
    }

    /**
     * Mapeia a origem para uma forma de pagamento do sistema
     */
    private function mapFormaPagamento(string $origem, string $manual)
    {
        if ($origem === 'mercadopago') return 'pix';
        return $manual;
    }

    /**
     * Parser manual simples para campos OFX
     */
    private function parseOfxTransaction($trn)
    {
        $fields = [
            'TRNTYPE' => '/<TRNTYPE>(.*)/',
            'DTPOSTED' => '/<DTPOSTED>(.*)/',
            'TRNAMT' => '/<TRNAMT>(.*)/',
            'FITID' => '/<FITID>(.*)/',
            'MEMO' => '/<MEMO>(.*)/'
        ];

        $data = [];
        foreach ($fields as $key => $pattern) {
            if (preg_match($pattern, $trn, $match)) {
                $data[$key] = trim($match[1]);
            }
        }

        if (!isset($data['FITID'])) return null;

        // Formatar data (YYYYMMDD...)
        $dateStr = substr($data['DTPOSTED'] ?? '', 0, 8);
        $date = Carbon::createFromFormat('Ymd', $dateStr)->toDateString();

        return [
            'fitid' => $data['FITID'],
            'data' => $date,
            'descricao' => $data['MEMO'] ?? 'Transação sem descrição',
            'valor' => (float) ($data['TRNAMT'] ?? 0),
            'raw' => $data
        ];
    }

    /**
     * Sincronizar relatórios de extrato completo (incluindo saídas/tarifas) do Mercado Pago
     */
    public function sincronizarRelatoriosMercadoPago(string $startDate, string $endDate): int
    {
        $accessToken = config('services.mercadopago.access_token');
        if (empty($accessToken)) {
            Log::warning('Token do Mercado Pago não configurado. Sincronização de relatórios ignorada.');
            return 0;
        }

        $count = 0;

        try {
            // 1. Listar relatórios existentes (Relatórios de Liquidação / Settlement Report & Bank Report)
            $listUrls = [
                "https://api.mercadopago.com/v1/account/settlement_report/list",
                "https://api.mercadopago.com/v1/account/bank_report/list"
            ];
            
            $reports = [];
            foreach ($listUrls as $listUrl) {
                $response = Http::withoutVerifying()->withToken($accessToken)->get($listUrl);

                if ($response->status() === 404 && str_contains($response->body(), 'config_not_found_for_user')) {
                    Log::info('Configuração de relatórios de liberação não encontrada no Mercado Pago. Criando...');
                    $this->criarConfiguracaoRelatorioMP($accessToken);
                    $response = Http::withoutVerifying()->withToken($accessToken)->get($listUrl);
                }

                if ($response->successful() && is_array($response->json())) {
                    $reports = array_merge($reports, $response->json());
                }
            }

            if (!empty($reports)) {
                $reqStart = Carbon::parse($startDate)->startOfDay();
                $reqEnd = Carbon::parse($endDate)->endOfDay();

                $processedReports = array_filter($reports, function ($report) use ($reqStart, $reqEnd) {
                    if (!isset($report['status']) || !in_array($report['status'], ['processed', 'enabled']) || !isset($report['file_name'])) {
                        return false;
                    }
                    
                    $repStart = isset($report['begin_date']) ? Carbon::parse($report['begin_date']) : null;
                    $repEnd = isset($report['end_date']) ? Carbon::parse($report['end_date']) : null;
                    
                    if ($repStart && $repEnd) {
                        return $repStart->lte($reqEnd) && $repEnd->gte($reqStart);
                    }
                    
                    return true;
                });

                usort($processedReports, function ($a, $b) {
                    return strcmp($b['date_created'] ?? '', $a['date_created'] ?? '');
                });

                $processedReports = array_slice($processedReports, 0, 10);

                foreach ($processedReports as $report) {
                    $fileName = $report['file_name'];
                    Log::info("Processando relatório de extrato MP: {$fileName}");
                    
                    $downloadUrls = [
                        "https://api.mercadopago.com/v1/account/settlement_report/{$fileName}",
                        "https://api.mercadopago.com/v1/account/bank_report/{$fileName}"
                    ];

                    foreach ($downloadUrls as $downloadUrl) {
                        $downloadResponse = Http::withoutVerifying()->withToken($accessToken)->get($downloadUrl);
                        if ($downloadResponse->successful()) {
                            $csvContent = $downloadResponse->body();
                            $count += $this->processarCsvRelatorio($csvContent);
                            break;
                        }
                    }
                }
            }

            // 2. Solicitar a geração de um novo relatório de liberação para o período (processamento assíncrono)
            $beginDate = Carbon::parse($startDate)->startOfDay()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
            $endDate = Carbon::parse($endDate)->endOfDay()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');

            $generateUrl = "https://api.mercadopago.com/v1/account/release_report";
            $generateResponse = Http::withoutVerifying()
                ->withToken($accessToken)
                ->post($generateUrl, [
                    'begin_date' => $beginDate,
                    'end_date' => $endDate
                ]);

            if ($generateResponse->successful()) {
                Log::info("Novo relatório de liberação solicitado com sucesso ao MP para o período {$startDate} a {$endDate}.");
            } else {
                Log::info("Aviso ao solicitar novo relatório de liberação MP (pode já existir uma solicitação em andamento): " . $generateResponse->body());
            }

        } catch (\Exception $e) {
            Log::error("Erro ao processar relatórios de liberação do Mercado Pago: " . $e->getMessage());
        }

        return $count;
    }

    /**
     * Processa o conteúdo CSV de um relatório de liberação do Mercado Pago
     */
    private function processarCsvRelatorio(string $csvContent): int
    {
        // Converter codificação para UTF-8 se necessário
        $encoding = mb_detect_encoding($csvContent, ['UTF-8', 'ISO-8859-1', 'Windows-1252', 'ASCII'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $csvContent = mb_convert_encoding($csvContent, 'UTF-8', $encoding);
        }

        $lines = explode("\n", str_replace("\r", "", $csvContent));
        if (count($lines) < 2) {
            return 0;
        }

        // 1. Procurar a linha de cabeçalho varrendo as primeiras 30 linhas
        $headerLineIndex = -1;
        $headers = [];
        $delimiter = ',';
        
        $maxHeaderScan = min(count($lines), 30);
        for ($i = 0; $i < $maxHeaderScan; $i++) {
            $line = trim($lines[$i]);
            if (empty($line)) continue;
            
            // Auto-detectar delimitador (, ou ;)
            $delim = ',';
            if (strpos($line, ';') !== false && strpos($line, ',') === false) {
                $delim = ';';
            } else if (strpos($line, ';') !== false && strpos($line, ',') !== false) {
                $delim = substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
            }
            
            $cols = str_getcsv($line, $delim);
            $colsLower = array_map(function ($h) {
                return trim(mb_strtolower(str_replace(['"', "'"], '', $h), 'UTF-8'));
            }, $cols);
            
            // Candidatos a cabeçalho da transação: deve conter alguma coluna identificadora de ID
            $hasId = false;
            $idCandidates = [
                'source_id', 'id', 'operation_id', 'transaction_id', 'operacion_id', 
                'id_transacao', 'id_transação', 'id da transacao', 'id da transação', 
                'payment_id', 'payment', 'transacao_id', 'transação_id', 'reference_id',
                'reference', 'referencia', 'referência'
            ];
            foreach ($idCandidates as $cand) {
                if (in_array($cand, $colsLower)) {
                    $hasId = true;
                    break;
                }
            }
            
            // E deve conter alguma coluna de data ou valor
            $hasDateOrVal = false;
            $dateValCandidates = [
                'date', 'generation_date', 'data', 'fecha_liberacion', 'date_released', 
                'date_created', 'date_approved', 'fecha', 'data_liberacao', 'data_liberação',
                'release_date', 'net_credit_amount', 'net_debit_amount', 'amount', 'valor',
                'valor_liquido', 'net_received_amount', 'valor_liquido_recebido', 'valor_recebido',
                'transaction_net_amount', 'net_amount', 'settlement_net_amount'
            ];
            foreach ($dateValCandidates as $cand) {
                if (in_array($cand, $colsLower)) {
                    $hasDateOrVal = true;
                    break;
                }
            }
            
            if ($hasId && $hasDateOrVal) {
                $headerLineIndex = $i;
                $headers = $colsLower;
                $delimiter = $delim;
                break;
            }
        }

        // Se colunas fundamentais não forem encontradas, abortar processamento
        if ($headerLineIndex === -1) {
            $preview = array_slice($lines, 0, 10);
            Log::error('Cabeçalho do CSV do Mercado Pago inválido. Colunas cruciais não encontradas.', [
                'first_lines_preview' => $preview
            ]);
            return 0;
        }

        // Mapeamento de colunas importantes baseado no cabeçalho encontrado
        $colIndex = [
            'date' => $this->findHeaderIndex($headers, [
                'date', 'generation_date', 'data', 'fecha_liberacion', 'date_released', 
                'date_created', 'date_approved', 'fecha', 'data_liberacao', 'data_liberação',
                'release_date', 'transaction_date_short', 'settlement_date_short', 'money_release_date'
            ]),
            'source_id' => $this->findHeaderIndex($headers, [
                'source_id', 'id', 'operation_id', 'transaction_id', 'operacion_id', 
                'id_transacao', 'id_transação', 'id da transacao', 'id da transação', 
                'payment_id', 'payment', 'transacao_id', 'transação_id', 'reference_id',
                'reference', 'referencia', 'referência'
            ]),
            'description' => $this->findHeaderIndex($headers, [
                'description', 'descricao', 'descrição', 'concept', 'concepto', 'detail', 
                'record_type', 'concept_desc', 'motivo', 'tipo_movimentacao', 'tipo_movimentação',
                'store_name', 'transaction_type', 'tipo_transacao', 'tipo_transação'
            ]),
            'net_credit' => $this->findHeaderIndex($headers, [
                'net_credit_amount', 'net_credit', 'credit', 'credito', 'crédito', 
                'amount_credited', 'valor_bruto'
            ]),
            'net_debit' => $this->findHeaderIndex($headers, [
                'net_debit_amount', 'net_debit', 'debit', 'debito', 'débito', 'amount_debited'
            ]),
            'value_signed' => $this->findHeaderIndex($headers, [
                'net_received_amount', 'valor_liquido', 'valor_liquido_recebido', 'valor_líquido', 
                'valor_líquido_recebido', 'valor', 'amount', 'net_amount', 'settlement_net_amount', 
                'transaction_amount', 'valor_recebido', 'transaction_net_amount'
            ]),
            'external_reference' => $this->findHeaderIndex($headers, [
                'external_reference', 'id_externo', 'referencia_externa', 'referência_externa', 'purchase_order'
            ]),
            'saldo' => $this->findHeaderIndex($headers, [
                'saldo', 'balance', 'saldo_atual', 'saldo atual', 'saldo_total', 'saldo total', 'valor_saldo'
            ]),
        ];

        // Se por acaso as colunas principais mapeadas de data ou id forem -1, abortar
        if ($colIndex['source_id'] === -1 || $colIndex['date'] === -1) {
            Log::error('Erro ao mapear colunas essenciais após encontrar linha de cabeçalho.', [
                'headers' => $headers,
                'colIndex' => $colIndex
            ]);
            return 0;
        }

        $count = 0;
        $seenIds = [];

        // Processar registros reais a partir de $headerLineIndex + 1
        for ($i = $headerLineIndex + 1; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if (empty($line)) continue;

            $row = str_getcsv($line, $delimiter);
            if (count($row) < count($headers)) {
                continue;
            }

            $sourceId = trim($row[$colIndex['source_id']] ?? '');
            if (empty($sourceId) || !is_numeric($sourceId)) {
                continue;
            }

            $dateStr = trim($row[$colIndex['date']] ?? '');
            $description = $colIndex['description'] !== -1 ? trim($row[$colIndex['description']] ?? '') : '';
            $externalReference = $colIndex['external_reference'] !== -1 ? trim($row[$colIndex['external_reference']] ?? '') : null;

            // Ignorar lançamentos de retenção/reserva interna do Mercado Pago (ex: reserve_for_payment, reserve_for_payout)
            if (str_contains(strtolower($description), 'reserve_for_')) {
                continue;
            }

            try {
                // Tratar data no formato brasileiro DD-MM-YYYY ou DD/MM/YYYY ou ISO
                if (preg_match('/^(\d{2})[\/-](\d{2})[\/-](\d{4})(.*)$/', $dateStr, $matches)) {
                    $date = "{$matches[3]}-{$matches[2]}-{$matches[1]}";
                } else {
                    $date = Carbon::parse($dateStr)->toDateString();
                }
            } catch (\Exception $e) {
                $date = now()->toDateString();
            }

            $netCredit = $colIndex['net_credit'] !== -1 ? $this->parseMoneyValue($row[$colIndex['net_credit']] ?? '0') : 0.0;
            $netDebit = $colIndex['net_debit'] !== -1 ? $this->parseMoneyValue($row[$colIndex['net_debit']] ?? '0') : 0.0;

            $tipo = 'entrada';
            $valor = 0.0;

            if ($colIndex['value_signed'] !== -1 && ($colIndex['net_credit'] === -1 || $colIndex['net_debit'] === -1)) {
                // Relatórios que utilizam coluna única com sinal positivo/negativo (ex: settlement_net_amount)
                $rawVal = $row[$colIndex['value_signed']] ?? '0';
                $floatVal = $this->parseMoneyValueRaw($rawVal);
                $valor = abs($floatVal);
                $tipo = $floatVal >= 0 ? 'entrada' : 'saida';
            } else if ($netDebit > 0) {
                $tipo = 'saida';
                $valor = $netDebit;
            } else if ($netCredit > 0) {
                $tipo = 'entrada';
                $valor = $netCredit;
            } else if ($colIndex['value_signed'] !== -1) {
                $rawVal = $row[$colIndex['value_signed']] ?? '0';
                $floatVal = $this->parseMoneyValueRaw($rawVal);
                $valor = abs($floatVal);
                $tipo = $floatVal >= 0 ? 'entrada' : 'saida';
            } else {
                continue;
            }

            if (empty($description) || in_array(strtolower($description), ['settlement', 'payout', 'payouts', 'payment', 'regular_payment'])) {
                $payMethodIdx = $this->findHeaderIndex($headers, ['payment_method']);
                $methodVal = $payMethodIdx !== -1 ? strtolower(trim($row[$payMethodIdx] ?? '')) : '';
                if ($methodVal === 'available_money') {
                    $description = $tipo === 'saida' ? 'Pagamento com saldo da conta' : 'Recebimento em conta';
                } elseif ($methodVal === 'pix') {
                    $description = $tipo === 'saida' ? 'Pix enviado' : 'Pix recebido';
                } else {
                    $description = $tipo === 'saida' ? 'Pagamento Mercado Pago' : 'Recebimento Mercado Pago';
                }
            }

            $contaMp = \App\Models\ContaBancaria::where('nome', 'like', '%Mercado Pago%')->first();
            $contaBancariaId = $contaMp ? $contaMp->id : 2;

            $payloadOriginal = [];
            foreach ($colIndex as $key => $index) {
                if ($index !== -1) {
                    $payloadOriginal[$key] = $row[$index] ?? null;
                }
            }
            if (!empty($externalReference)) {
                $payloadOriginal['external_reference'] = $externalReference;
            }

            if (!isset($seenIds[$sourceId])) {
                $seenIds[$sourceId] = 0;
                $fitid = (string) $sourceId;
            } else {
                $seenIds[$sourceId]++;
                $fitid = $sourceId . '_' . $seenIds[$sourceId];
            }

            $existingExtrato = TransacaoExtrato::where('fitid', (string) $fitid)->first();
            $statusToKeep = ($existingExtrato && in_array($existingExtrato->status, ['conciliado', 'ignorado'])) ? $existingExtrato->status : 'pendente';

            // Preservar descrição real já existente (ex: vinda do /v1/payments/search) e enriquecer via API se vier genérica do CSV
            if ($this->isDescricaoGenericaMercadoPago($description)) {
                if ($existingExtrato && !$this->isDescricaoGenericaMercadoPago($existingExtrato->descricao)) {
                    $description = $existingExtrato->descricao;
                } else {
                    $enriched = $this->buscarDescricaoPagamentoMercadoPago($sourceId, $tipo === 'saida');
                    if (!empty($enriched)) {
                        $description = $enriched;
                    }
                }
            }

            // Preservar payload_original detalhado da API se já existir no registro
            $payloadToSave = $payloadOriginal;
            if ($existingExtrato && is_array($existingExtrato->payload_original) && (isset($existingExtrato->payload_original['point_of_interaction']) || isset($existingExtrato->payload_original['transaction_amount']))) {
                $payloadToSave = $existingExtrato->payload_original;
            }

            // Preservar valor_bruto, valor_taxa e valor_liquido reais (vindos da API /v1/payments) para não zerar taxa nem quebrar auto-conciliação
            $valorBrutoToSave = $valor;
            $valorTaxaToSave = 0.0;
            $valorLiquidoToSave = $valor;

            if ($tipo === 'entrada') {
                if ($existingExtrato && (float) $existingExtrato->valor_taxa > 0 && (float) $existingExtrato->valor_bruto > 0) {
                    $valorBrutoToSave = (float) $existingExtrato->valor_bruto;
                    $valorTaxaToSave = (float) $existingExtrato->valor_taxa;
                    $valorLiquidoToSave = (float) ($existingExtrato->valor_liquido ?: max(0, $valorBrutoToSave - $valorTaxaToSave));
                } elseif (is_array($payloadToSave) && !empty($payloadToSave['transaction_amount'])) {
                    $txAmt = round((float) $payloadToSave['transaction_amount'], 2);
                    $netAmt = round((float) ($payloadToSave['transaction_details']['net_received_amount'] ?? $valor), 2);
                    if ($txAmt > $netAmt && $netAmt > 0) {
                        $valorBrutoToSave = $txAmt;
                        $valorLiquidoToSave = $netAmt;
                        $valorTaxaToSave = round(max(0, $txAmt - $netAmt), 2);
                    }
                }
            }

            $transacao = TransacaoExtrato::updateOrCreate(
                ['fitid' => (string) $fitid],
                [
                    'data' => $date,
                    'descricao' => $description,
                    'valor' => $valorBrutoToSave,
                    'valor_bruto' => $valorBrutoToSave,
                    'valor_taxa' => $valorTaxaToSave,
                    'valor_liquido' => $valorLiquidoToSave,
                    'tipo' => $tipo,
                    'status' => $statusToKeep,
                    'origem' => 'mercadopago',
                    'conta_bancaria_id' => $contaBancariaId,
                    'payload_original' => $payloadToSave
                ]
            );

            if ($tipo === 'entrada' && $externalReference && is_numeric($externalReference)) {
                $pedido = \App\Models\Pedido::find($externalReference);
                if ($pedido && ($transacao->status === 'pendente' || empty($transacao->status) || $transacao->wasRecentlyCreated)) {
                    if ($pedido->status_pagamento !== 'aprovado') {
                        $pedido->status_pagamento = 'aprovado';
                        $pedido->status_pedido = 'pago';
                        $pedido->save();
                    }
                    $this->autoConciliarPedido($transacao, $pedido);
                }
            }

            $count++;
        }

        return $count;
    }

    /**
     * Verifica se a descrição de uma transação do Mercado Pago é genérica/vazia.
     */
    private function isDescricaoGenericaMercadoPago(?string $desc): bool
    {
        $norm = mb_strtolower(trim((string) $desc), 'UTF-8');
        if ($norm === '') {
            return true;
        }

        return in_array($norm, [
            'pagamento com saldo da conta',
            'recebimento em conta',
            'pagamento mercado pago',
            'recebimento mercado pago',
            'pagamento via mercado pago',
            'pix enviado',
            'pix recebido',
            'settlement',
            'payout',
            'payouts',
            'payment',
            'regular_payment',
        ], true);
    }

    /**
     * Extrai a descrição mais informativa possível de um pagamento da API do Mercado Pago.
     */
    private function extrairDescricaoMercadoPago(array $payment, bool $isSaida): ?string
    {
        $desc = trim((string) ($payment['description'] ?? ''));
        if ($desc !== '' && !$this->isDescricaoGenericaMercadoPago($desc)) {
            return $desc;
        }

        $commerceName = trim((string) ($payment['point_of_interaction']['transaction_data']['commerce']['name'] ?? ''));
        if ($commerceName !== '') {
            return $commerceName;
        }

        $descriptor = trim((string) ($payment['statement_descriptor'] ?? ''));
        if ($descriptor !== '') {
            return $descriptor;
        }

        $itemTitle = trim((string) ($payment['additional_info']['items'][0]['title'] ?? ''));
        if ($itemTitle !== '') {
            return $itemTitle;
        }

        $paymentType = (string) ($payment['payment_type_id'] ?? '');
        $bankInfo = $payment['point_of_interaction']['transaction_data']['bank_info'] ?? [];
        if ($isSaida) {
            $counterpartyBank = trim((string) ($bankInfo['collector']['long_name'] ?? ''));
            $counterpartyName = trim(trim((string) ($payment['collector']['first_name'] ?? '')) . ' ' . trim((string) ($payment['collector']['last_name'] ?? '')));
        } else {
            $counterpartyBank = trim((string) ($bankInfo['payer']['long_name'] ?? ''));
            $counterpartyName = trim(trim((string) ($payment['payer']['first_name'] ?? '')) . ' ' . trim((string) ($payment['payer']['last_name'] ?? '')));
        }

        $labelPrefix = ($paymentType === 'bank_transfer')
            ? ($isSaida ? 'Pix enviado' : 'Pix recebido')
            : ($isSaida ? 'Pagamento MP' : 'Recebimento MP');

        if ($counterpartyName !== '' && $counterpartyBank !== '') {
            return "{$labelPrefix} - {$counterpartyName} ({$counterpartyBank})";
        }
        if ($counterpartyName !== '') {
            return "{$labelPrefix} - {$counterpartyName}";
        }
        if ($counterpartyBank !== '') {
            return "{$labelPrefix} - {$counterpartyBank}";
        }

        return null;
    }

    /**
     * Consulta /v1/payments/{id} no Mercado Pago para enriquecer descrições vazias vindas do CSV.
     */
    public function buscarDescricaoPagamentoMercadoPago(string $paymentId, bool $isSaida): ?string
    {
        if (!is_numeric($paymentId)) {
            return null;
        }

        $accessToken = config('services.mercadopago.access_token');
        if (empty($accessToken)) {
            return null;
        }

        try {
            $response = Http::withoutVerifying()
                ->timeout(5)
                ->withToken($accessToken)
                ->get("https://api.mercadopago.com/v1/payments/{$paymentId}");

            if ($response->successful()) {
                $payment = $response->json();
                if (is_array($payment)) {
                    return $this->extrairDescricaoMercadoPago($payment, $isSaida);
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Falha ao enriquecer descrição MP para payment #{$paymentId}: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Auxiliar para buscar índice correspondente de cabeçalhos candidatos
     */
    private function findHeaderIndex(array $headers, array $candidates): int
    {
        foreach ($candidates as $candidate) {
            $index = array_search(strtolower($candidate), $headers);
            if ($index !== false) {
                return (int) $index;
            }
        }
        return -1;
    }

    /**
     * Auxiliar para converter valores monetários do CSV em float (preservando valor absoluto)
     */
    private function parseMoneyValue(string $val): float
    {
        $clean = preg_replace('/[^0-9\.,-]/', '', $val);
        if (empty($clean)) return 0.0;

        if (strpos($clean, ',') !== false) {
            if (strpos($clean, '.') !== false) {
                $clean = str_replace('.', '', $clean);
            }
            $clean = str_replace(',', '.', $clean);
        }

        return abs((float) $clean);
    }

    /**
     * Auxiliar para converter valores monetários preservando o sinal negativo
     */
    private function parseMoneyValueRaw(string $val): float
    {
        $clean = preg_replace('/[^0-9\.,-]/', '', $val);
        if (empty($clean)) return 0.0;

        if (strpos($clean, ',') !== false) {
            if (strpos($clean, '.') !== false) {
                $clean = str_replace('.', '', $clean);
            }
            $clean = str_replace(',', '.', $clean);
        }

        return (float) $clean;
    }

    /**
     * Cria a configuração padrão para geração de relatórios de liquidação no Mercado Pago
     */
    private function criarConfiguracaoRelatorioMP(string $accessToken): bool
    {
        try {
            $configUrl = "https://api.mercadopago.com/v1/account/release_report/config";
            $response = Http::withoutVerifying()
                ->withToken($accessToken)
                ->post($configUrl, [
                    'file_name_prefix' => 'mp-liberacoes',
                    'execute_after_withdrawal' => false,
                    'frequency' => [
                        'type' => 'daily',
                        'hour' => 0
                    ],
                    'columns' => [
                        ['key' => 'DATE'],
                        ['key' => 'SOURCE_ID'],
                        ['key' => 'EXTERNAL_REFERENCE'],
                        ['key' => 'RECORD_TYPE'],
                        ['key' => 'DESCRIPTION'],
                        ['key' => 'NET_CREDIT_AMOUNT'],
                        ['key' => 'NET_DEBIT_AMOUNT']
                    ]
                ]);

            if ($response->successful()) {
                Log::info('Configuração de relatórios de liberação criada com sucesso no Mercado Pago.');
                return true;
            }

            Log::error('Erro ao criar configuração de relatórios de liberação no Mercado Pago', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
        } catch (\Exception $e) {
            Log::error('Exceção ao criar configuração de relatórios no Mercado Pago: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Sincroniza o Account Money Report do Mercado Pago.
     * Esse relatório contém TODAS as movimentações da conta: entradas, saídas,
     * compras no Mercado Livre, transferências, tarifas, etc.
     * É a fonte correta para capturar débitos como "Compra - Mercado Livre".
     */
    public function sincronizarAccountMoneyReport(string $startDate, string $endDate): int
    {
        $accessToken = config('services.mercadopago.access_token');
        if (empty($accessToken)) {
            Log::warning('Token do Mercado Pago não configurado. Account Money Report ignorado.');
            return 0;
        }

        $count = 0;

        try {
            // 1. Listar relatórios disponíveis do tipo settlement_report (Account Money)
            $listUrl = 'https://api.mercadopago.com/v1/account/settlement_report/list';
            $response = Http::withoutVerifying()->withToken($accessToken)->get($listUrl);

            if (!$response->successful()) {
                Log::warning('Account Money Report: não foi possível listar relatórios.', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                // Tenta solicitar a geração mesmo assim
                $this->solicitarAccountMoneyReport($accessToken, $startDate, $endDate);
                return 0;
            }

            $reports = $response->json();
            if (!is_array($reports)) {
                Log::warning('Account Money Report: resposta inesperada (não é array).', ['body' => $response->body()]);
                return 0;
            }

            $reqStart = Carbon::parse($startDate)->startOfDay();
            $reqEnd   = Carbon::parse($endDate)->endOfDay();

            // 2. Filtrar relatórios que intersectam o período solicitado
            $relevantes = array_filter($reports, function ($report) use ($reqStart, $reqEnd) {
                $status = $report['status'] ?? '';
                if (!in_array($status, ['processed', 'enabled', 'ready'])) {
                    return false;
                }
                $repStart = !empty($report['begin_date']) ? Carbon::parse($report['begin_date']) : null;
                $repEnd   = !empty($report['end_date'])   ? Carbon::parse($report['end_date'])   : null;

                if ($repStart && $repEnd) {
                    return $repStart->lte($reqEnd) && $repEnd->gte($reqStart);
                }
                return true; // Se não tiver datas, inclui por precaução
            });

            // Ordena por data de criação decrescente e pega os 5 mais recentes
            usort($relevantes, fn($a, $b) => strcmp($b['date_created'] ?? '', $a['date_created'] ?? ''));
            $relevantes = array_slice($relevantes, 0, 5);

            foreach ($relevantes as $report) {
                $fileName = $report['file_name'] ?? null;
                if (!$fileName) continue;

                Log::info("Account Money Report: baixando {$fileName}");
                $downloadUrl = "https://api.mercadopago.com/v1/account/settlement_report/{$fileName}";
                $download = Http::withoutVerifying()->withToken($accessToken)->get($downloadUrl);

                if ($download->successful()) {
                    // Reutiliza o mesmo parser de CSV que já existe
                    $count += $this->processarCsvRelatorio($download->body());
                } else {
                    Log::error("Account Money Report: erro ao baixar {$fileName}", [
                        'status' => $download->status(),
                    ]);
                }
            }

            // 3. Solicitar geração de um novo relatório para o período (assíncrono)
            $this->solicitarAccountMoneyReport($accessToken, $startDate, $endDate);

        } catch (\Exception $e) {
            Log::error('Erro ao processar Account Money Report do Mercado Pago: ' . $e->getMessage());
        }

        return $count;
    }

    /**
     * Solicita a geração assíncrona de um novo Account Money Report no MP
     */
    private function solicitarAccountMoneyReport(string $accessToken, string $startDate, string $endDate): void
    {
        $beginDate = Carbon::parse($startDate)->startOfDay()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
        $endDate   = Carbon::parse($endDate)->endOfDay()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');

        $response = Http::withoutVerifying()
            ->withToken($accessToken)
            ->post('https://api.mercadopago.com/v1/account/settlement_report', [
                'begin_date' => $beginDate,
                'end_date'   => $endDate,
            ]);

        if ($response->successful()) {
            Log::info("Account Money Report: geração solicitada para {$startDate} a {$endDate}.");
        } else {
            Log::info('Account Money Report: aviso ao solicitar geração (pode já existir): ' . $response->body());
        }
    }

    /**
     * Sincroniza as transações do extrato do Banco Inter via API Banking v2
     */
    public function sincronizarBancoInter(string $startDate, string $endDate): int
    {
        $config = config('services.banco_inter');
        if (empty($config['client_id']) || empty($config['client_secret'])) {
            throw new \Exception("Credenciais do Banco Inter (Client ID / Client Secret) não configuradas no arquivo .env.");
        }

        $certPath = $config['cert_path'];
        $keyPath = $config['key_path'];

        // Resolve caminhos relativos ao diretório storage se não forem absolutos
        if (!str_starts_with($certPath, '/') && !str_starts_with($certPath, '\\') && !preg_match('/^[a-zA-Z]:/', $certPath)) {
            $certPath = storage_path($certPath);
        }
        if (!str_starts_with($keyPath, '/') && !str_starts_with($keyPath, '\\') && !preg_match('/^[a-zA-Z]:/', $keyPath)) {
            $keyPath = storage_path($keyPath);
        }

        // Simulador de Sandbox para facilitar testes locais sem certificados reais configurados
        if ($config['sandbox'] && (!file_exists($certPath) || !file_exists($keyPath))) {
            Log::warning('Banco Inter em modo Sandbox sem certificados mTLS configurados. Simulando resposta para o período selecionado.');
            return $this->simularResponseSandboxBancoInter($startDate, $endDate);
        }

        if (!file_exists($certPath) || !file_exists($keyPath)) {
            throw new \Exception("Arquivos de certificado mTLS do Banco Inter não foram encontrados. Certificado esperado em: {$certPath}. Chave esperada em: {$keyPath}");
        }

        $baseUrl = $config['sandbox'] ? 'https://cdpj-sandbox.partners.uatinter.co' : 'https://cdpj.partners.bancointer.com.br';
        $tokenUrl = $config['sandbox'] ? 'https://cdpj-sandbox.partners.uatinter.co/oauth/v2/token' : 'https://cdpj.partners.bancointer.com.br/oauth/v2/token';

        Log::info('Solicitando token OAuth para Banco Inter...', ['url' => $tokenUrl]);

        // 1. Obter Token OAuth com mTLS
        $tokenResponse = Http::withoutVerifying()
            ->withOptions([
                'cert' => $certPath,
                'ssl_key' => $keyPath,
            ])
            ->asForm()
            ->post($tokenUrl, [
                'grant_type' => 'client_credentials',
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'scope' => 'extrato.read'
            ]);

        if (!$tokenResponse->successful()) {
            Log::error('Erro na autenticação OAuth2 do Banco Inter', [
                'status' => $tokenResponse->status(),
                'body' => $tokenResponse->body()
            ]);
            throw new \Exception("Erro ao autenticar no Banco Inter (Status {$tokenResponse->status()}): " . $tokenResponse->body());
        }

        $accessToken = $tokenResponse->json()['access_token'] ?? null;
        if (empty($accessToken)) {
            throw new \Exception("Token de acesso não encontrado na resposta do Banco Inter.");
        }

        // 2. Chamar API de Extrato
        $beginDate = Carbon::parse($startDate)->toDateString();
        $endDate = Carbon::parse($endDate)->toDateString();
        
        $extratoUrl = "{$baseUrl}/banking/v2/extrato?dataInicio={$beginDate}&dataFim={$endDate}";
        Log::info('Buscando extrato da conta Banco Inter...', ['url' => $extratoUrl]);

        $response = Http::withoutVerifying()
            ->withToken($accessToken)
            ->withOptions([
                'cert' => $certPath,
                'ssl_key' => $keyPath,
            ])
            ->get($extratoUrl);

        if (!$response->successful()) {
            Log::error('Erro ao buscar extrato do Banco Inter', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            throw new \Exception("Erro ao obter extrato do Banco Inter (Status {$response->status()}): " . $response->body());
        }

        $data = $response->json();
        $transacoes = $data['transacoes'] ?? [];

        Log::info("Processando " . count($transacoes) . " transações retornadas pelo Banco Inter.");

        // Localiza a conta do Banco Inter pelo nome ou ID
        $contaInter = \App\Models\ContaBancaria::where('nome', 'like', '%Inter%')->first();
        $contaBancariaId = $contaInter ? $contaInter->id : 1;

        $count = 0;
        $seenFitids = [];
        foreach ($transacoes as $item) {
            $tipo = isset($item['tipoOperacao']) && strtolower($item['tipoOperacao']) === 'd' ? 'saida' : 'entrada';
            $valor = abs((float) ($item['valor'] ?? 0));
            if ($valor <= 0) continue;

            $date = Carbon::parse($item['dataEntrada'] ?? now())->toDateString();
            $descricao = $item['descricao'] ?? $item['titulo'] ?? 'Movimentação Banco Inter';

            // Garante um FITID único. Se CPMF/NSU não forem retornados, criamos um hash determinístico.
            $baseFitid = $item['cpmf'] ?? $item['nsu'] ?? 'inter_' . md5($date . $tipo . $valor . $descricao);

            if (!isset($seenFitids[$baseFitid])) {
                $seenFitids[$baseFitid] = 0;
                $fitid = $baseFitid;
            } else {
                $seenFitids[$baseFitid]++;
                $fitid = $baseFitid . '_' . $seenFitids[$baseFitid];
            }

            TransacaoExtrato::updateOrCreate(
                ['fitid' => (string) $fitid],
                [
                    'data' => $date,
                    'descricao' => $descricao,
                    'valor' => $valor,
                    'valor_bruto' => $valor,
                    'valor_taxa' => 0,
                    'valor_liquido' => $valor,
                    'tipo' => $tipo,
                    'origem' => 'bancointer',
                    'conta_bancaria_id' => $contaBancariaId,
                    'payload_original' => $item
                ]
            );

            $count++;
        }

        try {
            $this->autoConciliarTransacoesPendentes($contaBancariaId);
        } catch (\Exception $e) {
            Log::error("Erro na auto-conciliação pós-sincronização Banco Inter: " . $e->getMessage());
        }

        return $count;
    }

    /**
     * Simula transações do Banco Inter para o ambiente de Sandbox sem certificados
     */
    private function simularResponseSandboxBancoInter(string $startDate, string $endDate): int
    {
        $contaInter = \App\Models\ContaBancaria::where('nome', 'like', '%Inter%')->first();
        $contaBancariaId = $contaInter ? $contaInter->id : 1;

        $mockTransacoes = [
            [
                'dataEntrada' => Carbon::parse($startDate)->toDateString(),
                'tipoTransacao' => 'PIX RECEBIDO',
                'tipoOperacao' => 'C',
                'valor' => '120.50',
                'titulo' => 'Pix Recebido',
                'descricao' => 'Pix recebido de Maria Oliveira Silva'
            ],
            [
                'dataEntrada' => Carbon::parse($startDate)->addDays(1)->toDateString(),
                'tipoTransacao' => 'TARIFA',
                'tipoOperacao' => 'D',
                'valor' => '5.90',
                'titulo' => 'Tarifa de Conta',
                'descricao' => 'Tarifa Mensalidade Conta PJ Banco Inter'
            ],
            [
                'dataEntrada' => Carbon::parse($endDate)->toDateString(),
                'tipoTransacao' => 'PIX ENVIADO',
                'tipoOperacao' => 'D',
                'valor' => '45.00',
                'titulo' => 'Pix Enviado',
                'descricao' => 'Pix enviado para Distribuidora de Sacolas LTDA'
            ]
        ];

        $count = 0;
        $seenFitids = [];
        foreach ($mockTransacoes as $item) {
            $tipo = strtolower($item['tipoOperacao']) === 'd' ? 'saida' : 'entrada';
            $valor = (float) $item['valor'];
            $date = $item['dataEntrada'];
            $descricao = $item['descricao'];
            
            $baseFitid = 'mock_inter_' . md5($date . $item['tipoOperacao'] . $item['valor'] . $descricao);

            if (!isset($seenFitids[$baseFitid])) {
                $seenFitids[$baseFitid] = 0;
                $fitid = $baseFitid;
            } else {
                $seenFitids[$baseFitid]++;
                $fitid = $baseFitid . '_' . $seenFitids[$baseFitid];
            }

            TransacaoExtrato::updateOrCreate(
                ['fitid' => (string) $fitid],
                [
                    'data' => $date,
                    'descricao' => $descricao,
                    'valor' => $valor,
                    'valor_bruto' => $valor,
                    'valor_taxa' => 0,
                    'valor_liquido' => $valor,
                    'tipo' => $tipo,
                    'origem' => 'bancointer',
                    'conta_bancaria_id' => $contaBancariaId,
                    'payload_original' => $item
                ]
            );
            $count++;
        }

        return $count;
    }

    /**
     * Tenta conciliar automaticamente transações pendentes que já possuem movimentações correspondentes no sistema
     */
    public function autoConciliarTransacoesPendentes(?int $contaBancariaId = null): int
    {
        // 0. Auto-conciliar pares de transferências entre contas bancárias da empresa primeiro
        $countTransferencias = 0;
        try {
            $countTransferencias = $this->autoConciliarTransferenciasEntreContas($contaBancariaId);
        } catch (\Exception $e) {
            Log::error("Erro na auto-conciliação de transferências entre contas: " . $e->getMessage());
        }

        $query = TransacaoExtrato::where('status', 'pendente');
        if ($contaBancariaId) {
            $query->where('conta_bancaria_id', $contaBancariaId);
        }
        $transacoes = $query->get();
        $regrasRaw = \DB::table('configuracoes')->where('chave', 'regras_conciliacao')->value('valor');
        $regras = json_decode($regrasRaw, true) ?: [];

        $count = $countTransferencias;
        foreach ($transacoes as $transacao) {
            $valorCheck = $transacao->valor_bruto ?? $transacao->valor;
            $dataMinCheck = Carbon::parse($transacao->data)->subDays(3)->toDateString();
            $dataMaxCheck = Carbon::parse($transacao->data)->addDays(3)->toDateString();

            // Pré-checagem rápida sem lock para evitar transações de BD desnecessárias
            $hasCandidateMovs = \App\Models\Movimentacao::where('valor_pago', $valorCheck)
                ->where('conta_bancaria_id', $transacao->conta_bancaria_id)
                ->whereDoesntHave('transacaoExtrato')
                ->whereBetween('data_pagamento', [$dataMinCheck, $dataMaxCheck])
                ->exists();

            $hasMatchingRule = false;
            if (!empty($regras)) {
                $tDescLower = mb_strtolower($transacao->descricao, 'UTF-8');
                foreach ($regras as $r) {
                    if (($r['tipo'] ?? 'sugestao') === 'sugestao') {
                        $ruleDescLower = mb_strtolower($r['descricao_banco'], 'UTF-8');
                        if (str_contains($tDescLower, $ruleDescLower)) {
                            if (isset($r['valor']) && $r['valor'] !== '' && $r['valor'] !== null) {
                                if (abs((float)$r['valor'] - (float)$valorCheck) < 0.05) {
                                    $hasMatchingRule = true;
                                    break;
                                }
                            } else {
                                $hasMatchingRule = true;
                                break;
                            }
                        }
                    }
                }
            }

            // Identificar se a transação refere-se a um Pedido do sistema (ex: external_reference ou "Pedido #PED-XXXXXX")
            $pedidoIdRef = null;
            if ($transacao->tipo === 'entrada') {
                $payloadRef = $transacao->payload_original['external_reference'] ?? null;
                if ($payloadRef && is_numeric($payloadRef)) {
                    $pedidoIdRef = (int) $payloadRef;
                } elseif (preg_match('/ped-0*([0-9]+)/i', $transacao->descricao, $mPed)) {
                    $pedidoIdRef = (int) $mPed[1];
                }
            }

            $pedidoCandidate = null;
            if ($pedidoIdRef) {
                $pedidoCandidate = \App\Models\Pedido::find($pedidoIdRef);
            }

            if (!$hasCandidateMovs && !$hasMatchingRule && !$pedidoCandidate) {
                continue;
            }

            $matched = \DB::transaction(function () use ($transacao, $pedidoCandidate) {
                // Lock row
                $tLock = TransacaoExtrato::lockForUpdate()->find($transacao->id);
                if (!$tLock || $tLock->status === 'conciliado') {
                    return false;
                }

                // Se houver pedido candidato direto pelo extrato, concilia com prioridade máxima
                if ($pedidoCandidate) {
                    if ($pedidoCandidate->status_pagamento !== 'aprovado') {
                        $pedidoCandidate->status_pagamento = 'aprovado';
                        $pedidoCandidate->status_pedido    = 'pago';
                        $pedidoCandidate->save();
                    }
                    $this->autoConciliarPedido($tLock, $pedidoCandidate);
                    return true;
                }

                $valor = $tLock->valor_bruto ?? $tLock->valor;
                $dataMin = Carbon::parse($tLock->data)->subDays(3)->toDateString();
                $dataMax = Carbon::parse($tLock->data)->addDays(3)->toDateString();

                // Busca movimentações pendentes de vinculação com mesmo valor e conta
                $movs = \App\Models\Movimentacao::where('valor_pago', $valor)
                    ->where('conta_bancaria_id', $tLock->conta_bancaria_id)
                    ->whereDoesntHave('transacaoExtrato')
                    ->whereBetween('data_pagamento', [$dataMin, $dataMax])
                    ->with('lancamento.pessoa')
                    ->get();

                foreach ($movs as $mov) {
                    $lancamento = $mov->lancamento;
                    if (!$lancamento) continue;

                    $match = false;

                    // 1. Tenta casar pelo nome da pessoa
                    if ($lancamento->pessoa && $lancamento->pessoa->nome) {
                        $nomePessoa = mb_strtolower($lancamento->pessoa->nome, 'UTF-8');
                        $descTransacao = mb_strtolower($tLock->descricao, 'UTF-8');

                        // Remove acentos/caracteres especiais
                        $nomeNormalizado = preg_replace('/[^a-z0-9 ]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $nomePessoa));
                        $descNormalizada = preg_replace('/[^a-z0-9 ]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $descTransacao));

                        $partes = explode(' ', $nomeNormalizado);
                        $partesValidas = array_filter($partes, function($p) { return strlen($p) > 2; });

                        if (!empty($partesValidas)) {
                            $matchCount = 0;
                            foreach ($partesValidas as $parte) {
                                if (str_contains($descNormalizada, $parte)) {
                                    $matchCount++;
                                }
                            }
                            if ($matchCount >= max(1, count($partesValidas) / 2)) {
                                $match = true;
                            }
                        }
                    }

                    // 2. Tenta casar se for pedido e a descrição contiver o ID do pedido
                    if (!$match && $lancamento->referencia_tipo === 'pedido') {
                        $pedidoId = $lancamento->referencia_id;
                        $descTransacao = mb_strtolower($tLock->descricao, 'UTF-8');
                        if (str_contains($descTransacao, "ped-" . str_pad($pedidoId, 6, '0', STR_PAD_LEFT)) || str_contains($descTransacao, (string)$pedidoId)) {
                            $match = true;
                        }
                    }

                    if ($match) {
                        // Vincula!
                        $mov->update(['transacao_extrato_id' => $tLock->id]);
                        $tLock->update([
                            'status' => 'conciliado',
                            'movimentacao_id' => $mov->id
                        ]);
                        Log::info("Auto-conciliação automática de extrato realizada: Movimentacao #{$mov->id} -> Transacao {$tLock->fitid}");
                        return true;
                    }
                }

                // 3. Regra Solicitada pelo Usuário: Aplica a sugestão padrão de maior pontuação (Score >= 140)
                $regrasRaw = \DB::table('configuracoes')->where('chave', 'regras_conciliacao')->value('valor');
                $regras = json_decode($regrasRaw, true) ?: [];

                if (!empty($regras)) {
                    $sugestoes = $this->obterSugestoesParaTransacao($tLock, null, $regras);
                    if ($sugestoes->isNotEmpty()) {
                        $sug = $sugestoes->first();
                        if (isset($sug->score) && $sug->score >= 140) {
                            // Trava de Segurança: Transferências NUNCA podem ser auto-conciliadas de forma unilateral/solta por regra padrão!
                            $isTransferCat = false;
                            if (!empty($sug->classificacao_financeira_id)) {
                                $catObj = \App\Models\ClassificacaoFinanceira::find($sug->classificacao_financeira_id);
                                if ($catObj && (str_contains(mb_strtolower($catObj->nome, 'UTF-8'), 'transfer') || $catObj->codigo_contabil === '9.99')) {
                                    $isTransferCat = true;
                                }
                            }

                            if ($isTransferCat) {
                                Log::info("Auto-conciliação unilateral por regra ignorada para Transação #{$tLock->id}: Transferências exigem paridade entre contas.");
                                return false;
                            }

                            if (!empty($sug->is_virtual)) {
                                $this->vincularNovoLancamento(
                                    $tLock->id,
                                    $sug->classificacao_financeira_id,
                                    $sug->pessoa_id,
                                    $tLock->conta_bancaria_id
                                );
                            } elseif (!empty($sug->id)) {
                                $this->vincular($tLock->id, $sug->id);
                            }
                            Log::info("Auto-conciliação por Regra Padrão realizada: Transação #{$tLock->id} ({$tLock->descricao}) -> Pessoa #{$sug->pessoa_id}, Classificação #{$sug->classificacao_financeira_id}");
                            return true;
                        }
                    }
                }

                return false;
            });

            if ($matched) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Obtém todas as sugestões para uma transação de extrato pendente (usado para auto-conciliação de regra única)
     */
    public function obterSugestoesParaTransacao(TransacaoExtrato $t, $lancamentos = null, ?array $regras = null)
    {
        if ($lancamentos === null) {
            $lancamentos = Lancamento::with(['pessoa', 'classificacaoFinanceira'])
                ->where(function ($q) {
                    $q->where('status', 'pendente')
                        ->orWhere(function ($q2) {
                            $q2->where('status', 'pago')
                                ->whereDoesntHave('movimentacoes', function ($q3) {
                                    $q3->whereHas('transacaoExtrato');
                                });
                        });
                })
                ->orderBy('data_vencimento', 'asc')
                ->get();
        }

        if ($regras === null) {
            $regrasRaw = \DB::table('configuracoes')->where('chave', 'regras_conciliacao')->value('valor');
            $regras = json_decode($regrasRaw, true) ?: [];
        }

        $regraCorrespondente = null;
        $tDescLower = mb_strtolower($t->descricao, 'UTF-8');
        $candidateRules = [];
        foreach ($regras as $r) {
            if (($r['tipo'] ?? 'sugestao') === 'sugestao') {
                $ruleDescLower = mb_strtolower($r['descricao_banco'], 'UTF-8');
                if (str_contains($tDescLower, $ruleDescLower)) {
                    $candidateRules[] = $r;
                }
            }
        }

        // 1. Tentar regra com valor específico primeiro
        foreach ($candidateRules as $r) {
            if (isset($r['valor']) && $r['valor'] !== '' && $r['valor'] !== null) {
                if (abs((float)$r['valor'] - (float)$t->valor) < 0.05) {
                    $regraCorrespondente = $r;
                    break;
                }
            }
        }

        // 2. Fallback para regra geral (sem valor)
        if (!$regraCorrespondente) {
            foreach ($candidateRules as $r) {
                if (!isset($r['valor']) || $r['valor'] === '' || $r['valor'] === null) {
                    $regraCorrespondente = $r;
                    break;
                }
            }
        }

        $exclusoes = [];
        foreach ($regras as $r) {
            if (($r['tipo'] ?? 'sugestao') === 'exclusao') {
                $ruleDescLower = mb_strtolower($r['descricao_banco'], 'UTF-8');
                if (str_contains($tDescLower, $ruleDescLower)) {
                    if (isset($r['valor']) && $r['valor'] !== '' && $r['valor'] !== null) {
                        if (abs((float)$r['valor'] - (float)$t->valor) >= 0.05) {
                            continue;
                        }
                    }
                    $exclusoes[] = [
                        'pessoa_id' => (int) $r['pessoa_id'],
                        'classificacao_financeira_id' => (int) $r['classificacao_financeira_id']
                    ];
                }
            }
        }

        $sugestoesFinal = collect();

        if ($regraCorrespondente) {
            $matchedRuleOpen = $lancamentos->filter(function ($l) use ($regraCorrespondente, $t) {
                $tTipoMapped = ($t->tipo === 'entrada') ? 'receita' : 'despesa';
                if ($l->tipo !== $tTipoMapped 
                    || $l->pessoa_id != $regraCorrespondente['pessoa_id'] 
                    || $l->classificacao_financeira_id != $regraCorrespondente['classificacao_financeira_id']) {
                    return false;
                }
                
                if ($l->status === 'pago') {
                    $diferencaDias = abs(Carbon::parse($t->data)->diffInDays(Carbon::parse($l->data_vencimento)));
                    if ($diferencaDias > 10) return false;
                }
                
                $valorPagoTotal = (float) $l->movimentacoes->sum('valor_pago');
                $saldoRestante = max(0.00, (float) $l->valor_total - $valorPagoTotal);
                $valMatch = abs((float)$t->valor - (float)$l->valor_total) < 0.05;
                $saldoMatch = abs((float)$t->valor - $saldoRestante) < 0.05;
                return $valMatch || $saldoMatch;
            });

            foreach ($matchedRuleOpen as $l) {
                $lClone = clone $l;
                $lClone->score = 150;
                $lClone->motivos_match = ['Regra padrão de conciliação'];
                $lClone->is_valid_suggestion = true;
                $sugestoesFinal->push($lClone);
            }

            $pessoaModel = \App\Models\Pessoa::find($regraCorrespondente['pessoa_id']);
            $classificacaoModel = \App\Models\ClassificacaoFinanceira::find($regraCorrespondente['classificacao_financeira_id']);
            
            if ($pessoaModel && $classificacaoModel) {
                $virtualRule = (object) [
                    'id' => null,
                    'is_virtual' => true,
                    'descricao' => 'Criar Lançamento Rápido',
                    'tipo' => ($t->tipo === 'entrada') ? 'receita' : 'despesa',
                    'valor_total' => $t->valor,
                    'pessoa_id' => $pessoaModel->id,
                    'pessoa' => $pessoaModel,
                    'classificacao_financeira_id' => $classificacaoModel->id,
                    'classificacaoFinanceira' => $classificacaoModel,
                    'score' => 140,
                    'motivos_match' => ['Regra padrão'],
                    'is_valid_suggestion' => true
                ];
                $sugestoesFinal->push($virtualRule);
            }
        }

        $sugestoesFinal = $sugestoesFinal->reject(function ($sug) use ($exclusoes) {
            foreach ($exclusoes as $exc) {
                if ($exc['pessoa_id'] == $sug->pessoa_id && $exc['classificacao_financeira_id'] == $sug->classificacao_financeira_id) {
                    return true;
                }
            }
            return false;
        });

        $sugestoesUnicas = collect();
        foreach ($sugestoesFinal as $sug) {
            if ($sug->id !== null) {
                if (!$sugestoesUnicas->contains('id', $sug->id)) {
                    $sugestoesUnicas->push($sug);
                }
            } else {
                $exists = $sugestoesUnicas->contains(function ($value) use ($sug) {
                    return $value->id === null 
                        && $value->pessoa_id == $sug->pessoa_id 
                        && $value->classificacao_financeira_id == $sug->classificacao_financeira_id;
                });
                if (!$exists) {
                    $sugestoesUnicas->push($sug);
                }
            }
        }

        return $sugestoesUnicas->sortByDesc('score');
    }

    /**
     * Identifica e concilia automaticamente transferências entre contas bancárias da empresa.
     */
    public function autoConciliarTransferenciasEntreContas(?int $contaBancariaId = null): int
    {
        $query = TransacaoExtrato::where('status', 'pendente')->where('tipo', 'saida');
        if ($contaBancariaId) {
            $query->where('conta_bancaria_id', $contaBancariaId);
        }
        $saidasPendentes = $query->get();

        $catTransferencia = \App\Models\ClassificacaoFinanceira::where(function ($q) {
                $q->where('nome', 'like', '%Transfer%')
                  ->orWhere('codigo_contabil', '9.99');
            })
            ->first();

        if (!$catTransferencia) {
            $catTransferencia = \App\Models\ClassificacaoFinanceira::create([
                'user_id' => 1,
                'nome' => 'Transferência entre Contas',
                'codigo_contabil' => '9.99',
                'tipo_natureza' => 'despesa',
                'nivel' => 'sintetico',
                'area_finalidade' => 'geral',
            ]);
        }

        $count = 0;

        foreach ($saidasPendentes as $saida) {
            $valorCheck = (float) ($saida->valor_bruto ?? $saida->valor);
            $dataMinCheck = Carbon::parse($saida->data)->subDays(3)->toDateString();
            $dataMaxCheck = Carbon::parse($saida->data)->addDays(3)->toDateString();

            $hasEntradaCandidate = TransacaoExtrato::where('status', 'pendente')
                ->where('tipo', 'entrada')
                ->where('conta_bancaria_id', '!=', $saida->conta_bancaria_id)
                ->whereBetween('data', [$dataMinCheck, $dataMaxCheck])
                ->whereRaw('ABS(COALESCE(valor_bruto, valor) - ?) < 0.05', [$valorCheck])
                ->exists();

            if (!$hasEntradaCandidate) {
                continue;
            }

            $matched = \DB::transaction(function () use ($saida, $catTransferencia) {
                $saidaLock = TransacaoExtrato::lockForUpdate()->find($saida->id);
                if (!$saidaLock || $saidaLock->status === 'conciliado') {
                    return false;
                }

                $valor = (float) ($saidaLock->valor_bruto ?? $saidaLock->valor);
                $dataMin = Carbon::parse($saidaLock->data)->subDays(3)->toDateString();
                $dataMax = Carbon::parse($saidaLock->data)->addDays(3)->toDateString();

                // Buscar uma entrada pendente correspondente em OUTRA conta bancária
                $entradaQuery = TransacaoExtrato::lockForUpdate()
                    ->where('status', 'pendente')
                    ->where('tipo', 'entrada')
                    ->where('conta_bancaria_id', '!=', $saidaLock->conta_bancaria_id)
                    ->whereBetween('data', [$dataMin, $dataMax])
                    ->whereRaw('ABS(valor - ?) < 0.05', [$valor]);

                $entradasCandidatas = $entradaQuery->get();

                if ($entradasCandidatas->isEmpty()) {
                    return false;
                }

                $entradaMatched = null;
                foreach ($entradasCandidatas as $cand) {
                    if ($this->isTransacaoTransferenciaContasProprias($saidaLock, $cand)) {
                        $entradaMatched = $cand;
                        break;
                    }
                }

                if (!$entradaMatched || $entradaMatched->status === 'conciliado') {
                    return false;
                }

                // Conciliar Par de Extratos de Transferência entre Contas Próprias
                $lancSaida = Lancamento::create([
                    'user_id' => \Illuminate\Support\Facades\Auth::id() ?? 1,
                    'tipo' => 'despesa',
                    'status' => 'pago',
                    'pessoa_id' => null,
                    'classificacao_financeira_id' => $catTransferencia->id,
                    'data_emissao' => $saidaLock->data,
                    'data_vencimento' => $saidaLock->data,
                    'valor_total' => $valor,
                    'descricao' => 'Transferência enviada - ' . $saidaLock->descricao,
                ]);

                $movSaida = \App\Models\Movimentacao::create([
                    'lancamento_id' => $lancSaida->id,
                    'conta_bancaria_id' => $saidaLock->conta_bancaria_id,
                    'data_pagamento' => $saidaLock->data,
                    'valor_pago' => $valor,
                    'forma_pagamento' => 'transferencia',
                    'transacao_extrato_id' => $saidaLock->id,
                ]);

                $saidaLock->update([
                    'status' => 'conciliado',
                    'movimentacao_id' => $movSaida->id
                ]);

                $lancEntrada = Lancamento::create([
                    'user_id' => \Illuminate\Support\Facades\Auth::id() ?? 1,
                    'tipo' => 'receita',
                    'status' => 'pago',
                    'pessoa_id' => null,
                    'classificacao_financeira_id' => $catTransferencia->id,
                    'data_emissao' => $entradaMatched->data,
                    'data_vencimento' => $entradaMatched->data,
                    'valor_total' => $valor,
                    'descricao' => 'Transferência recebida - ' . $entradaMatched->descricao,
                ]);

                $movEntrada = \App\Models\Movimentacao::create([
                    'lancamento_id' => $lancEntrada->id,
                    'conta_bancaria_id' => $entradaMatched->conta_bancaria_id,
                    'data_pagamento' => $entradaMatched->data,
                    'valor_pago' => $valor,
                    'forma_pagamento' => 'transferencia',
                    'transacao_extrato_id' => $entradaMatched->id,
                ]);

                $entradaMatched->update([
                    'status' => 'conciliado',
                    'movimentacao_id' => $movEntrada->id
                ]);

                Log::info("Auto-conciliação de Transferência entre Contas realizada: Saída #{$saidaLock->id} (Conta {$saidaLock->conta_bancaria_id}) <-> Entrada #{$entradaMatched->id} (Conta {$entradaMatched->conta_bancaria_id}) | Valor: R$ {$valor}");

                return true;
            });

            if ($matched) {
                $count++;
            }
        }

        // Etapa 2: Resolver extratos pendentes que tenham contrapartida de movimentação de transferência solta na outra conta
        $pendentesQuery = TransacaoExtrato::where('status', 'pendente');
        if ($contaBancariaId) {
            $pendentesQuery->where('conta_bancaria_id', $contaBancariaId);
        }
        $pendentesRestantes = $pendentesQuery->get();

        foreach ($pendentesRestantes as $tPendente) {
            $valorCheck = (float) ($tPendente->valor_bruto ?? $tPendente->valor);
            $dataMinCheck = Carbon::parse($tPendente->data)->subDays(3)->toDateString();
            $dataMaxCheck = Carbon::parse($tPendente->data)->addDays(3)->toDateString();

            // Procurar Movimentação de transferência sem transacao_extrato_id em OUTRA conta bancária
            $movOrfa = \App\Models\Movimentacao::where('conta_bancaria_id', '!=', $tPendente->conta_bancaria_id)
                ->whereNull('transacao_extrato_id')
                ->whereBetween('data_pagamento', [$dataMinCheck, $dataMaxCheck])
                ->whereRaw('ABS(valor_pago - ?) < 0.05', [$valorCheck])
                ->whereHas('lancamento', function($q) use ($catTransferencia) {
                    $q->where('classificacao_financeira_id', $catTransferencia->id)
                      ->orWhere('descricao', 'like', '%Transfer%');
                })
                ->first();

            if ($movOrfa) {
                $linked = \DB::transaction(function() use ($tPendente, $movOrfa) {
                    $tLock = TransacaoExtrato::lockForUpdate()->find($tPendente->id);
                    if (!$tLock || $tLock->status === 'conciliado') return false;

                    $movOrfa->update(['transacao_extrato_id' => $tLock->id]);
                    $tLock->update([
                        'status' => 'conciliado',
                        'movimentacao_id' => $movOrfa->id
                    ]);
                    Log::info("Auto-vinculação de extrato pendente a contrapartida de transferência solta realizada: Transacao #{$tLock->id} -> Movimentacao #{$movOrfa->id}");
                    return true;
                });
                if ($linked) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Valida estritamente se duas transações de extrato (saída e entrada) são genuinamente uma transferência entre contas próprias.
     */
    private function isTransacaoTransferenciaContasProprias(TransacaoExtrato $saida, TransacaoExtrato $entrada): bool
    {
        $saidaDesc = mb_strtolower($saida->descricao, 'UTF-8');
        $entradaDesc = mb_strtolower($entrada->descricao, 'UTF-8');

        // 1. Rejeição explícita: Pix enviado/recebido de Terceiro/Pessoa Física com chave CPF (ex: Cp :00360305-Fabio dos Santos)
        if (preg_match('/cp\s*:[0-9]+-[a-z]/i', $saidaDesc) && !str_contains($saidaDesc, 'mania') && !str_contains($saidaDesc, 'sdb') && !str_contains($saidaDesc, 'eloalef')) {
            return false;
        }
        if (preg_match('/cp\s*:[0-9]+-[a-z]/i', $entradaDesc) && !str_contains($entradaDesc, 'mania') && !str_contains($entradaDesc, 'sdb') && !str_contains($entradaDesc, 'eloalef')) {
            return false;
        }

        // 2. Termos obrigatórios de contas próprias / bancos da empresa
        $termosContasProprias = [
            'inter', 'banco inter', 'mercado pago', 'mercadopago', 'mp', 
            'mania de melissa', 'minha mania', 'sdb comercio', 'eloalef', 'eloalef comercio',
            'mesma titularidade', 'entre contas', 'aplicacao', 'resgate', 'transf'
        ];

        $saidaTemTermoProprio = false;
        foreach ($termosContasProprias as $t) {
            if (str_contains($saidaDesc, $t)) {
                $saidaTemTermoProprio = true;
                break;
            }
        }

        $entradaTemTermoProprio = false;
        foreach ($termosContasProprias as $t) {
            if (str_contains($entradaDesc, $t)) {
                $entradaTemTermoProprio = true;
                break;
            }
        }

        // Se nenhuma das descrições menciona um termo de transferência entre contas próprias, REJEITA auto-conciliação!
        if (!$saidaTemTermoProprio && !$entradaTemTermoProprio) {
            return false;
        }

        return true;
    }
}
