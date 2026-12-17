<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\ContaCorrente; 
use Carbon\Carbon;


class PortalClienteController extends Controller
{
    public function curadoria()
    {
        $user = Auth::user();
        $wishes = \App\Models\ClientWish::where('user_id', $user->id)
            ->orderBy('id', 'desc')
            ->get();
        return view('portal.cliente.curadoria', compact('user', 'wishes'));
    }

    public function mani()
    {
        $user = Auth::user();
        return view('portal.cliente.mani', compact('user'));
    }

	public function dashboard()
	{
		$user = Auth::user();

		// 1) Saldo correto (última transação)
		$saldo = 0;
		try {
			$ultima = \App\Models\ContaCorrente::where('user_id', $user->id)
				->orderByDesc('data_movimentacao')
				->orderByDesc('id')
				->first();

			$saldo = $ultima?->saldo_atual ?? 0;
		} catch (\Exception $e) {
			$saldo = 0;
		}

		// 2) Sacolinha (dados reais)
		$sacolinhaRow = DB::table('sacolinhas')
			->where('user_id', $user->id)
			->where('status', '!=', 'pedido')
			->selectRaw('COUNT(*) as itens')
			->selectRaw('COALESCE(SUM(price),0) as valor')
			->selectRaw('MIN(add_at) as aberto_em')
			->first();

		$sacolinha = [
			'itens'  => (int) ($sacolinhaRow->itens ?? 0),
			'valor'  => (float) ($sacolinhaRow->valor ?? 0),
			'status' => 'aberto',
			'data'   => !empty($sacolinhaRow->aberto_em)
				? \Carbon\Carbon::parse($sacolinhaRow->aberto_em)->format('d/m/Y')
				: 'N/A',
		];

		// 3) Limite Sacolinha (cliente_limites)
		$limitesRow = DB::table('cliente_limites')
			->where('user_id', $user->id)
			->first();

		$valorLimite = (float) ($limitesRow->limite_credito ?? 0);
		$utilizado   = (float) ($limitesRow->limite_utilizado ?? 0);
		$valorPago   = (float) ($saldo ?? 0);

		$disponivel = $valorLimite + $valorPago - $utilizado;
		$disponivelUI = max(0, $disponivel);

		$base = $valorLimite + $valorPago;
		$percentual = $base > 0 ? ($utilizado / $base) * 100 : 0;

		$limite = [
			'valor_limite' => $valorLimite,
			'utilizado'    => $utilizado,
			'valor_pago'   => $valorPago,
			'disponivel'   => $disponivelUI,
			'percentual'   => min(100, max(0, $percentual)),
		];

		// 4) NOVO: Dados do Clube Mania (snapshot apenas leitura)
		$clubeIndicadores = DB::table('cliente_clube_indicadores')
			->where('user_id', $user->id)
			->first();

		// Se não existir registro, usamos valores padrão para não quebrar a view
		$clubeData = [
			'mensalidade_status'        => $clubeIndicadores->mensalidade_status ?? 'inativa',
			'mensalidades_sequencia'    => (int) ($clubeIndicadores->mensalidades_sequencia ?? 0),
			'pedidos_concluidos'        => (int) ($clubeIndicadores->pedidos_concluidos ?? 0),
			'taxa_cancel_devol_percent' => (float) ($clubeIndicadores->taxa_cancel_devol_percent ?? 0.00),
			'atualizado_em'             => $clubeIndicadores->atualizado_em ?? null,
		];

		// 5) Retorno ÚNICO para a view correta
		return view('portal.cliente.dashboard', compact(
			'user', 
			'saldo', 
			'sacolinha', 
			'limite', 
			'clubeData'
		));
	}
    

	public function perfil(Request $request)
	{
		$user = Auth::user();
        $returnTo = $request->query('return_to');
		return view('portal.cliente.perfil', compact('user', 'returnTo'));
	}

