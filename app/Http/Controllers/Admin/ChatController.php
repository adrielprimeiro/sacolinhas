<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\EvolutionApiService;
use App\Services\Whatsapp\MetaWhatsappCloudService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class ChatController extends Controller
{
    protected function isChatMaster($user): bool
    {
        if (!$user || (int) $user->is_admin !== 1) {
            return false;
        }
        if (($user->role ?? '') === 'admin_master') {
            return true;
        }
        return empty($user->brecho_id) && ($user->role ?? '') !== 'brecho_admin';
    }

    public function index()
    {
        return view('admin.chat');
    }

	public function getConversations()
	{
		$authAdmin = auth()->user();
		$isMaster = $this->isChatMaster($authAdmin);

		// Subquery para pegar a última mensagem de cada cliente
		$subLastMessage = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MAX(id) as last_message_id'))
			->whereNotNull('user_id')
			->groupBy('user_id');

		// Subquery para pegar a última mensagem recebida de cada cliente
		$subLastInbound = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MAX(created_at) as last_inbound_at'))
			->where('direction', 'inbound')
			->whereNotNull('user_id')
			->groupBy('user_id');

		$query = DB::table('whatsapp_messages as wm')
			->joinSub($subLastMessage, 'last_msg', 'wm.id', '=', 'last_msg.last_message_id')
			->leftJoinSub($subLastInbound, 'sub_inbound', 'sub_inbound.user_id', '=', 'wm.user_id')
			->join('users', 'users.id', '=', 'wm.user_id')
			->leftJoin('chat_assignments as ca', 'ca.user_id', '=', 'wm.user_id')
			->leftJoin('users as admin_user', 'admin_user.id', '=', 'ca.assigned_admin_id') // Para pegar o nome do atendente
			->select(
				'wm.user_id',
				'users.name as user_name',
				'wm.body as last_message_body',
				'wm.created_at as last_message_at',
				'wm.account_sid as last_account_sid',
				'wm.media_content_type as last_media_content_type',
				DB::raw("CASE WHEN wm.media_url IS NOT NULL AND wm.media_url != '' THEN 1 ELSE 0 END as last_message_has_media"),
				'ca.assigned_admin_id',
				'admin_user.name as assigned_admin_name',
				'ca.expires_at',
				'sub_inbound.last_inbound_at'
			)
			->orderBy('wm.created_at', 'desc');

		// Se não for master, filtra pelas conversas atribuídas
		if (!$isMaster) {
			$query->where('ca.assigned_admin_id', $authAdmin->id);
		}

		$conversations = $query->get();

		// Mapa de cancelamentos/vencimentos recentes ainda com peças abertas na sacolinha (para a Samira retirar fisicamente)
		$removalAlertsByUser = [];
		if ($isMaster && \Illuminate\Support\Facades\Schema::hasTable('live_closing_followups')) {
			$pendingRemovals = DB::table('live_closing_followups as f')
				->whereIn('f.status', ['declined', 'expired'])
				->where('f.updated_at', '>=', now()->subDays(7))
				->whereExists(function ($q) {
					$q->select(DB::raw(1))
					  ->from('sacolinhas as s')
					  ->whereColumn('s.user_id', 'f.user_id')
					  ->whereColumn('s.live_id', 'f.live_id')
					  ->where('s.status', '!=', 'pedido');
				})
				->orderByDesc('f.id')
				->get(['f.user_id', 'f.live_id', 'f.status']);

			foreach ($pendingRemovals as $pr) {
				if (!isset($removalAlertsByUser[$pr->user_id])) {
					$removalAlertsByUser[$pr->user_id] = [
						'status'  => $pr->status,
						'live_id' => (int) $pr->live_id,
					];
				}
			}
		}

		// Adiciona contagem de não lidas e calcula window_expires_at
		$conversations->each(function ($conv) use ($isMaster, $removalAlertsByUser) {
			$conv->unread_count = DB::table('whatsapp_messages')
				->where('user_id', $conv->user_id)
				->where('direction', 'inbound')
				->where('status', '!=', 'read')
				->count();

			// A janela oficial do WhatsApp de 24h é baseada estritamente na última mensagem recebida
			if ($conv->last_inbound_at) {
				$expires = Carbon::parse($conv->last_inbound_at)->addHours(24);
				$conv->window_expires_at = $expires->toDateTimeString();
				$conv->window_expires_timestamp = $expires->timestamp * 1000;
			} else {
				$conv->window_expires_at = null;
				$conv->window_expires_timestamp = null;
			}
			
			// Canal da última mensagem ('meta_cloud' vs 'twilio')
			$conv->last_channel = ($conv->last_account_sid === 'meta_cloud') ? 'meta_cloud' : 'twilio';

			// Formata a prévia da última mensagem para ficar limpa como no WhatsApp
			if ($conv->last_message_body) {
				$preview = (string) $conv->last_message_body;
				if (str_starts_with($preview, 'TEMPLATE ')) {
					$preview = '📋 Template automático enviado';
				} else {
					$preview = preg_replace('/^\[TESTE[^\]]*\]\s*/u', '', $preview);
					$preview = preg_replace('/^Template\s+[a-z0-9_]+:\s*/i', '', $preview);
					$preview = preg_replace('/\n\[Bot(?:ões|ão):[^\]]+\]$/u', '', $preview);
					$preview = preg_replace('/\*([^*\n]+)\*/u', '$1', $preview);
					$preview = preg_replace('/`([^`\n]+)`/u', '$1', $preview);
					$preview = preg_replace('/~([^~\n]+)~/u', '$1', $preview);
					$preview = trim(preg_replace('/\s+/', ' ', $preview));
				}
				$conv->last_message_body = $preview;
			}

			// Estado da IA nesta conversa (apenas Matriz)
			if ($isMaster) {
				$aiState = \App\Services\Ai\ChatAssistantService::getUserState((int) $conv->user_id);
				$conv->ai_paused = $aiState['paused'];
				$conv->ai_escalation_reason = $aiState['reason'];
				$conv->ai_in_human_cooldown = $aiState['in_human_cooldown'];
				$conv->pending_physical_removal = $removalAlertsByUser[$conv->user_id] ?? null;
			}
		});

		return response()->json($conversations);
	}
	
	
	
	
	
	public function getMessages($userId)
	{
		$authAdmin = auth()->user();
		$isMaster = $this->isChatMaster($authAdmin);
		$userId = (int) $userId;

		if (!$isMaster) {
			$assignment = DB::table('chat_assignments')->where('user_id', $userId)->first();

			if (!$assignment || $assignment->assigned_admin_id != $authAdmin->id) {
				return response()->json(['error' => 'Você não tem permissão para acessar esta conversa.'], 403);
			}
		}

		$limit = (int) request()->query('limit', 50);
		$clientUser = User::find($userId, ['id', 'name']);
		$clientFirstName = trim(explode(' ', trim((string) ($clientUser?->name ?? '')))[0] ?? '') ?: 'amiga';

		$messages = DB::table('whatsapp_messages')
			->leftJoin('users', 'whatsapp_messages.admin_id', '=', 'users.id')
			->where('whatsapp_messages.user_id', $userId)
			->orderBy('whatsapp_messages.created_at', 'desc')
			->take($limit)
			->select('whatsapp_messages.*', 'users.name as admin_name')
			->get()
			->reverse()
			->values()
			->map(function ($m) use ($clientFirstName) {
				$m->has_media = !empty($m->media_url);
				$m->download_url = $m->has_media ? route('admin.chat.download', ['id' => $m->id]) : null;
				if (($m->message_type ?? '') === 'ai_chat' && empty($m->admin_name)) {
					$m->admin_name = 'Mani da Mania';
				}

				$m->wa_ui = $this->resolveWhatsappUiForMessage($m, $clientFirstName);

				return $m;
			});

		return response()->json($messages);
	}

	/**
	 * Constrói os metadados de visualização estilo WhatsApp (header, footer, botões, template, PDF)
	 * tanto para mensagens novas (salvas em raw_payload.wa_ui) quanto retrocompatíveis já no banco.
	 */
	protected function resolveWhatsappUiForMessage(object $m, string $clientFirstName): ?array
	{
		$body = (string) ($m->body ?? '');
		$raw = null;
		if (!empty($m->raw_payload) && is_string($m->raw_payload)) {
			$decoded = json_decode($m->raw_payload, true);
			if (is_array($decoded)) {
				$raw = $decoded;
			}
		}

		// 1) Se já temos wa_ui salvo no momento do envio, usa diretamente
		if (is_array($raw) && !empty($raw['wa_ui']) && is_array($raw['wa_ui'])) {
			$ui = $raw['wa_ui'];
			if (($ui['kind'] ?? '') === 'document' && empty($ui['filename']) && !empty($m->media_url)) {
				$ui['filename'] = basename((string) parse_url((string) $m->media_url, PHP_URL_PATH)) ?: 'documento.pdf';
			}
			return $ui;
		}

		// 2) Mensagem recebida por clique em botão nativo
		if (($m->direction ?? '') === 'inbound' && ($m->message_type ?? '') === 'button') {
			return [
				'kind' => 'button_reply',
				'button_text' => $m->button_text ?: $body,
			];
		}

		// 3) Templates Twilio legados ("TEMPLATE HX... VARS {...}")
		if (str_starts_with($body, 'TEMPLATE ')) {
			if (preg_match('/^TEMPLATE\s+([A-Za-z0-9]+)\s+VARS\s+(.*)$/s', $body, $matches)) {
				$sid = $matches[1];
				$vars = json_decode($matches[2], true) ?? [];

				$templates = [
					'HXa53e481bb778394ef9db617d050bc19e' => "Oi {{1}}, você adicionou {{2}} peças na sacola que totalizam R$ {{3}}",
					'HX683ab296fb0256860ac186db30c9462c' => "Oi {{1}}, você adicionou {{2}} peças na sacola que totalizam R$ {{3}}. Acesse seu portal: {{4}}",
					'HX1adbad63d8d7d779e092cfffdbb10d18' => "Oi {{1}}, sua sacola com {{2}} itens está aguardando avaliação. Acesse: {{3}}",
					'HX378937c73b703db60f41b0acfbd497e3' => "Oi {{1}}, você adicionou {{2}} peças na sacola que totalizam R$ {{3}}",
				];

				$text = $templates[$sid] ?? "Mensagem de template enviada";
				if (!isset($templates[$sid])) {
					foreach ($vars as $k => $v) {
						$text .= "\n• Variável {{$k}}: {$v}";
					}
				} else {
					foreach ($vars as $k => $v) {
						$text = str_replace("{{" . $k . "}}", (string) $v, $text);
					}
				}

				$m->body = $text;
				return [
					'kind' => 'template',
					'template_name' => $sid,
					'header' => null,
					'footer' => 'Template automático',
					'buttons' => [],
				];
			}
		}

		// Extrai eventual prefixo de teste legado ("[TESTE ...]") sem perder a informação
		$testLabel = null;
		if (preg_match('/^\[(TESTE[^\]]*)\]\s*/u', $body, $testMatch)) {
			$testLabel = trim($testMatch[1]);
			$body = substr($body, strlen($testMatch[0]));
			$m->body = $body;
		}

		// 4) Template inicial Meta legado ("Template fechamento_live_resumo: Oi ...")
		if (preg_match('/^Template\s+([a-z0-9_]+):\s*(.*)$/is', $body, $tplMatch)) {
			$tplName = $tplMatch[1];
			$tplRest = trim($tplMatch[2]);

			if ($tplName === 'fechamento_live_resumo') {
				if (preg_match('/^Oi\s+(.+?)!\s*Seu resumo da Live #(\d+)\s*\((\d+)\s*peça\(s\)\s*[—-]\s*R\$\s*([0-9.,]+)\)\s*(?:já\s*)?está pronto\.?/iu', $tplRest, $p)) {
					$m->body = "Oi {$p[1]}! Seu resumo da Live #{$p[2]} ({$p[3]} peça(s) — R$ {$p[4]}) já está pronto.\n\n"
						. "Toque no botão abaixo para receber seu PDF e escolher como deseja prosseguir.";
				} else {
					$m->body = $tplRest;
				}
				return [
					'kind'          => 'template',
					'template_name' => $tplName,
					'is_test'       => $testLabel !== null,
					'test_label'    => $testLabel,
					'header'        => null,
					'footer'        => null,
					'buttons'       => [
						['type' => 'reply', 'title' => 'Ver meu resumo'],
					],
				];
			}

			$m->body = $tplRest;
			return [
				'kind'          => 'template',
				'template_name' => $tplName,
				'is_test'       => $testLabel !== null,
				'test_label'    => $testLabel,
				'header'        => null,
				'footer'        => null,
				'buttons'       => [],
			];
		}

		// 5) Documentos PDF (cartão de arquivo estilo WhatsApp)
		$isPdf = (($m->media_content_type ?? '') === 'application/pdf')
			|| (!empty($m->media_url) && preg_match('/\.pdf($|\?)/i', (string) $m->media_url));
		if ($isPdf && !empty($m->media_url)) {
			$pathName = basename((string) parse_url((string) $m->media_url, PHP_URL_PATH));
			$filename = ($pathName && str_ends_with(strtolower($pathName), '.pdf'))
				? $pathName
				: ('Fechamento_Live_' . ($m->live_id ?: 'resumo') . '.pdf');

			return [
				'kind'       => 'document',
				'filename'   => $filename,
				'is_test'    => $testLabel !== null,
				'test_label' => $testLabel,
			];
		}

		// 6) Mensagens legadas da Etapa 3 com marcador "[Botões: A | B]" ou "[Botão: Título → URL]"
		if (preg_match('/\n\[Botões:\s*([^\]]+)\]\s*$/u', $body, $btnMatch)) {
			$m->body = trim(substr($body, 0, -strlen($btnMatch[0])));
			$titles = array_values(array_filter(array_map('trim', explode('|', $btnMatch[1]))));
			$buttons = array_map(fn($t) => ['type' => 'reply', 'title' => $t], $titles);
			return [
				'kind'       => 'interactive_buttons',
				'is_test'    => $testLabel !== null,
				'test_label' => $testLabel,
				'header'     => null,
				'footer'     => null,
				'buttons'    => $buttons,
			];
		}

		if (preg_match('/\n\[Botão:\s*([^→\]]+)\s*→\s*([^\]]+)\]\s*$/u', $body, $ctaMatch)) {
			$m->body = trim(substr($body, 0, -strlen($ctaMatch[0])));
			return [
				'kind'       => 'cta_url',
				'is_test'    => $testLabel !== null,
				'test_label' => $testLabel,
				'header'     => null,
				'footer'     => null,
				'buttons'    => [
					['type' => 'url', 'title' => trim($ctaMatch[1]), 'url' => trim($ctaMatch[2])],
				],
			];
		}

		// 7) Mensagens legadas da Etapa 2 (5 perfis) enviadas antes de salvarmos wa_ui no raw_payload
		if (($m->account_sid ?? '') === 'meta_cloud' && ($m->direction ?? '') === 'outbound' && in_array($m->message_type ?? '', ['second', 'test'], true)) {
			$nome = $clientFirstName;
			if ($testLabel && preg_match('/•\s*(.+)$/u', $testLabel, $nm)) {
				$nome = trim($nm[1]);
			}
			$liveLabel = $m->live_id ? "Live #{$m->live_id}" : 'Live';

			if (str_contains($body, 'Como membro do *Clube Mania*')) {
				return [
					'kind'       => 'interactive_buttons',
					'is_test'    => $testLabel !== null,
					'test_label' => $testLabel,
					'header'     => "👑 Clube Mania — Resumo da {$liveLabel}",
					'footer'     => 'Benefício exclusivo Clube Mania',
					'buttons'    => [
						['type' => 'reply', 'title' => 'Adicionar na Sacola'],
						['type' => 'reply', 'title' => 'Pedir Envio Agora'],
						['type' => 'reply', 'title' => 'Ajustar Pedido'],
					],
				];
			}

			if (str_contains($body, 'Como é sua *primeira compra*')) {
				return [
					'kind'       => 'interactive_buttons',
					'is_test'    => $testLabel !== null,
					'test_label' => $testLabel,
					'header'     => "🎉 Bem-vinda à Minha Mania, {$nome}!",
					'footer'     => 'Sem retorno em 24h as peças voltam ao estoque',
					'buttons'    => [
						['type' => 'reply', 'title' => 'Guardar Sacolinha'],
						['type' => 'reply', 'title' => 'Envio imediato'],
						['type' => 'reply', 'title' => 'Falar com Equipe'],
					],
				];
			}

			if (str_contains($body, 'Agora é hora de escolher:')) {
				return [
					'kind'       => 'interactive_buttons',
					'is_test'    => $testLabel !== null,
					'test_label' => $testLabel,
					'header'     => "✨ Que bom te ver de novo, {$nome}!",
					'footer'     => 'Toque na sua opção abaixo',
					'buttons'    => [
						['type' => 'reply', 'title' => 'Abrir Sacolinha'],
						['type' => 'reply', 'title' => 'Cotar Frete/Envio'],
						['type' => 'reply', 'title' => 'Ajustar Pedido'],
					],
				];
			}

			if (str_contains($body, '*Sua sacolinha atualizada:*')) {
				return [
					'kind'       => 'interactive_buttons',
					'is_test'    => $testLabel !== null,
					'test_label' => $testLabel,
					'header'     => "🛍️ Resumo da sua Sacolinha, {$nome}",
					'footer'     => 'Você pode juntar peças por até 30 dias',
					'buttons'    => [
						['type' => 'reply', 'title' => 'Manter Sacolinha'],
						['type' => 'reply', 'title' => 'Fechar e Enviar'],
						['type' => 'reply', 'title' => 'Ajustar Pedido'],
					],
				];
			}

			if (str_contains($body, 'Notamos um valor em aberto:') || str_contains($body, 'passou do prazo de 30 dias')) {
				return [
					'kind'       => 'interactive_buttons',
					'is_test'    => $testLabel !== null,
					'test_label' => $testLabel,
					'header'     => "⚠️ Atenção na sua Sacolinha, {$nome}",
					'footer'     => 'Regularize em até 24h para garantir suas peças',
					'buttons'    => [
						['type' => 'reply', 'title' => 'Regularizar'],
						['type' => 'reply', 'title' => 'Quitar e Enviar'],
						['type' => 'reply', 'title' => 'Falar com Equipe'],
					],
				];
			}
		}

		if ($testLabel !== null) {
			return [
				'kind'       => 'text',
				'is_test'    => true,
				'test_label' => $testLabel,
			];
		}

		return null;
	}

	public function getAdmins()
	{
		$auth = auth()->user();

		if (!$auth || ((int)$auth->is_admin !== 1 && !in_array($auth->role, ['admin', 'admin_master', 'brecho_admin']))) {
			return response()->json(['error' => 'Não autorizado'], 403);
		}

		// Lista atendentes (role = admin), masters e operadores de brechós parceiros
		$admins = User::where(function ($q) {
				$q->where('is_admin', 1)
				  ->orWhere('role', 'brecho_admin')
				  ->orWhereNotNull('brecho_id');
			})
			->whereIn('role', ['admin', 'admin_master', 'brecho_admin'])
			->orderBy('name')
			->with('brecho:id,nome')
			->get(['id', 'name', 'role', 'brecho_id'])
			->map(function ($u) {
				$label = $u->name;
				if ($u->brecho && $u->brecho_id > 1) {
					$label .= ' (' . $u->brecho->nome . ')';
				}
				return [
					'id' => $u->id,
					'name' => $label,
					'role' => $u->role,
				];
			});

		return response()->json($admins);
	}

	public function assignConversation(Request $request)
	{
		$authAdmin = auth()->user();
		if (!$this->isChatMaster($authAdmin)) {
			return response()->json(['success' => false, 'error' => 'Apenas o administrador master pode atribuir conversas.'], 403);
		}

		$validated = $request->validate([
			'user_id' => 'required|integer|exists:users,id',
			'assigned_admin_id' => 'nullable|integer|exists:users,id',
		]);

		$userId = $validated['user_id'];
		$assignedAdminId = $validated['assigned_admin_id'];

		// Calcula a expiração da janela de 24h
		$lastInboundAt = DB::table('whatsapp_messages')
			->where('user_id', $userId)
			->where('direction', 'inbound')
			->max('created_at');

		$expiresAt = $lastInboundAt ? Carbon::parse($lastInboundAt)->addHours(24) : null;

		DB::table('chat_assignments')->updateOrInsert(
			['user_id' => $userId],
			[
				'assigned_admin_id' => $assignedAdminId,
				'assigned_by_admin_id' => $authAdmin->id,
				'assigned_at' => now(),
				'expires_at' => $expiresAt,
				'created_at' => now(),
				'updated_at' => now(),
			]
		);

		return response()->json(['success' => true, 'message' => 'Conversa atribuída com sucesso.']);
	}

	public function getTwilioBalance()
	{
		$accountSid = config('services.twilio.account_sid');
		$authToken  = config('services.twilio.auth_token');

		if (!$accountSid || !$authToken) {
			return response()->json(['success' => false, 'error' => 'Credenciais não configuradas.']);
		}

		try {
			$resp = \Illuminate\Support\Facades\Http::withBasicAuth($accountSid, $authToken)
				->get("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Balance.json");

			if ($resp->successful()) {
				$data = $resp->json();
				return response()->json([
					'success' => true, 
					'balance' => $data['balance'] ?? 0, 
					'currency' => $data['currency'] ?? 'USD'
				]);
			}

			return response()->json(['success' => false, 'error' => 'Erro na API Twilio.']);
		} catch (\Exception $e) {
			return response()->json(['success' => false, 'error' => $e->getMessage()]);
		}
	}



	/**
	 * Lista os pedidos recentes da cliente para seleção no menu de anexos do Chat (exclusivo Matriz).
	 */
	public function getClientOrders($userId)
	{
		$authAdmin = auth()->user();
		if ($authAdmin && method_exists($authAdmin, 'isBrechoParceiro') && $authAdmin->isBrechoParceiro()) {
			return response()->json(['success' => false, 'error' => 'Recurso exclusivo da Matriz.'], 403);
		}

		$orders = \App\Models\Pedido::where('user_id', (int) $userId)
			->where('status_pedido', '!=', 'cancelado')
			->where(function ($q) {
				$q->where('brecho_id', 1)->orWhereNull('brecho_id');
			})
			->orderByDesc('id')
			->limit(10)
			->get(['id', 'numero_pedido', 'data_pedido', 'created_at', 'valor_total', 'status_pedido', 'status_pagamento', 'codigo_rastreamento']);

		return response()->json([
			'success' => true,
			'orders' => $orders->map(function ($p) {
				$dt = $p->data_pedido ?: $p->created_at;
				return [
					'id' => $p->id,
					'numero_pedido' => $p->numero_pedido ?: ('#' . $p->id),
					'data' => $dt ? \Carbon\Carbon::parse($dt)->format('d/m/Y') : '',
					'valor_total' => number_format((float) ($p->valor_total ?? 0), 2, ',', '.'),
					'status_pedido' => (string) ($p->status_pedido ?? ''),
					'status_pagamento' => (string) ($p->status_pagamento ?? ''),
					'codigo_rastreamento' => (string) ($p->codigo_rastreamento ?? ''),
				];
			})->values(),
		]);
	}

	/**
	 * Prepara os dados de preview (nome do PDF + mensagem padrão) para anexar na barra do chat
	 * SEM enviar ainda — o operador revisa e só dispara ao clicar em Enviar (exclusivo Matriz).
	 */
	public function preparePdfAttachment(Request $request, $userId)
	{
		$authAdmin = auth()->user();
		if ($authAdmin && method_exists($authAdmin, 'isBrechoParceiro') && $authAdmin->isBrechoParceiro()) {
			return response()->json(['success' => false, 'error' => 'Recurso exclusivo da Matriz.'], 403);
		}

		$type = (string) $request->query('type', '');
		if (!in_array($type, ['sacolinha', 'pedido'], true)) {
			return response()->json(['success' => false, 'error' => 'Tipo de anexo inválido.'], 422);
		}

		$user = User::find((int) $userId);
		if (!$user) {
			return response()->json(['success' => false, 'error' => 'Cliente não encontrada.'], 404);
		}

		$primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';

		if ($type === 'sacolinha') {
			$itens = DB::table('sacolinhas as s')
				->where('s.user_id', $user->id)
				->where('s.status', '!=', 'pedido')
				->where(function ($q) {
					$q->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
				})
				->get(['s.quantity', 's.price', 's.add_at']);

			if ($itens->isEmpty()) {
				return response()->json(['success' => false, 'error' => 'Esta cliente não possui itens abertos na sacolinha.'], 422);
			}

			$total = (float) $itens->sum(fn ($it) => (float) $it->price * max(1, (int) ($it->quantity ?? 1)));
			$qtdPecas = (int) $itens->sum(fn ($it) => max(1, (int) ($it->quantity ?? 1)));
			$aberturaRaw = $itens->min('add_at');
			$aberturaCarbon = $aberturaRaw ? \Carbon\Carbon::parse($aberturaRaw) : now();
			$aberturaFmt = $aberturaCarbon->format('d/m/Y');
			$vencimentoFmt = $aberturaCarbon->copy()->addDays(30)->format('d/m/Y');
			$totalFmt = number_format($total, 2, ',', '.');

			$ultimaCc = \App\Models\ContaCorrente::where('user_id', $user->id)
				->orderByDesc('data_movimentacao')
				->orderByDesc('id')
				->first();
			$valorPago = (float) ($ultimaCc?->saldo_atual ?? 0);

			$body = "🛍️ Oi *{$primeiroNome}*! Segue em anexo o PDF atualizado da sua sacolinha:\n"
				. "• Total: *{$qtdPecas} peça(s)* — *R$ {$totalFmt}*\n"
				. "• Aberta em: *{$aberturaFmt}* (prazo até *{$vencimentoFmt}*)";

			if ($valorPago > 0.009) {
				$body .= "\n• Saldo em carteira: *R$ " . number_format($valorPago, 2, ',', '.') . "*";
			}
			$body .= "\n\nQualquer dúvida, é só chamar por aqui! 💖";

			$slugNome = \Illuminate\Support\Str::slug($primeiroNome, '_') ?: 'cliente';

			return response()->json([
				'success' => true,
				'attachment_type' => 'sacolinha',
				'pedido_id' => null,
				'filename' => "Sacolinha_{$slugNome}.pdf",
				'default_body' => $body,
			]);
		}

		$pedidoQuery = \App\Models\Pedido::where('user_id', $user->id)
			->where(function ($q) {
				$q->where('brecho_id', 1)->orWhereNull('brecho_id');
			});

		$pedidoId = $request->query('pedido_id');
		$pedido = $pedidoId
			? (clone $pedidoQuery)->where('id', (int) $pedidoId)->first()
			: (clone $pedidoQuery)->where('status_pedido', '!=', 'cancelado')->orderByDesc('id')->first();

		if (!$pedido) {
			return response()->json(['success' => false, 'error' => 'Esta cliente não possui pedidos registrados.'], 422);
		}

		$numPed = $pedido->numero_pedido ?: ('PED-' . $pedido->id);
		$totalFmt = number_format((float) ($pedido->valor_total ?? 0), 2, ',', '.');
		$body = "📦 Oi *{$primeiroNome}*! Segue em anexo o PDF do seu pedido *{$numPed}*:\n"
			. "• Valor total: *R$ {$totalFmt}*";
		if (!empty($pedido->codigo_rastreamento)) {
			$body .= "\n• Rastreio: *{$pedido->codigo_rastreamento}*";
		}
		$body .= "\n\nQualquer dúvida, estamos por aqui! 💖";

		return response()->json([
			'success' => true,
			'attachment_type' => 'pedido',
			'pedido_id' => $pedido->id,
			'filename' => "Pedido_{$numPed}.pdf",
			'default_body' => $body,
		]);
	}

	public function sendMessage(Request $request)
	{
		$request->validate([
			'user_id' => 'required|integer|exists:users,id',
			'body' => 'nullable|string|max:1600',
			'file' => 'nullable|file|max:20480',
			'attachment_type' => 'nullable|in:sacolinha,pedido',
			'pedido_id' => 'nullable|integer|exists:pedidos,id',
		]);

		$userId = (int) $request->input('user_id');
		$body = trim((string) $request->input('body', ''));
		$attachmentType = $request->input('attachment_type');

		if ($body === '' && !$request->hasFile('file') && !$attachmentType) {
			return response()->json([
				'success' => false,
				'error' => 'Envie uma mensagem ou um anexo.',
			], 422);
		}

		$authAdmin = auth()->user();
		$isMaster = $this->isChatMaster($authAdmin);

		if (!$isMaster) {
			$assignment = DB::table('chat_assignments')->where('user_id', $userId)->first();
			if (!$assignment || $assignment->assigned_admin_id != $authAdmin->id) {
				return response()->json([
					'success' => false,
					'error' => 'Você não tem permissão para responder nesta conversa.',
				], 403);
			}
		}



		$user = User::find($userId);
		if (!$user || !$user->whatsapp) {
			return response()->json(['success' => false, 'error' => 'Usuário ou WhatsApp não encontrado.'], 404);
		}

		$to = $this->normalizeToWhatsapp((string) $user->whatsapp);
		if (!$to) {
			return response()->json(['success' => false, 'error' => 'Usuário ou WhatsApp inválido.'], 404);
		}

		// Upload local do arquivo (se existir) - MESMO LUGAR DO PDF
		$publicMediaUrl = null;
		$mediaContentType = null;
		$uploadedAbsPath = null;
		$uploadedOriginalName = null;

		if ($request->hasFile('file')) {
			$file = $request->file('file');

			if (!$file || !$file->isValid()) {
				return response()->json(['success' => false, 'error' => 'Arquivo inválido.'], 422);
			}

			$mediaContentType = $file->getMimeType();
			$uploadedOriginalName = $file->getClientOriginalName();

			// Salva no MESMO disco do PDF (public) e pasta similar
			$filename = 'chat_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
			$relativePath = "pedidos/chat_uploads/{$filename}";
			Storage::disk('public')->put($relativePath, file_get_contents($file->getRealPath()));
			$uploadedAbsPath = storage_path('app/public/' . $relativePath);

			// URL pública IGUAL ao padrão do PDF
			$publicMediaUrl = asset("storage/{$relativePath}");

		} elseif ($attachmentType === 'sacolinha' || $attachmentType === 'pedido') {
			$isPartnerCheck = $authAdmin && method_exists($authAdmin, 'isBrechoParceiro') && $authAdmin->isBrechoParceiro();
			if ($isPartnerCheck) {
				return response()->json(['success' => false, 'error' => 'Recurso exclusivo da Matriz.'], 403);
			}

			$primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';

			if ($attachmentType === 'sacolinha') {
				$itens = DB::table('sacolinhas as s')
					->join('items as i', 'i.id', '=', 's.item_id')
					->where('s.user_id', $user->id)
					->where('s.status', '!=', 'pedido')
					->where(function ($q) {
						$q->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
					})
					->orderBy('s.add_at', 'asc')
					->select([
						's.id as sacolinha_id', 's.item_id', 's.live_id', 's.quantity', 's.price',
						's.preco_manual', 's.add_at', 's.status as sacolinha_status',
						'i.codigo', 'i.nome_do_produto', 'i.tamanho', 'i.marca',
					])
					->get();

				if ($itens->isEmpty()) {
					return response()->json(['success' => false, 'error' => 'Esta cliente não possui itens abertos na sacolinha.'], 422);
				}

				$total = (float) $itens->sum(fn ($it) => (float) $it->price * (int) ($it->quantity ?? 1));
				$ultimaCc = \App\Models\ContaCorrente::where('user_id', $user->id)
					->orderByDesc('data_movimentacao')
					->orderByDesc('id')
					->first();
				$valorPago = (float) ($ultimaCc?->saldo_atual ?? 0);
				$isParceiro = false;
				$brechoAtual = DB::table('brechos')->where('id', 1)->first();

				$pdfOutput = \Barryvdh\DomPDF\Facade\Pdf::loadView(
					'admin.sacolinhas.pdf',
					compact('user', 'itens', 'total', 'valorPago', 'isParceiro', 'brechoAtual')
				)->output();

				$slugNome = \Illuminate\Support\Str::slug($primeiroNome, '_') ?: 'cliente';
				$filename = 'sacolinha_' . $user->id . '_' . time() . '_' . uniqid() . '.pdf';
				$relativePath = "pedidos/chat_uploads/{$filename}";
				Storage::disk('public')->put($relativePath, $pdfOutput);

				$uploadedAbsPath = storage_path('app/public/' . $relativePath);
				$publicMediaUrl = asset("storage/{$relativePath}");
				$mediaContentType = 'application/pdf';
				$uploadedOriginalName = "Sacolinha_{$slugNome}.pdf";

				if ($body === '') {
					$qtdPecas = (int) $itens->sum(fn ($it) => max(1, (int) ($it->quantity ?? 1)));
					$aberturaRaw = $itens->min('add_at');
					$aberturaCarbon = $aberturaRaw ? \Carbon\Carbon::parse($aberturaRaw) : now();
					$aberturaFmt = $aberturaCarbon->format('d/m/Y');
					$vencimentoFmt = $aberturaCarbon->copy()->addDays(30)->format('d/m/Y');
					$totalFmt = number_format($total, 2, ',', '.');

					$body = "🛍️ Oi *{$primeiroNome}*! Segue em anexo o PDF atualizado da sua sacolinha:\n"
						. "• Total: *{$qtdPecas} peça(s)* — *R$ {$totalFmt}*\n"
						. "• Aberta em: *{$aberturaFmt}* (prazo até *{$vencimentoFmt}*)";

					if ($valorPago > 0.009) {
						$body .= "\n• Saldo em carteira: *R$ " . number_format($valorPago, 2, ',', '.') . "*";
					}
					$body .= "\n\nQualquer dúvida, é só chamar por aqui! 💖";
				}
			} else {
				$pedidoQuery = \App\Models\Pedido::where('user_id', $user->id)
					->where(function ($q) {
						$q->where('brecho_id', 1)->orWhereNull('brecho_id');
					});

				if ($request->filled('pedido_id')) {
					$pedido = (clone $pedidoQuery)->where('id', (int) $request->input('pedido_id'))->first();
				} else {
					$pedido = (clone $pedidoQuery)->where('status_pedido', '!=', 'cancelado')->orderByDesc('id')->first();
				}

				if (!$pedido) {
					return response()->json(['success' => false, 'error' => 'Esta cliente não possui pedidos registrados.'], 422);
				}

				$pdfOutput = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.pedidos.pdf', compact('pedido'))->output();

				$numPed = $pedido->numero_pedido ?: ('PED-' . $pedido->id);
				$filename = 'pedido_' . $pedido->id . '_' . time() . '_' . uniqid() . '.pdf';
				$relativePath = "pedidos/chat_uploads/{$filename}";
				Storage::disk('public')->put($relativePath, $pdfOutput);

				$uploadedAbsPath = storage_path('app/public/' . $relativePath);
				$publicMediaUrl = asset("storage/{$relativePath}");
				$mediaContentType = 'application/pdf';
				$uploadedOriginalName = "Pedido_{$numPed}.pdf";

				if ($body === '') {
					$totalFmt = number_format((float) ($pedido->valor_total ?? 0), 2, ',', '.');
					$body = "📦 Oi *{$primeiroNome}*! Segue em anexo o PDF do seu pedido *{$numPed}*:\n"
						. "• Valor total: *R$ {$totalFmt}*";
					if (!empty($pedido->codigo_rastreamento)) {
						$body .= "\n• Rastreio: *{$pedido->codigo_rastreamento}*";
					}
					$body .= "\n\nQualquer dúvida, estamos por aqui! 💖";
				}
			}
		}

		// Roteamento automático para Meta Cloud API Direta (exclusivo Matriz) quando a conversa for 'meta_cloud'
		$isPartnerBrecho = $authAdmin && method_exists($authAdmin, 'isBrechoParceiro') && $authAdmin->isBrechoParceiro();
		$requestedChannel = (string) $request->input('channel', '');
		$latestChannelMsg = DB::table('whatsapp_messages')
			->where('user_id', $userId)
			->whereNotNull('account_sid')
			->orderByDesc('id')
			->first(['account_sid', 'wa_id']);

		$useMetaCloud = !$isPartnerBrecho
			&& ($requestedChannel === 'meta_cloud' || ($requestedChannel !== 'twilio' && ($latestChannelMsg?->account_sid === 'meta_cloud')));

		if ($useMetaCloud) {
			$cloud = app(MetaWhatsappCloudService::class);
			if (!$cloud->isConfigured()) {
				return response()->json([
					'success' => false,
					'error' => 'Meta WhatsApp Cloud API não está configurada no servidor.',
				], 500);
			}

			$metaWaId = DB::table('whatsapp_messages')
				->where('user_id', $userId)
				->where('account_sid', 'meta_cloud')
				->whereNotNull('wa_id')
				->where('wa_id', '!=', '')
				->orderByDesc('id')
				->value('wa_id');

			$toDigits = $metaWaId
				? preg_replace('/\D+/', '', (string) $metaWaId)
				: MetaWhatsappCloudService::normalizeBrazilPhone((string) $user->whatsapp);

			if ($uploadedAbsPath && is_file($uploadedAbsPath)) {
				$mime = (string) ($mediaContentType ?: 'application/octet-stream');
				if (str_starts_with($mime, 'image/')) {
					$metaRes = $cloud->sendImageFromFile($toDigits, $uploadedAbsPath, $body, $publicMediaUrl, $mime);
				} else {
					$docName = $uploadedOriginalName ?: basename($uploadedAbsPath);
					$metaRes = $cloud->sendDocumentFromFile($toDigits, $uploadedAbsPath, $docName, $body, $publicMediaUrl, $mime);
				}
			} else {
				$metaRes = $cloud->sendText($toDigits, $body, false);
			}

			if (empty($metaRes['success'])) {
				$errCode = (int) ($metaRes['error_code'] ?? 0);
				if ($errCode === 131047) {
					return response()->json([
						'success' => false,
						'error_type' => 'outside_allowed_window',
						'error' => 'Não é possível enviar mensagem livre fora da janela de 24h na Meta. Envie um Template aprovado ou aguarde a cliente responder.',
						'meta_code' => $errCode,
					], 422);
				}

				return response()->json([
					'success' => false,
					'error_type' => 'meta_cloud_error',
					'error' => $metaRes['error'] ?? 'Falha ao enviar mensagem pela Meta Cloud API.',
					'meta_code' => $errCode ?: null,
				], 422);
			}

			DB::table('whatsapp_messages')->insert([
				'user_id' => $userId,
				'admin_id' => auth()->id(),
				'direction' => 'outbound',
				'status' => 'sent',
				'message_sid' => $metaRes['message_id'] ?? null,
				'account_sid' => 'meta_cloud',
				'from' => 'meta:' . $cloud->getPhoneNumberId(),
				'to' => 'whatsapp:+' . $toDigits,
				'wa_id' => $toDigits,
				'body' => $body !== '' ? $body : ($uploadedOriginalName ?: '[Mídia]'),
				'message_type' => 'chat',
				'media_url' => $publicMediaUrl,
				'media_content_type' => $mediaContentType,
				'num_media' => $publicMediaUrl ? 1 : 0,
				'raw_payload' => json_encode($metaRes['raw'] ?? $metaRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				'status_updated_at' => now(),
				'created_at' => now(),
				'updated_at' => now(),
			]);

			\App\Services\Ai\ChatAssistantService::markHumanReplied($userId);
			app(\App\Services\Whatsapp\LiveClosingFollowupService::class)->markPaused(
				$userId,
				null,
				'human_support',
				'Atendente humana respondeu no chat'
			);

			return response()->json([
				'success' => true,
				'channel' => 'meta_cloud',
				'message' => 'Mensagem enviada via Meta Oficial.',
			]);
		}

		// Registra resposta humana para pausar piloto automático da IA durante o cooldown
		\App\Services\Ai\ChatAssistantService::markHumanReplied($userId);

		$accountSid = (string) config('services.twilio.account_sid');
		$authToken  = (string) config('services.twilio.auth_token');
		$from       = trim((string) config('services.twilio.whatsapp_from'));

		$payload = [
			'From' => $from,
			'To'   => $to,
			'Body' => $body,
			'StatusCallback' => url('/twilio-status'),
		];

		if ($publicMediaUrl) {
			$payload['MediaUrl'] = $publicMediaUrl;
		}
		
		if ($accountSid === '' || $authToken === '' || $from === '') {
			Log::error('TWILIO_CONFIG_MISSING', [
				'account_sid_present' => $accountSid !== '',
				'auth_token_present'  => $authToken !== '',
				'from_present'        => $from !== '',
			]);

			return response()->json([
				'success' => false,
				'error' => 'Configuração do Twilio ausente no servidor.',
			], 500);
		}

		if (!str_starts_with($from, 'whatsapp:')) {
			$from = 'whatsapp:' . $from;
		}		

		$resp = Http::withBasicAuth($accountSid, $authToken)
			->asForm()
			->withoutVerifying()
			->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", $payload);

		$respJson = $resp->json();
		$sid = $respJson['sid'] ?? null;

		Log::info('TWILIO SEND RAW', [
			'http_status' => $resp->status(),
			'successful' => $resp->successful(),
			'sid' => $sid,
			'json' => $respJson,
			'body' => $resp->body(),
			'media_url' => $publicMediaUrl,
		]);

		if (!$sid) {
			$twilioCode = $respJson['error_code'] ?? $respJson['code'] ?? null;
			$twilioMessage = $respJson['message'] ?? 'Falha ao enviar mensagem no Twilio.';

			if ((int)$twilioCode === 63016) {
				return response()->json([
					'success' => false,
					'error_type' => 'outside_allowed_window',
					'error' => 'Não é possível enviar mensagem livre fora da janela de 24h. Envie um Template aprovado ou aguarde o cliente mandar uma mensagem para reabrir a janela.',
					'twilio_code' => (int)$twilioCode,
				], 422);
			}

			return response()->json([
				'success' => false,
				'error_type' => 'twilio_error',
				'error' => $twilioMessage,
				'twilio_code' => $twilioCode ? (int)$twilioCode : null,
				'debug_twilio' => $respJson,
			], 422);
		}

		DB::table('whatsapp_messages')->insert([
			'user_id' => $userId,
			'admin_id' => auth()->id(),
			'direction' => 'outbound',
			'status' => 'queued',
			'message_sid' => $sid,
			'account_sid' => $accountSid,
			'from' => $from,
			'to' => $to,
			'body' => $body,
			'message_type' => 'chat',
			'media_url' => $publicMediaUrl,
			'media_content_type' => $mediaContentType,
			'num_media' => $publicMediaUrl ? 1 : 0,
			'raw_payload' => json_encode($respJson ?? ['raw' => $resp->body()]),
			'status_updated_at' => now(),
			'created_at' => now(),
			'updated_at' => now(),
		]);

		return response()->json([
			'success' => true,
			'message' => 'Mensagem enviada.',
		]);
	}

    private function normalizeToWhatsapp(string $raw): ?string
    {
        $digits = EvolutionApiService::normalizeBrazilPhone($raw);
        if (strlen($digits) < 12) return null;

        return 'whatsapp:+' . $digits;
    }

	public function downloadMedia($id)
	{
		$message = WhatsappMessage::findOrFail($id);

		if (!$message->media_url) {
			abort(404, 'Nenhuma mídia encontrada.');
		}

		$appUrl = rtrim((string) config('app.url'), '/');
		$mediaUrl = (string) $message->media_url;

		// Se for URL local (como o PDF), redireciona direto
		$path = (string) parse_url($mediaUrl, PHP_URL_PATH);
		if ($path !== '' && str_starts_with($path, '/storage/')) {
			return redirect()->away($mediaUrl);
		}

		// Se NÃO for Twilio, apenas redireciona (evita tentar BasicAuth à toa)
		$host = (string) parse_url($mediaUrl, PHP_URL_HOST);
		if ($host === '' || !str_contains($host, 'twilio.com')) {
			return redirect()->away($mediaUrl);
		}

		// Credenciais do Twilio via config/services.php (não use env() aqui)
		$sid = (string) config('services.twilio.account_sid');
		$token = (string) config('services.twilio.auth_token');

		if ($sid === '' || $token === '') {
			abort(500, 'Credenciais do Twilio não configuradas (services.twilio.account_sid/auth_token).');
		}

		$response = Http::timeout(30)
			->withBasicAuth($sid, $token)
			->withoutVerifying()
			->get($mediaUrl);

		if (!$response->successful()) {
			abort(502, 'Erro ao baixar do Twilio.');
		}

		$contentType = $message->media_content_type ?: $response->header('Content-Type');
		$ext = $this->guessExtension($contentType);
		$filename = "anexo-{$message->id}" . ($ext ? ".{$ext}" : "");

		return response($response->body(), 200)
			->header('Content-Type', $contentType ?: 'application/octet-stream')
			->header('Content-Disposition', "inline; filename=\"{$filename}\"");
	}

    private function guessExtension($mime)
    {
        return match (strtolower((string)$mime)) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'application/pdf' => 'pdf',
            'video/mp4' => 'mp4',
            default => null,
        };
    }

    public function twilioStatus(Request $request)
    {
        // VALIDAÇÃO DESABILITADA - COMENTADO PARA NÃO USAR
        /*
        $authToken = env('TWILIO_AUTH_TOKEN');
        $signature = $request->header('X-Twilio-Signature');
        $url = $request->fullUrl();
        $params = $request->all();

        unset($params['X-Twilio-Signature']);

        if (!$this->validateTwilioSignature($url, $params, $signature, $authToken)) {
            Log::warning('Webhook Twilio: assinatura inválida', [
                'url' => $url,
                'params' => $params,
                'signature' => $signature
            ]);
            return response()->json(['error' => 'Invalid signature'], 403);
        }
        */

        Log::info('TWILIO_STATUS_WEBHOOK_RECEIVED', [
           'full_url' => $request->fullUrl(),
           'all_params' => $request->all(),
           'headers' => $request->headers->all(),
        ]);
	   
        $messageSid = $request->input('MessageSid');
        $messageStatus = $request->input('MessageStatus');
        $errorCode = $request->input('ErrorCode');
        $errorMessage = $request->input('ErrorMessage');

        if (!$messageSid || !$messageStatus) {
            Log::error('Webhook Twilio: dados obrigatórios ausentes', $request->all());
            return response()->json(['error' => 'MessageSid and MessageStatus required'], 400);
        }

        $message = DB::table('whatsapp_messages')
            ->where('message_sid', $messageSid)
            ->first();

        if (!$message) {
            Log::warning('Webhook Twilio: MessageSid não encontrado', [
                'message_sid' => $messageSid,
                'status' => $messageStatus
            ]);
            return response()->json(['error' => 'Message not found'], 404);
        }

        $currentStatus = strtolower((string) ($message->status ?? ''));
        $incomingStatus = strtolower((string) $messageStatus);
        $failureStatuses = ['failed', 'undelivered'];
        $progressRank = [
            'queued' => 1,
            'accepted' => 1,
            'sending' => 2,
            'sent' => 3,
            'delivered' => 4,
            'read' => 5,
        ];

        $ignoreDowngrade = false;
        if (in_array($currentStatus, $failureStatuses, true) && !in_array($incomingStatus, $failureStatuses, true)) {
            if (($progressRank[$incomingStatus] ?? 0) <= 3) {
                $ignoreDowngrade = true;
            }
        } elseif (isset($progressRank[$currentStatus], $progressRank[$incomingStatus]) && $progressRank[$incomingStatus] < $progressRank[$currentStatus]) {
            $ignoreDowngrade = true;
        }

        if ($ignoreDowngrade) {
            Log::info('Webhook Twilio: status fora de ordem ignorado para preservar estado final', [
                'message_id' => $message->id,
                'message_sid' => $messageSid,
                'current_status' => $message->status,
                'ignored_status' => $messageStatus,
                'user_id' => $message->user_id,
                'live_id' => $message->live_id,
            ]);
            return response()->json(['success' => true, 'ignored' => true]);
        }

        $updateData = [
            'status' => $messageStatus,
            'status_updated_at' => now(),
            'updated_at' => now(),
        ];

        if ($messageStatus === 'delivered') {
            $updateData['delivery_timestamp'] = now();
        } elseif ($messageStatus === 'read') {
            $updateData['read_timestamp'] = now();
        }

        if (in_array($incomingStatus, $failureStatuses, true)) {
            $updateData['failed_reason'] = $errorMessage ?: 'Erro Twilio';
            $updateData['error_code'] = $errorCode;
        }

        DB::table('whatsapp_messages')
            ->where('id', $message->id)
            ->update($updateData);

        Log::info('Webhook Twilio: status atualizado', [
            'message_id' => $message->id,
            'message_sid' => $messageSid,
            'old_status' => $message->status,
            'new_status' => $messageStatus,
            'user_id' => $message->user_id,
            'live_id' => $message->live_id, // ADICIONADO
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ]);

        return response()->json(['success' => true]);
    }

    private function validateTwilioSignature(string $url, array $params, ?string $signature, string $authToken): bool
    {
        if (!$signature || !is_string($signature)) {
            return false;
        }

        ksort($params);
        
        $data = $url;
        foreach ($params as $key => $value) {
            $data .= $key . $value;
        }
        
        $expected = base64_encode(hash_hmac('sha1', $data, $authToken, true));
        
        // LOGS PARA DEBUG
        Log::info('TWILIO_SIGNATURE_DEBUG', [
            'url' => $url,
            'params' => $params,
            'data_string' => $data,
            'signature_received' => $signature,
            'signature_expected' => $expected,
            'match' => hash_equals($expected, $signature),
        ]);
        
        return hash_equals($expected, $signature);
    }

	public function dashboard(Request $request)
	{
		$recentLives = DB::table('lives')
			->where(function ($q) {
				$q->whereNull('brecho_id')->orWhere('brecho_id', 1);
			})
			->orderByDesc('id')
			->limit(25)
			->get(['id', 'data', 'tipo_live', 'ativo', 'encerrada_em']);

		$liveId = (int) $request->query('live_id');

		if (!$liveId) {
			$liveId = (int) ($recentLives->first()->id ?? DB::table('lives')->max('id'));
		}

		if (!$liveId) {
			abort(404, 'Nenhuma live encontrada.');
		}

		return view('admin.whatsapp_dashboard', compact('liveId', 'recentLives'));
	}

	public function sendStage1FromDashboard(Request $request)
	{
		$validated = $request->validate([
			'live_id' => 'required|integer|exists:lives,id',
			'user_id' => 'required|integer|exists:users,id',
		]);

		try {
			$flows = app(\App\Services\Whatsapp\LiveClosingFiveFlowsService::class);
			$result = $flows->sendStage1Template((int) $validated['user_id'], (int) $validated['live_id']);

			if (empty($result['success'])) {
				return response()->json([
					'success' => false,
					'error' => $result['error'] ?? 'Falha ao enviar Etapa 1 via Meta.',
				], 422);
			}

			return response()->json([
				'success' => true,
				'message' => 'Template Etapa 1 enviado via Meta Cloud API com sucesso!',
				'result' => $result,
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'success' => false,
				'error' => 'Erro ao enviar Etapa 1: ' . $e->getMessage(),
			], 500);
		}
	}

	public function getDashboardStats(Request $request)
	{
		$liveId = (int) $request->query('live_id');
		if (!$liveId) {
			return response()->json(['error' => 'live_id é obrigatório'], 422);
		}

		$live = DB::table('lives')->where('id', $liveId)->first(['id', 'data', 'tipo_live', 'ativo', 'encerrada_em', 'created_at']);
		$liveCreatedAt = $live?->created_at;

		// 1. Todas as clientes com sacolinha nesta live (exclui pedidos já fechados, mas cai para todas se a live inteira já virou pedido)
		$sacolinhasByUser = DB::table('sacolinhas')
			->where('live_id', $liveId)
			->where('status', '!=', 'pedido')
			->groupBy('user_id')
			->selectRaw('user_id, SUM(COALESCE(quantity, 1)) as items_count, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as live_total')
			->get()
			->keyBy('user_id');

		// 2. Todas as mensagens WhatsApp desta live (outbound e inbound)
		$liveMsgs = DB::table('whatsapp_messages')
			->where('live_id', $liveId)
			->whereNotNull('user_id')
			->orderBy('id', 'asc')
			->get([
				'id', 'user_id', 'direction', 'status', 'account_sid', 'body',
				'message_type', 'button_text', 'button_payload', 'num_media',
				'media_url', 'media_content_type', 'created_at',
			]);

		$msgsByUser = $liveMsgs->groupBy('user_id');

		// 3. Followups (Régua 24h) desta live
		$followupsByUser = collect();
		if (\Illuminate\Support\Facades\Schema::hasTable('live_closing_followups')) {
			$followupsByUser = DB::table('live_closing_followups')
				->where('live_id', $liveId)
				->get()
				->keyBy('user_id');
		}

		// União de todos os user_ids relevantes na live (quem tem sacolinha + quem tem msg + quem está na régua)
		$allUserIds = $sacolinhasByUser->keys()
			->merge($msgsByUser->keys())
			->merge($followupsByUser->keys())
			->filter()
			->unique()
			->values()
			->all();

		$usersMap = empty($allUserIds)
			? collect()
			: DB::table('users')
				->whereIn('id', $allUserIds)
				->get(['id', 'name', 'apelido', 'instagram', 'youtube', 'tiktok', 'whatsapp', 'phone', 'telefone_principal'])
				->keyBy('id');

		// Última mensagem inbound geral (últimas 24h) para indicador de Janela Meta Aberta
		$windowCutoff = now()->subHours(24);
		$openWindowUsers = empty($allUserIds)
			? []
			: DB::table('whatsapp_messages')
				->whereIn('user_id', $allUserIds)
				->where('direction', 'inbound')
				->where('created_at', '>=', $windowCutoff)
				->groupBy('user_id')
				->selectRaw('user_id, MAX(created_at) as last_inbound_at')
				->pluck('last_inbound_at', 'user_id')
				->all();

		// KPIs agregados
		$totalClientes = $sacolinhasByUser->count();
		$totalPecas = (int) $sacolinhasByUser->sum('items_count');
		$totalValorLive = round((float) $sacolinhasByUser->sum('live_total'), 2);

		$templatesEnviados = 0;
		$entregues = 0;
		$lidos = 0;
		$falhas = 0;
		$semEnvio = 0;
		$clicouResumo = 0;
		$escolheuAcao = 0;
		$pediuEquipe = 0;
		$comComprovante = 0;
		$naoVouFicar = 0;

		// Contadores da Régua 24h (espelhando /admin/sacolinhas)
		$regua = [
			'active' => 0,
			'reminders_sent' => 0,
			'protected' => 0,
			'declined' => 0,
			'expired' => 0,
		];

		foreach ($followupsByUser as $f) {
			$st = (string) ($f->status ?? '');
			if ($st === 'active') {
				$regua['active']++;
			} elseif ($st === 'declined') {
				$regua['declined']++;
			} elseif ($st === 'expired') {
				$regua['expired']++;
			} elseif ($st !== '') {
				// clube_exempt, paused, completed, human_support, receipt_sent, paid, etc.
				$regua['protected']++;
			}
			if (!empty($f->touch1_sent_at)) $regua['reminders_sent']++;
			if (!empty($f->touch2_sent_at)) $regua['reminders_sent']++;
		}

		$stage1ButtonAliases = ['ver meu resumo', 'revisar e confirmar', 'resumo', 'pdf'];
		$rows = collect();

		foreach ($allUserIds as $uid) {
			$u = $usersMap->get($uid);
			if (!$u) continue;

			$sac = $sacolinhasByUser->get($uid);
			$uMsgs = $msgsByUser->get($uid, collect());
			$fup = $followupsByUser->get($uid);

			$msg1 = $uMsgs->where('direction', 'outbound')->where('message_type', 'first')->last();
			$msg2 = $uMsgs->where('direction', 'outbound')->where('message_type', 'second')->last();

			$msg1Status = strtolower((string) ($msg1->status ?? ''));
			$msg1Channel = $msg1 ? (($msg1->account_sid === 'meta_cloud') ? 'meta' : 'twilio') : null;

			if ($msg1) {
				$templatesEnviados++;
				if (in_array($msg1Status, ['delivered', 'read'], true)) {
					$entregues++;
				}
				if ($msg1Status === 'read') {
					$lidos++;
				}
				if (in_array($msg1Status, ['failed', 'undelivered'], true)) {
					$falhas++;
				}
			} elseif ($sac) {
				$semEnvio++;
			}

			$inboundMsgs = $uMsgs->where('direction', 'inbound');
			$msg1Time = $msg1?->created_at;

			// Detecta clique na Etapa 1 ("Ver meu resumo" ou "Revisar e Confirmar") ou abertura da Etapa 2
			$stage1ClickMsg = $inboundMsgs->first(function ($m) use ($stage1ButtonAliases) {
				$b = mb_strtolower(trim((string) ($m->body ?? '')), 'UTF-8');
				$bt = mb_strtolower(trim((string) ($m->button_text ?? '')), 'UTF-8');
				return in_array($b, $stage1ButtonAliases, true) || in_array($bt, $stage1ButtonAliases, true);
			});

			$openedStage2 = (bool) ($stage1ClickMsg || $msg2 || ($fup && !empty($fup->stage2_opened_at)));
			if ($openedStage2) {
				$clicouResumo++;
			}

			// Detecta decisão / botões clicados e comprovante enviado após início da live
			$decision = null; // sacolinha | envio | equipe | cancelou | regularizar
			$decisionLabel = null;
			$decisionAt = null;
			$hasReceipt = false;
			$receiptAt = null;
			$lastHumanMsg = null;

			foreach ($inboundMsgs as $m) {
				$rawBody = trim((string) ($m->body ?? ''));
				$rawBtn = trim((string) ($m->button_text ?? ''));
				$rawPayload = trim((string) ($m->button_payload ?? ''));
				$lowerAll = mb_strtolower($rawBody . ' ' . $rawBtn . ' ' . $rawPayload, 'UTF-8');
				$lowerBody = mb_strtolower($rawBody, 'UTF-8');

				// Comprovante / mídia recebida
				$hasMedia = ((int) ($m->num_media ?? 0) > 0) || !empty($m->media_url);
				$mime = strtolower((string) ($m->media_content_type ?? ''));
				if ($hasMedia && ($mime === '' || str_starts_with($mime, 'image/') || str_contains($mime, 'pdf'))) {
					$hasReceipt = true;
					$receiptAt = $m->created_at;
				}

				if (str_contains($lowerAll, 'não vou ficar') || str_contains($lowerAll, 'nao vou ficar')) {
					$decision = 'cancelou';
					$decisionLabel = 'Não vou ficar';
					$decisionAt = $m->created_at;
				} elseif (str_contains($lowerAll, 'equipe') || str_contains($lowerAll, 'ajustar')) {
					$decision = 'equipe';
					$decisionLabel = 'Pediu Equipe / Ajuste';
					$decisionAt = $m->created_at;
				} elseif (str_contains($lowerAll, 'quitar') || str_contains($lowerAll, 'envio') || str_contains($lowerAll, 'frete')) {
					$decision = 'envio';
					$decisionLabel = 'Envio / Frete';
					$decisionAt = $m->created_at;
				} elseif (str_contains($lowerAll, 'sacola') || str_contains($lowerAll, 'sacolinha') || str_contains($lowerAll, 'guardar')) {
					$decision = 'sacolinha';
					$decisionLabel = 'Guardar na Sacolinha';
					$decisionAt = $m->created_at;
				} elseif (str_contains($lowerAll, 'regularizar')) {
					$decision = 'regularizar';
					$decisionLabel = 'Regularizar';
					$decisionAt = $m->created_at;
				}

				// Mensagem humana (não é clique de botão padrão nem placeholder de mídia)
				$isButtonOnly = ($m->message_type === 'button') || in_array($lowerBody, $stage1ButtonAliases, true);
				$isMediaPlaceholder = in_array($lowerBody, ['[image]', '[document]', '[sticker]', '[audio]', '[video]'], true);
				if (!$isButtonOnly && !$isMediaPlaceholder && $rawBody !== '') {
					$lastHumanMsg = $m;
				}
			}

			if ($fup && ($fup->status ?? '') === 'declined') {
				$decision = 'cancelou';
				$decisionLabel = 'Não vou ficar';
			}

			if ($hasReceipt) $comComprovante++;
			if ($decision === 'equipe') $pediuEquipe++;
			if ($decision === 'cancelou') $naoVouFicar++;
			if ($hasReceipt || in_array($decision, ['sacolinha', 'envio', 'regularizar'], true)) {
				$escolheuAcao++;
			}

			$phoneRaw = $u->whatsapp ?: ($u->phone ?: ($u->telefone_principal ?: ''));
			$handle = $u->instagram ? ('@' . ltrim($u->instagram, '@'))
				: ($u->youtube ? ('YT: ' . ltrim($u->youtube, '@'))
					: ($u->tiktok ? ('TT: @' . ltrim($u->tiktok, '@')) : null));

			// Prioridade de ordenação: 1) Falha/Sem envio, 2) Pediu Equipe, 3) Comprovante/Ação, 4) Abriu Resumo, 5) Demais por msg1_id desc
			$priority = 50;
			if ($decision === 'equipe') $priority = 10;
			elseif (!$msg1 && $sac) $priority = 15;
			elseif (in_array($msg1Status, ['failed', 'undelivered'], true)) $priority = 12;
			elseif ($hasReceipt) $priority = 20;
			elseif ($decision === 'cancelou') $priority = 22;
			elseif ($openedStage2) $priority = 30;

			$rows->push((object) [
				'user_id' => (int) $u->id,
				'user_name' => $u->name ?: ('Cliente #' . $u->id),
				'user_handle' => $handle,
				'user_whatsapp' => $phoneRaw,
				'items_count' => (int) ($sac->items_count ?? 0),
				'live_total' => round((float) ($sac->live_total ?? 0), 2),
				'has_open_window' => isset($openWindowUsers[$uid]),
				'last_inbound_at' => $openWindowUsers[$uid] ?? null,
				'msg1_id' => (int) ($msg1->id ?? 0),
				'msg1_preview' => $msg1 ? mb_substr((string) $msg1->body, 0, 50, 'UTF-8') : '',
				'msg1_status' => $msg1Status,
				'msg1_channel' => $msg1Channel,
				'msg1_at' => $msg1->created_at ?? '',
				'msg2_preview' => $msg2 ? mb_substr((string) $msg2->body, 0, 50, 'UTF-8') : '',
				'msg2_status' => strtolower((string) ($msg2->status ?? '')),
				'msg2_at' => $msg2->created_at ?? '',
				'opened_stage2' => $openedStage2,
				'stage1_click_at' => $stage1ClickMsg->created_at ?? ($fup->stage2_opened_at ?? ''),
				'decision' => $decision,
				'decision_label' => $decisionLabel,
				'decision_at' => $decisionAt,
				'has_receipt' => $hasReceipt,
				'receipt_at' => $receiptAt,
				'last_human_msg' => $lastHumanMsg ? mb_substr((string) $lastHumanMsg->body, 0, 75, 'UTF-8') : '',
				'last_human_at' => $lastHumanMsg->created_at ?? '',
				'flow' => $fup->flow ?? null,
				'followup_status' => $fup->status ?? null,
				'followup_reason' => $fup->pause_reason ?? null,
				'touch1_sent_at' => $fup->touch1_sent_at ?? null,
				'touch2_sent_at' => $fup->touch2_sent_at ?? null,
				'is_conflict' => false,
				'conflict_id' => null,
				'_priority' => $priority,
			]);
		}

		// Conflitos de telefone duplicado ainda não resolvidos
		$conflicts = DB::table('whatsapp_conflicts')
			->where('resolved', 0)
			->where(function ($q) use ($liveId, $liveCreatedAt) {
				$q->where('live_id', $liveId);
				if ($liveCreatedAt) {
					$q->orWhere(function ($sub) use ($liveCreatedAt) {
						$sub->whereNull('live_id')->where('created_at', '>=', $liveCreatedAt);
					});
				}
			})
			->get();

		foreach ($conflicts as $conflict) {
			$rows->push((object) [
				'user_id' => null,
				'user_name' => 'CONFLITO #' . $conflict->id,
				'user_handle' => 'Telefone duplicado (' . count(explode(',', (string) $conflict->matched_user_ids)) . ' cadastros)',
				'user_whatsapp' => $conflict->digits,
				'items_count' => 0,
				'live_total' => 0,
				'has_open_window' => false,
				'last_inbound_at' => null,
				'msg1_id' => 0,
				'msg1_preview' => '',
				'msg1_status' => 'failed',
				'msg1_channel' => null,
				'msg1_at' => '',
				'msg2_preview' => 'ERRO: Telefone duplicado',
				'msg2_status' => 'failed',
				'msg2_at' => $conflict->created_at,
				'opened_stage2' => false,
				'stage1_click_at' => '',
				'decision' => null,
				'decision_label' => null,
				'decision_at' => null,
				'has_receipt' => false,
				'receipt_at' => null,
				'last_human_msg' => '',
				'last_human_at' => '',
				'flow' => null,
				'followup_status' => null,
				'followup_reason' => null,
				'touch1_sent_at' => null,
				'touch2_sent_at' => null,
				'is_conflict' => true,
				'conflict_id' => (int) $conflict->id,
				'_priority' => 5,
			]);
		}

		$sortedRows = $rows
			->sortBy([
				['_priority', 'asc'],
				['msg1_id', 'desc'],
			])
			->values();

		return response()->json([
			'live_id' => $liveId,
			'live' => $live,
			'cards' => [
				'total_sacolinhas' => $totalClientes,
				'total_pecas' => $totalPecas,
				'total_valor_live' => $totalValorLive,
				'templates_enviados' => $templatesEnviados,
				'primeira_entregues' => $entregues,
				'primeira_lidas' => $lidos,
				'primeira_respondidas' => $clicouResumo,
				'escolheu_acao' => $escolheuAcao,
				'pediu_equipe' => $pediuEquipe,
				'com_comprovante' => $comComprovante,
				'nao_vou_ficar' => $naoVouFicar,
				'primeira_falhas' => $falhas,
				'sem_envio' => $semEnvio,
			],
			'regua' => $regua,
			'table' => $sortedRows,
		]);
	}


	public function sendMsg2FromConflict(Request $request, $id)
	{
		$conflictId = (int) $id;

		$conflict = DB::table('whatsapp_conflicts')->where('id', $conflictId)->first();
		if (!$conflict) {
			return response()->json(['success' => false, 'error' => 'Conflito não encontrado.'], 404);
		}

		if ((int)$conflict->resolved === 1) {
			return response()->json(['success' => false, 'error' => 'Este conflito já foi resolvido.'], 422);
		}

		// digits pode estar "2199..." ou "+5521..." dependendo de como você gravou.
		$digits = preg_replace('/\D+/', '', (string)$conflict->digits);
		$without55 = EvolutionApiService::stripBrazilDdi($digits);
		$with55 = EvolutionApiService::normalizeBrazilPhone($without55);

		// Opção A: só envia se agora existir 1 único usuário com esse whatsapp (exceto Sistema)
		$users = DB::table('users')
			->whereIn('whatsapp', array_values(array_unique(array_filter([$digits, $with55, $without55]))))
			->where('id', '<>', 1)
			->get(['id', 'name', 'whatsapp']);

		if ($users->count() !== 1) {
			return response()->json([
				'success' => false,
				'error' => 'Ainda existe duplicidade. Resolva o cadastro (deixe somente 1 usuário com este WhatsApp) e tente novamente.',
				'debug' => ['matched_users' => $users->pluck('id')]
			], 422);
		}

		$user = $users->first();

		// Busca PDF ready para enviar Msg2
		$pdfRow = DB::table('live_pdfs')
			->where('user_id', $user->id)
			->where('status', 'ready')
			->orderByDesc('id')
			->first();

		if (!$pdfRow) {
			return response()->json([
				'success' => false,
				'error' => 'Não existe PDF com status ready para este usuário.'
			], 422);
		}

		$to = 'whatsapp:+' . EvolutionApiService::normalizeBrazilPhone($digits);

		// Mensagem padrão Msg2 (pedido com anexo) — use a que você já usa no WhatsappController
		$msg = "📋 Checklist!\n"
			. "🔍 Dá uma espiadinha no pedido anexado\n"
			. "🔧 Se precisar ajustar → grita aqui que a gente conserta!\n"
			. "✅ Se bater tudo certinho → os itens serão incluídos em sua sacolinha.\n\n"
			. "Quando quiser o envio do pedido é só falar!";

		// Envia via Twilio (igual seu sendWhatsappMedia, mas aqui dentro do ChatController)
		$accountSid = (string) env('TWILIO_ACCOUNT_SID', '');
		$authToken  = (string) env('TWILIO_AUTH_TOKEN', '');
		$from       = trim((string) env('TWILIO_WHATSAPP_FROM', ''));

		if ($from !== '' && !str_starts_with($from, 'whatsapp:')) {
			$from = 'whatsapp:' . $from;
		}

		$resp = Http::withBasicAuth($accountSid, $authToken)
			->asForm()
			->withoutVerifying()
			->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", [
				'From' => $from,
				'To' => $to,
				'Body' => $msg,
				'MediaUrl' => (string) $pdfRow->pdf_url,
				'StatusCallback' => rtrim((string) config('app.url'), '/') . '/twilio-status',
			]);

		$respJson = $resp->json();
		$sid = $respJson['sid'] ?? null;

		DB::table('whatsapp_messages')->insert([
			'user_id' => $user->id,
			'live_id' => (int)$pdfRow->live_id,
			'direction' => 'outbound',
			'status' => ($resp->successful() && $sid) ? 'queued' : 'failed',
			'message_sid' => $sid,
			'account_sid' => $accountSid,
			'from' => $from,
			'to' => $to,
			'body' => $msg,
			'media_url' => (string) $pdfRow->pdf_url,
			'media_content_type' => 'application/pdf',
			'message_type' => 'second',
			'raw_payload' => json_encode($respJson ?? ['raw' => $resp->body()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'status_updated_at' => now(),
			'created_at' => now(),
			'updated_at' => now(),
		]);

		if (!$resp->successful() || !$sid) {
			return response()->json([
				'success' => false,
				'error' => 'Falha ao enviar Msg2 via Twilio.',
				'debug_twilio' => $respJson,
			], 422);
		}

		// marca conflito como resolvido
		DB::table('whatsapp_conflicts')->where('id', $conflictId)->update([
			'resolved' => 1,
			'updated_at' => now(),
		]);

		return response()->json(['success' => true]);
	}	
		
	public function markMessagesAsRead($userId)
	{
		$authAdmin = auth()->user();
		$isMaster = $this->isChatMaster($authAdmin);
		$userId = (int) $userId;

		if (!$isMaster) {
			$assignment = DB::table('chat_assignments')->where('user_id', $userId)->first();
			if (!$assignment || $assignment->assigned_admin_id != $authAdmin->id) {
				return response()->json(['error' => 'Não autorizado'], 403);
			}
		}

		DB::table('whatsapp_messages')
			->where('user_id', $userId)
			->where('direction', 'inbound')
			->where('status', '!=', 'read')
			->update([
				'status' => 'read',
				'read_timestamp' => now(),
				'updated_at' => now()
			]);

		return response()->json(['success' => true]);
	}

	/**
	 * Lê ou atualiza a configuração do Assistente IA do Chat (exclusivo Minha Mania Matriz)
	 */
	public function aiConfig(Request $request)
	{
		$authAdmin = auth()->user();
		if (!$this->isChatMaster($authAdmin)) {
			return response()->json(['success' => false, 'error' => 'Acesso exclusivo da matriz.'], 403);
		}

		if ($request->isMethod('post')) {
			$validated = $request->validate([
				'mode' => 'nullable|in:off,test,auto',
				'test_phone' => 'nullable|string|max:30',
				'model' => 'nullable|string|max:80',
				'human_cooldown_minutes' => 'nullable|integer|min:5|max:240',
			]);
			$config = \App\Services\Ai\ChatAssistantService::saveConfig($validated);
			return response()->json(['success' => true, 'config' => $config]);
		}

		return response()->json([
			'success' => true,
			'config' => \App\Services\Ai\ChatAssistantService::getConfig(),
		]);
	}

	/**
	 * Gera sugestão de resposta verificada com IA para a conversa ativa (exclusivo Matriz)
	 */
	public function aiSuggest($userId)
	{
		$authAdmin = auth()->user();
		if (!$this->isChatMaster($authAdmin)) {
			return response()->json(['success' => false, 'error' => 'Acesso exclusivo da matriz.'], 403);
		}

		$user = User::find((int) $userId);
		if (!$user) {
			return response()->json(['success' => false, 'error' => 'Cliente não encontrado.'], 404);
		}

		$result = app(\App\Services\Ai\ChatAssistantService::class)->generateReply($user, false);
		return response()->json($result, !empty($result['success']) ? 200 : 422);
	}

	/**
	 * Pausa ou retoma o Piloto Automático da IA em uma conversa específica (exclusivo Matriz)
	 */
	public function aiConversationState(Request $request, $userId)
	{
		$authAdmin = auth()->user();
		if (!$this->isChatMaster($authAdmin)) {
			return response()->json(['success' => false, 'error' => 'Acesso exclusivo da matriz.'], 403);
		}

		$paused = (bool) $request->input('paused', false);
		$reason = $request->input('reason');
		$state = \App\Services\Ai\ChatAssistantService::setUserPaused((int) $userId, $paused, $reason ? (string) $reason : null);

		return response()->json(['success' => true, 'state' => $state]);
	}
}