<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Avaliacao;
use App\Models\AvaliacaoItem;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Item;
use App\Models\ContaCorrente;
use App\Models\ContaBancaria;
use App\Models\Lancamento;
use App\Models\Movimentacao;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AvaliacaoController extends Controller
{
    /**
     * Display a listing of evaluations.
     */
    public function index(Request $request)
    {
        $query = Avaliacao::with(['user', 'items']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('tipo_compra')) {
            $query->where('tipo_compra', $request->tipo_compra);
        }

        $avaliacoes = $query->orderBy('created_at', 'desc')->paginate(15);
        $clientes = Cliente::clientes()->orderBy('name')->get();

        return view('admin.avaliacoes.index', compact('avaliacoes', 'clientes'));
    }

    /**
     * Show the form for creating a new evaluation.
     */
    public function create()
    {
        $clientes = Cliente::clientes()->orderBy('name')->get();
        $categorias = $this->getTreeCategoriesList();
        $marcas = \App\Models\Marca::orderBy('total_registros', 'desc')->orderBy('nome')->get();
        $parceiros = \App\Models\Brecho::where('id', '!=', 1)->where('ativo', true)->orderBy('nome')->get();
        return view('admin.avaliacoes.form', compact('clientes', 'categorias', 'marcas', 'parceiros'));
    }

    /**
     * Store a newly created evaluation in storage (as draft).
     */
    /**
     * Pre-processa e sanitiza os itens enviados no payload JSON antes da validação.
     */
    private function prepareEvaluationItems(Request $request)
    {
        if (!$request->has('items_json')) {
            return null;
        }

        $rawJson = $request->input('items_json');
        $items = is_array($rawJson) ? $rawJson : json_decode($rawJson, true);
        if (!is_array($items)) {
            return null;
        }

        // Filtrar apenas itens com nome preenchido
        $items = array_filter($items, function($item) {
            return !empty($item['nome']) && trim($item['nome']) !== '';
        });

        $defaultSemMarca = \App\Models\Marca::whereRaw('LOWER(nome) in (?, ?)', ['sem marca', 'sem_marca'])->first();
        $defaultMarcaId = $defaultSemMarca ? $defaultSemMarca->id : 1;

        foreach ($items as &$it) {
            $it['nome'] = trim($it['nome']);

            // Tratar categoria_id (se vazio ou 0, converte para null para passar no nullable|exists)
            if (empty($it['categoria_id'])) {
                $it['categoria_id'] = null;
            }

            // Tratar marca_id e marca
            if (empty($it['marca_id'])) {
                $marcaNome = !empty($it['marca']) ? trim($it['marca']) : (!empty($it['brandSearch']) ? trim($it['brandSearch']) : '');
                if (!empty($marcaNome)) {
                    $brand = \App\Models\Marca::whereRaw('LOWER(nome) = ?', [strtolower($marcaNome)])->first();
                    if ($brand) {
                        $it['marca_id'] = $brand->id;
                        $it['marca'] = $brand->nome;
                    } else {
                        $newBrand = \App\Models\Marca::firstOrCreate(
                            ['nome' => $marcaNome],
                            ['porcentagem_valor' => 100]
                        );
                        $it['marca_id'] = $newBrand->id;
                        $it['marca'] = $newBrand->nome;
                    }
                } else {
                    $it['marca_id'] = $defaultMarcaId;
                    $it['marca'] = $defaultSemMarca ? $defaultSemMarca->nome : 'Sem Marca';
                }
            }

            if (empty($it['nota_curadoria'])) {
                $it['nota_curadoria'] = 10;
            }

            if (empty($it['estado']) || !in_array($it['estado'], ['Novo', 'Seminovo', 'Usado'])) {
                $it['estado'] = 'Seminovo';
            }

            if (!isset($it['preco_base']) || $it['preco_base'] === '') {
                $it['preco_base'] = 0.00;
            } else {
                $it['preco_base'] = (float) $it['preco_base'];
            }

            if (isset($it['preco_venda']) && $it['preco_venda'] !== '') {
                $it['preco_venda'] = (float) $it['preco_venda'];
            } else {
                $it['preco_venda'] = null;
            }
        }
        unset($it);

        $sanitizedItems = array_values($items);
        $request->merge(['items' => $sanitizedItems]);
        $request->merge(['items_json' => json_encode($sanitizedItems)]);

        return $sanitizedItems;
    }

    public function store(Request $request)
    {
        if (!$request->has('items_json')) {
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => false, 'message' => 'Nenhum item foi enviado.'], 422);
            }
            return redirect()->back()->withInput()->with('error', 'O seu navegador está usando uma versão desatualizada da página em cache. Por favor, pressione CTRL + F5 para atualizar a página e tente novamente.');
        }

        $this->prepareEvaluationItems($request);

        $validator = Validator::make($request->all(), [
            'fornecedor_id' => 'required|string',
            'tipo_compra' => 'required|in:avaliados,direta,parceria',
            'prefixo_codigo' => 'nullable|string|max:6',
            'parceiro_id' => 'nullable|exists:brechos,id',
            'taxa_cadastro_peca' => 'nullable|numeric|min:0',
            'comissao_parceiro_porcentagem' => 'nullable|numeric|min:0|max:100',
            'tipo_cliente' => 'required|in:clube,fora_clube',
            'frete' => 'nullable|numeric|min:0',
            'observacoes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.nome' => 'required|string|max:255',
            'items.*.categoria_id' => 'nullable|exists:categorias,id',
            'items.*.marca_id' => 'required|exists:marcas,id',
            'items.*.estado' => 'required|string|in:Novo,Seminovo,Usado',
            'items.*.nota_curadoria' => 'required|integer|min:1|max:10',
            'items.*.motivo_curadoria' => 'nullable|string|max:100',
            'items.*.cor' => 'nullable|string|max:100',
            'items.*.tamanho' => 'nullable|string|max:50',
            'items.*.preco_base' => 'required|numeric|min:0',
            'items.*.preco_venda' => 'nullable|numeric|min:0',
        ], [
            'fornecedor_id.required' => 'Por favor, selecione um Fornecedor/Cliente válido pesquisando pelo nome.',
            'items.required' => 'Adicione pelo menos 1 peça na avaliação.',
            'items.min' => 'Adicione pelo menos 1 peça com nome na avaliação.',
            'items.*.nome.required' => 'O nome da peça é obrigatório.',
            'items.*.marca_id.required' => 'Selecione uma marca válida.',
            'items.*.marca_id.exists' => 'A marca selecionada é inválida.',
            'items.*.categoria_id.exists' => 'A categoria selecionada é inválida.',
        ]);

        if ($validator->fails()) {
            Log::warning('Erro de validação ao criar avaliação: ' . json_encode($validator->errors()->toArray(), JSON_UNESCAPED_UNICODE));
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->back()->withInput()->withErrors($validator);
        }

        $validated = $validator->validated();

        DB::beginTransaction();
        try {
            $frete = $request->input('frete', 0.00) ?: 0.00;

            $fornecedorIdRaw = $validated['fornecedor_id'];
            $userId = null;
            $pessoaId = null;

            if (str_starts_with($fornecedorIdRaw, 'user_')) {
                $uid = str_replace('user_', '', $fornecedorIdRaw);
                $user = User::find($uid);
                if (!$user) throw new \Exception('Usuário não encontrado.');
                
                $pessoa = Pessoa::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'nome' => $user->name,
                        'documento' => $user->cpf ?? $user->whatsapp ?? $user->email,
                        'tipo' => 'cliente_circular'
                    ]
                );
                $userId = $user->id;
                $pessoaId = $pessoa->id;
            } else if (str_starts_with($fornecedorIdRaw, 'pessoa_')) {
                $pid = str_replace('pessoa_', '', $fornecedorIdRaw);
                $pessoa = Pessoa::find($pid);
                if (!$pessoa) throw new \Exception('Contato Financeiro não encontrado.');
                
                $pessoaId = $pessoa->id;
                $userId = $pessoa->user_id;
            }

            $prefixo = !empty($validated['prefixo_codigo']) ? strtoupper(trim($validated['prefixo_codigo'])) : null;
            if ($validated['tipo_compra'] === 'parceria' && empty($prefixo)) {
                $prefixo = 'PAR';
            }

            $avaliacao = Avaliacao::create([
                'user_id' => $userId,
                'pessoa_id' => $pessoaId,
                'tipo_compra' => $validated['tipo_compra'],
                'prefixo_codigo' => $prefixo,
                'parceiro_id' => $validated['parceiro_id'] ?? null,
                'taxa_cadastro_peca' => $validated['taxa_cadastro_peca'] ?? 0.00,
                'comissao_parceiro_porcentagem' => $validated['comissao_parceiro_porcentagem'] ?? 20.00,
                'tipo_cliente' => $validated['tipo_cliente'],
                'frete' => $frete,
                'pagamento_escolhido' => 'pendente',
                'status' => 'rascunho',
                'data_avaliacao' => now(),
                'observacoes' => $validated['observacoes'] ?? null,
            ]);

            $itemsData = $validated['items'];
            $itemCount = count($itemsData);
            $fretePorItem = $itemCount > 0 ? ($frete / $itemCount) : 0.00;

            $totalVenda = 0;
            $totalPayout = 0;

            foreach ($itemsData as $itemData) {
                $marcaObj = \App\Models\Marca::find($itemData['marca_id']);
                $avItem = new AvaliacaoItem([
                    'avaliacao_id' => $avaliacao->id,
                    'categoria_id' => $itemData['categoria_id'] ?? null,
                    'marca_id' => $itemData['marca_id'],
                    'nome' => $itemData['nome'],
                    'marca' => $marcaObj ? $marcaObj->nome : 'Sem Marca',
                    'estado' => $itemData['estado'],
                    'nota_curadoria' => $itemData['nota_curadoria'],
                    'motivo_curadoria' => $itemData['motivo_curadoria'] ?? null,
                    'cor' => $itemData['cor'] ?? null,
                    'tamanho' => $itemData['tamanho'] ?? null,
                    'preco_base' => $itemData['preco_base'],
                    'preco_venda' => $itemData['preco_venda'] ?? null,
                    'is_fixed_price' => isset($itemData['is_fixed_price']) ? filter_var($itemData['is_fixed_price'], FILTER_VALIDATE_BOOLEAN) : false,
                ]);

                // Se for Compra Direta, o valor de payout (crédito/dinheiro) é o próprio valor inserido em preco_base,
                // e o preco_venda é calculado multiplicando pelo Markup (2.0231) se não estiver definido
                if ($avaliacao->tipo_compra === 'direta') {
                    if (is_null($avItem->preco_venda) || $avItem->preco_venda < 0) {
                        if (isset($itemData['is_fixed_price']) && filter_var($itemData['is_fixed_price'], FILTER_VALIDATE_BOOLEAN)) {
                            $avItem->preco_venda = $itemData['preco_base'];
                        } else {
                            $avItem->preco_venda = $itemData['preco_base'] * 2.023121387;
                        }
                    }
                    $avItem->taxa_curadoria = 0.00;
                    $avItem->payout_credito = $itemData['preco_base'];
                    $avItem->payout_dinheiro = $itemData['preco_base'];
                } elseif ($avaliacao->tipo_compra === 'parceria') {
                    // Parceria/Consignação: Preço de venda é definido no cadastro da peça.
                    // O repasse estimado é a % de comissão acordada (ex: 80% do valor de venda) menos a taxa de cadastro por peça
                    $precoVendaItem = (!is_null($avItem->preco_venda) && $avItem->preco_venda > 0) ? $avItem->preco_venda : $avItem->preco_base;
                    $avItem->preco_venda = $precoVendaItem;
                    $avItem->taxa_curadoria = 0.00;
                    
                    $comissaoPct = (float) ($avaliacao->comissao_parceiro_porcentagem ?: 20.00);
                    $repassePct = max(0, (100.00 - $comissaoPct) / 100.00);
                    $taxaCad = (float) ($avaliacao->taxa_cadastro_peca ?: 0.00);
                    
                    $payoutEstimado = max(0, ($precoVendaItem * $repassePct) - $taxaCad);
                    $avItem->payout_credito = $payoutEstimado;
                    $avItem->payout_dinheiro = $payoutEstimado;
                } else {
                    $avItem->recalculate($fretePorItem, $avaliacao->tipo_cliente);
                }

                $avItem->save();

                $totalVenda += $avItem->preco_venda;
                $totalPayout += $avItem->payout_dinheiro;
            }

            $avaliacao->update([
                'total_venda' => $totalVenda,
                'total_payout' => $totalPayout,
            ]);

            DB::commit();
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => true, 'id' => $avaliacao->id]);
            }
            return redirect()->route('admin.avaliacoes.index')->with('success', 'Avaliação de desapego salva como Rascunho com sucesso!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao salvar avaliação: ' . $e->getMessage());
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return redirect()->back()->withInput()->with('error', 'Ocorreu um erro ao salvar a avaliação: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified evaluation.
     */
    public function show(Avaliacao $avaliacao)
    {
        $avaliacao->load(['user', 'items.categoria', 'items.item']);
        return view('admin.avaliacoes.show', compact('avaliacao'));
    }

    /**
     * Show the form for editing the specified evaluation.
     */
    public function edit(Avaliacao $avaliacao)
    {
        if ($avaliacao->status !== 'rascunho') {
            return redirect()->route('admin.avaliacoes.index')->with('error', 'Apenas avaliações em status Rascunho podem ser editadas.');
        }

        $clientes = Cliente::clientes()->orderBy('name')->get();
        $categorias = $this->getTreeCategoriesList();
        $marcas = \App\Models\Marca::orderBy('total_registros', 'desc')->orderBy('nome')->get();
        $parceiros = \App\Models\Brecho::where('id', '!=', 1)->where('ativo', true)->orderBy('nome')->get();
        $avaliacao->load(['items.categoria', 'parceiro']);

        return view('admin.avaliacoes.form', compact('avaliacao', 'clientes', 'categorias', 'marcas', 'parceiros'));
    }

    /**
     * Update the specified evaluation in storage.
     */
    public function update(Request $request, Avaliacao $avaliacao)
    {
        if ($avaliacao->status !== 'rascunho') {
            return redirect()->route('admin.avaliacoes.index')->with('error', 'Apenas avaliações em status Rascunho podem ser editadas.');
        }

        if (!$request->has('items_json')) {
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => false, 'message' => 'Nenhum item foi enviado.'], 422);
            }
            return redirect()->back()->withInput()->with('error', 'O seu navegador está usando uma versão desatualizada da página em cache. Por favor, pressione CTRL + F5 para atualizar a página e tente novamente.');
        }

        $this->prepareEvaluationItems($request);

        $validator = Validator::make($request->all(), [
            'fornecedor_id' => 'required|string',
            'tipo_compra' => 'required|in:avaliados,direta,parceria',
            'prefixo_codigo' => 'nullable|string|max:6',
            'parceiro_id' => 'nullable|exists:brechos,id',
            'taxa_cadastro_peca' => 'nullable|numeric|min:0',
            'comissao_parceiro_porcentagem' => 'nullable|numeric|min:0|max:100',
            'tipo_cliente' => 'required|in:clube,fora_clube',
            'frete' => 'nullable|numeric|min:0',
            'observacoes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.nome' => 'required|string|max:255',
            'items.*.categoria_id' => 'nullable|exists:categorias,id',
            'items.*.marca_id' => 'required|exists:marcas,id',
            'items.*.estado' => 'required|string|in:Novo,Seminovo,Usado',
            'items.*.nota_curadoria' => 'required|integer|min:1|max:10',
            'items.*.motivo_curadoria' => 'nullable|string|max:100',
            'items.*.cor' => 'nullable|string|max:100',
            'items.*.tamanho' => 'nullable|string|max:50',
            'items.*.preco_base' => 'required|numeric|min:0',
            'items.*.preco_venda' => 'nullable|numeric|min:0',
        ], [
            'fornecedor_id.required' => 'Por favor, selecione um Fornecedor/Cliente válido pesquisando pelo nome.',
            'items.required' => 'Adicione pelo menos 1 peça na avaliação.',
            'items.min' => 'Adicione pelo menos 1 peça com nome na avaliação.',
            'items.*.nome.required' => 'O nome da peça é obrigatório.',
            'items.*.marca_id.required' => 'Selecione uma marca válida.',
            'items.*.marca_id.exists' => 'A marca selecionada é inválida.',
            'items.*.categoria_id.exists' => 'A categoria selecionada é inválida.',
        ]);

        if ($validator->fails()) {
            Log::warning('Erro de validação ao atualizar avaliação #' . $avaliacao->id . ': ' . json_encode($validator->errors()->toArray(), JSON_UNESCAPED_UNICODE));
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->back()->withInput()->withErrors($validator);
        }

        $validated = $validator->validated();

        DB::beginTransaction();
        try {
            $frete = $request->input('frete', 0.00) ?: 0.00;

            $fornecedorIdRaw = $validated['fornecedor_id'];
            $userId = null;
            $pessoaId = null;

            if (str_starts_with($fornecedorIdRaw, 'user_')) {
                $uid = str_replace('user_', '', $fornecedorIdRaw);
                $user = User::find($uid);
                if (!$user) throw new \Exception('Usuário não encontrado.');
                
                $pessoa = Pessoa::firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'nome' => $user->name,
                        'documento' => $user->cpf ?? $user->whatsapp ?? $user->email,
                        'tipo' => 'cliente_circular'
                    ]
                );
                $userId = $user->id;
                $pessoaId = $pessoa->id;
            } else if (str_starts_with($fornecedorIdRaw, 'pessoa_')) {
                $pid = str_replace('pessoa_', '', $fornecedorIdRaw);
                $pessoa = Pessoa::find($pid);
                if (!$pessoa) throw new \Exception('Contato Financeiro não encontrado.');
                
                $pessoaId = $pessoa->id;
                $userId = $pessoa->user_id;
            }

            $prefixo = !empty($validated['prefixo_codigo']) ? strtoupper(trim($validated['prefixo_codigo'])) : null;
            if ($validated['tipo_compra'] === 'parceria' && empty($prefixo)) {
                $prefixo = 'PAR';
            }

            $avaliacao->update([
                'user_id' => $userId,
                'pessoa_id' => $pessoaId,
                'tipo_compra' => $validated['tipo_compra'],
                'prefixo_codigo' => $prefixo,
                'parceiro_id' => $validated['parceiro_id'] ?? null,
                'taxa_cadastro_peca' => $validated['taxa_cadastro_peca'] ?? 0.00,
                'comissao_parceiro_porcentagem' => $validated['comissao_parceiro_porcentagem'] ?? 20.00,
                'tipo_cliente' => $validated['tipo_cliente'],
                'frete' => $frete,
                'observacoes' => $validated['observacoes'] ?? null,
            ]);

            // Remover itens antigos
            $avaliacao->items()->delete();

            $itemsData = $validated['items'];
            $itemCount = count($itemsData);
            $fretePorItem = $itemCount > 0 ? ($frete / $itemCount) : 0.00;

            $totalVenda = 0;
            $totalPayout = 0;

            foreach ($itemsData as $itemData) {
                $marcaObj = \App\Models\Marca::find($itemData['marca_id']);
                $avItem = new AvaliacaoItem([
                    'avaliacao_id' => $avaliacao->id,
                    'categoria_id' => $itemData['categoria_id'] ?? null,
                    'marca_id' => $itemData['marca_id'],
                    'nome' => $itemData['nome'],
                    'marca' => $marcaObj ? $marcaObj->nome : 'Sem Marca',
                    'estado' => $itemData['estado'],
                    'nota_curadoria' => $itemData['nota_curadoria'],
                    'motivo_curadoria' => $itemData['motivo_curadoria'] ?? null,
                    'cor' => $itemData['cor'] ?? null,
                    'tamanho' => $itemData['tamanho'] ?? null,
                    'preco_base' => $itemData['preco_base'],
                    'preco_venda' => $itemData['preco_venda'] ?? null,
                    'is_fixed_price' => isset($itemData['is_fixed_price']) ? filter_var($itemData['is_fixed_price'], FILTER_VALIDATE_BOOLEAN) : false,
                ]);

                if ($avaliacao->tipo_compra === 'direta') {
                    if (is_null($avItem->preco_venda) || $avItem->preco_venda < 0) {
                        if (isset($itemData['is_fixed_price']) && filter_var($itemData['is_fixed_price'], FILTER_VALIDATE_BOOLEAN)) {
                            $avItem->preco_venda = $itemData['preco_base'];
                        } else {
                            $avItem->preco_venda = $itemData['preco_base'] * 2.023121387;
                        }
                    }
                    $avItem->taxa_curadoria = 0.00;
                    $avItem->payout_credito = $itemData['preco_base'];
                    $avItem->payout_dinheiro = $itemData['preco_base'];
                } elseif ($avaliacao->tipo_compra === 'parceria') {
                    $precoVendaItem = (!is_null($avItem->preco_venda) && $avItem->preco_venda > 0) ? $avItem->preco_venda : $avItem->preco_base;
                    $avItem->preco_venda = $precoVendaItem;
                    $avItem->taxa_curadoria = 0.00;
                    
                    $comissaoPct = (float) ($avaliacao->comissao_parceiro_porcentagem ?: 20.00);
                    $repassePct = max(0, (100.00 - $comissaoPct) / 100.00);
                    $taxaCad = (float) ($avaliacao->taxa_cadastro_peca ?: 0.00);
                    
                    $payoutEstimado = max(0, ($precoVendaItem * $repassePct) - $taxaCad);
                    $avItem->payout_credito = $payoutEstimado;
                    $avItem->payout_dinheiro = $payoutEstimado;
                } else {
                    $avItem->recalculate($fretePorItem, $avaliacao->tipo_cliente);
                }

                $avItem->save();

                $totalVenda += $avItem->preco_venda;
                $totalPayout += $avItem->payout_dinheiro;
            }

            $avaliacao->update([
                'total_venda' => $totalVenda,
                'total_payout' => $totalPayout,
            ]);

            DB::commit();
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => true, 'id' => $avaliacao->id]);
            }
            return redirect()->route('admin.avaliacoes.index')->with('success', 'Avaliação atualizada com sucesso!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao atualizar avaliação: ' . $e->getMessage());
            if ($request->wantsJson() || $request->has('ajax')) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
            return redirect()->back()->withInput()->with('error', 'Ocorreu um erro ao atualizar a avaliação: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified evaluation from storage (only if draft).
     */
    public function destroy(Avaliacao $avaliacao)
    {
        if ($avaliacao->status !== 'rascunho') {
            return redirect()->route('admin.avaliacoes.index')->with('error', 'Apenas avaliações em status Rascunho podem ser deletadas.');
        }

        $avaliacao->delete();
        return redirect()->route('admin.avaliacoes.index')->with('success', 'Lote de avaliação removido com sucesso!');
    }

    /**
     * Finaliza a avaliação, gera créditos/pagamento e cadastra os itens no estoque.
     */
    public function finalize(Request $request, Avaliacao $avaliacao)
    {
        if ($avaliacao->status !== 'rascunho') {
            return redirect()->route('admin.avaliacoes.index')->with('error', 'Esta avaliação já foi finalizada ou cancelada.');
        }

        $validated = $request->validate([
            'pagamento_escolhido' => 'required|in:credito,dinheiro',
        ]);

        $pagamento = $validated['pagamento_escolhido'];

        $items = $avaliacao->items;
        if ($items->isEmpty()) {
            return redirect()->back()->with('error', 'Não é possível finalizar uma avaliação sem itens.');
        }

        DB::beginTransaction();
        try {
            $itemCount = count($items);
            $fretePorItem = $avaliacao->frete / $itemCount;

            $totalVenda = 0;
            $totalPayout = 0;
            $seqIndex = 1;

            foreach ($items as $item) {
                // Recalcula pra ter certeza absoluta
                if ($avaliacao->tipo_compra === 'direta') {
                    if (is_null($item->preco_venda) || $item->preco_venda < 0) {
                        if ($item->is_fixed_price) {
                            $item->preco_venda = $item->preco_base;
                        } else {
                            $item->preco_venda = $item->preco_base * 2.023121387;
                        }
                    }
                    $item->taxa_curadoria = 0.00;
                    $item->payout_credito = $item->preco_base;
                    $item->payout_dinheiro = $item->preco_base;
                } elseif ($avaliacao->tipo_compra === 'parceria') {
                    $precoVendaItem = (!is_null($item->preco_venda) && $item->preco_venda > 0) ? $item->preco_venda : $item->preco_base;
                    $item->preco_venda = $precoVendaItem;
                    $item->taxa_curadoria = 0.00;

                    $comissaoPct = (float) ($avaliacao->comissao_parceiro_porcentagem ?: 20.00);
                    $repassePct = max(0, (100.00 - $comissaoPct) / 100.00);
                    $taxaCad = (float) ($avaliacao->taxa_cadastro_peca ?: 0.00);

                    $payoutEstimado = max(0, ($precoVendaItem * $repassePct) - $taxaCad);
                    $item->payout_credito = $payoutEstimado;
                    $item->payout_dinheiro = $payoutEstimado;
                } else {
                    $item->recalculate($fretePorItem, $avaliacao->tipo_cliente);
                }
                $item->save();

                $payout = $pagamento === 'credito' ? $item->payout_credito : $item->payout_dinheiro;

                // 1. Cadastra ou atualiza o item no estoque (tabela items) se o preço de venda > 0
                if ($item->preco_venda > 0) {
                    $prefixoLote = $avaliacao->prefixo_codigo ?: 'DES';
                    $uniqueCode = $prefixoLote . '-' . $avaliacao->id . '-' . str_pad($seqIndex, 3, '0', STR_PAD_LEFT);
                    $brechoId = $avaliacao->brecho_id ?: (auth()->check() && !empty(auth()->user()->brecho_id) ? auth()->user()->brecho_id : 1);
                    $marcaTxt = $item->marcaRel ? $item->marcaRel->nome : ($item->marca ?: 'Sem Marca');

                    $parceiroNome = null;
                    if ($avaliacao->tipo_compra === 'parceria') {
                        if ($avaliacao->parceiro) {
                            $parceiroNome = $avaliacao->parceiro->nome;
                        } elseif ($avaliacao->pessoa) {
                            $parceiroNome = $avaliacao->pessoa->nome;
                        } elseif ($avaliacao->user) {
                            $parceiroNome = $avaliacao->user->name;
                        }
                    }

                    $itemData = [
                        'brecho_id' => $brechoId,
                        'parceiro_id' => $avaliacao->tipo_compra === 'parceria' ? $avaliacao->parceiro_id : null,
                        'origem_parceiro' => $parceiroNome,
                        'codigo' => $uniqueCode,
                        'nome_do_produto' => $item->nome,
                        'custo' => $payout,
                        'preco' => $item->preco_venda,
                        'codigo_da_categoria' => $item->categoria_id,
                        'marca' => $marcaTxt,
                        'estado' => $item->estado,
                        'cor' => $item->cor,
                        'tamanho' => $item->tamanho,
                    ];

                    $newItem = null;
                    if ($item->item_id) {
                        $newItem = Item::where('id', $item->item_id)->first();
                    }
                    if (!$newItem) {
                        $newItem = Item::where('brecho_id', $brechoId)->where('codigo', $uniqueCode)->first();
                    }

                    if ($newItem) {
                        $newItem->update($itemData);
                    } else {
                        $itemData['status'] = 'disponivel';
                        $newItem = Item::create($itemData);
                    }

                    // Vincula categoria na tabela pivô se existir relacionamento belongsToMany
                    if ($item->categoria_id) {
                        $newItem->categorias()->sync([$item->categoria_id]);
                    }

                    $item->update(['item_id' => $newItem->id]);
                }

                $totalVenda += $item->preco_venda;
                $totalPayout += $payout;
                
                $seqIndex++;
            }

            // 2. Realiza o lançamento contábil/carteira do repasse
            // NOTA: Se for do tipo 'parceria', é consignação. Não lança despesa no contas a pagar agora,
            // pois o repasse só é feito após as peças serem vendidas e pagas pelas clientes!
            if ($totalPayout > 0 && $avaliacao->tipo_compra !== 'parceria') {
                if ($pagamento === 'credito') {
                    if (!$avaliacao->user_id) {
                        throw new \Exception("Apenas fornecedores do tipo 'Cliente do App' podem receber créditos na loja. Como este fornecedor é do tipo 'Pessoa do Financeiro', selecione a opção 'Dinheiro/PIX' para gerar o contas a pagar.");
                    }

                    // Obter último saldo do usuário para calcular saldo_anterior e saldo_atual
                    $ultimoMovimento = \Illuminate\Support\Facades\DB::table('conta_corrente')
                        ->where('user_id', $avaliacao->user_id)
                        ->orderByDesc('data_movimentacao')
                        ->orderByDesc('id')
                        ->first();

                    $saldoAnterior = $ultimoMovimento ? (float) $ultimoMovimento->saldo_atual : 0.0;
                    $saldoAtual = $saldoAnterior + $totalPayout;

                    // Lançamento de crédito na conta corrente virtual do fornecedor
                    $mov = ContaCorrente::create([
                        'user_id' => $avaliacao->user_id,
                        'tipo_movimentacao' => 'credito',
                        'valor' => $totalPayout,
                        'descricao' => 'Crédito por Avaliação de Desapego #' . $avaliacao->id,
                        'referencia_tipo' => 'avaliacao',
                        'referencia_id' => $avaliacao->id,
                        'classificacao_id' => 19, // Classificação Padrão de Avaliação
                        'saldo_anterior' => $saldoAnterior,
                        'saldo_atual' => $saldoAtual,
                        'data_movimentacao' => now(),
                    ]);

                    // Dispatch o job para recalcular qualquer movimentação posterior se houver
                    \App\Jobs\RecalcularSaldosJob::dispatch($avaliacao->user_id, $mov->data_movimentacao->toDateString());
                } else {
                    
                    if ($avaliacao->pessoa_id) {
                        $pessoaId = $avaliacao->pessoa_id;
                    } else {
                        $userName = $avaliacao->user ? $avaliacao->user->name : 'Fornecedor #' . $avaliacao->user_id;
                        $userDoc = $avaliacao->user 
                            ? ($avaliacao->user->cpf ?? $avaliacao->user->whatsapp ?? $avaliacao->user->email)
                            : 'FORN-' . $avaliacao->user_id;
    
                        $pessoa = Pessoa::firstOrCreate(
                            ['user_id' => $avaliacao->user_id],
                            [
                                'nome' => $userName,
                                'documento' => $userDoc ?? 'FORN-' . $avaliacao->user_id,
                                'tipo' => 'cliente_circular',
                            ]
                        );
                        $pessoaId = $pessoa->id;
                    }

                    $lancamento = Lancamento::create([
                        'tipo' => 'despesa',
                        'status' => 'pendente', // Mantido como 'pendente' (em aberto) para o financeiro liquidar/conciliar depois
                        'pessoa_id' => $pessoaId,
                        'classificacao_financeira_id' => 19, // Classificação de Avaliação
                        'data_emissao' => now(),
                        'data_vencimento' => now(),
                        'valor_total' => $totalPayout,
                        'descricao' => 'Pagamento da Avaliação de Desapego #' . $avaliacao->id,
                        'referencia_tipo' => 'avaliacao',
                        'referencia_id' => $avaliacao->id,
                    ]);
                }
            }

            // 3. Atualiza status da avaliação
            $avaliacao->update([
                'status' => 'finalizada',
                'pagamento_escolhido' => $pagamento,
                'total_venda' => $totalVenda,
                'total_payout' => $totalPayout,
            ]);

            DB::commit();
            return redirect()->route('admin.avaliacoes.show', $avaliacao)->with('success', 'Avaliação finalizada com sucesso! Itens criados no estoque.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao finalizar avaliação: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Ocorreu um erro ao finalizar a avaliação: ' . $e->getMessage());
        }
    }

    /**
     * Atualização rápida (via modal/AJAX) de um item específico do lote.
     */
    public function quickUpdateItem(Request $request, $id)
    {
        $request->validate([
            'nome' => 'required|string|max:255',
            'cor' => 'nullable|string|max:255',
            'tamanho' => 'nullable|string|max:255',
        ]);

        try {
            $avaliacaoItem = \App\Models\AvaliacaoItem::findOrFail($id);
            
            $avaliacaoItem->update([
                'nome' => \Illuminate\Support\Str::title(strtolower($request->nome)),
                'cor' => \Illuminate\Support\Str::title(strtolower($request->cor)),
                'tamanho' => strtoupper($request->tamanho),
            ]);

            // Se o item já estiver no estoque, atualiza a tabela items também
            if ($avaliacaoItem->item_id) {
                $item = \App\Models\Item::find($avaliacaoItem->item_id);
                if ($item) {
                    $item->update([
                        'nome_do_produto' => \Illuminate\Support\Str::title(strtolower($request->nome)),
                        'cor' => \Illuminate\Support\Str::title(strtolower($request->cor)),
                        'tamanho' => strtoupper($request->tamanho),
                    ]);
                }
            }

            $marcaLabel = $avaliacaoItem->marca;
            if ($marcaLabel === 'sem_marca' || empty($marcaLabel)) $marcaLabel = 'Sem Marca';
            elseif ($marcaLabel === 'de_marca') $marcaLabel = 'De Marca';
            elseif (strtolower($marcaLabel) === 'farm') $marcaLabel = 'Farm';
            
            $codigo = $avaliacaoItem->item ? $avaliacaoItem->item->sku : 'AV'.$avaliacaoItem->id;
            
            $precoEtiqueta = $avaliacaoItem->item ? $avaliacaoItem->item->preco : $avaliacaoItem->preco_venda;
            
            $avaliacao = $avaliacaoItem->avaliacao;
            $nomeParceiro = null;
            if ($avaliacao && $avaliacao->tipo_compra === 'parceria') {
                if ($avaliacao->parceiro) {
                    $nomeParceiro = $avaliacao->parceiro->nome;
                } elseif ($avaliacao->pessoa) {
                    $nomeParceiro = $avaliacao->pessoa->nome;
                } elseif ($avaliacao->user) {
                    $nomeParceiro = $avaliacao->user->name;
                }
            }

            $etiqueta = [
                'codigo' => $codigo,
                'produto' => strtoupper($marcaLabel) . '   ' . \Illuminate\Support\Str::title($avaliacaoItem->nome) . ' ' . \Illuminate\Support\Str::title($avaliacaoItem->cor) . ' [' . strtolower($avaliacaoItem->estado) . ']',
                'tamanho' => trim($avaliacaoItem->tamanho),
                'parceiro' => $nomeParceiro,
                'preco' => number_format($precoEtiqueta, 2, ',', '.')
            ];

            return response()->json([
                'success' => true,
                'message' => 'Item atualizado com sucesso.',
                'item' => [
                    'id' => $avaliacaoItem->id,
                    'nome' => $avaliacaoItem->nome,
                    'cor' => $avaliacaoItem->cor,
                    'tamanho' => $avaliacaoItem->tamanho
                ],
                'etiqueta' => $etiqueta
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Erro no quickUpdateItem: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Erro ao atualizar o item.'
            ], 500);
        }
    }

    /**
     * Cancela uma avaliação finalizada, removendo os itens do estoque e estornando o financeiro.
     */
    public function cancel(Avaliacao $avaliacao)
    {
        if ($avaliacao->status !== 'finalizada') {
            return redirect()->route('admin.avaliacoes.index')->with('error', 'Apenas avaliações finalizadas podem ser canceladas.');
        }

        DB::beginTransaction();
        try {
            // Verificar se alguma peça já foi vendida ou está em sacolinha
            $itemIds = $avaliacao->items()->whereNotNull('item_id')->pluck('item_id')->toArray();
            if (!empty($itemIds)) {
                $soldItems = Item::whereIn('id', $itemIds)->where('status', '!=', 'disponivel')->count();
                if ($soldItems > 0) {
                    return redirect()->back()->with('error', 'Não é possível cancelar esta avaliação pois algumas peças já foram vendidas ou estão em sacolinhas.');
                }

                // Deletar itens do estoque
                Item::whereIn('id', $itemIds)->delete();
            }

            // Reverter Financeiro
            if ($avaliacao->pagamento_escolhido === 'credito') {
                // Deleta a movimentação da conta corrente (isso deleta automaticamente o lançamento/movimentação associados via hooks)
                ContaCorrente::where('referencia_tipo', 'avaliacao')
                    ->where('referencia_id', $avaliacao->id)
                    ->delete();
            } else {
                // Pagamento em dinheiro - deletar Lançamento e suas Movimentações
                $lancamento = Lancamento::where('referencia_tipo', 'avaliacao')
                    ->where('referencia_id', $avaliacao->id)
                    ->first();
                if ($lancamento) {
                    $lancamento->movimentacoes()->delete();
                    $lancamento->delete();
                }
            }

            // Resetar referências dos itens
            $avaliacao->items()->update(['item_id' => null]);

            // Atualiza status
            $avaliacao->update([
                'status' => 'cancelada',
            ]);

            DB::commit();
            return redirect()->route('admin.avaliacoes.index')->with('success', 'Avaliação cancelada com sucesso! Itens removidos do estoque e acerto contábil estornado.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao cancelar avaliação: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Ocorreu um erro ao cancelar a avaliação: ' . $e->getMessage());
        }
    }

    /**
     * Dispara a notificação de WhatsApp para o cliente sobre a avaliação.
     */
    public function sendWhatsappNotification(Avaliacao $avaliacao)
    {
        $user = $avaliacao->user;
        if (!$user) {
            return redirect()->back()->with('error', 'Cliente/Fornecedor não encontrado nesta avaliação.');
        }

        $phone = $user->whatsapp ?: $user->phone;
        $digits = preg_replace('/\D+/', '', $phone ?? '');

        if (empty($digits)) {
            return redirect()->back()->with('error', 'O cliente não possui um número de WhatsApp/Telefone cadastrado.');
        }

        try {
            // Disparar o Job SendWhatsAppMessage com tipo 'avaliacao'
            // Passamos o ID da avaliação como o segundo parâmetro (liveId)
            \App\Jobs\SendWhatsAppMessage::dispatch($digits, $avaliacao->id, $user->id, 'avaliacao');

            return redirect()->back()->with('success', 'Mensagem de WhatsApp enfileirada para envio com sucesso!');
        } catch (\Exception $e) {
            Log::error('Erro ao enfileirar WhatsApp de Avaliação: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Ocorreu um erro ao enviar a mensagem: ' . $e->getMessage());
        }
    }

    /**
     * Generate PDF for the evaluation.
     */
    public function pdf(Request $request, Avaliacao $avaliacao)
    {
        $avaliacao->load(['user', 'pessoa', 'parceiro', 'items.categoria', 'items.item', 'items.marcaRel']);

        // Se for parceria, buscar valores reais das sacolinhas para cada item
        $itemIds = $avaliacao->items->pluck('item_id')->filter()->toArray();
        $sacolinhas = collect();
        if (!empty($itemIds)) {
            $sacolinhas = DB::table('sacolinhas')
                ->whereIn('item_id', $itemIds)
                ->where('status', '!=', 'cancelada')
                ->select('item_id', 'price', 'status', 'user_id', 'created_at')
                ->orderBy('id', 'desc')
                ->get()
                ->keyBy('item_id');
        }

        foreach ($avaliacao->items as $item) {
            $item->sacolinha_info = ($item->item_id && isset($sacolinhas[$item->item_id]))
                ? $sacolinhas[$item->item_id]
                : null;
        }

        $isParceiro = ($avaliacao->tipo_compra === 'parceria');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.avaliacoes.pdf', compact('avaliacao', 'isParceiro'));
        $prefix = $isParceiro ? 'relatorio-parceiro-' : 'recibo-avaliacao-';
        return $pdf->stream($prefix . str_pad($avaliacao->id, 5, '0', STR_PAD_LEFT) . ".pdf");
    }

    /**
     * Retorna a lista de categorias ordenada de forma hierárquica.
     */
    private function getTreeCategoriesList()
    {
        $categorias = [];
        $buildTreeList = function($cats, $level = 0, $path = '') use (&$buildTreeList, &$categorias) {
            foreach ($cats as $cat) {
                $indent = str_repeat("\u{00A0}\u{00A0}\u{00A0}\u{00A0}", $level);
                $prefix = $level > 0 ? '↳ ' : '';
                $currentPath = $path ? $path . ' › ' . $cat->name : $cat->name;
                
                $categorias[] = [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'formatted_name' => $indent . $prefix . $cat->name,
                    'path' => $currentPath,
                    'preco_base' => (float) $cat->preco_base,
                ];
                
                if ($cat->children->isNotEmpty()) {
                    $buildTreeList($cat->children, $level + 1, $currentPath);
                }
            }
        };

        $rootCats = Categoria::forBrecho(1)
            ->whereNull('parent_id')
            ->with([
                'children' => function($q) {
                    $q->forBrecho(1)
                      ->orderBy('name')
                      ->with([
                          'children' => function($sq) {
                              $sq->forBrecho(1)->orderBy('name');
                          }
                      ]);
                }
            ])
            ->orderBy('name')
            ->get();
        $buildTreeList($rootCats);

        return $categorias;
    }
    /**
     * Busca Unificada de Clientes e Fornecedores (Contatos do Financeiro).
     * Retorna resultados de ambas as tabelas para o Select2.
     */
    public function searchFornecedorCliente(Request $request)
    {
        $term = $request->get('q', '');

        // 1. Busca em Pessoas (Contatos do Financeiro)
        $pessoas = Pessoa::where(function($q) use ($term) {
                $q->where('nome', 'like', "%{$term}%")
                  ->orWhere('documento', 'like', "%{$term}%")
                  ->orWhere('id', $term);
            })
            ->limit(10)
            ->get(['id', 'nome', 'documento']);

        // 1. Busca em Users (Clientes) - Prioridade
        $cleanTerm = ltrim(trim($term), '@');
        $cleanAlnum = strtolower(preg_replace('/[^a-zA-Z0-9À-ÿ]/u', '', $cleanTerm));
        $users = User::where(function($q) use ($term, $cleanTerm, $cleanAlnum) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('nome_cliente', 'like', "%{$term}%")
                  ->orWhere('apelido', 'like', "%{$term}%")
                  ->orWhere('tiktok', 'like', "%{$cleanTerm}%")
                  ->orWhere('instagram', 'like', "%{$cleanTerm}%")
                  ->orWhere('email', 'like', "%{$term}%")
                  ->orWhere('whatsapp', 'like', "%{$term}%")
                  ->orWhere('id', $term);
                if (mb_strlen($cleanAlnum) >= 3) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(name, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(instagram, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE(tiktok, '')), '.', ''), '_', ''), '-', ''), ' ', '') LIKE ?", ["%{$cleanAlnum}%"]);
                }
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'name', 'cpf', 'apelido']);

        // 2. Busca em Pessoas (Fornecedores sem app)
        $pessoas = Pessoa::whereNull('user_id')
            ->where(function($q) use ($term) {
                $q->where('nome', 'like', "%{$term}%")
                  ->orWhere('id', $term);
            })
            ->limit(20)
            ->get(['id', 'nome', 'documento']);

        $results = collect();

        // Carrega brechós parceiros ativos
        $parceiros = \App\Models\Brecho::where('id', '!=', 1)->where('ativo', true)->get();
        $parceirosByFornecedor = $parceiros->whereNotNull('fornecedor_id')->keyBy('fornecedor_id');

        // Helper para resolver informações do parceiro
        $resolveParceiro = function ($formattedId, $nome = '') use ($parceirosByFornecedor, $parceiros) {
            if ($parceirosByFornecedor->has($formattedId)) {
                $b = $parceirosByFornecedor->get($formattedId);
                return [
                    'id' => $b->id,
                    'nome' => $b->nome,
                    'prefixo_codigo' => $b->prefixo_codigo ?: 'PAR',
                    'taxa_cadastro_peca' => (float) ($b->taxa_cadastro_peca ?? 1.80),
                    'comissao_porcentagem' => (float) ($b->comissao_porcentagem ?? 20.00),
                ];
            }

            // Fallback por similaridade de nome se o vínculo fornecedor_id ainda não foi salvo
            $nomeLower = mb_strtolower($nome);
            foreach ($parceiros as $b) {
                $bNomeLower = mb_strtolower($b->nome);
                $bSlugLower = mb_strtolower($b->slug ?? '');
                if (($bSlugLower && str_contains($nomeLower, $bSlugLower)) || str_contains($nomeLower, $bNomeLower) || str_contains($bNomeLower, $nomeLower)) {
                    return [
                        'id' => $b->id,
                        'nome' => $b->nome,
                        'prefixo_codigo' => $b->prefixo_codigo ?: 'PAR',
                        'taxa_cadastro_peca' => (float) ($b->taxa_cadastro_peca ?? 1.80),
                        'comissao_porcentagem' => (float) ($b->comissao_porcentagem ?? 20.00),
                    ];
                }
            }

            return null;
        };

        // Adiciona os Users
        foreach ($users as $u) {
            $text = $u->name;
            if ($u->apelido) {
                $text .= " ({$u->apelido})";
            }

            $hasAssinatura = \Illuminate\Support\Facades\DB::table('clube_assinaturas')
                               ->where('user_id', $u->id)
                               ->where('status', 'ativa')
                               ->exists();
            
            $tipoCliente = $hasAssinatura ? 'clube' : 'fora_clube';
            $formattedId = "user_{$u->id}";
            $parceiroInfo = $resolveParceiro($formattedId, $u->name . ' ' . ($u->apelido ?? ''));

            if ($parceiroInfo) {
                $text .= " ✦ Brechó Parceiro: " . $parceiroInfo['nome'];
            }

            $results->push([
                'id' => $formattedId,
                'text' => $text,
                'tipo' => 'user',
                'tipo_cliente' => $tipoCliente,
                'original_id' => $u->id,
                'parceiro' => $parceiroInfo
            ]);
        }

        // Adiciona as Pessoas sem vínculo
        foreach ($pessoas as $p) {
            $formattedId = "pessoa_{$p->id}";
            $parceiroInfo = $resolveParceiro($formattedId, $p->nome);
            $text = $p->nome . " (Fornecedor)";
            if ($parceiroInfo) {
                $text .= " ✦ Brechó Parceiro: " . $parceiroInfo['nome'];
            }
            
            $results->push([
                'id' => $formattedId,
                'text' => $text,
                'tipo' => 'pessoa',
                'original_id' => $p->id,
                'parceiro' => $parceiroInfo
            ]);
        }

        // Se o termo de busca corresponder ao nome de um brechó parceiro, garantir que ele esteja no topo dos resultados
        foreach ($parceiros as $pBrecho) {
            $pNomeMatch = stripos($pBrecho->nome, $term) !== false || stripos($pBrecho->slug ?? '', $term) !== false;
            if ($pNomeMatch && $pBrecho->fornecedor_id) {
                // Se já estiver na lista, dar prioridade trazendo para o início
                $existingIndex = $results->search(function ($item) use ($pBrecho) {
                    return $item['id'] === $pBrecho->fornecedor_id;
                });

                if ($existingIndex !== false) {
                    $item = $results->pull($existingIndex);
                    $results->prepend($item);
                }
            }
        }

        return response()->json($results->take(30)->values());
    }

    /**
     * Dá baixa em todas as peças não vendidas de um lote de parceria/consignação,
     * marcando-as como 'devolvido' e retirando-as do estoque da loja.
     */
    public function devolverSobras(Request $request, Avaliacao $avaliacao)
    {
        if ($avaliacao->tipo_compra !== 'parceria') {
            return redirect()->back()->with('error', 'Apenas lotes em parceria / consignação podem ter sobras devolvidas ao parceiro.');
        }

        $itemIdsDoLote = $avaliacao->items()->pluck('item_id')->filter()->toArray();

        $itemIdsEmSacolinha = DB::table('sacolinhas')
            ->whereIn('status', ['aberta', 'em_aberto', 'pendente', 'aguardando', 'reservada'])
            ->whereIn('item_id', $itemIdsDoLote)
            ->pluck('item_id')
            ->toArray();

        $itensParaDevolver = Item::whereIn('id', $itemIdsDoLote)
            ->whereIn('status', ['disponivel', 'estoque'])
            ->whereNotIn('id', $itemIdsEmSacolinha)
            ->get();

        if ($itensParaDevolver->isEmpty()) {
            return redirect()->back()->with('warning', 'Nenhuma peça disponível para devolução deste lote (todas já foram vendidas, estão em sacolinhas ativas ou já foram devolvidas).');
        }

        $totalDevolvido = $itensParaDevolver->count();
        $valorTotal = $itensParaDevolver->sum('preco');
        $parceiroNome = $avaliacao->user ? $avaliacao->user->name : ($avaliacao->parceiro ? $avaliacao->parceiro->nome : 'Parceiro');

        DB::transaction(function () use ($itensParaDevolver, $parceiroNome, $avaliacao, $totalDevolvido) {
            $dataDevolucao = now();
            foreach ($itensParaDevolver as $item) {
                $item->status = 'devolvido';
                $item->localizacao = null; // Libera araras e prateleiras físicas
                $item->save();
            }

            $avaliacao->observacoes = trim(($avaliacao->observacoes ?: '') . " | Baixa de {$totalDevolvido} peças não vendidas devolvidas ao parceiro {$parceiroNome} em " . $dataDevolucao->format('d/m/Y H:i'), " |");
            $avaliacao->save();
        });

        return redirect()->back()->with('success', "Baixa realizada com sucesso! {$totalDevolvido} peças não vendidas (R$ " . number_format($valorTotal, 2, ',', '.') . ") foram marcadas como Devolvidas ao parceiro {$parceiroNome} e retiradas do estoque.");
    }

    /**
     * Importa uma peça existente pelo código/QR Code da etiqueta (ex: peças do Taco Balaio
     * que já possuem cadastro e etiqueta própria) para preencher automaticamente a avaliação.
     * Funcionalidade exclusiva da Matriz (Minha Mania).
     */
    public function importItemByQrCode(Request $request)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Funcionalidade exclusiva da Matriz.');

        $rawCode = trim((string) $request->get('code', ''));
        $parceiroId = $request->filled('parceiro_id') ? (int) $request->get('parceiro_id') : null;

        if ($rawCode === '') {
            return response()->json([
                'success' => false,
                'message' => 'Informe ou leia o QR Code / código da peça.'
            ], 422);
        }

        // Extrai o código caso o QR Code contenha uma URL completa
        $cleanCode = $rawCode;
        if (filter_var($cleanCode, FILTER_VALIDATE_URL)) {
            $path = parse_url($cleanCode, PHP_URL_PATH);
            $parts = array_values(array_filter(explode('/', (string) $path)));
            if (!empty($parts)) {
                $cleanCode = end($parts);
            }
        }
        $cleanCode = trim(ltrim($cleanCode, '#'));

        if ($cleanCode === '') {
            return response()->json([
                'success' => false,
                'message' => 'Código do QR Code inválido.'
            ], 422);
        }

        $codeVariants = array_values(array_unique([
            $rawCode,
            $cleanCode,
            mb_strtoupper($cleanCode, 'UTF-8'),
            mb_strtolower($cleanCode, 'UTF-8'),
        ]));

        $item = null;
        $sourceBrecho = null;

        if ($parceiroId && $parceiroId > 1) {
            // Busca estritamente no cadastro do brechó parceiro selecionado (evita colisão de códigos com a Matriz)
            $sourceBrecho = \App\Models\Brecho::find($parceiroId);
            $item = Item::withoutGlobalScopes()
                ->where('brecho_id', $parceiroId)
                ->where(function ($q) use ($codeVariants, $cleanCode) {
                    $q->whereIn('codigo', $codeVariants);
                    if (ctype_digit($cleanCode)) {
                        $q->orWhere('id', (int) $cleanCode);
                    }
                })
                ->orderByRaw("CASE WHEN status IN ('disponivel', 'estoque') THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->first();

            if (!$item) {
                $nomeParceiro = $sourceBrecho ? $sourceBrecho->nome : 'brechó parceiro selecionado';
                return response()->json([
                    'success' => false,
                    'message' => "Peça com código '{$cleanCode}' não encontrada no cadastro de {$nomeParceiro}."
                ], 404);
            }
        } else {
            // Sem parceiro selecionado ainda: prioriza busca nos brechós parceiros (brecho_id > 1)
            $partnerMatches = Item::withoutGlobalScopes()
                ->where('brecho_id', '>', 1)
                ->where(function ($q) use ($codeVariants, $cleanCode) {
                    $q->whereIn('codigo', $codeVariants);
                    if (ctype_digit($cleanCode)) {
                        $q->orWhere('id', (int) $cleanCode);
                    }
                })
                ->orderByRaw("CASE WHEN status IN ('disponivel', 'estoque') THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->get();

            $distinctPartnerIds = $partnerMatches->pluck('brecho_id')->unique()->values();
            if ($distinctPartnerIds->count() > 1) {
                return response()->json([
                    'success' => false,
                    'message' => "O código '{$cleanCode}' existe em mais de um brechó parceiro. Selecione primeiro o Fornecedor / Brechó Parceiro acima."
                ], 422);
            }

            if ($partnerMatches->isNotEmpty()) {
                $item = $partnerMatches->first();
                $sourceBrecho = \App\Models\Brecho::find($item->brecho_id);
            } else {
                // Fallback para catálogo da própria Matriz (brecho_id = 1)
                $item = Item::withoutGlobalScopes()
                    ->where(function ($q) {
                        $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                    })
                    ->where(function ($q) use ($codeVariants, $cleanCode) {
                        $q->whereIn('codigo', $codeVariants);
                        if (ctype_digit($cleanCode)) {
                            $q->orWhere('id', (int) $cleanCode);
                        }
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($item) {
                    $sourceBrecho = \App\Models\Brecho::find($item->brecho_id ?: 1);
                }
            }
        }

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => "Nenhuma peça encontrada com o código '{$cleanCode}'."
            ], 404);
        }

        // Resolve categoria equivalente na árvore da Minha Mania
        [$resolvedCatId, $resolvedCatName] = $this->resolveManiaCategoriaForImportedItem($item, $sourceBrecho);

        // Resolve marca na tabela marcas
        $rawMarca = trim((string) ($item->marca ?? ''));
        $resolvedMarcaId = '';
        $resolvedMarcaNome = '';
        $resolvedMarcaPct = 100;
        $isSemMarca = false;

        $semMarcaObj = \App\Models\Marca::whereRaw('LOWER(nome) IN (?, ?)', ['sem marca', 'sem_marca'])->first();
        if ($rawMarca === '' || in_array(mb_strtolower($rawMarca, 'UTF-8'), ['sem marca', 'sem_marca'], true)) {
            $isSemMarca = true;
            $resolvedMarcaId = $semMarcaObj ? $semMarcaObj->id : 1;
            $resolvedMarcaNome = $semMarcaObj ? $semMarcaObj->nome : 'Sem Marca';
            $resolvedMarcaPct = $semMarcaObj ? (float) $semMarcaObj->porcentagem_valor : 100;
        } else {
            $marcaMatch = \App\Models\Marca::whereRaw('LOWER(nome) = ?', [mb_strtolower($rawMarca, 'UTF-8')])->first();
            if ($marcaMatch) {
                $resolvedMarcaId = $marcaMatch->id;
                $resolvedMarcaNome = $marcaMatch->nome;
                $resolvedMarcaPct = (float) $marcaMatch->porcentagem_valor;
            } else {
                // Marca ainda não existe em marcas — será criada automaticamente ao salvar o lote
                $resolvedMarcaId = '';
                $resolvedMarcaNome = $rawMarca;
                $resolvedMarcaPct = 100;
            }
        }

        // Normaliza estado de conservação
        $rawEstado = trim((string) ($item->estado ?? 'Seminovo'));
        $estadoMap = [
            'novo' => 'Novo',
            'seminovo' => 'Seminovo',
            'usado' => 'Usado',
        ];
        $estadoNormalizado = $estadoMap[mb_strtolower($rawEstado, 'UTF-8')] ?? 'Seminovo';

        // Informações do brechó parceiro de origem (para auto-selecionar caso o operador ainda não tenha escolhido)
        $parceiroPayload = null;
        if ($sourceBrecho && (int) $sourceBrecho->id > 1) {
            $fornecedorText = $sourceBrecho->fornecedor_nome ?: $sourceBrecho->nome;
            $tipoClienteFornecedor = 'fora_clube';
            if ($sourceBrecho->fornecedor_id) {
                if (str_starts_with($sourceBrecho->fornecedor_id, 'user_')) {
                    $uId = (int) str_replace('user_', '', $sourceBrecho->fornecedor_id);
                    $uObj = User::find($uId);
                    if ($uObj) {
                        $fornecedorText = $uObj->name . ($uObj->apelido ? " ({$uObj->apelido})" : '') . " ✦ Brechó Parceiro: {$sourceBrecho->nome}";
                        $hasClube = DB::table('clube_assinaturas')->where('user_id', $uObj->id)->where('status', 'ativa')->exists();
                        $tipoClienteFornecedor = $hasClube ? 'clube' : 'fora_clube';
                    }
                } elseif (str_starts_with($sourceBrecho->fornecedor_id, 'pessoa_')) {
                    $pId = (int) str_replace('pessoa_', '', $sourceBrecho->fornecedor_id);
                    $pObj = Pessoa::find($pId);
                    if ($pObj) {
                        $fornecedorText = $pObj->nome . " (Fornecedor) ✦ Brechó Parceiro: {$sourceBrecho->nome}";
                    }
                }
            }

            $parceiroPayload = [
                'id' => $sourceBrecho->id,
                'nome' => $sourceBrecho->nome,
                'prefixo_codigo' => $sourceBrecho->prefixo_codigo ?: 'PAR',
                'taxa_cadastro_peca' => (float) ($sourceBrecho->taxa_cadastro_peca ?? 1.80),
                'comissao_porcentagem' => (float) ($sourceBrecho->comissao_porcentagem ?? 20.00),
                'fornecedor_id' => $sourceBrecho->fornecedor_id,
                'fornecedor_text' => $fornecedorText,
                'tipo_cliente' => $tipoClienteFornecedor,
            ];
        }

        return response()->json([
            'success' => true,
            'item' => [
                'source_item_id' => $item->id,
                'source_codigo' => $item->codigo,
                'source_brecho_id' => (int) ($item->brecho_id ?: 1),
                'source_brecho_nome' => $sourceBrecho ? $sourceBrecho->nome : 'Minha Mania (Matriz)',
                'source_status' => $item->status,
                'nome' => trim((string) ($item->nome_do_produto ?: $item->descricao ?: '')),
                'categoria_id' => $resolvedCatId,
                'categoria_nome' => $resolvedCatName,
                'marca_id' => $resolvedMarcaId,
                'marca' => $resolvedMarcaNome,
                'marca_porcentagem' => $resolvedMarcaPct,
                'is_sem_marca' => $isSemMarca,
                'estado' => $estadoNormalizado,
                'cor' => trim((string) ($item->cor ?? '')),
                'tamanho' => trim((string) ($item->tamanho ?? '')),
                'preco' => (float) ($item->preco ?? 0),
            ],
            'parceiro' => $parceiroPayload,
        ]);
    }

    /**
     * Resolve a categoria correspondente na árvore da Minha Mania ao importar uma peça
     * de um brechó parceiro (que pode usar categorias próprias daquele brechó).
     */
    private function resolveManiaCategoriaForImportedItem(Item $item, ?\App\Models\Brecho $sourceBrecho): array
    {
        $rawCatId = is_numeric($item->codigo_da_categoria) ? (int) $item->codigo_da_categoria : null;
        if (!$rawCatId) {
            $pivotCatId = DB::table('categoria_item')->where('item_id', $item->id)->value('categoria_id');
            if ($pivotCatId) {
                $rawCatId = (int) $pivotCatId;
            }
        }

        $sourceCat = $rawCatId ? Categoria::find($rawCatId) : null;

        // Se já for uma categoria padrão/global da Matriz, retorna diretamente
        if ($sourceCat && (is_null($sourceCat->brecho_id) || (int) $sourceCat->brecho_id === 1)) {
            return [$sourceCat->id, $sourceCat->name];
        }

        $maniaCats = $this->getTreeCategoriesList();
        $normalize = function (?string $text): string {
            $s = \Illuminate\Support\Str::ascii(mb_strtolower(trim((string) $text), 'UTF-8'));
            return preg_replace('/\s+/', ' ', $s);
        };

        $catClean = $sourceCat ? $normalize($sourceCat->name) : '';
        if ($sourceBrecho && $sourceBrecho->nome) {
            $brechoAscii = $normalize($sourceBrecho->nome);
            if ($brechoAscii !== '') {
                $catClean = trim(str_replace($brechoAscii, '', $catClean));
            }
        }
        $nomeClean = $normalize($item->nome_do_produto ?: '');
        $combined = trim($catClean . ' ' . $nomeClean);

        $isMasc = (bool) preg_match('/\b(masc|masculin[oa]?|homem)\b/', $combined);
        $isMenino = (bool) preg_match('/\bmenino\b/', $combined);
        $isInfantil = (bool) preg_match('/\b(infantil|menina|menino|kids|bebe|crianca)\b/', $combined);

        $preferredRoot = 'feminino';
        if ($isMenino) {
            $preferredRoot = 'menino';
        } elseif ($isInfantil) {
            $preferredRoot = 'menina';
        } elseif ($isMasc) {
            $preferredRoot = 'masculino';
        }

        $findManiaCat = function (array $namePatterns, ?string $rootPref = null) use ($maniaCats, $normalize) {
            $candidates = [];
            foreach ($maniaCats as $cat) {
                $cName = $normalize($cat['name']);
                $cPath = $normalize($cat['path']);
                foreach ($namePatterns as $prio => $pattern) {
                    if (preg_match($pattern, $cName)) {
                        $score = 100 - ($prio * 10);
                        if ($rootPref && str_contains($cPath, $rootPref)) {
                            $score += 30;
                        } elseif (str_contains($cPath, 'feminino')) {
                            $score += 5;
                        }
                        $candidates[] = ['cat' => $cat, 'score' => $score];
                        break;
                    }
                }
            }
            if (empty($candidates)) {
                return null;
            }
            usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']);
            return $candidates[0]['cat'];
        };

        // Regras de mapeamento inteligente (testa nome da categoria do parceiro e depois nome da peça)
        $rules = [
            ['/\bvestido\s+longo\b/', ['/^vestido\s+longo$/']],
            ['/\bvestido\s+curto\b/', ['/^vestido\s+curto$/']],
            ['/\bvestido\s+(midi|medio|retro)\b/', ['/^vestido\s+medio$/', '/^vestido/']],
            ['/\bvestido\b/', ['/^vestido\s+curto$/', '/^vestido\s+medio$/', '/^vestido/']],
            ['/\bmacaquinho\b/', ['/^macaquinho/']],
            ['/\bmacacao\b/', ['/^macaco/']],
            ['/\b(bermuda|bermudao|short|shorts)\b/', $isMasc ? ['/^bermudas$/', '/bermuda|short/'] : ['/shorts\/bermudas/', '/bermuda/']],
            ['/\bcalca\b/', ['/^calcas$/', '/^calca$/']],
            ['/\bpolo\b/', ['/^polos$/']],
            ['/\b(camiseta|t-?shirt)\b/', ['/^camisetas?$/']],
            ['/\bcamisa\b/', ['/^camisas?$/']],
            ['/\b(blusa.*manga\s*longa|manga\s*longa)\b/', ['/^blusas?\s+manga\s+longa$/']],
            ['/\bcropped\b/', ['/^cropped$/']],
            ['/\bregata\b/', ['/^regatas$/']],
            ['/\bblusa\b/', ['/^blusas?\s+manga\s+curta$/', '/^blusas$/']],
            ['/\b(mini\s*saia|saia)\b/', ['/^saias$/']],
            ['/\bjaqueta\b/', ['/^jaqueta$/']],
            ['/\bblazer\b/', ['/^blazer$/']],
            ['/\b(casaco|sueter|trico|cardiga|moletom|sobretudo)\b/', ['/^casacos$/']],
            ['/\bcolete\b/', ['/^colete$/']],
            ['/\b(kimono|quimon)/', ['/^kimono$/']],
            ['/\b(xale|lenco|echarpe|cachecol)\b/', ['/^lencos$/']],
            ['/\btenis\b/', ['/^tenis$/']],
            ['/\bsandalia\b/', ['/^sandalias?$/']],
            ['/\bbota\b/', ['/^botas$/']],
            ['/\bscarpin\b/', ['/^scarpins$/']],
            ['/\bsapatilha\b/', ['/^sapatilhas$/']],
            ['/\bchinelo\b/', ['/^chinelo$/']],
            ['/\b(calcado|calcados|sapato)\b/', ['/^sapato$/', '/^calcados$/']],
            ['/\bmochila\b/', ['/^mochilas$/']],
            ['/\bclutch\b/', ['/^clutches$/']],
            ['/\bbolsa\b/', ['/^bolsas$/']],
            ['/\b(bijuteria|brinco|colar|pulseira|anel)\b/', ['/^bijuterias$/']],
            ['/\bcinto\b/', ['/^cintos$/']],
            ['/\boculos\b/', ['/^oculos/']],
            ['/\brelogio\b/', ['/^relogios?$/']],
            ['/\bacessorio/', ['/^acessorios$/']],
            ['/\blivro/', ['/^livros$/']],
            ['/\bbrinquedo/', ['/^brinquedos$/']],
            ['/\bpijama/', ['/^pijamas$/']],
            ['/\bbody\b/', ['/^body$/']],
            ['/\bconjunto\b/', ['/^conjuntos?$/']],
            ['/\btop\b/', ['/^top$/']],
        ];

        // 1. Tenta primeiro pelo nome do produto (mais específico para categorias genéricas como "Freelancer Taco Balaio")
        //    e pela categoria do parceiro
        $searchTexts = array_values(array_filter([
            ($catClean !== '' && !str_contains($catClean, 'freelancer')) ? $catClean : null,
            $nomeClean,
        ]));

        foreach ($searchTexts as $txt) {
            foreach ($rules as [$textRegex, $catRegexes]) {
                if (preg_match($textRegex, $txt)) {
                    $matched = $findManiaCat($catRegexes, $preferredRoot);
                    if ($matched) {
                        return [$matched['id'], $matched['path'] ?? $matched['name']];
                    }
                }
            }
        }

        // 2. Se ainda não casou, mantém a categoria original do item caso exista no banco
        if ($sourceCat) {
            return [$sourceCat->id, $sourceCat->name];
        }

        return ['', ''];
    }
}