	public function perfilAtualizar(Request $request)
	{
		$user = Auth::user();

		$rules = [
			'name' => ['required', 'string', 'max:255'],
			'email' => [
				'required',
				'email',
				'max:255',
				Rule::unique('users', 'email')->ignore($user->id),
			],
            'apelido' => ['nullable', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:255'],
            'cep' => ['nullable', 'string', 'max:9'],
            'endereco' => ['nullable', 'string', 'max:255'],
            'numero_endereco' => ['nullable', 'string', 'max:20'],
            'complemento' => ['nullable', 'string', 'max:255'],
            'bairro' => ['nullable', 'string', 'max:100'],
            'cidade' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'string', 'max:2'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp'],
		];

        if ($request->filled('password')) {
            $rules['password'] = ['required', 'string', 'min:6', 'confirmed'];
        }

        $request->validate($rules);

		$user->name = $request->name;
		$user->email = $request->email;
        $user->apelido = $request->apelido;
        $user->whatsapp = $request->whatsapp;

        // Atualizar endereço
        $user->cep = $request->cep;
        $user->endereco = $request->endereco;
        $user->numero_endereco = $request->numero_endereco;
        $user->complemento = $request->complemento;
        $user->bairro = $request->bairro;
        $user->cidade = $request->cidade;
        $user->estado = $request->estado;

		if (!empty($request->password)) {
			$user->password = Hash::make($request->password);
		}

        // Upload de foto de perfil
        if ($request->hasFile('photo')) {
            if ($user->photo) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->photo);
            }
            
            $croppedTempFile = false;
            // Verifica se a biblioteca GD está instalada no PHP do servidor
            if (extension_loaded('gd') && function_exists('imagecreatefromjpeg')) {
                // Crop and resize to 300x300
                $croppedTempFile = $this->cropAndResizeImage($request->file('photo'), 300, 300);
            }

            if ($croppedTempFile) {
                $filename = 'profiles/' . uniqid() . '.' . $request->file('photo')->getClientOriginalExtension();
                \Illuminate\Support\Facades\Storage::disk('public')->put($filename, file_get_contents($croppedTempFile));
                @unlink($croppedTempFile);
                $user->photo = $filename;
            } else {
                $path = $request->file('photo')->store('profiles', 'public');
                $user->photo = $path;
            }
        }

