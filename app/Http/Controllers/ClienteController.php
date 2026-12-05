<?php

namespace App\Http\Controllers;

use App\Models\Cliente; // ✅ USAR MODEL CLIENTE
use App\Models\User;
use App\Models\UserSocialHandle;
use App\Models\Sacolinhas;
use App\Models\Brecho;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class ClienteController extends Controller
{
    public function index(Request $request)
    {
        $query = Cliente::clientes()->with(['limite', 'brechosVinculados', 'socialHandles']); // ✅ USAR SCOPE E CARREGAR LIMITE, BRECHÓS E HANDLES SOCIAIS

        $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();

        // Se for operador de brechó parceiro, filtra apenas clientes vinculados a este brechó
        if ($isParceiro) {
            $brechoId = auth()->user()->brecho_id;
            $query->whereExists(function ($sub) use ($brechoId) {
                $sub->select(DB::raw(1))
                    ->from('brecho_clientes')
                    ->whereColumn('brecho_clientes.user_id', 'users.id')
                    ->where('brecho_clientes.brecho_id', $brechoId);
            });
        } elseif ($request->filled('brecho_id')) {
            $brechoId = (int) $request->brecho_id;
            $query->whereExists(function ($sub) use ($brechoId) {
                $sub->select(DB::raw(1))
                    ->from('brecho_clientes')
                    ->whereColumn('brecho_clientes.user_id', 'users.id')
                    ->where('brecho_clientes.brecho_id', $brechoId);
            });
        }

        if ($request->filled('user_id')) {
            $query->where('id', $request->user_id);
        } elseif ($request->filled('search')) {
            $search = $request->get('search');
            $query->buscar($search); // ✅ USAR SCOPE DO MODEL
        }
        
        if ($request->filled('status')) {
            if ($request->status === 'bloqueado') {
                $query->bloqueados();
            } else {
                $query->ativos();
            }
        }
        
        if ($request->filled('cidade')) {
            $query->porCidade($request->cidade);
        }

        if ($request->filled('estado')) {
            $query->porEstado($request->estado);
        }

        if ($request->filled('rede_social')) {
            if ($request->rede_social === 'instagram') {
                $query->comInstagram();
            } elseif ($request->rede_social === 'whatsapp') {
                $query->comWhatsApp();
            } elseif ($request->rede_social === 'tiktok') {
                $query->comTikTok();
            } elseif ($request->rede_social === 'youtube') {
                $query->comYoutube();
            }
        }

        if ($request->filled('pedidos')) {
            if ($request->pedidos === 'com') {
                $query->comPedidos();
            } elseif ($request->pedidos === 'sem') {
                $query->semPedidos();
            }
        }
        
        $clientes = $query->orderBy('created_at', 'desc')->paginate(15)->withQueryString();

        $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
        $clientesIncompletosCount = 0;

        if (!$isParceiro) {
            $targetBrechoId = 2;
            $clientesIncompletosCount = User::whereExists(function ($sub) use ($targetBrechoId) {
                $sub->select(DB::raw(1))
                    ->from('brecho_clientes')
                    ->whereColumn('brecho_clientes.user_id', 'users.id')
                    ->where('brecho_clientes.brecho_id', $targetBrechoId);
            })->where(function ($q) {
                $q->where(function ($subQ) {
                    $subQ->whereNull('whatsapp')->orWhere('whatsapp', '');
                })->where(function ($subQ) {
                    $subQ->whereNull('phone')->orWhere('phone', '');
                });
            })->count();
        }

        $todosBrechos = Brecho::where('ativo', true)->orderBy('id')->get();

        return view('admin.clientes.index', compact('clientes', 'clientesIncompletosCount', 'isParceiro', 'todosBrechos'));
    }

    public function create()
    {
        $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
        return view('admin.clientes.create', compact('isParceiro'));
    }

	public function store(Request $request)
	{
		// ✅ VALIDAÇÃO COM CAMPOS CORRETOS
		$request->validate([
			'name' => 'nullable|string|max:255',
			'instagram' => 'nullable|string|max:500',
			'tiktok' => 'nullable|string|max:500',
			'youtube' => 'nullable|string|max:500',
			'social_handles' => 'nullable|array',
			'social_handles.instagram' => 'nullable|array',
			'social_handles.instagram.*' => 'nullable|string|max:255',
			'social_handles.tiktok' => 'nullable|array',
			'social_handles.tiktok.*' => 'nullable|string|max:255',
			'social_handles.youtube' => 'nullable|array',
			'social_handles.youtube.*' => 'nullable|string|max:255',
			'telefone' => 'nullable|string|max:50',
			'whatsapp' => 'nullable|string|max:50',
			'phone' => 'nullable|string|max:50',
			'limite_credito' => 'nullable|numeric|min:0',
		], [
			'name.max' => 'O nome não pode ter mais de 255 caracteres.',
			'instagram.max' => 'O Instagram não pode ter mais de 500 caracteres.',
			'tiktok.max' => 'O TikTok não pode ter mais de 500 caracteres.',
			'youtube.max' => 'O YouTube não pode ter mais de 500 caracteres.',
			'limite_credito.numeric' => 'O limite de crédito deve ser um número válido.',
			'limite_credito.min' => 'O limite de crédito não pode ser negativo.',
		]);

		try {
			DB::beginTransaction();

			$isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
			$socialInput = (!$isParceiro && is_array($request->input('social_handles')))
				? $request->input('social_handles')
				: [];

			$instaHandles = UserSocialHandle::parseMultipleInput(
				!empty($socialInput['instagram']) ? $socialInput['instagram'] : ($request->input('instagram') ?: '')
			);
			$tiktokHandles = UserSocialHandle::parseMultipleInput(
				!empty($socialInput['tiktok']) ? $socialInput['tiktok'] : ($request->input('tiktok') ?: '')
			);
			$youtubeHandles = !$isParceiro
				? UserSocialHandle::parseMultipleInput(
					!empty($socialInput['youtube']) ? $socialInput['youtube'] : ($request->input('youtube') ?: '')
				)
				: [];

			$primaryInsta = $instaHandles[0] ?? null;
			$primaryTiktok = $tiktokHandles[0] ?? null;
			$primaryYoutube = $youtubeHandles[0] ?? null;

			// ✅ LÓGICA PARA DETERMINAR O NOME
			$nomeCliente = trim((string) $request->name);
			
			// Se nome estiver vazio, usar Instagram, YouTube ou TikTok
			if (empty($nomeCliente)) {
				if (!empty($primaryInsta)) {
					$nomeCliente = $primaryInsta;
				} elseif (!empty($primaryYoutube)) {
					$nomeCliente = $primaryYoutube;
				} elseif (!empty($primaryTiktok)) {
					$nomeCliente = $primaryTiktok;
				} else {
					// Se todos estiverem vazios, dar erro
					$errMsg = $isParceiro
						? 'Preencha pelo menos o Nome, Instagram ou TikTok.'
						: 'Preencha pelo menos o Nome, Instagram, YouTube ou TikTok.';
					if ($request->ajax() || $request->wantsJson()) {
						return response()->json(['success' => false, 'message' => $errMsg], 422);
					}
					return redirect()->back()
								   ->withErrors(['name' => $errMsg])
								   ->withInput();
				}
			}
			
			// ✅ GERAÇÃO AUTOMÁTICA DE EMAIL (igual ao original)
			$nomeParaEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $nomeCliente));
			$emailAutomatico = ($nomeParaEmail ?: 'cliente' . time()) . '@mania.com';
			
			// Garante que o e-mail seja único
			if (User::where('email', $emailAutomatico)->exists()) {
				$emailAutomatico = ($nomeParaEmail ?: 'cliente') . '_' . time() . '@mania.com';
			}

			// Telefone / WhatsApp sanitizado
			$rawPhone = $request->input('telefone') ?: ($request->input('whatsapp') ?: $request->input('phone'));
			$phoneDigits = $rawPhone ? preg_replace('/\D/', '', $rawPhone) : null;

			// ✅ SALVAR COM CAMPOS CORRETOS
			$cliente = Cliente::create([
				'name' => $nomeCliente,              // Nome final
				'email' => $emailAutomatico,         // Email automático
				'password' => Hash::make('123456'),  // Senha padrão
				'role' => 'client',
				
				// ✅ CAMPOS CORRETOS PARA REDES SOCIAIS E CONTATO
				'instagram' => $primaryInsta,
				'tiktok' => $primaryTiktok,
				'youtube' => $primaryYoutube,
				'whatsapp' => $phoneDigits,
				'phone' => $phoneDigits,
				'telefone_principal' => $phoneDigits,
			]);

			$cliente->syncSocialHandles([
				'instagram' => $instaHandles,
				'tiktok' => $tiktokHandles,
				'youtube' => $youtubeHandles,
			]);

			// Criar limite de crédito
			$limiteCredito = $request->filled('limite_credito') ? (float) $request->limite_credito : 300.00;
			\App\Models\ClienteLimite::create([
				'user_id' => $cliente->id,
				'limite_credito' => $limiteCredito,
				'limite_utilizado' => 0.00,
				'limite_disponivel' => $limiteCredito,
				'ativo' => true,
			]);

			// Vincular ao brechó caso seja parceiro
			if ($isParceiro) {
				DB::table('brecho_clientes')->insertOrIgnore([
					'brecho_id' => auth()->user()->brecho_id,
					'user_id' => $cliente->id,
					'origem' => 'manual',
					'created_at' => now(),
					'updated_at' => now(),
				]);
			}

			DB::commit();
			$this->bumpLiveUsersCacheVersion();
			$cliente->load('socialHandles');

			if ($request->ajax() || $request->wantsJson()) {
				return response()->json([
					'success' => true,
					'message' => 'Cliente cadastrado com sucesso!',
					'client' => [
						'id' => $cliente->id,
						'name' => $cliente->name,
						'instagram' => $cliente->instagram,
						'tiktok' => $cliente->tiktok,
						'youtube' => $cliente->youtube,
						'social_handles' => $cliente->getSerializedSocialHandles(),
						'whatsapp' => $cliente->whatsapp,
						'phone' => $cliente->phone,
					]
				]);
			}

			return redirect()->route('admin.clientes.index')
						   ->with('success', 'Cliente criado com sucesso!');

		} catch (\Exception $e) {
			DB::rollBack();
			Log::error('Erro ao criar cliente: ' . $e->getMessage());
			
			if ($request->ajax() || $request->wantsJson()) {
				return response()->json(['success' => false, 'message' => 'Erro ao criar cliente: ' . $e->getMessage()], 500);
			}

			return redirect()->back()
						   ->with('error', 'Erro ao criar cliente.')
						   ->withInput();
		}
	}

    public function show($id)
    {
        try {
            $cliente = Cliente::clientes()->with(['limite', 'socialHandles'])->findOrFail($id);
            $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
            return view('admin.clientes.show', compact('cliente', 'isParceiro'));
        } catch (\Exception $e) {
            Log::error('Erro em ClienteController@show: ' . $e->getMessage());
            return redirect()->route('admin.clientes.index')
                            ->with('error', 'Cliente não encontrado.');
        }
    }

    public function edit($id)
    {
        try {
            $cliente = Cliente::clientes()->with(['limite', 'socialHandles'])->findOrFail($id);
            $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
            return view('admin.clientes.edit', compact('cliente', 'isParceiro'));
        } catch (\Exception $e) {
            Log::error('Erro em ClienteController@edit: ' . $e->getMessage());
            return redirect()->route('admin.clientes.index')
                            ->with('error', 'Cliente não encontrado.');
        }
    }

	public function update(Request $request, $id)
	{
		try {
			// ✅ VALIDAÇÃO COMPLETA COM MENSAGENS CUSTOMIZADAS
			$validated = $request->validate([
				// Dados Pessoais
				'name' => 'required|string|max:255',
				'apelido' => 'nullable|string|max:255',
				'data_nascimento' => 'nullable|date|before:today',
				'sexo' => 'nullable|in:M,F,Outro',
				
				// Contato
				'email' => 'required|email|max:255|unique:users,email,' . $id,
				'telefone_principal' => 'nullable|string|max:20',
				'telefone_2' => 'nullable|string|max:20',
				
				// Redes Sociais (CAMPOS CORRETOS + MÚLTIPLOS HANDLES!)
				'instagram' => 'nullable|string|max:255',
				'whatsapp' => 'nullable|string|max:255',
				'tiktok' => 'nullable|string|max:255',
				'youtube' => 'nullable|string|max:255',
				'social_handles' => 'nullable|array',
				'social_handles.instagram' => 'nullable|array',
				'social_handles.instagram.*' => 'nullable|string|max:255',
				'social_handles.tiktok' => 'nullable|array',
				'social_handles.tiktok.*' => 'nullable|string|max:255',
				'social_handles.youtube' => 'nullable|array',
				'social_handles.youtube.*' => 'nullable|string|max:255',
				
				// Endereço
				'endereco' => 'nullable|string|max:500',
				'numero_endereco' => 'nullable|string|max:10',
				'complemento' => 'nullable|string|max:255',
				'bairro' => 'nullable|string|max:255',
				'cidade' => 'nullable|string|max:255',
				'estado' => 'nullable|string|max:2',
				'cep' => 'nullable|string|max:10',
				'pais' => 'nullable|string|max:255',
				
				// Documentos - VALIDAÇÃO MELHORADA
				'cpf' => [
					'nullable',
					'string',
					'max:14',
					'unique:users,cpf,' . $id,
					'regex:/^\d{3}\.\d{3}\.\d{3}\-\d{2}$|^\d{11}$/', // CPF formatado ou só números
				],
				'rg' => 'nullable|string|max:20',
				
				// Comercial
				'codigo_cliente' => 'nullable|integer',
				'tipo_cliente' => 'nullable|string|max:100',
				'observacao_cliente' => 'nullable|string',
				'limite_credito' => 'nullable|numeric|min:0',
				
				// Segurança
				'password' => 'nullable|string|min:6|confirmed',
				'role' => 'nullable|in:client,admin',
				'is_admin' => 'nullable|boolean',
			], [
				// ✅ MENSAGENS CUSTOMIZADAS
				'name.required' => 'O nome é obrigatório.',
				'name.max' => 'O nome não pode ter mais de 255 caracteres.',
				
				'email.required' => 'O email é obrigatório.',
				'email.email' => 'Digite um email válido.',
				'email.unique' => 'Este email já está sendo usado por outro cliente.',
				
				'cpf.unique' => 'Este CPF já está cadastrado para outro cliente.',
				'cpf.regex' => 'Digite um CPF válido (000.000.000-00).',
				
				'data_nascimento.date' => 'Digite uma data válida.',
				'data_nascimento.before' => 'A data de nascimento deve ser anterior a hoje.',
				
				'sexo.in' => 'Sexo deve ser Masculino, Feminino ou Outro.',
				
				'password.min' => 'A senha deve ter pelo menos 6 caracteres.',
				'password.confirmed' => 'A confirmação da senha não confere.',
				
				'role.in' => 'Função deve ser Cliente ou Administrador.',
				'limite_credito.numeric' => 'O limite de crédito deve ser um número válido.',
				'limite_credito.min' => 'O limite de crédito não pode ser negativo.',
			]);

			DB::beginTransaction();

			$cliente = Cliente::clientes()->findOrFail($id);
			$isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
			
			// Dados para atualizar
			$updateData = $validated;
			unset($updateData['social_handles']);
			
			// ✅ Tratar senha separadamente
			if ($request->filled('password')) {
				$updateData['password'] = Hash::make($request->password);
			} else {
				unset($updateData['password']); // Remove se vazio
			}

			// ✅ Tratar checkbox bloqueado
			$updateData['bloqueado'] = $request->has('bloqueado');

			// Se a Matriz enviou o gerenciador completo de redes sociais (múltiplos handles)
			$managedSocial = !$isParceiro && ($request->boolean('social_handles_managed') || $request->has('social_handles'));
			if ($managedSocial) {
				$socialInput = is_array($request->input('social_handles')) ? $request->input('social_handles') : [];
				$instaList = UserSocialHandle::parseMultipleInput($socialInput['instagram'] ?? []);
				$tiktokList = UserSocialHandle::parseMultipleInput($socialInput['tiktok'] ?? []);
				$youtubeList = UserSocialHandle::parseMultipleInput($socialInput['youtube'] ?? []);

				$updateData['instagram'] = $instaList[0] ?? null;
				$updateData['tiktok'] = $tiktokList[0] ?? null;
				$updateData['youtube'] = $youtubeList[0] ?? null;
			} elseif ($isParceiro) {
				// Parceiro não manipula youtube nem sobrescreve handles extras da Matriz
				unset($updateData['youtube']);
			}

			// ✅ Executar atualização
			$cliente->update($updateData);

			if ($managedSocial) {
				$cliente->syncSocialHandles([
					'instagram' => $instaList,
					'tiktok' => $tiktokList,
					'youtube' => $youtubeList,
				]);
			} else {
				// Modo legado / parceiro: preserva handles extras já existentes e garante o principal
				if ($request->filled('instagram')) {
					$cliente->attachSocialHandle('instagram', $request->input('instagram'), true);
				}
				if ($request->filled('tiktok')) {
					$cliente->attachSocialHandle('tiktok', $request->input('tiktok'), true);
				}
				if (!$isParceiro && $request->filled('youtube')) {
					$cliente->attachSocialHandle('youtube', $request->input('youtube'), true);
				}
			}

			// Atualizar limite de crédito
			$limiteCredito = $request->filled('limite_credito') ? (float) $request->limite_credito : 300.00;
			$limite = \App\Models\ClienteLimite::where('user_id', $cliente->id)->first();
			if ($limite) {
				$diferenca = $limiteCredito - $limite->limite_credito;
				$limite->update([
					'limite_credito' => $limiteCredito,
					'limite_disponivel' => $limite->limite_disponivel + $diferenca,
					'data_ultimo_ajuste' => now(),
					'motivo_ultimo_ajuste' => 'Ajuste de limite via painel',
				]);
			} else {
				\App\Models\ClienteLimite::create([
					'user_id' => $cliente->id,
					'limite_credito' => $limiteCredito,
					'limite_utilizado' => 0.00,
					'limite_disponivel' => $limiteCredito,
					'ativo' => true,
				]);
			}
			
			DB::commit();
			$this->bumpLiveUsersCacheVersion();

			return redirect()->route('admin.clientes.show', $cliente->id)
						   ->with('success', 'Cliente atualizado com sucesso!');

		} catch (\Illuminate\Validation\ValidationException $e) {
			// ✅ ERRO DE VALIDAÇÃO - RETORNA COM ERROS
			return redirect()->back()
						   ->withErrors($e->validator)
						   ->withInput()
						   ->with('error', 'Corrija os erros abaixo e tente novamente.');
						   
		} catch (\Exception $e) {
			DB::rollBack();
			Log::error('Erro ao atualizar cliente: ' . $e->getMessage());
			
			return redirect()->back()
						   ->with('error', 'Erro interno: ' . $e->getMessage())
						   ->withInput();
		}
	}

    /**
     * Anexa rapidamente um novo handle social (Instagram, YouTube ou TikTok) ao cliente (Exclusivo Matriz).
     */
    public function attachSocialHandle(Request $request, $id)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $validated = $request->validate([
            'plataforma' => 'required|in:instagram,tiktok,youtube',
            'username' => 'required|string|max:255',
            'is_primary' => 'nullable|boolean',
        ]);

        $cliente = Cliente::clientes()->findOrFail($id);
        $clean = UserSocialHandle::normalizeUsername($validated['username']);
        if (!$clean) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Informe um @usuário válido.'], 422);
            }
            return redirect()->back()->with('error', 'Informe um @usuário válido.');
        }

        $handle = $cliente->attachSocialHandle(
            $validated['plataforma'],
            $clean,
            (bool) ($validated['is_primary'] ?? false)
        );
        $this->bumpLiveUsersCacheVersion();

        $platLabel = UserSocialHandle::platformLabel($validated['plataforma']);

        if ($request->expectsJson()) {
            $cliente->refresh()->load('socialHandles');
            return response()->json([
                'success' => true,
                'message' => "{$platLabel} @{$clean} anexado com sucesso!",
                'handle' => $handle,
                'social_handles' => $cliente->getSerializedSocialHandles(),
            ]);
        }

        return redirect()->back()->with('success', "{$platLabel} @{$clean} anexado com sucesso!");
    }

    /**
     * Remove um handle social específico do cliente (Exclusivo Matriz).
     */
    public function detachSocialHandle(Request $request, $id, $handleId)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $cliente = Cliente::clientes()->findOrFail($id);
        $handle = UserSocialHandle::where('user_id', $cliente->id)->where('id', $handleId)->firstOrFail();
        $removedName = $handle->username;
        $platLabel = UserSocialHandle::platformLabel($handle->plataforma);

        $handle->delete();
        $cliente->syncLegacySocialColumnsFromHandles();
        $this->bumpLiveUsersCacheVersion();

        if ($request->expectsJson()) {
            $cliente->refresh()->load('socialHandles');
            return response()->json([
                'success' => true,
                'message' => "{$platLabel} @{$removedName} removido.",
                'social_handles' => $cliente->getSerializedSocialHandles(),
            ]);
        }

        return redirect()->back()->with('success', "{$platLabel} @{$removedName} removido com sucesso!");
    }

    /**
     * Define um handle social como principal daquela plataforma (Exclusivo Matriz).
     */
    public function setPrimarySocialHandle(Request $request, $id, $handleId)
    {
        abort_if(auth()->check() && auth()->user()->isBrechoParceiro(), 403, 'Acesso exclusivo da Matriz.');

        $cliente = Cliente::clientes()->findOrFail($id);
        $handle = UserSocialHandle::where('user_id', $cliente->id)->where('id', $handleId)->firstOrFail();

        $cliente->attachSocialHandle($handle->plataforma, $handle->username, true);
        $this->bumpLiveUsersCacheVersion();

        $platLabel = UserSocialHandle::platformLabel($handle->plataforma);

        if ($request->expectsJson()) {
            $cliente->refresh()->load('socialHandles');
            return response()->json([
                'success' => true,
                'message' => "@{$handle->username} definido como {$platLabel} principal.",
                'social_handles' => $cliente->getSerializedSocialHandles(),
            ]);
        }

        return redirect()->back()->with('success', "@{$handle->username} definido como {$platLabel} principal.");
    }

    protected function bumpLiveUsersCacheVersion(): void
    {
        $cur = (int) Cache::get('live_chat_users_ver', 1);
        Cache::forever('live_chat_users_ver', $cur + 1);
    }

    public function destroy($id)
    {
        try {
            // Busca o cliente (usando o escopo 'clientes' se aplicável)
            $cliente = Cliente::clientes()->findOrFail($id);
            
            // ✅ MUDANÇA: Exclusão real do registro
            $cliente->delete();
            
            return redirect()->route('admin.clientes.index')
                            ->with('success', 'Cliente excluído com sucesso!');
                            
        } catch (\Illuminate\Database\QueryException $e) {
            // Captura erro específico de chave estrangeira (caso o cliente tenha sacolinhas/pedidos)
            Log::error('Erro de integridade ao excluir cliente: ' . $e->getMessage());
            return redirect()->route('admin.clientes.index')
                            ->with('error', 'Não é possível excluir este cliente pois ele possui registros vinculados (sacolinhas, pedidos, etc).');
                            
        } catch (\Exception $e) {
            Log::error('Erro em ClienteController@destroy: ' . $e->getMessage());
            return redirect()->route('admin.clientes.index')
                            ->with('error', 'Erro ao excluir cliente.');
        }
    }
	
	
    public function toggleBlock($id)
    {
        try {
            $cliente = Cliente::clientes()->findOrFail($id);
            
            if ($cliente->isBloqueado()) {
                $cliente->desbloquear();
                $message = 'Cliente desbloqueado com sucesso!';
            } else {
                $cliente->bloquear(); 
                $message = 'Cliente bloqueado com sucesso!';
            }
            
            return redirect()->back()->with('success', $message);
                            
        } catch (\Exception $e) {
            Log::error('Erro em ClienteController@toggleBlock: ' . $e->getMessage());
            return redirect()->back()
                            ->with('error', 'Erro ao alterar status do cliente.');
        }
    }
    
    public function search(Request $request)
    {
        $query = $request->get('q');
        
        if (!$query) {
            return response()->json([
                'success' => false,
                'message' => 'Query parameter is required',
                'data' => []
            ]);
        }

        try {
            $queryBuilder = Cliente::clientes();

            $isParceiro = auth()->check() && auth()->user()->isBrechoParceiro();
            $brechoId = $isParceiro ? auth()->user()->brecho_id : 1;

            $liveType = $request->get('live_type');
            if (empty($liveType) && $isParceiro) {
                $activeLive = DB::table('lives')
                    ->where('ativo', 1)
                    ->where('brecho_id', $brechoId)
                    ->first();
                if ($activeLive) {
                    $liveType = $activeLive->tipo_live;
                }
            }

            $isColaborativa = in_array($liveType, ['colaborativa', 'live-colaborativa']);

            // Se for operador de brechó parceiro e NÃO for live colaborativa, filtra apenas clientes vinculados a este brechó
            if ($isParceiro && !$isColaborativa) {
                $queryBuilder->whereExists(function ($sub) use ($brechoId) {
                    $sub->select(DB::raw(1))
                        ->from('brecho_clientes')
                        ->whereColumn('brecho_clientes.user_id', 'users.id')
                        ->where('brecho_clientes.brecho_id', $brechoId);
                });
            }

            $cleanTerm = trim(ltrim(trim($query), '@'));
            $cleanTermLower = mb_strtolower($cleanTerm, 'UTF-8');
            $clientes = $queryBuilder->with('socialHandles')
                             ->buscar($query) // ✅ USAR SCOPE
                             ->orderByRaw("
                                CASE
                                    WHEN LOWER(name) = LOWER(?) OR LOWER(instagram) = LOWER(?) OR LOWER(tiktok) = LOWER(?) OR LOWER(youtube) = LOWER(?) OR LOWER(apelido) = LOWER(?)
                                         OR EXISTS (SELECT 1 FROM user_social_handles ush WHERE ush.user_id = users.id AND ush.username_normalized = ?) THEN 0
                                    WHEN LOWER(name) LIKE LOWER(?) OR LOWER(instagram) LIKE LOWER(?) OR LOWER(tiktok) LIKE LOWER(?) OR LOWER(youtube) LIKE LOWER(?) OR LOWER(apelido) LIKE LOWER(?)
                                         OR EXISTS (SELECT 1 FROM user_social_handles ush WHERE ush.user_id = users.id AND ush.username_normalized LIKE ?) THEN 1
                                    ELSE 2
                                END ASC,
                                id DESC
                             ", [
                                $cleanTerm, $cleanTerm, $cleanTerm, $cleanTerm, $cleanTerm, $cleanTermLower,
                                $cleanTerm . '%', $cleanTerm . '%', $cleanTerm . '%', $cleanTerm . '%', $cleanTerm . '%', $cleanTermLower . '%'
                             ])
                             ->limit(20)
                             ->get([
                                'id', 
                                'name', 
                                'email', 
                                'apelido',
                                'instagram', 
                                'tiktok',
                                'youtube',
                                'whatsapp',
                                'phone',
                                'telefone_principal',
                                'codigo_cliente',
                                'cpf'
                             ]);

            $clientesData = $clientes->map(function ($c) use ($isParceiro, $isColaborativa, $brechoId) {
                $hasAssinatura = \Illuminate\Support\Facades\DB::table('clube_assinaturas')
                                   ->where('user_id', $c->id)
                                   ->where('status', 'ativa')
                                   ->exists();
                
                $c->tipo_cliente = $hasAssinatura ? 'clube' : 'fora_clube';
                $phoneVal = $c->whatsapp ?: ($c->phone ?: ($c->telefone_principal ?: ''));
                $c->phone = $phoneVal;
                $c->has_phone = !empty($phoneVal);

                $byPlat = $c->getHandlesByPlatform();
                $c->instagrams = $byPlat['instagram'];
                $c->tiktoks = $byPlat['tiktok'];
                $c->youtubes = $byPlat['youtube'];
                $c->social_handles_list = $c->getSerializedSocialHandles();
                if (empty($c->instagram) && !empty($byPlat['instagram'][0])) {
                    $c->instagram = $byPlat['instagram'][0];
                }
                if (empty($c->tiktok) && !empty($byPlat['tiktok'][0])) {
                    $c->tiktok = $byPlat['tiktok'][0];
                }
                if (empty($c->youtube) && !empty($byPlat['youtube'][0])) {
                    $c->youtube = $byPlat['youtube'][0];
                }

                if ($isParceiro && $isColaborativa) {
                    $vinculado = DB::table('brecho_clientes')
                        ->where('user_id', $c->id)
                        ->where('brecho_id', $brechoId)
                        ->exists();
                    $c->origem_badge = $vinculado ? 'Taco Balaio' : 'Minha Mania';
                }

                return $c;
            });

            return response()->json([
                'success' => true,
                'data' => $clientesData,
                'search_term' => $query
            ]);

        } catch (\Exception $e) {
            Log::error('Erro na busca de clientes: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro interno do servidor',
                'data' => []
            ], 500);
        }
    }

    /**
     * Tela de vinculação e transferência de clientes da Minha Mania para o brechó parceiro.
     */
    public function vincularMania(Request $request)
    {
        $user = auth()->user();
        if ($user && $user->isBrechoParceiro()) {
            abort(403, 'Acesso restrito à Minha Mania.');
        }

        $brechoId = (int) $request->get('brecho_id', 2);
        $brecho = Brecho::find($brechoId) ?? Brecho::first();

        if (!$brecho) {
            return redirect()->route('admin.clientes.index')->with('error', 'Nenhum brechó parceiro encontrado.');
        }

        // Buscar clientes vinculados a este brechó
        $clientes = User::whereExists(function ($sub) use ($brechoId) {
            $sub->select(DB::raw(1))
                ->from('brecho_clientes')
                ->whereColumn('brecho_clientes.user_id', 'users.id')
                ->where('brecho_clientes.brecho_id', $brechoId);
        })
        ->withCount(['sacolinhas as sacolinhas_brecho_count' => function ($q) use ($brechoId) {
            $q->where('brecho_id', $brechoId);
        }])
        ->orderBy('sacolinhas_brecho_count', 'desc')
        ->orderBy('name', 'asc')
        ->get();

        // Para cada cliente, identificar se é incompleto e buscar sugestões da Mania
        $clientesComSugestoes = $clientes->map(function ($c) use ($brechoId) {
            $emailAuto = str_ends_with($c->email, '@mania.com') || str_ends_with($c->email, '@temp.cliente.com');
            $isIncompleto = (empty($c->whatsapp) && empty($c->phone)) || $emailAuto;
            $c->is_incompleto = $isIncompleto;

            // Busca sugestões inteligentes na base da Mania (excluindo o próprio dummy)
            $c->sugestoes = $this->gerarSugestoesMania($c->name);

            return $c;
        });

        $todosBrechos = Brecho::where('ativo', true)->get();

        return view('admin.clientes.vincular_mania', compact(
            'brecho',
            'brechoId',
            'clientesComSugestoes',
            'todosBrechos',
            'isParceiro'
        ));
    }

    /**
     * Busca inteligente na base de clientes da Minha Mania (para AJAX).
     */
    public function buscarMania(Request $request)
    {
        $query = trim($request->get('q', ''));
        $targetBrechoId = (int) $request->get('brecho_id', 2);

        if (mb_strlen($query) < 2) {
            return response()->json(['success' => true, 'data' => []]);
        }

        try {
            $cleanPhone = preg_replace('/\D/', '', $query);

            $candidates = User::where('role', 'client')
                ->where(function ($q) use ($query, $cleanPhone) {
                    $cleanHandle = trim(ltrim($query, '@'));
                    $q->where('name', 'like', "%{$query}%")
                      ->orWhere('nome_cliente', 'like', "%{$query}%")
                      ->orWhere('apelido', 'like', "%{$query}%")
                      ->orWhere('instagram', 'like', "%{$cleanHandle}%")
                      ->orWhere('tiktok', 'like', "%{$cleanHandle}%")
                      ->orWhere('youtube', 'like', "%{$cleanHandle}%")
                      ->orWhere('cpf', 'like', "%{$query}%");

                    if (User::hasSocialHandlesTable()) {
                        $q->orWhereHas('socialHandles', function ($h) use ($cleanHandle) {
                            $h->where('username_normalized', 'like', '%' . mb_strtolower($cleanHandle, 'UTF-8') . '%');
                        });
                    }

                    if (!empty($cleanPhone) && strlen($cleanPhone) >= 4) {
                        $q->orWhere('whatsapp', 'like', "%{$cleanPhone}%")
                          ->orWhere('phone', 'like', "%{$cleanPhone}%");
                    }
                })
                ->limit(20)
                ->get();

            $jaVinculados = DB::table('brecho_clientes')
                ->where('brecho_id', $targetBrechoId)
                ->whereIn('user_id', $candidates->pluck('id'))
                ->pluck('user_id')
                ->toArray();

            $data = $candidates->map(function ($c) use ($jaVinculados) {
                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'apelido' => $c->apelido,
                    'email' => $c->email,
                    'whatsapp' => $c->whatsapp ?: $c->phone,
                    'instagram' => $c->instagram,
                    'cidade' => $c->cidade,
                    'estado' => $c->estado,
                    'cpf' => $c->cpf,
                    'total_pedidos' => $c->total_pedidos,
                    'ja_vinculado' => in_array($c->id, $jaVinculados),
                ];
            });

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar clientes da Mania: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Transfere sacolinhas e vincula o cliente real da Mania ao brechó parceiro,
     * limpando o cadastro temporário/dummy.
     */
    public function transferirDadosMania(Request $request)
    {
        $request->validate([
            'dummy_user_id' => 'required|integer',
            'mania_user_id' => 'required|integer|exists:users,id',
            'brecho_id' => 'nullable|integer',
        ]);

        $user = auth()->user();
        $brechoId = ($user && $user->isBrechoParceiro()) ? $user->brecho_id : (int) ($request->brecho_id ?: 2);
        $dummyUserId = (int) $request->dummy_user_id;
        $maniaUserId = (int) $request->mania_user_id;

        try {
            $sacolasTransferidas = 0;

            DB::transaction(function () use ($brechoId, $dummyUserId, $maniaUserId, &$sacolasTransferidas) {
                // 1. Garante o vínculo do cliente real da Mania em brecho_clientes
                DB::table('brecho_clientes')->updateOrInsert(
                    ['brecho_id' => $brechoId, 'user_id' => $maniaUserId],
                    ['origem' => 'vinculo_mania', 'updated_at' => now()]
                );

                // 2. Transfere sacolinhas deste brechó do dummy para o cliente real
                $sacolasTransferidas = Sacolinhas::where('brecho_id', $brechoId)
                    ->where('user_id', $dummyUserId)
                    ->update(['user_id' => $maniaUserId]);

                // 3. Transfere pedidos deste brechó se houver
                DB::table('pedidos')
                    ->where('brecho_id', $brechoId)
                    ->where('user_id', $dummyUserId)
                    ->update(['user_id' => $maniaUserId]);

                // 4. Se o usuário dummy for diferente do real, desvincula do brecho_clientes
                if ($dummyUserId !== $maniaUserId) {
                    DB::table('brecho_clientes')
                        ->where('brecho_id', $brechoId)
                        ->where('user_id', $dummyUserId)
                        ->delete();

                    // Se não tiver mais nenhuma sacolinha e nenhum outro brechó, remove o dummy para manter o banco limpo
                    $sacolinhasRestantes = Sacolinhas::where('user_id', $dummyUserId)->count();
                    $brechosRestantes = DB::table('brecho_clientes')->where('user_id', $dummyUserId)->count();
                    
                    if ($sacolinhasRestantes === 0 && $brechosRestantes === 0) {
                        \App\Models\ClienteLimite::where('user_id', $dummyUserId)->delete();
                        User::where('id', $dummyUserId)->delete();
                    }
                }
            });

            $clienteReal = User::find($maniaUserId);

            return response()->json([
                'success' => true,
                'message' => "Cliente {$clienteReal->name} vinculado com sucesso e {$sacolasTransferidas} peça(s) transferida(s)!",
                'cliente' => [
                    'id' => $clienteReal->id,
                    'name' => $clienteReal->name,
                    'whatsapp' => $clienteReal->whatsapp ?: $clienteReal->phone,
                    'cidade' => $clienteReal->cidade,
                    'estado' => $clienteReal->estado,
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao transferir dados da Mania: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Importa diretamente um cliente da Mania para o brechó parceiro (sem precisar de cadastro prévio).
     */
    public function importarMania(Request $request)
    {
        $request->validate([
            'mania_user_id' => 'required|integer|exists:users,id',
            'brecho_id' => 'nullable|integer',
        ]);

        $user = auth()->user();
        $brechoId = ($user && $user->isBrechoParceiro()) ? $user->brecho_id : (int) ($request->brecho_id ?: 2);
        $maniaUserId = (int) $request->mania_user_id;

        try {
            DB::table('brecho_clientes')->updateOrInsert(
                ['brecho_id' => $brechoId, 'user_id' => $maniaUserId],
                ['origem' => 'importacao_mania', 'updated_at' => now()]
            );

            $clienteReal = User::find($maniaUserId);

            return response()->json([
                'success' => true,
                'message' => "Cliente {$clienteReal->name} importado e vinculado ao brechó com sucesso!",
                'cliente' => [
                    'id' => $clienteReal->id,
                    'name' => $clienteReal->name,
                    'whatsapp' => $clienteReal->whatsapp ?: $clienteReal->phone,
                    'cidade' => $clienteReal->cidade,
                    'estado' => $clienteReal->estado,
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao importar cliente da Mania: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Helper privado para gerar sugestões de clientes Mania com base no nome digitado.
     */
    private function gerarSugestoesMania(string $name): array
    {
        $cleanName = trim($name);
        $words = array_filter(explode(' ', $cleanName), fn($w) => mb_strlen($w) >= 3);

        $candidates = User::where('role', 'client')
            ->where(function ($q) use ($words, $cleanName) {
                foreach ($words as $w) {
                    $q->orWhere('name', 'like', "%{$w}%")
                      ->orWhere('nome_cliente', 'like', "%{$w}%")
                      ->orWhere('apelido', 'like', "%{$w}%")
                      ->orWhere('instagram', 'like', "%{$w}%");
                }
                // Variações fonéticas conhecidas
                if (stripos($cleanName, 'rock') !== false) {
                    $q->orWhere('name', 'like', '%Roque%')->orWhere('instagram', 'like', '%roque%');
                }
                if (stripos($cleanName, 'jane') !== false) {
                    $q->orWhere('name', 'like', '%Jany%')->orWhere('apelido', 'like', '%Jany%');
                }
                if (stripos($cleanName, 'tacia') !== false) {
                    $q->orWhere('name', 'like', '%Taci%');
                }
                if (stripos($cleanName, 'concei') !== false) {
                    $q->orWhere('name', 'like', '%Concei%');
                }
            })
            ->select('id', 'name', 'apelido', 'whatsapp', 'phone', 'instagram', 'cidade', 'estado', 'cpf')
            ->limit(50)
            ->get();

        $normDummy = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $cleanName) ?: $cleanName));

        $scored = $candidates->map(function ($c) use ($normDummy) {
            $score = 0;
            $normC = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $c->name) ?: $c->name));
            if ($normC === $normDummy) $score += 100;
            elseif (!empty($normDummy) && (str_contains($normC, $normDummy) || str_contains($normDummy, $normC))) $score += 50;

            if (in_array(strtoupper($c->estado ?? ''), ['SC', 'SANTA CATARINA'])) $score += 30;
            if (preg_match('/(florian|jose|biguac|palhoca)/i', $c->cidade ?? '')) $score += 30;

            if ($c->whatsapp) $score += 15;
            if ($c->instagram) $score += 10;

            $c->score = $score;
            return $c;
        })->sortByDesc('score')->take(3)->values();

        return $scored->map(function ($c) {
            return [
                'id' => $c->id,
                'name' => $c->name,
                'apelido' => $c->apelido,
                'whatsapp' => $c->whatsapp ?: $c->phone,
                'instagram' => $c->instagram,
                'cidade' => $c->cidade,
                'estado' => $c->estado,
                'score' => $c->score,
            ];
        })->toArray();
    }
}