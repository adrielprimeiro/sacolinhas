<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Pedido;
use App\Models\Sacolinhas;
use App\Services\MelhorEnvioService;
use App\Services\ShippingCalculatorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckoutController extends Controller
{
    protected $shippingCalculator;
    protected $melhorEnvio;

    public function __construct(ShippingCalculatorService $shippingCalculator, MelhorEnvioService $melhorEnvio)
    {
        $this->shippingCalculator = $shippingCalculator;
        $this->melhorEnvio = $melhorEnvio;
    }

    /**
     * Inicia o processo de checkout criando um pedido com os itens selecionados.
     */
    public function iniciar(Request $request)
    {
        $request->validate([
            'itens' => 'required|array',
            'itens.*' => 'integer|exists:sacolinhas,id'
        ]);

        try {
            return DB::transaction(function () use ($request) {
                $user = auth()->user();

                // 1. Obter itens da sacolinha e validar brechó de origem (lockForUpdate evita duplo clique)
                $itensSacolinha = DB::table('sacolinhas')
                    ->whereIn('id', $request->itens)
                    ->where('user_id', $user->id)
                    ->where('status', '!=', 'pedido')
                    ->lockForUpdate()
                    ->get();

                if ($itensSacolinha->isEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Nenhum item válido selecionado na sacolinha.'
                    ], 400);
                }

                // Preencher preço automaticamente apenas para itens sem preço (<= 0) que não tenham preço manual definido
                foreach ($itensSacolinha as $sacola) {
                    if (!empty($sacola->preco_manual) || (float) $sacola->price > 0) {
                        continue;
                    }
                    $itemDb = DB::table('items')->where('id', $sacola->item_id)->first();
                    if ($itemDb && (float)$itemDb->preco > 0) {
                        $liveRow = $sacola->live_id ? DB::table('lives')->where('id', $sacola->live_id)->first() : null;
                        $expectedPrice = (float) $itemDb->preco;
                        if ($liveRow && $liveRow->tipo_live === 'precinho') {
                            $expectedPrice = round($expectedPrice * 0.5, 2);
                        }
                        if (abs((float)$sacola->price - $expectedPrice) > 0.001) {
                            DB::table('sacolinhas')->where('id', $sacola->id)->update([
                                'price' => $expectedPrice,
                                'updated_at' => now()
                            ]);
                            $sacola->price = $expectedPrice;
                        }
                    }
                }

                $brechoIds = $itensSacolinha->pluck('brecho_id')->map(fn($b) => $b ? (int)$b : 1)->unique();
                if ($brechoIds->count() > 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Não é possível fechar pedidos com itens de brechós diferentes ao mesmo tempo. Selecione apenas itens do mesmo brechó.'
                    ], 422);
                }
                $brechoId = $brechoIds->first();

                // 2. Criar o número do pedido
                $ultimoPedido = DB::table('pedidos')->latest('id')->first();
                $numero = $ultimoPedido ? $ultimoPedido->id + 1 : 1;
                $numeroPedido = 'PED-' . str_pad($numero, 6, '0', STR_PAD_LEFT);

                // 3. Criar o Pedido via Eloquent
                $pedido = Pedido::create([
                    'numero_pedido'   => $numeroPedido,
                    'user_id'         => $user->id,
                    'brecho_id'       => $brechoId,
                    'status_pedido'   => 'pendente', 
                    'data_pedido'     => now(),
                    'valor_total'     => 0,
                    'valor_frete'     => 0,
                    'valor_desconto'  => 0,
                    'status_pagamento'=> 'pendente',
                    'origem_pedido'   => 'portal',

                    // Auto-preencher dados de entrega do cliente
                    'endereco_entrega' => trim(($user->endereco ?? '') . ' ' . ($user->numero_endereco ?? '') . ' ' . ($user->complemento ?? '') . ' ' . ($user->bairro ?? '')),
                    'cep_entrega'      => $user->cep ?? null,
                    'cidade_entrega'   => $user->cidade ?? null,
                    'estado_entrega'   => $user->estado ?? null,
                ]);

                $pedidoId = $pedido->id;

                // 4. Mover itens da sacolinha para o pedido

                foreach ($itensSacolinha as $sacola) {
                    DB::table('items_pedido')->insert([
                        'pedido_id' => $pedidoId,
                        'item_id' => $sacola->item_id,
                        'quantidade' => 1,
                        'preco_unitario' => $sacola->price,
                        'status_item' => 'ativo',
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);
                    
                    // Atualizar status na sacolinha em vez de deletar
                    DB::table('sacolinhas')->where('id', $sacola->id)->update([
                        'status' => 'pedido',
                        'obs' => 'Pedido ' . $pedido->numero_pedido,
                        'updated_at' => now()
                    ]);

                    // Remover eventuais registros duplicados abertos do mesmo item na sacolinha do cliente
                    DB::table('sacolinhas')
                        ->where('user_id', $user->id)
                        ->where('item_id', $sacola->item_id)
                        ->where('id', '!=', $sacola->id)
                        ->where('status', '!=', 'pedido')
                        ->delete();
                }

                // Recarregar o pedido do banco para obter o valor_total atualizado pelo trigger e disparar o PedidoObserver com os dados finais corretos
                $pedidoAtualizado = Pedido::find($pedidoId);
                if ($pedidoAtualizado) {
                    $pedidoAtualizado->touch();
                }

                return response()->json([
                    'success' => true,
                    'redirect' => route('portal.checkout.show', $pedidoId)
                ]);
            });

        } catch (\Throwable $e) {
            Log::error('Erro ao iniciar checkout: ' . $e->getMessage() . ' - Linha: ' . $e->getLine());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar checkout. Tente novamente.'
            ], 500);
        }
    }

    /**
     * Exibe a página de revisão do checkout.
     */
    public function show($pedidoId)
    {
        $pedido = DB::table('pedidos')
            ->where('id', $pedidoId)
            ->where('user_id', auth()->id())
            ->first();

        if (!$pedido || $pedido->status_pedido !== 'pendente') {
            return redirect()->route('sacolinhas.index')->with('error', 'Pedido não encontrado ou já finalizado.');
        }

        // Se for um pedido de recarga legado (inicia com REC-)
        if (str_starts_with($pedido->numero_pedido, 'REC-')) {
            $lancamento = \App\Models\Lancamento::where('referencia_tipo', 'pedido')
                ->where('referencia_id', $pedido->id)
                ->first();

            if (!$lancamento) {
                $user = auth()->user();
                $pessoa = $user->perfilFinanceiro;
                if (!$pessoa) {
                    $pessoa = \App\Models\Pessoa::create([
                        'user_id'   => $user->id,
                        'nome'      => $user->name,
                        'documento' => $user->cpf ?? $user->whatsapp ?? $user->phone,
                        'tipo'      => 'cliente_circular',
                    ]);
                }
                $classificacao = \App\Models\ClassificacaoFinanceira::where('nome', 'Recarga de Carteira')
                    ->orWhere('nome', 'Aporte de Carteira')
                    ->orWhere('nome', 'Receitas')
                    ->first();
                $classificacaoId = $classificacao ? $classificacao->id : 3;

                $lancamento = \App\Models\Lancamento::create([
                    'tipo'                        => 'receita',
                    'status'                      => 'pendente',
                    'pessoa_id'                   => $pessoa->id,
                    'classificacao_financeira_id' => $classificacaoId,
                    'data_emissao'                => $pedido->data_pedido ?? now(),
                    'data_vencimento'             => $pedido->data_pedido ?? now(),
                    'valor_total'                 => $pedido->valor_total,
                    'descricao'                   => 'Recarga de Carteira',
                    'referencia_tipo'             => 'pedido',
                    'referencia_id'               => $pedido->id,
                    'payment_token'               => bin2hex(random_bytes(32)),
                ]);
            }

            return redirect()->route('portal.checkout_lancamento.show', $lancamento->id);
        }

        $valorCobrar = null;

        $itens = DB::table('items_pedido')
            ->join('items', 'items_pedido.item_id', '=', 'items.id')
            ->where('items_pedido.pedido_id', $pedidoId)
            ->select('items.*', 'items_pedido.preco_unitario', 'items_pedido.id as item_pedido_id')
            ->get();

        // Calcular frete inicial se o usuário tiver CEP
        $shippingOptions = [];
        
        // Adicionar opção "Retirar na Loja" (sem custo) por padrão
        $shippingOptions[] = [
            'id' => 'retirada',
            'name' => 'Retirar na Loja',
            'price' => 0.0,
            'delivery_time' => 0,
            'company' => [
                'name' => 'Retirada local',
                'picture' => null
            ]
        ];

        $packageData = $this->shippingCalculator->calculateForItems($itens->pluck('id')->toArray());
        
        $cep = $pedido->cep_entrega ?? auth()->user()->cep ?? null;
        if ($cep) {
            $result = $this->melhorEnvio->calculateShipping($cep, $packageData);
            if ($result['success']) {
                $shippingOptions = array_merge($shippingOptions, $result['options']);
            }
        }

        $authUser = auth()->user();
        $isMatriz = !$authUser || $authUser->brecho_id === null || (int) $authUser->brecho_id === 1;
        $missingProfileFields = ($isMatriz && $authUser)
            ? \App\Services\ShippingProfileValidator::getMissingFields($authUser)
            : [];

        return view('portal.cliente.checkout', compact('pedido', 'itens', 'shippingOptions', 'packageData', 'valorCobrar', 'missingProfileFields'));
    }

    /**
     * Cancela o checkout e devolve os itens para a sacolinha.
     */
    public function cancelar($pedidoId)
    {
        try {
            DB::transaction(function () use ($pedidoId) {
                $pedido = DB::table('pedidos')
                    ->where('id', $pedidoId)
                    ->where('user_id', auth()->id())
                    ->lockForUpdate()
                    ->first();

                if (!$pedido || $pedido->status_pedido !== 'pendente') {
                    throw new \Exception('Pedido não elegível para cancelamento.');
                }

                $itensPedido = DB::table('items_pedido')->where('pedido_id', $pedidoId)->get();

                foreach ($itensPedido as $itemPedido) {
                    // Se o item já estiver aberto na sacolinha do usuário, não duplicar
                    $alreadyOpen = DB::table('sacolinhas')
                        ->where('user_id', auth()->id())
                        ->where('item_id', $itemPedido->item_id)
                        ->where('status', '!=', 'pedido')
                        ->exists();

                    if ($alreadyOpen) {
                        continue;
                    }

                    // Tenta encontrar o registro de sacolinha vinculado a este pedido primeiro, ou o último com status 'pedido'
                    $existsInSacolinha = DB::table('sacolinhas')
                        ->where('user_id', auth()->id())
                        ->where('item_id', $itemPedido->item_id)
                        ->where('status', 'pedido')
                        ->orderByRaw('CASE WHEN obs = ? THEN 0 ELSE 1 END', ['Pedido ' . $pedido->numero_pedido])
                        ->orderByDesc('id')
                        ->first();

                    if ($existsInSacolinha) {
                        DB::table('sacolinhas')
                            ->where('id', $existsInSacolinha->id)
                            ->update([
                                'status' => 'pendente',
                                'obs' => null,
                                'updated_at' => now()
                            ]);
                    } else {
                        // Se não encontrar o histórico por algum motivo, insere de volta
                        DB::table('sacolinhas')->insert([
                            'user_id' => auth()->id(),
                            'brecho_id' => $pedido->brecho_id ?? 1,
                            'item_id' => $itemPedido->item_id,
                            'price' => $itemPedido->preco_unitario,
                            'quantity' => 1,
                            'live_id' => 1,
                            'status' => 'pendente',
                            'add_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now()
                        ]);
                    }
                }

                DB::table('items_pedido')->where('pedido_id', $pedidoId)->delete();

                // Usar Eloquent Model para deletar o pedido e disparar os Observers corretamente
                $pedidoModel = Pedido::find($pedidoId);
                if ($pedidoModel) {
                    $pedidoModel->delete();
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Checkout cancelado e itens devolvidos à sacolinha.'
            ]);

        } catch (\Exception $e) {
            Log::error('Erro ao cancelar checkout: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Finaliza a revisão, grava o frete e redireciona para o Mercado Pago.
     */
    public function finalizarRevision(Request $request, $pedidoId)
    {
        Log::info('Tentativa de finalizar checkout', [
            'pedido_id' => $pedidoId,
            'request' => $request->all()
        ]);

        $request->validate([
            'shipping_id' => 'required|string',
            'shipping_price' => 'required|numeric',
            'shipping_name' => 'required|string',
            'payment_method' => 'nullable|string'
        ]);

        try {
            $pedido = Pedido::where('id', $pedidoId)
                ->where('user_id', auth()->id())
                ->firstOrFail();

            // Calcular o subtotal dos itens no pedido
            $subtotal = DB::table('items_pedido')
                ->where('pedido_id', $pedidoId)
                ->select(DB::raw('SUM(preco_unitario * quantidade) as total'))
                ->first()->total ?? 0;

            $totalBruto = $subtotal + $request->shipping_price;

            // Preservar o saldo da carteira já utilizado no pedido (se houver)
            $saldoUtilizado = (float) ($pedido->valor_saldo_utilizado ?? 0);

            $pedido->valor_frete = $request->shipping_price;
            $pedido->valor_total = $totalBruto; // Mantemos o bruto no valor_total
            $pedido->valor_saldo_utilizado = $saldoUtilizado;
            $pedido->status_pedido = 'pendente'; 
            
            // Define a forma de pagamento selecionada
            $paymentMethod = $request->input('payment_method', 'pix');
            $pedido->forma_pagamento = $paymentMethod === 'pix' ? 'pix' : 'cartao_credito';
            $pedido->save();

            // Roteamento condicional
            if ($paymentMethod === 'pix') {
                // Calcular valor líquido restante a cobrar
                $valorAPagarOriginal = $totalBruto - $saldoUtilizado;
                $lancamento = \App\Models\Lancamento::where('referencia_tipo', 'pedido')
                    ->where('referencia_id', $pedido->id)
                    ->first();
                $jaPago = $lancamento ? (float)$lancamento->movimentacoes()->sum('valor_pago') : 0;
                $valorRestante = max(0.00, $valorAPagarOriginal - $jaPago);

                $valorCobrar = $valorRestante;

                // Invocar serviço do Banco Inter para criar cobrança Pix
                $pixService = resolve(\App\Services\BancoInterPixService::class);
                $response = $pixService->criarPixCob(
                    $pedido->numero_pedido,
                    $valorCobrar,
                    $pedido->user->name,
                    $pedido->user->cpf
                );

                $pedido->inter_txid = $response['txid'];
                $pedido->save();

                // Salvar dados na sessão para a view de checkout Pix
                session(["inter_pix_{$pedido->id}" => [
                    'txid' => $response['txid'],
                    'pixCopiaECola' => $response['pixCopiaECola'] ?? $response['pix_copia_e_cola'] ?? '',
                    'valor' => $valorCobrar
                ]]);

                $redirectUrl = route('portal.inter.checkout', $pedido->id);
            } else {
                $redirectUrl = route('portal.mercadopago.checkout', $pedido->id);
            }

            return response()->json([
                'success' => true,
                'redirect' => $redirectUrl
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao finalizar revisão de checkout: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar frete/pagamento: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Exibe a tela de pagamento do Banco Inter Pix.
     */
    public function checkoutInter(Pedido $pedido)
    {
        if ($pedido->user_id !== auth()->id()) {
            abort(403, 'Acesso não autorizado.');
        }

        if ($pedido->status_pagamento === 'aprovado') {
            return redirect()->route('portal.pedidos')->with('info', 'Este pedido já está pago.');
        }

        // Calcular valor restante
        $valorAPagarOriginal = (float) $pedido->valor_total - (float) ($pedido->valor_saldo_utilizado ?? 0);
        $lancamento = \App\Models\Lancamento::where('referencia_tipo', 'pedido')
            ->where('referencia_id', $pedido->id)
            ->first();
        $jaPago = $lancamento ? (float)$lancamento->movimentacoes()->sum('valor_pago') : 0;
        $valorRestante = max(0.00, $valorAPagarOriginal - $jaPago);

        $valorCobrar = $valorRestante;

        $pixData = session("inter_pix_{$pedido->id}");

        // Se o txid no banco mudou ou a sessão expirou, gera uma nova cobrança para garantir
        if (!$pixData || ($pedido->inter_txid && $pixData['txid'] !== $pedido->inter_txid)) {
            try {
                $pixService = resolve(\App\Services\BancoInterPixService::class);
                $response = $pixService->criarPixCob(
                    $pedido->numero_pedido,
                    $valorCobrar,
                    $pedido->user->name,
                    $pedido->user->cpf
                );

                $pedido->inter_txid = $response['txid'];
                $pedido->forma_pagamento = 'pix';
                $pedido->save();

                $pixData = [
                    'txid' => $response['txid'],
                    'pixCopiaECola' => $response['pixCopiaECola'] ?? $response['pix_copia_e_cola'] ?? '',
                    'valor' => $valorCobrar
                ];
                session(["inter_pix_{$pedido->id}" => $pixData]);
            } catch (\Exception $e) {
                Log::error("Erro ao gerar Pix no Banco Inter para a view: " . $e->getMessage());
                return redirect()->route('portal.pedidos')->with('error', 'Não foi possível gerar a cobrança Pix. Tente novamente mais tarde.');
            }
        }

        return view('portal.cliente.checkout-inter-pix', [
            'pedido' => $pedido,
            'pixCopiaECola' => $pixData['pixCopiaECola'],
            'valorCobrar' => $pixData['valor']
        ]);
    }

    /**
     * Endpoint de consulta para o polling de status de pagamento do Pix Inter.
     */
    public function checkInterStatus(Pedido $pedido)
    {
        if ($pedido->user_id !== auth()->id()) {
            return response()->json(['error' => 'Não autorizado'], 403);
        }

        // Se já estiver aprovado localmente, retorna de imediato
        if ($pedido->status_pagamento === 'aprovado') {
            return response()->json([
                'status_pagamento' => $pedido->status_pagamento,
                'status_pedido' => $pedido->status_pedido
            ]);
        }

        // Se ainda não estiver aprovado localmente, mas tiver inter_txid, consulta a API do Banco Inter
        if ($pedido->inter_txid) {
            try {
                $pixService = resolve(\App\Services\BancoInterPixService::class);
                $consultResult = $pixService->consultarPixCob($pedido->inter_txid);

                if (isset($consultResult['status']) && $consultResult['status'] === 'CONCLUIDA') {
                    Log::info("Pagamento Pix confirmado via consulta de status no Banco Inter para Pedido #{$pedido->id}");

                    DB::transaction(function () use ($pedido, $consultResult) {
                        // 1. Atualiza status do pedido
                        $pedido->status_pagamento = 'aprovado';
                        $pedido->status_pedido = 'pago';
                        $pedido->forma_pagamento = 'pix';
                        $pedido->save(); // Dispara PedidoObserver

                        // 2. Dar baixa no estoque
                        if (!str_starts_with($pedido->numero_pedido, 'REC-')) {
                            $itemIds = DB::table('items_pedido')
                                ->where('pedido_id', $pedido->id)
                                ->pluck('item_id');

                            if ($itemIds->count() > 0) {
                                DB::table('items')
                                    ->whereIn('id', $itemIds)
                                    ->update([
                                        'status' => 'vendido',
                                        'updated_at' => now()
                                    ]);
                            }
                        }

                        // 3. Registrar movimentação de caixa
                        $lancamento = \App\Models\Lancamento::where('referencia_tipo', 'pedido')
                            ->where('referencia_id', $pedido->id)
                            ->first();

                        if ($lancamento) {
                            $contaInter = \App\Models\ContaBancaria::where('nome', 'like', '%Inter%')->first();
                            $contaBancariaId = $contaInter ? $contaInter->id : 1;

                            // Tenta obter valor pago e horário da resposta da API
                            $valorPago = (float)($pedido->valor_total);
                            if (isset($consultResult['pix']) && is_array($consultResult['pix'])) {
                                $lastPix = end($consultResult['pix']);
                                if ($lastPix && isset($lastPix['valor'])) {
                                    $valorPago = (float)$lastPix['valor'];
                                }
                            }

                            \App\Models\Movimentacao::updateOrCreate(
                                [
                                    'lancamento_id'    => $lancamento->id,
                                    'forma_pagamento'  => 'pix',
                                ],
                                [
                                    'conta_bancaria_id' => $contaBancariaId,
                                    'data_pagamento'   => now()->toDateString(),
                                    'valor_pago'       => $valorPago,
                                ]
                            );
                        }
                    });

                    // Recarrega o status atualizado do pedido
                    $pedido->refresh();
                }
            } catch (\Exception $e) {
                Log::error("Erro ao consultar/processar status do Pix Banco Inter para Pedido #{$pedido->id}: " . $e->getMessage());
            }
        }

        return response()->json([
            'status_pagamento' => $pedido->status_pagamento,
            'status_pedido' => $pedido->status_pedido
        ]);
    }

    /**
     * Acesso ao checkout via Token (sem login manual).
     */
    public function pagamentoToken($token)
    {
        // 1. Tentar encontrar nos pedidos
        $pedido = Pedido::where('payment_token', $token)->first();

        if ($pedido) {
            // Login silencioso para permitir acesso às rotas protegidas do portal
            \Illuminate\Support\Facades\Auth::login($pedido->user);

            if ($pedido->status_pedido !== 'pendente') {
                return redirect()->route('portal.pedidos')->with('info', 'Este pedido já foi finalizado ou cancelado.');
            }

            if (str_starts_with($pedido->numero_pedido, 'REC-')) {
                return redirect()->route('portal.checkout.show', ['pedido' => $pedido->id]);
            }

            // Se já tiver forma de pagamento e frete definidos, pula a escolha e vai pro checkout correspondente
            if (!empty($pedido->forma_pagamento) && (float)$pedido->valor_total > 0) {
                if ($pedido->forma_pagamento === 'pix') {
                    return redirect()->route('portal.inter.checkout', ['pedido' => $pedido->id]);
                } else {
                    return redirect()->route('portal.mercadopago.checkout', ['pedido' => $pedido->id]);
                }
            }

            return redirect()->route('portal.checkout.show', ['pedido' => $pedido->id]);
        }

        // 2. Tentar encontrar nos lançamentos (recargas)
        $lancamento = \App\Models\Lancamento::where('payment_token', $token)->first();
        if ($lancamento) {
            $user = $lancamento->pessoa->user;
            if (!$user) {
                abort(404, 'Cliente associado não encontrado.');
            }
            \Illuminate\Support\Facades\Auth::login($user);

            if ($lancamento->status === 'pago') {
                return redirect()->route('portal.pedidos')->with('info', 'Esta recarga já foi paga.');
            }

            return redirect()->route('portal.checkout_lancamento.show', ['lancamento' => $lancamento->id]);
        }

        abort(404, 'Link de pagamento inválido ou expirado.');
    }

    /**
     * Exibe a tela de pagamento do Banco Inter Pix para Lançamentos (Recargas).
     */
    public function checkoutInterLancamento(\App\Models\Lancamento $lancamento)
    {
        $user = $lancamento->pessoa->user;
        if (!$user || $user->id !== auth()->id()) {
            abort(403, 'Acesso não autorizado.');
        }

        if ($lancamento->status === 'pago') {
            return redirect()->route('portal.pedidos')->with('info', 'Esta recarga já está paga.');
        }

        $valorCobrar = (float) $lancamento->valor_total;

        $pixData = session("inter_pix_lanc_{$lancamento->id}");

        if (!$pixData || ($lancamento->inter_txid && $pixData['txid'] !== $lancamento->inter_txid)) {
            try {
                $pixService = resolve(\App\Services\BancoInterPixService::class);
                
                // Vamos gerar um identificador amigável de cobrança para o Banco Inter
                $refCob = 'REC-' . str_pad($lancamento->id, 6, '0', STR_PAD_LEFT);

                $response = $pixService->criarPixCob(
                    $refCob,
                    $valorCobrar,
                    $user->name,
                    $user->cpf
                );

                $lancamento->inter_txid = $response['txid'];
                $lancamento->save();

                $pixData = [
                    'txid' => $response['txid'],
                    'pixCopiaECola' => $response['pixCopiaECola'] ?? $response['pix_copia_e_cola'] ?? '',
                    'valor' => $valorCobrar
                ];
                session(["inter_pix_lanc_{$lancamento->id}" => $pixData]);
            } catch (\Exception $e) {
                Log::error("Erro ao gerar Pix no Banco Inter para Lançamento: " . $e->getMessage());
                return redirect()->route('portal.pedidos')->with('error', 'Não foi possível gerar a cobrança Pix. Tente novamente mais tarde.');
            }
        }

        return view('portal.cliente.checkout-inter-pix-lancamento', [
            'lancamento' => $lancamento,
            'pixCopiaECola' => $pixData['pixCopiaECola'],
            'valorCobrar' => $pixData['valor']
        ]);
    }

    /**
     * Endpoint de consulta para o polling de status de pagamento do Pix Inter (Lançamentos).
     */
    public function checkInterStatusLancamento(\App\Models\Lancamento $lancamento)
    {
        $user = $lancamento->pessoa->user;
        if (!$user || $user->id !== auth()->id()) {
            return response()->json(['error' => 'Não autorizado'], 403);
        }

        if ($lancamento->status === 'pago') {
            return response()->json([
                'status' => $lancamento->status
            ]);
        }

        if ($lancamento->inter_txid) {
            try {
                $pixService = resolve(\App\Services\BancoInterPixService::class);
                $consultResult = $pixService->consultarPixCob($lancamento->inter_txid);

                if (isset($consultResult['status']) && $consultResult['status'] === 'CONCLUIDA') {
                    Log::info("Pagamento Pix confirmado para Lançamento #{$lancamento->id}");

                    DB::transaction(function () use ($lancamento, $consultResult) {
                        // 1. Atualizar status do Lançamento
                        $lancamento->status = 'pago';
                        $lancamento->save();

                        // 2. Registrar a Movimentacao
                        $contaInter = \App\Models\ContaBancaria::where('nome', 'like', '%Inter%')->first();
                        $contaBancariaId = $contaInter ? $contaInter->id : 1;

                        $valorPago = (float)($lancamento->valor_total);
                        if (isset($consultResult['pix']) && is_array($consultResult['pix'])) {
                            $lastPix = end($consultResult['pix']);
                            if ($lastPix && isset($lastPix['valor'])) {
                                $valorPago = (float)$lastPix['valor'];
                            }
                        }

                        \App\Models\Movimentacao::create([
                            'lancamento_id'    => $lancamento->id,
                            'conta_bancaria_id' => $contaBancariaId,
                            'data_pagamento'   => now()->toDateString(),
                            'valor_pago'       => $valorPago,
                            'forma_pagamento'  => 'pix',
                        ]);
                    });

                    $lancamento->refresh();
                }
            } catch (\Exception $e) {
                Log::error("Erro ao consultar status do Pix Inter para Lançamento #{$lancamento->id}: " . $e->getMessage());
            }
        }

        return response()->json([
            'status' => $lancamento->status
        ]);
    }

    /**
     * Exibe a página de revisão de recarga (Lançamento).
     */
    public function showLancamento(\App\Models\Lancamento $lancamento)
    {
        $user = $lancamento->pessoa->user;
        if (!$user || $user->id !== auth()->id()) {
            abort(403, 'Acesso não autorizado.');
        }

        if ($lancamento->status === 'pago') {
            return redirect()->route('portal.pedidos')->with('info', 'Esta recarga já está paga.');
        }

        return view('portal.cliente.checkout-lancamento', compact('lancamento'));
    }

    /**
     * Confirma a revisão da recarga e redireciona para a forma de pagamento apropriada.
     */
    public function confirmarLancamento(\App\Models\Lancamento $lancamento, Request $request)
    {
        $user = $lancamento->pessoa->user;
        if (!$user || $user->id !== auth()->id()) {
            return response()->json(['error' => 'Não autorizado'], 403);
        }

        $request->validate([
            'payment_method' => 'required|in:pix,cartao_credito'
        ]);

        $paymentMethod = $request->input('payment_method');

        if ($paymentMethod === 'pix') {
            $redirectUrl = route('portal.inter.checkout_lancamento', $lancamento->id);
        } else {
            $redirectUrl = route('portal.mercadopago.checkout_lancamento', $lancamento->id);
        }

        return response()->json([
            'success' => true,
            'redirect' => $redirectUrl
        ]);
    }

    /**
     * Acesso automático e seguro ao portal do cliente via URL assinada.
     */
     public function autologin(\App\Models\User $user, Request $request)
     {
         \Illuminate\Support\Facades\Auth::login($user);
 
         if ($request->filled('redirect')) {
             return redirect($request->redirect);
         }
 
         return redirect()->route('portal.welcome');
     }

    /**
     * Acesso automático e seguro ao portal do cliente via link curto (/p/{code}).
     */
    public function shortAutologin(string $code)
    {
        $row = \Illuminate\Support\Facades\DB::table('portal_short_links')
            ->where('code', $code)
            ->first();

        if (!$row || \Carbon\Carbon::parse($row->expires_at)->isPast()) {
            return redirect()->route('login')
                ->with('error', 'Este link de acesso expirou. Faça login ou peça um novo link pelo WhatsApp.');
        }

        $user = \App\Models\User::find($row->user_id);
        if (!$user) {
            return redirect()->route('login');
        }

        \Illuminate\Support\Facades\DB::table('portal_short_links')
            ->where('id', $row->id)
            ->update([
                'clicks'          => ((int) $row->clicks) + 1,
                'last_clicked_at' => now(),
                'updated_at'      => now(),
            ]);

        \Illuminate\Support\Facades\Auth::login($user);

        $redirect = (string) ($row->redirect_path ?? '');
        if ($redirect !== '' && str_starts_with($redirect, '/') && !str_starts_with($redirect, '//')) {
            return redirect($redirect);
        }

        return redirect()->route('portal.welcome');
    }
}