		$user->save();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Perfil atualizado com sucesso.',
                'photo_url' => $user->photo ? asset('storage/' . $user->photo) : null,
                'brand_name' => 'Mania de ' . ($user->apelido ?: explode(' ', $user->name)[0])
            ]);
        }

		return redirect($request->input('return_to', route('portal.dashboard')))
			->with('success', 'Perfil updated.');
	}
	
	
	public function pedidos()
	{
		$user = Auth::user();

		$pedidos = \App\Models\Pedido::where('user_id', $user->id)
			->orderBy('data_pedido', 'desc')
			->get();

		foreach ($pedidos as $pedido) {
			if (($pedido->codigo_rastreamento || $pedido->melhor_envio_id || preg_match('/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/', $pedido->observacoes)) && !in_array(strtolower($pedido->status_pedido ?? ''), ['entregue', 'concluido', 'cancelado'])) {
				$pedido->checkAndSyncTracking();
			}
		}

		return view('portal.cliente.pedidos', compact('user', 'pedidos'));
	}

	public function mostrarPedido(\App\Models\Pedido $pedido)
	{
		$user = Auth::user();

		// Garante que o pedido pertence ao usuário logado
		if ($pedido->user_id !== $user->id) {
			abort(403, 'Acesso não autorizado a este pedido.');
		}

		// Sincroniza o rastreio em tempo real se necessário
		if (($pedido->codigo_rastreamento || $pedido->melhor_envio_id || preg_match('/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/', $pedido->observacoes)) && !in_array(strtolower($pedido->status_pedido ?? ''), ['entregue', 'concluido', 'cancelado'])) {
			$pedido->checkAndSyncTracking();
		}

		$itensPedido = DB::table('items_pedido as ip')
			->join('items as i', 'i.id', '=', 'ip.item_id')
			->where('ip.pedido_id', $pedido->id)
			->select([
				'ip.quantidade',
				'ip.preco_unitario',
				'ip.valor_total',
				'ip.status_item',
				'i.nome_do_produto',
				'i.codigo',
				'i.marca',
				'i.estado',
				'i.cor',
				'i.tamanho',
				'i.image',
			])
			->get();

		return view('portal.cliente.show', compact('user', 'pedido', 'itensPedido'));
	}

	public function sacolinha()
	{
		$user = Auth::user();

		// Verificar se tem itens com status 'Em Analize'
		$temEmAnalise = DB::table('sacolinhas')
			->where('user_id', $user->id)
			->where('status', 'em analise')
			->exists();

		// Calcular total dos itens em análise
		$totalItensEmAnalise = DB::table('sacolinhas')
			->where('user_id', $user->id)
			->where('status', 'em analise')
			->sum('price');

		// Excedente = total dos itens em análise
		$excedente = $totalItensEmAnalise;

		// Buscar dados do limite
		$limitesRow = DB::table('cliente_limites')
			->where('user_id', $user->id)
			->first();

		$valorLimite = (float) ($limitesRow->limite_credito ?? 0);
		$utilizado   = (float) ($limitesRow->limite_utilizado ?? 0);
		
		// Buscar saldo
		$saldo = 0;
		try {
			$ultima = ContaCorrente::where('user_id', $user->id)
				->orderByDesc('data_movimentacao')
				->orderByDesc('id')
				->first();
			$saldo = $ultima?->saldo_atual ?? 0;
		} catch (\Exception $e) {
			$saldo = 0;
		}
		
		$valorPago   = (float) ($saldo ?? 0);
		$disponivel  = $valorLimite + $valorPago - $utilizado;
		$disponivelUI = max(0, $disponivel);

		// Buscar itens da sacolinha
		$itens = DB::table('sacolinhas as s')
			->join('items as i', 'i.id', '=', 's.item_id')
			->where('s.user_id', $user->id)
			->where('s.status', '!=', 'pedido')
			->orderBy('s.add_at', $temEmAnalise ? 'desc' : 'asc') // Se tiver em análise, mais novo primeiro
			->select([
				's.id as sacolinha_id',
				's.item_id',
				's.price',
				's.add_at',
				's.status as sacolinha_status',
				's.obs',

				'i.codigo',
				'i.nome_do_produto',
				'i.estado',
				'i.cor',
				'i.tamanho',
				'i.image',
				'i.marca',
			])
			->get();

		$total = (float) $itens->sum('price');

		return view('portal.cliente.sacolinha', compact(
			'user', 
			'itens', 
			'total',
			'temEmAnalise',
			'totalItensEmAnalise',
			'excedente',
			'valorLimite',
			'utilizado',
			'valorPago',
			'disponivelUI'
		));
	}

    public function sacolinhaExcluir($id)
    {
        $user = Auth::user();

        DB::table('sacolinhas')
            ->where('id', $id)
            ->where('user_id', $user->id) // Segurança: só exclui do próprio cliente
            ->delete();

        return redirect()
            ->route('portal.sacolinha')
            ->with('success', 'Item removido da sacolinha.');
    }

	public function movimentacao()
	{
		$user = Auth::user();
		$movimentacoes = ContaCorrente::where('user_id', $user->id)
									  ->orderBy('data_movimentacao', 'desc')
									  ->orderBy('id', 'desc')
									  ->get();
		
		$saldo = $movimentacoes->first()?->saldo_atual ?? 0;
		
		return view('portal.cliente.movimentacao', compact('user', 'movimentacoes', 'saldo'));
	}

    public function desafios()
    {
        $user = Auth::user();

        // Desafios ativos e dentro do prazo
        $desafios = \App\Models\Desafio::where('status', 'ativo')
            ->where(function ($q) {
                $hoje = now()->toDateString();
                $q->whereNull('inicio_em')->orWhereDate('inicio_em', '<=', $hoje);
            })
            ->where(function ($q) {
                $hoje = now()->toDateString();
                $q->whereNull('fim_em')->orWhereDate('fim_em', '>=', $hoje);
            })
            ->orderBy('nome')
            ->get();

        // Histórico de pontos de desafio lançados para este cliente
        $historico = DB::table('pontos_desafios')
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get();

        // Total de pontos de desafios acumulados
        $totalDesafios = $historico->sum('pontos');

        return view('portal.cliente.desafios', compact('user', 'desafios', 'historico', 'totalDesafios'));
    }

    /**
     * Crop image to center square and resize it using native GD library.
     */
    private function cropAndResizeImage($file, $targetWidth = 300, $targetHeight = 300)
    {
        $info = getimagesize($file->getRealPath());
        if (!$info) {
            return false;
        }

        $width = $info[0];
        $height = $info[1];
        $type = $info[2];

        switch ($type) {
            case IMAGETYPE_JPEG:
                $sourceImage = imagecreatefromjpeg($file->getRealPath());
                break;
            case IMAGETYPE_PNG:
                $sourceImage = imagecreatefrompng($file->getRealPath());
                break;
            case IMAGETYPE_GIF:
                $sourceImage = imagecreatefromgif($file->getRealPath());
                break;
            case IMAGETYPE_WEBP:
                if (function_exists('imagecreatefromwebp')) {
                    $sourceImage = imagecreatefromwebp($file->getRealPath());
                } else {
                    return false;
                }
                break;
            default:
                return false;
        }

        if (!$sourceImage) {
            return false;
        }

        // Corrigir orientação EXIF se for JPEG e a função exif_read_data estiver disponível
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file->getRealPath());
            if ($exif && isset($exif['Orientation'])) {
                $orientation = $exif['Orientation'];
                $angle = 0;
                $flip = false;

                switch ($orientation) {
                    case 2:
                        $flip = 'horizontal';
                        break;
                    case 3:
                        $angle = 180;
                        break;
                    case 4:
                        $flip = 'vertical';
                        break;
                    case 5:
                        $angle = 270;
                        $flip = 'vertical';
                        break;
                    case 6:
                        $angle = 270; // 90 graus CW (rotacionar 270 no PHP que rotaciona CCW)
                        break;
                    case 7:
                        $angle = 90;
                        $flip = 'vertical';
                        break;
                    case 8:
                        $angle = 90; // 270 graus CW (rotacionar 90 no PHP que rotaciona CCW)
                        break;
                }

                if ($angle !== 0) {
                    $rotatedImage = imagerotate($sourceImage, $angle, 0);
                    if ($rotatedImage !== false) {
                        imagedestroy($sourceImage);
                        $sourceImage = $rotatedImage;
                        // Se rotacionado 90 ou 270 graus, a largura e altura da imagem de origem se invertem
                        if ($angle === 90 || $angle === 270) {
                            $temp = $width;
                            $width = $height;
                            $height = $temp;
                        }
                    }
                }

                if ($flip && function_exists('imageflip')) {
                    $flipMode = ($flip === 'horizontal') ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL;
                    imageflip($sourceImage, $flipMode);
                }
            }
        }

        $destImage = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
            imagealphablending($destImage, false);
            imagesavealpha($destImage, true);
            $transparent = imagecolorallocatealpha($destImage, 255, 255, 255, 127);
            imagefilledrectangle($destImage, 0, 0, $targetWidth, $targetHeight, $transparent);
        }

        $srcX = 0;
        $srcY = 0;
        $srcW = $width;
        $srcH = $height;

        if ($width > $height) {
            $srcW = $height;
            $srcX = (int)(($width - $height) / 2);
        } else {
            $srcH = $width;
            $srcY = (int)(($height - $width) / 2);
        }

        imagecopyresampled(
            $destImage,
            $sourceImage,
            0,
            0,
            $srcX,
            $srcY,
            $targetWidth,
            $targetHeight,
            $srcW,
            $srcH
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'profile_');
        
        switch ($type) {
            case IMAGETYPE_JPEG:
                imagejpeg($destImage, $tempPath, 90);
                break;
            case IMAGETYPE_PNG:
                imagepng($destImage, $tempPath);
                break;
            case IMAGETYPE_GIF:
                imagegif($destImage, $tempPath);
                break;
            case IMAGETYPE_WEBP:
                imagewebp($destImage, $tempPath, 90);
                break;
            default:
                imagejpeg($destImage, $tempPath, 90);
                break;
        }

        imagedestroy($sourceImage);
        imagedestroy($destImage);

        return $tempPath;
    }

    /**
     * Avalia o perfil real do cliente para definir qual das 5 opções de boas-vindas se aplica.
     */
    public static function resolveUserWelcomeFlow(int $userId, ?int $liveId = null): array
    {
        $user = \App\Models\User::find($userId);

        // 1. É do clube?
        $isClube = \Illuminate\Support\Facades\DB::table('clube_assinaturas')
            ->where('user_id', $userId)
            ->where('status', 'ativa')
            ->exists();

        // 2. É a primeira compra? (Sem pedidos aprovados anteriores)
        $hasPreviousOrders = \App\Models\Pedido::where('user_id', $userId)
            ->where('status_pagamento', 'aprovado')
            ->where('status_pedido', '!=', 'cancelado')
            ->exists();
        $isFirstPurchase = !$hasPreviousOrders;

        // 3. Itens abertos na sacolinha de lives ANTERIORES à live atual
        $sacolinhaAnteriorQuery = \Illuminate\Support\Facades\DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('status', '!=', 'pedido');

        if ($liveId) {
            $sacolinhaAnteriorQuery->where('live_id', '!=', $liveId);
        }

        $itensAnteriores = $sacolinhaAnteriorQuery->get();
        $hasSacolinhaAberta = $itensAnteriores->isNotEmpty();

        // 4. Saldo e limite de crédito
        $saldoCliente = (float) (\Illuminate\Support\Facades\DB::table('conta_corrente')
            ->where('user_id', $userId)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0);

        $limiteDisponivel = (float) (\Illuminate\Support\Facades\DB::table('cliente_limites')
            ->where('user_id', $userId)
            ->where('ativo', 1)
            ->value('limite_disponivel') ?? 0);

        // 5. Verificar pendência ou vencimento (> 30 dias) na sacolinha acumulada
        $hasUnpaidItems = false;
        $isExpired = false;
        $oldestItemDateFmt = null;
        $valorEmAberto = 0.0;

        // Nunca deixar limite_disponivel negativo abater o saldo positivo (dinheiro já pago pela cliente)
        $limiteDisponivelPositivo = max(0.0, $limiteDisponivel);

        if ($hasSacolinhaAberta) {
            $totalAnteriores = (float) $itensAnteriores->sum(fn($i) => ($i->quantity ?? 1) * ($i->price ?? 0));
            $valorEmAberto = max(0.0, round($totalAnteriores - $saldoCliente, 2));

            if (!$isClube) {
                $hasUnpaidItems = $valorEmAberto > ($limiteDisponivelPositivo + 0.01);
            }

            $oldestDate = $itensAnteriores->min('add_at');
            if ($oldestDate) {
                $isExpired = \Carbon\Carbon::parse($oldestDate)->diffInDays(now()) > 30;
                $oldestItemDateFmt = \Carbon\Carbon::parse($oldestDate)->format('d/m/Y');
            }
        } elseif ($saldoCliente < -0.01) {
            $valorEmAberto = round(abs($saldoCliente), 2);
        }

        $isBlocked = !empty($user?->bloqueado);

        if ($isClube) {
            $flow = 'clube';
            $label = 'Opção 4 - Membro do Clube';
        } elseif ($isExpired || $hasUnpaidItems || $isBlocked) {
            $flow = 'pendencies';
            $label = 'Opção 5 - Sacolinha Vencida/Bloqueada';
        } elseif ($isFirstPurchase && !$hasSacolinhaAberta) {
            $flow = 'first_purchase';
            $label = 'Opção 1 - Primeira Compra';
        } elseif (!$hasSacolinhaAberta) {
            $flow = 'no_bag';
            $label = 'Opção 2 - Cliente Recorrente sem sacolinha aberta';
        } else {
            $flow = 'regular';
            $label = 'Opção 3 - Cliente Recorrente com sacolinha aberta';
        }

        return [
            'flow' => $flow,
            'label' => $label,
            'isClube' => $isClube,
            'isFirstPurchase' => $isFirstPurchase,
            'hasSacolinha' => $hasSacolinhaAberta,
            'saldoCliente' => $saldoCliente,
            'limiteDisponivel' => $limiteDisponivel,
            'hasUnpaidItems' => $hasUnpaidItems,
            'valorEmAberto' => $valorEmAberto,
            'isExpired' => $isExpired,
            'oldestItemDateFmt' => $oldestItemDateFmt,
        ];
    }

    /**
     * Tela inteligente de boas-vindas e checkout personalizado.
     */
    public function welcomeLanding()
    {
        $user = auth()->user();
        $testContext = \Illuminate\Support\Facades\Cache::get('portal_welcome_test_context');
        $isFlowTest = request()->has('flow') && in_array(request()->query('flow'), ['clube', 'first_purchase', 'pendencies', 'regular', 'no_bag']);

        if (!empty($testContext['user_id']) && ($isFlowTest || !auth()->check() || (auth()->user()->role ?? '') !== 'client')) {
            $testUser = \App\Models\User::find($testContext['user_id']);
            if ($testUser) {
                $user = $testUser;
                // No celular (não logado ou logado como outro cliente), autentica o cliente em teste para que botões funcionem
                if (!auth()->check() || (auth()->user()->role === 'client' && auth()->id() !== $testUser->id)) {
                    auth()->login($testUser);
                }
            }
        }

        // Fallback para teste de ?flow=... caso o cache tenha expirado ou não esteja logado como cliente
        if ($isFlowTest && (!$user || ($user->role ?? '') !== 'client')) {
            $lastSacolaUserId = \Illuminate\Support\Facades\DB::table('sacolinhas')->orderByDesc('id')->value('user_id');
            if ($lastSacolaUserId) {
                $fallbackUser = \App\Models\User::find($lastSacolaUserId);
                if ($fallbackUser) {
                    $user = $fallbackUser;
                    if (!auth()->check()) {
                        auth()->login($fallbackUser);
                    }
                }
            }
        }

        if (!$user) {
            return redirect()->guest(route('login'))->with('error', 'Faça login no portal do cliente.');
        }

        // 0. Se o cliente tiver algum pedido PENDENTE de pagamento (e não estiver testando layout via ?flow=...), redireciona para o checkout
        if (!$isFlowTest) {
            $pendingPedido = \App\Models\Pedido::where('user_id', $user->id)
                ->where('status_pagamento', 'pendente')
                ->where('status_pedido', '!=', 'cancelado')
                ->orderByDesc('id')
                ->first();

            if ($pendingPedido) {
                return redirect()->route('portal.checkout.show', $pendingPedido->id);
            }
        }

        // Obter itens da sacolinha atual
        $sacolinhaItens = \Illuminate\Support\Facades\DB::table('sacolinhas')
            ->join('items', 'sacolinhas.item_id', '=', 'items.id')
            ->where('sacolinhas.user_id', $user->id)
            ->where('sacolinhas.status', '!=', 'pedido')
            ->select(
                'sacolinhas.id as sacolinha_id',
                'sacolinhas.item_id',
                'sacolinhas.live_id',
                'sacolinhas.price',
                'sacolinhas.quantity',
                'sacolinhas.add_at',
                'items.nome_do_produto as item_name',
                'items.codigo as item_sku',
                'items.marca as item_brand',
                'items.cor as item_color',
                'items.tamanho as item_size'
            )
            ->get();

        // Buscar dados da live selecionada (em teste) ou última live do cliente
        $targetLiveId = request()->query('live_id') ?? ($testContext['live_id'] ?? null);
        $ultimaLive = null;
        if ($targetLiveId) {
            $ultimaLive = \Illuminate\Support\Facades\DB::table('lives')->where('id', $targetLiveId)->first();
        }
        if (!$ultimaLive) {
            $lastUserLiveId = $sacolinhaItens->max('live_id');
            $ultimaLive = $lastUserLiveId
                ? \Illuminate\Support\Facades\DB::table('lives')->where('id', $lastUserLiveId)->first()
                : \Illuminate\Support\Facades\DB::table('lives')->orderByDesc('id')->first();
        }

        $resolved = self::resolveUserWelcomeFlow($user->id, $ultimaLive?->id);
        $isClube = $resolved['isClube'];
        $isFirstPurchase = $resolved['isFirstPurchase'];
        $hasSacolinha = $resolved['hasSacolinha'];
        $saldoCliente = $resolved['saldoCliente'];
        $hasUnpaidItems = $resolved['hasUnpaidItems'];
        $isExpired = $resolved['isExpired'];
        $oldestItemDateFmt = $resolved['oldestItemDateFmt'];
        $flow = $resolved['flow'];

        // Informações do clube (Pontos no jogo, etc.)
        $mesAtual = date('m/Y');
        $pontosClube = (int) (\Illuminate\Support\Facades\DB::table('pontuacoes_clientes')
            ->where('user_id', $user->id)
            ->where('mes_ano', $mesAtual)
            ->value('total') ?? 0);

        // Permite sobrescrever o fluxo via parâmetro de URL (ex: ?flow=first_purchase)
        if (request()->has('flow')) {
            $requestedFlow = request()->query('flow');
            if (in_array($requestedFlow, ['clube', 'first_purchase', 'pendencies', 'regular', 'no_bag'])) {
                $flow = $requestedFlow;
            }
        }
        
        // Obter os itens da sacolinha relativos à live atual
        $itensLiveAtual = collect();
        if ($ultimaLive) {
            $itensLiveAtual = $sacolinhaItens->where('live_id', $ultimaLive->id);
            // Em modo de teste, garante carregar os itens da live selecionada mesmo se já estiverem com status 'pedido'
            if ($itensLiveAtual->isEmpty() && $isFlowTest) {
                $itensLiveAtual = \Illuminate\Support\Facades\DB::table('sacolinhas')
                    ->join('items', 'sacolinhas.item_id', '=', 'items.id')
                    ->where('sacolinhas.user_id', $user->id)
                    ->where('sacolinhas.live_id', $ultimaLive->id)
                    ->select(
                        'sacolinhas.id as sacolinha_id',
                        'sacolinhas.item_id',
                        'sacolinhas.live_id',
                        'sacolinhas.price',
                        'sacolinhas.quantity',
                        'sacolinhas.add_at',
                        'items.nome_do_produto as item_name',
                        'items.codigo as item_sku',
                        'items.marca as item_brand',
                        'items.cor as item_color',
                        'items.tamanho as item_size'
                    )
                    ->get();
            }
        }

        if ($sacolinhaItens->isEmpty() && $itensLiveAtual->isNotEmpty()) {
            $sacolinhaItens = $itensLiveAtual;
            $hasSacolinha = true;
        }

        return view('portal.cliente.welcome', compact(
            'user',
            'isClube',
            'isFirstPurchase',
            'hasSacolinha',
            'sacolinhaItens',
            'itensLiveAtual',
            'saldoCliente',
            'hasUnpaidItems',
            'isExpired',
            'oldestItemDateFmt',
            'pontosClube',
            'flow',
            'ultimaLive'
        ));
    }

    /**
     * Limpa itens antigos da sacolinha (desfazer sacolinha).
     */
    public function desfazerSacolinha()
    {
        $user = auth()->user();
        
        $ultimaLive = \Illuminate\Support\Facades\DB::table('lives')->orderByDesc('id')->first();
        
        if ($ultimaLive) {
            // Apaga itens que não pertencem à última live e que estão na sacolinha
            \Illuminate\Support\Facades\DB::table('sacolinhas')
                ->where('user_id', $user->id)
                ->where('live_id', '!=', $ultimaLive->id)
                ->where('status', '!=', 'pedido')
                ->delete();
        }
        
        return redirect()->route('portal.welcome')->with('success', 'Itens antigos da sua sacolinha foram removidos com sucesso.');
    }

    /**
     * Cancela (exclui) itens selecionados ou todos os itens da live na sacolinha do cliente.
     */
    public function cancelarItensLive(Request $request)
    {
        $user = auth()->user();
        $testContext = \Illuminate\Support\Facades\Cache::get('portal_welcome_test_context');

        if (!empty($testContext['user_id']) && (!$user || ($user->role ?? '') !== 'client')) {
            $user = \App\Models\User::find($testContext['user_id']);
        }

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Sessão expirada. Faça login novamente.'], 401);
        }

        $ids = array_values(array_filter(array_map('intval', (array) $request->input('sacolinha_ids', []))));
        if (empty($ids)) {
            return response()->json(['success' => false, 'message' => 'Selecione ao menos um item para cancelar.'], 422);
        }

        $sacolas = \Illuminate\Support\Facades\DB::table('sacolinhas')
            ->whereIn('id', $ids)
            ->where('user_id', $user->id)
            ->where('status', '!=', 'pedido')
            ->get();

        if ($sacolas->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Nenhum item encontrado para cancelar.'], 404);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($sacolas) {
            foreach ($sacolas as $sacola) {
                \Illuminate\Support\Facades\DB::table('sacolinhas')->where('id', $sacola->id)->delete();

                $outras = \Illuminate\Support\Facades\DB::table('sacolinhas')
                    ->where('item_id', $sacola->item_id)
                    ->where('status', '!=', 'pedido')
                    ->exists();

                if (!$outras) {
                    \Illuminate\Support\Facades\DB::table('items')
                        ->where('id', $sacola->item_id)
                        ->update([
                            'status' => 'estoque',
                            'updated_at' => now(),
                        ]);
                }
            }
        });

        $msg = $sacolas->count() === 1
            ? 'Item cancelado e removido da sua sacolinha.'
            : $sacolas->count() . ' itens cancelados e removidos da sua sacolinha.';

        session()->flash('success', $msg);

        return response()->json([
            'success' => true,
            'removed_count' => $sacolas->count(),
            'message' => $msg,
        ]);
    }

    /**
     * Exibe o resumo das avaliações do cliente.
     */
    public function avaliacoes()
    {
        $user = auth()->user();

        // Obter avaliações do cliente com a lista de itens avaliados
        $avaliacoes = \Illuminate\Support\Facades\DB::table('avaliacoes')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get()
            ->map(function($av) {
                $av->itens = \Illuminate\Support\Facades\DB::table('avaliacao_items')
                    ->where('avaliacao_id', $av->id)
                    ->get();
                $av->qtd_itens = $av->itens->count();
                return $av;
            });

        return view('portal.cliente.avaliacoes', compact('user', 'avaliacoes'));
    }

    /**
     * Exibe os detalhes de uma avaliação do cliente (sem valores individuais).
     */
    public function verAvaliacao($id)
    {
        $user = auth()->user();

        // Obter a avaliação garantindo que pertence ao usuário
        $avaliacao = \App\Models\Avaliacao::where('id', $id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        // Eager load items
        $avaliacao->load('items.categoria');

        return view('portal.cliente.ver_avaliacao', compact('user', 'avaliacao'));
    }
}