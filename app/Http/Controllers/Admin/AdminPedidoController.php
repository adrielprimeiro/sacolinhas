<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\MelhorEnvioService;

class AdminPedidoController extends Controller
{
	public function index(Request $request)
	{
		$query = Pedido::query()->with(['user', 'brecho']);

		$isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
		if ($isParceiro) {
			$query->where('brecho_id', auth()->user()->brecho_id);
		} else {
			// Minha Mania (Matriz): por padrão exibe APENAS pedidos da Mania (brecho_id = 1 ou NULL)
			if ($request->filled('brecho_id')) {
				if ($request->brecho_id !== 'all') {
					$query->where('brecho_id', (int) $request->input('brecho_id'));
				}
			} else {
				$query->where(function ($q) {
					$q->where('brecho_id', 1)->orWhereNull('brecho_id');
				});
			}
		}

		$query->when($request->filled('numero_pedido'), function ($q) use ($request) {
			$q->where('numero_pedido', 'like', '%' . $request->input('numero_pedido') . '%');
		});

		if ($request->filled('user_id')) {
			$query->where('user_id', $request->input('user_id'));
		} else {
			$query->when($request->filled('cliente'), function ($q) use ($request) {
				$term = trim($request->input('cliente'));
				$cleanTerm = ltrim($term, '@');

				$q->whereHas('user', function ($uq) use ($term, $cleanTerm) {
					$uq->where('name', 'like', '%' . $term . '%')
					   ->orWhere('nome_cliente', 'like', '%' . $term . '%')
					   ->orWhere('apelido', 'like', '%' . $term . '%')
					   ->orWhere('instagram', 'like', '%' . $cleanTerm . '%')
					   ->orWhere('tiktok', 'like', '%' . $cleanTerm . '%')
					   ->orWhere('youtube', 'like', '%' . $cleanTerm . '%')
					   ->orWhereHas('socialHandles', function ($hq) use ($cleanTerm) {
						   $hq->where('username_normalized', 'like', '%' . mb_strtolower($cleanTerm, 'UTF-8') . '%');
					   })
					   ->orWhere('email', 'like', '%' . $term . '%')
					   ->orWhere('whatsapp', 'like', '%' . $term . '%');
				});
			});
		}

		$query->when($request->filled('status_pedido'), function ($q) use ($request) {
			$q->where('status_pedido', $request->input('status_pedido'));
		});

		$query->when($request->filled('origem_pedido'), function ($q) use ($request) {
			$q->where('origem_pedido', $request->input('origem_pedido'));
		});

		$query->when($request->filled('status_pagamento'), function ($q) use ($request) {
			$q->where('status_pagamento', $request->input('status_pagamento'));
		});

		$query->when($request->filled('de'), function ($q) use ($request) {
			$q->whereDate('data_pedido', '>=', $request->input('de'));
		});

		$query->when($request->filled('ate'), function ($q) use ($request) {
			$q->whereDate('data_pedido', '<=', $request->input('ate'));
		});

		$pedidos = $query
			->orderByDesc('data_pedido')
			->orderByDesc('id')
			->paginate(15)
			->withQueryString();

		$brechos = \App\Models\Brecho::where('ativo', 1)->orderBy('id')->get();
		return view('admin.pedidos.index', compact('pedidos', 'isParceiro', 'brechos'));
	}

    public function create()
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            $brechoId = auth()->user()->brecho_id;
            $users = User::join('brecho_clientes as bc', 'bc.user_id', '=', 'users.id')
                ->where('bc.brecho_id', $brechoId)
                ->select('users.id', 'users.name', 'users.email')
                ->orderBy('users.name')
                ->get();
        } else {
            $users = User::select('id', 'name', 'email')
                ->where('role', 'client')
                ->orderBy('name')
                ->limit(200)
                ->get();
        }

        $proximoNumero = Pedido::max('id') + 1;
        $numeroPedido = 'PED-' . str_pad($proximoNumero, 6, '0', STR_PAD_LEFT);

        return view('admin.pedidos.create', compact('users', 'numeroPedido'));
    }

    public function store(Request $request)
    {
        $rules = $this->rules();
        $rules['items'] = ['required', 'array', 'min:1'];
        $rules['items.*.item_id'] = ['required', 'exists:items,id'];
        $rules['items.*.preco_unitario'] = ['required', 'numeric', 'min:0'];
        $rules['items.*.quantidade'] = ['required', 'integer', 'min:1'];

        $validated = $request->validate($rules);

        // Validar saldo da carteira (não permitir negativo nem maior que o saldo do cliente)
        $valorSaldoUtilizado = (float) ($validated['valor_saldo_utilizado'] ?? 0);
        if ($valorSaldoUtilizado < 0) {
            return back()->withInput()->withErrors(['valor_saldo_utilizado' => 'O saldo utilizado não pode ser negativo.']);
        }
        if ($valorSaldoUtilizado > 0) {
            $saldoCarteira = (float) (DB::table('conta_corrente')
                ->where('user_id', $validated['user_id'])
                ->orderByDesc('data_movimentacao')
                ->orderByDesc('id')
                ->value('saldo_atual') ?? 0);

            if ($valorSaldoUtilizado > $saldoCarteira) {
                return back()->withInput()->withErrors([
                    'valor_saldo_utilizado' => 'O valor utilizado da carteira (R$ ' . number_format($valorSaldoUtilizado, 2, ',', '.') . ') é maior que o saldo disponível do cliente (R$ ' . number_format($saldoCarteira, 2, ',', '.') . ').'
                ]);
            }
        }

        if (empty($validated['numero_pedido'])) {
            $proximoNumero = Pedido::max('id') + 1;
            $validated['numero_pedido'] = 'PED-' . str_pad($proximoNumero, 6, '0', STR_PAD_LEFT);
        }

        if (empty($validated['origem_pedido'])) {
            $validated['origem_pedido'] = 'admin';
        }

        $validated['valor_frete'] = $validated['valor_frete'] ?? 0;
        $validated['valor_desconto'] = $validated['valor_desconto'] ?? 0;
        $validated['valor_saldo_utilizado'] = $validated['valor_saldo_utilizado'] ?? 0;

        $pedidoData = collect($validated)->except('items')->toArray();

        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            $pedidoData['brecho_id'] = auth()->user()->brecho_id;
        }

        DB::transaction(function () use ($pedidoData, $request) {
            $pedido = Pedido::create($pedidoData);
            
            foreach ($request->input('items', []) as $itemData) {
                DB::table('items_pedido')->insert([
                    'pedido_id'      => $pedido->id,
                    'item_id'        => $itemData['item_id'],
                    'quantidade'     => $itemData['quantidade'],
                    'preco_unitario' => $itemData['preco_unitario'],
                    'status_item'    => 'ativo',
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
            }

            $pedido->refresh();
            $pedido->touch();
        });

        return redirect()
            ->route('admin.pedido.index')
            ->with('success', 'Pedido criado com sucesso.');
    }

    public function show(Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        $pedido->load('user');
        $pedido->checkAndSyncTracking();
        return view('admin.pedidos.show', compact('pedido'));
    }

    public function pdf($id)
    {
        $pedido = Pedido::findOrFail($id);

        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.pedidos.pdf', compact('pedido'));
        return $pdf->stream("pedido-{$pedido->numero_pedido}.pdf");
    }

    public function edit(Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
            $brechoId = auth()->user()->brecho_id;
            $users = User::join('brecho_clientes as bc', 'bc.user_id', '=', 'users.id')
                ->where('bc.brecho_id', $brechoId)
                ->select('users.id', 'users.name', 'users.email')
                ->orderBy('users.name')
                ->get();
        } else {
            $users = User::select('id', 'name', 'email')
                ->orderBy('name')
                ->limit(200)
                ->get();
        }

        // Subtotal: soma dos itens do pedido
        $subtotal = DB::table('items_pedido')
            ->where('pedido_id', $pedido->id)
            ->sum('valor_total');

        // Saldo atual da carteira do cliente (ordem cronológica correta)
        $saldoCarteira = (float) (DB::table('conta_corrente')
            ->where('user_id', $pedido->user_id)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0);

        // Saldo já alocado neste pedido (pode ser negativo = dívida embutida)
        $saldoJaAlocado = (float) ($pedido->valor_saldo_utilizado ?? 0);

        // Saldo disponível SEM considerar o que já está alocado neste pedido
        // (adicionamos de volta o saldoJaAlocado pois ele já foi debitado da carteira)
        $saldoDisponivel = $saldoCarteira + $saldoJaAlocado;

        // Manter compatibilidade com qualquer referência antiga
        $saldoMaximoPermitido = max(0, $saldoDisponivel);

        return view('admin.pedidos.edit', compact('pedido', 'users', 'subtotal', 'saldoCarteira', 'saldoDisponivel', 'saldoJaAlocado', 'saldoMaximoPermitido'));
    }

    public function updateStatus(Request $request, Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        $request->validate([
            'status_pedido' => 'required|in:aberto,pago,embalado,enviado,entregue,cancelado'
        ]);

        $pedido->update([
            'status_pedido' => $request->status_pedido
        ]);

        return redirect()->route('admin.pedidos.show', $pedido)->with('success', 'Status atualizado com sucesso!');
    }

    public function sincronizarMelhorEnvio(Pedido $pedido)
    {
        $success = $pedido->checkAndSyncTracking(true);

        if (!$success) {
            return back()->with('error', 'Não foi possível localizar este envio no Melhor Envio. Certifique-se de que a etiqueta já foi gerada.');
        }

        return back()->with('success', 'Informações de rastreio sincronizadas com sucesso!');
    }

    /**
     * Dispara ou reenvia manualmente a notificação de envio + rastreio no WhatsApp oficial (Exclusivo Matriz).
     */
    public function enviarRastreioWhatsapp(Request $request, Pedido $pedido)
    {
        if (
            (auth()->check() && auth()->user()->isBrechoParceiro())
            || (!empty($pedido->brecho_id) && (int) $pedido->brecho_id > 1)
        ) {
            abort(403, 'Funcionalidade disponível apenas para a Matriz (Minha Mania).');
        }

        $trackingCode = trim((string) ($pedido->codigo_rastreamento ?? ''));
        if ($trackingCode === '') {
            return back()->with('error', 'Cadastre primeiro o código de rastreamento do pedido antes de enviar pelo WhatsApp.');
        }

        $res = app(\App\Services\Whatsapp\OrderShippedWhatsappService::class)
            ->notifyOrderShipped((int) $pedido->id, true);

        if (!empty($res['success'])) {
            $via = ($res['mode'] ?? '') === 'free_24h_cta'
                ? 'janela gratuita de 24h'
                : 'template oficial Meta';
            return back()->with('success', "Rastreio ({$trackingCode}) enviado no WhatsApp da cliente com sucesso ({$via})!");
        }

        return back()->with('error', 'Falha ao enviar rastreio no WhatsApp: ' . ($res['error'] ?? $res['skipped'] ?? 'erro desconhecido'));
    }

    public function update(Request $request, Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        $validated = $request->validate($this->rules($pedido->id));

        // Validar saldo da carteira (não permitir negativo nem maior que o saldo disponível + alocado)
        $valorSaldoUtilizado = (float) ($validated['valor_saldo_utilizado'] ?? 0);
        if ($valorSaldoUtilizado < 0) {
            return back()->withInput()->withErrors(['valor_saldo_utilizado' => 'O saldo utilizado não pode ser negativo.']);
        }
        
        $saldoCarteira = (float) (DB::table('conta_corrente')
            ->where('user_id', $validated['user_id'])
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0);

        $saldoJaAlocado = (float) ($pedido->valor_saldo_utilizado ?? 0);
        
        // O saldo disponível real desconsiderando este pedido é o saldo atual mais o valor total do pedido
        $saldoDisponivel = $saldoCarteira + (float) $pedido->valor_total;

        if ($valorSaldoUtilizado > $saldoJaAlocado && $valorSaldoUtilizado > $saldoDisponivel) {
            return back()->withInput()->withErrors([
                'valor_saldo_utilizado' => 'O valor utilizado da carteira (R$ ' . number_format($valorSaldoUtilizado, 2, ',', '.') . ') é maior que o saldo disponível do cliente (R$ ' . number_format($saldoDisponivel, 2, ',', '.') . ').'
            ]);
        }

        DB::transaction(function () use ($validated, $pedido) {
            $pedido->update($validated);
        });

        return redirect()
            ->route('admin.pedido.index')
            ->with('success', 'Pedido atualizado com sucesso.');
    }

    public function destroy(Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        DB::transaction(function () use ($pedido) {
            $pedido->delete();
        });

        return redirect()
            ->route('admin.pedido.index')
            ->with('success', 'Pedido excluído com sucesso.');
    }

    public function adicionarItem(Request $request, Pedido $pedido)
    {
        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            if ($pedido->brecho_id != auth()->user()->brecho_id) {
                abort(403, 'Acesso não autorizado a este pedido.');
            }
        }

        $validated = $request->validate([
            'item_id' => 'required|exists:items,id',
            'preco_unitario' => 'required|numeric|min:0',
            'quantidade' => 'nullable|integer|min:1',
        ]);

        $quantidade = $validated['quantidade'] ?? 1;
        $valorTotal = $validated['preco_unitario'] * $quantidade;

        DB::table('items_pedido')->insert([
            'pedido_id'      => $pedido->id,
            'item_id'        => $validated['item_id'],
            'quantidade'     => $quantidade,
            'preco_unitario' => $validated['preco_unitario'],
            'status_item'    => 'ativo',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $pedido->refresh();
        $pedido->touch();

        return response()->json(['success' => true, 'message' => 'Item adicionado com sucesso.']);
    }

    public function removerItem(Request $request, Pedido $pedido, $itemId)
    {
        DB::table('items_pedido')
            ->where('id', $itemId)
            ->where('pedido_id', $pedido->id)
            ->delete();

        $pedido->refresh();
        $pedido->touch();

        return response()->json(['success' => true, 'message' => 'Item removido com sucesso.']);
    }

    public function buscarItem(Request $request)
    {
        $q = trim($request->get('q', ''));

        if (strlen($q) < 2) {
            return response()->json(['success' => false, 'data' => []]);
        }

        $itemsQuery = \App\Models\Item::query();

        if (auth()->check() && auth()->user()->isBrechoParceiro()) {
            $itemsQuery->where('brecho_id', auth()->user()->brecho_id);
        } elseif ($request->filled('brecho_id')) {
            $itemsQuery->where('brecho_id', $request->brecho_id);
        }

        $items = $itemsQuery->where(function ($query) use ($q) {
                $query->where('codigo', 'like', "%{$q}%")
                      ->orWhere('nome_do_produto', 'like', "%{$q}%");
            })
            ->limit(10)
            ->get(['id', 'codigo', 'nome_do_produto', 'marca', 'estado', 'cor', 'tamanho', 'preco', 'image', 'status']);

        $data = $items->map(fn($i) => [
            'id'            => $i->id,
            'codigo'        => $i->codigo,
            'nome_do_produto' => $i->nome_do_produto,
            'marca'         => $i->marca,
            'estado'        => $i->estado,
            'cor'           => $i->cor,
            'tamanho'       => $i->tamanho,
            'preco'         => $i->preco,
            'status'        => $i->status,
            'image_url'     => $i->image ? asset('storage/' . $i->image) : asset('images/no-image.png'),
        ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    private function rules(?int $id = null): array
    {
        return [
            'numero_pedido' => [
                'required',
                'string',
                'max:20',
                Rule::unique('pedidos', 'numero_pedido')->ignore($id),
            ],

            'user_id' => ['required', 'exists:users,id'],
            'live_id' => ['nullable', 'integer'],

            'data_pedido' => ['required', 'date'],

            'status_pedido' => [
                'required',
                Rule::in(['pendente', 'confirmado', 'processando', 'embalado', 'enviado', 'entregue', 'pago', 'concluido', 'cancelado']),
            ],

            'valor_total' => ['required', 'numeric', 'min:0'],
            'valor_saldo_utilizado' => ['nullable', 'numeric'],
            'valor_frete' => ['nullable', 'numeric', 'min:0'],
            'valor_frete_real' => ['nullable', 'numeric', 'min:0'],
            'valor_desconto' => ['nullable', 'numeric', 'min:0'],

            'forma_pagamento' => [
                'nullable',
                Rule::in(['pix', 'cartao_credito', 'cartao_debito', 'boleto', 'dinheiro', 'transferencia', 'saldo_carteira']),
            ],

            'status_pagamento' => [
                'required',
                Rule::in(['pendente', 'aprovado', 'rejeitado', 'estornado']),
            ],

            'endereco_entrega' => ['nullable', 'string'],
            'cep_entrega' => ['nullable', 'string', 'max:10'],
            'cidade_entrega' => ['nullable', 'string', 'max:255'],
            'estado_entrega' => ['nullable', 'string', 'size:2'],

            'codigo_rastreamento' => ['nullable', 'string', 'max:50'],

            'data_envio' => ['nullable', 'date'],
            'data_entrega_prevista' => ['nullable', 'date'],
            'data_entrega_realizada' => ['nullable', 'date'],

            'observacoes' => ['nullable', 'string'],
            'cupom_desconto' => ['nullable', 'string', 'max:50'],

            'origem_pedido' => [
                'required',
                Rule::in(['live', 'site', 'whatsapp', 'instagram', 'admin', 'portal']),
            ],
        ];
    }

	public function devolucao(Request $request, Pedido $pedido)
	{
		$validated = $request->validate([
			'itens_devolver' => ['required', 'array', 'min:1'],
			'itens_devolver.*' => ['integer'],
		]);

		$ids = $validated['itens_devolver'];

		DB::transaction(function () use ($pedido, $ids) {
			// Pega itens do pedido (somente os selecionados e pertencentes ao pedido)
			$itens = DB::table('items_pedido')
				->where('pedido_id', $pedido->id)
				->whereIn('id', $ids)
				->select(['id', 'valor_total', 'status_item'])
				->lockForUpdate()
				->get();

			if ($itens->isEmpty()) {
				throw new \RuntimeException('Nenhum item válido selecionado para devolução.');
			}

			// Opcional: impedir devolução duplicada
			$idsValidos = $itens
				->filter(fn($i) => $i->status_item !== 'devolvido')
				->pluck('id')
				->values()
				->all();

			if (empty($idsValidos)) {
				return; // nada a fazer
			}

			$valorDevolver = (float) $itens
				->filter(fn($i) => in_array($i->id, $idsValidos))
				->sum(fn($i) => (float) ($i->valor_total ?? 0));

			// Atualiza status dos itens
			DB::table('items_pedido')
				->where('pedido_id', $pedido->id)
				->whereIn('id', $idsValidos)
				->update([
					'status_item' => 'devolvido',
					'updated_at' => now(),
				]);

			// Saldo atual do usuário (último movimento)
			$ultimo = DB::table('conta_corrente')
				->where('user_id', $pedido->user_id)
				->orderByDesc('data_movimentacao')
				->orderByDesc('id')
				->lockForUpdate()
				->first();

			$saldoAnterior = $ultimo ? (float) $ultimo->saldo_atual : 0.0;
			$saldoAtual = $saldoAnterior + $valorDevolver;

			// Insere crédito na conta_corrente
			DB::table('conta_corrente')->insert([
				'user_id' => $pedido->user_id,
				'tipo_movimentacao' => 'credito',
				'valor' => $valorDevolver,
				'descricao' => 'Crédito por devolução de itens do pedido ' . ($pedido->numero_pedido ?? $pedido->id),
				'referencia_tipo' => 'pedido',
				'referencia_id' => $pedido->id,
				'live_id' => $pedido->live_id,
				'saldo_anterior' => $saldoAnterior,
				'saldo_atual' => $saldoAtual,
				'data_movimentacao' => now(),
				'observacoes' => 'Itens devolvidos: ' . implode(',', $idsValidos),
				'classificacao_id' => 81, // ajuste para o ID correto no seu sistema
				'created_at' => now(),
				'updated_at' => now(),
			]);

			// Garantir perfil financeiro (Pessoa)
			$pessoa = \App\Models\Pessoa::where('user_id', $pedido->user_id)->first();
			if (!$pessoa) {
				$user = \App\Models\User::find($pedido->user_id);
				if ($user) {
					$pessoa = \App\Models\Pessoa::create([
						'user_id'   => $user->id,
						'nome'      => $user->name,
						'documento' => $user->cpf ?? $user->whatsapp ?? $user->phone,
						'tipo'      => 'cliente_circular',
					]);
				}
			}
			$pessoaId = $pessoa ? $pessoa->id : null;

			// Criar o lançamento de despesa por devolução no financeiro (Categoria 81)
			$lancamento = \App\Models\Lancamento::create([
				'tipo'                        => 'despesa',
				'status'                      => 'pago', // Já liquidado na carteira
				'description'                 => 'Devolução de Itens: Pedido ' . ($pedido->numero_pedido ?? $pedido->id),
				'pessoa_id'                   => $pessoaId,
				'classificacao_financeira_id' => 81, // Devolução de Vendas
				'data_emissao'                => now(),
				'data_vencimento'             => now(),
				'valor_total'                 => $valorDevolver,
				'descricao'                   => 'Devolução de Itens: Pedido ' . ($pedido->numero_pedido ?? $pedido->id),
				'referencia_tipo'             => 'pedido_devolucao',
				'referencia_id'               => $pedido->id,
			]);

			// Vincular movimentação de saída na conta virtual de Carteira (saldo_carteira)
			$contaCarteira = \App\Models\ContaBancaria::where('nome', 'like', '%carteira%')->first();
			$contaBancariaId = $contaCarteira ? $contaCarteira->id : 3;

			\App\Models\Movimentacao::create([
				'lancamento_id'     => $lancamento->id,
				'conta_bancaria_id' => $contaBancariaId,
				'data_pagamento'    => now(),
				'valor_pago'        => $valorDevolver,
				'forma_pagamento'   => 'saldo_carteira',
			]);
		});

		return redirect()
			->route('admin.pedido.edit', $pedido->id)
			->with('success', 'Devolução registrada e crédito lançado com sucesso.');
	}

    public function freteOpcoes(Request $request, Pedido $pedido)
    {
        $rules = [];
        if ($request->has('volumes')) {
            $rules['volumes'] = 'required|array|min:1';
            $rules['volumes.*.weight'] = 'required|numeric|min:0.1';
            $rules['volumes.*.width'] = 'required|numeric|min:1';
            $rules['volumes.*.height'] = 'required|numeric|min:1';
            $rules['volumes.*.length'] = 'required|numeric|min:1';
        } else {
            $rules['weight'] = 'required|numeric|min:0.1';
            $rules['width'] = 'required|numeric|min:1';
            $rules['height'] = 'required|numeric|min:1';
            $rules['length'] = 'required|numeric|min:1';
        }

        $request->validate($rules);

        $pedido->load('user');
        $cepDestino = $pedido->cep_entrega ?? $pedido->user->cep ?? null;

        if (!$cepDestino) {
            return response()->json(['error' => 'CEP de destino não encontrado no pedido ou cliente.'], 400);
        }

        $service = new MelhorEnvioService();
        $quoteData = $request->all();
        if (!isset($quoteData['insurance_value']) && (float) ($pedido->valor_total ?? 0) > 0) {
            $quoteData['insurance_value'] = (float) $pedido->valor_total;
        }
        $result = $service->calculateShipping($cepDestino, $quoteData);

        if (!$result['success'] ?? false) {
            return response()->json(['error' => $result['message'] ?? 'Erro ao calcular frete'], 400);
        }

        return response()->json($result['options']);
    }

    public function gerarEtiqueta(Request $request, Pedido $pedido)
    {
        $rules = [
            'service_id' => 'required',
        ];

        if ($request->has('volumes')) {
            $rules['volumes'] = 'required|array|min:1';
            $rules['volumes.*.weight'] = 'required|numeric';
            $rules['volumes.*.width'] = 'required|numeric';
            $rules['volumes.*.height'] = 'required|numeric';
            $rules['volumes.*.length'] = 'required|numeric';
        } else {
            $rules['weight'] = 'required|numeric';
            $rules['width'] = 'required|numeric';
            $rules['height'] = 'required|numeric';
            $rules['length'] = 'required|numeric';
        }

        $request->validate($rules);

        $pedido->load('user');
        if (!$pedido->user) {
            return response()->json(['success' => false, 'message' => 'Pedido sem cliente associado.']);
        }

        $service = new MelhorEnvioService();
        
        // 1. Add to cart
        $packageData = $request->has('volumes') 
            ? ['volumes' => $request->volumes] 
            : $request->only(['weight', 'width', 'height', 'length']);

        $cartResult = $service->createCart($pedido, $pedido->user, $packageData, $request->service_id);
        if (!$cartResult['success']) {
            return response()->json($cartResult);
        }
        $cartOrderId = $cartResult['order_id'];

        // 2. Checkout
        $checkoutResult = $service->checkout($cartOrderId);
        if (!$checkoutResult['success']) {
            return response()->json($checkoutResult);
        }

        // 3. Generate
        $generateResult = $service->generateLabel($cartOrderId);
        if (!$generateResult['success']) {
            return response()->json($generateResult);
        }

        // 4. Print
        $printResult = $service->printLabel($cartOrderId);
        if (!$printResult['success']) {
            return response()->json($printResult);
        }

        // 5. Get Tracking Code
        $trackingCode = $service->getTrackingCode($cartOrderId);

        // Save tracking/url and real freight cost
        $pedido->update([
            'status_pedido' => 'embalado',
            'observacoes' => trim($pedido->observacoes . "\n\nEtiqueta Melhor Envio: " . $printResult['url']),
            'codigo_rastreamento' => $trackingCode,
            'melhor_envio_id' => $cartOrderId,
            'valor_frete_real' => isset($cartResult['price']) ? (float)$cartResult['price'] : null,
        ]);

        return response()->json([
            'success' => true,
            'url' => $printResult['url'],
            'message' => 'Etiqueta gerada com sucesso!'
        ]);
    }

    public function saldoMelhorEnvio()
    {
        $service = new MelhorEnvioService();
        $result = $service->getBalance();

        if ($result['success']) {
            return response()->json(['saldo' => $result['balance']]);
        }

        return response()->json(['error' => 'Não foi possível carregar o saldo.'], 400);
    }
}