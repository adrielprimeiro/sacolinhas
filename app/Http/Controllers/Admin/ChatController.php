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
					$m->admin_name = '🤖 Assistente IA';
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



	public function sendMessage(Request $request)
	{
		$request->validate([
			'user_id' => 'required|integer|exists:users,id',
			'body' => 'nullable|string|max:1600',
			'file' => 'nullable|file|max:20480',
		]);

		$userId = (int) $request->input('user_id');
		$body = trim((string) $request->input('body', ''));

		if ($body === '' && !$request->hasFile('file')) {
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
		$liveId = (int) $request->query('live_id');

		if (!$liveId) {
			// Pega a última live (maior id). Se você preferir "última encerrada", me avise.
			$liveId = (int) DB::table('lives')->max('id');
		}

		if (!$liveId) {
			abort(404, 'Nenhuma live encontrada.');
		}

		return view('admin.whatsapp_dashboard', compact('liveId'));
	}
	

	public function getDashboardStats(Request $request)
	{
		$liveId = (int) $request->query('live_id');
		if (!$liveId) {
			return response()->json(['error' => 'live_id é obrigatório'], 422);
		}

		// TOTAL SACOLINHAS
		$totalSacolinhas = DB::table('sacolinhas')
			->where('live_id', $liveId)
			->where('status', '!=', 'pedido')
			->distinct()
			->count('user_id');

		// STATS MSG1
		$statsMsg1 = DB::table('whatsapp_messages')
			->where('direction', 'outbound')
			->where('live_id', $liveId)
			->where('message_type', 'first')
			->selectRaw("
				COUNT(*) as total_msg1,
				SUM(CASE WHEN status IN ('delivered','read') THEN 1 ELSE 0 END) as msg1_entregues,
				SUM(CASE WHEN status IN ('failed','undelivered') THEN 1 ELSE 0 END) as msg1_falhas
			")
			->first();

		// 1ª MSG RESPONDIDA
		$msg1Respondida = DB::table('whatsapp_messages')
			->where('direction', 'inbound')
			->where('live_id', $liveId)
			->whereNotNull('user_id')
			->whereRaw("TRIM(LOWER(body)) = 'revisar e confirmar'")
			->distinct()
			->count('user_id');

		// SUBQUERIES PARA TABELA
		$subMsg1 = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MAX(id) as msg1_id'))
			->where('live_id', $liveId)
			->where('direction', 'outbound')
			->where('message_type', 'first')
			->whereNotNull('user_id')
			->groupBy('user_id');

		$subMsg2 = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MAX(id) as msg2_id'))
			->where('live_id', $liveId)
			->where('direction', 'outbound')
			->where('message_type', 'second')
			->whereNotNull('user_id')
			->groupBy('user_id');

		$subConfirm = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MAX(id) as confirm_id'))
			->where('live_id', $liveId)
			->where('direction', 'inbound')
			->whereNotNull('user_id')
			->whereRaw("TRIM(LOWER(body)) = 'revisar e confirmar'")
			->groupBy('user_id');

		$subMsg3 = DB::table('whatsapp_messages')
			->select('user_id', DB::raw('MIN(id) as msg3_id'))
			->where('live_id', $liveId)
			->where('direction', 'inbound')
			->whereNotNull('user_id')
			->whereRaw("TRIM(LOWER(body)) <> 'revisar e confirmar'")
			->groupBy('user_id');

		$usersInLive = DB::query()
			->fromSub(function ($q) use ($subMsg1, $subMsg2, $subConfirm, $subMsg3) {
				$q->fromSub($subMsg1, 'a')->select('user_id')
				  ->union(DB::query()->fromSub($subMsg2, 'b')->select('user_id'))
				  ->union(DB::query()->fromSub($subConfirm, 'c')->select('user_id'))
				  ->union(DB::query()->fromSub($subMsg3, 'd')->select('user_id'));
			}, 'x');

		$rows = DB::query()
			->fromSub($usersInLive, 'x')
			->join('users as u', 'u.id', '=', 'x.user_id')
			->leftJoinSub($subMsg1, 'm1', fn($j) => $j->on('m1.user_id','=','x.user_id'))
			->leftJoinSub($subMsg2, 'm2', fn($j) => $j->on('m2.user_id','=','x.user_id'))
			->leftJoinSub($subConfirm, 'cf', fn($j) => $j->on('cf.user_id','=','x.user_id'))
			->leftJoinSub($subMsg3, 'm3', fn($j) => $j->on('m3.user_id','=','x.user_id'))
			->leftJoin('whatsapp_messages as w1', 'w1.id', '=', 'm1.msg1_id')
			->leftJoin('whatsapp_messages as w2', 'w2.id', '=', 'm2.msg2_id')
			->leftJoin('whatsapp_messages as w3', 'w3.id', '=', 'm3.msg3_id')
			->select([
				'u.id as user_id',
				'u.name as user_name',
				'u.whatsapp as user_whatsapp',
				DB::raw("(SELECT COUNT(*) FROM users u2 WHERE u2.whatsapp = u.whatsapp AND u2.id <> 1) as conflict_count"),
				DB::raw("LEFT(COALESCE(w1.body,''), 30) as msg1_preview"),
				DB::raw("COALESCE(w1.status,'') as msg1_status"),
				DB::raw("COALESCE(w1.created_at,'') as msg1_at"),
				DB::raw("LEFT(COALESCE(w2.body,''), 30) as msg2_preview"),
				DB::raw("COALESCE(w2.status,'') as msg2_status"),
				DB::raw("COALESCE(w2.created_at,'') as msg2_at"),
				DB::raw("LEFT(COALESCE(w3.body,''), 30) as msg3_preview"),
				DB::raw("COALESCE(w3.created_at,'') as msg3_at"),
				DB::raw("CASE WHEN cf.confirm_id IS NULL THEN 0 ELSE 1 END as has_confirm")
			])
			->orderByDesc(DB::raw('COALESCE(w1.id, 0)'))
			->get();

		// CONFLITOS PARA MOSTRAR NA TABELA (COM MSG2 = ERRO)
		$liveCreatedAt = DB::table('lives')->where('id', $liveId)->value('created_at');
		$conflicts = DB::table('whatsapp_conflicts')
			->where('resolved', 0)
			->where(function ($q) use ($liveId, $liveCreatedAt) {
				$q->where('live_id', $liveId);
				if ($liveCreatedAt) {
					$q->orWhere(function($sub) use ($liveCreatedAt) {
						$sub->whereNull('live_id')->where('created_at', '>=', $liveCreatedAt);
					});
				}
			})
			->get();

		// ADICIONA LINHAS DE CONFLITO NA TABELA (COM MSG2 = ERRO)
		foreach ($conflicts as $conflict) {
			$rows->push((object) [
				'user_id' => null,
				'user_name' => 'CONFLITO #' . $conflict->id,
				'user_whatsapp' => $conflict->digits,
				'conflict_count' => 0,
				'msg1_preview' => '',
				'msg1_status' => '',
				'msg1_at' => '',
				'msg2_preview' => 'ERRO: Telefone duplicado - ' . count(explode(',', $conflict->matched_user_ids)) . ' cadastros',
				'msg2_status' => '',
				'msg2_at' => $conflict->created_at,
				'msg3_preview' => '',
				'msg3_at' => '',
				'has_confirm' => 0
			]);
		}

		return response()->json([
			'live_id' => $liveId,
			'cards' => [
				'total_sacolinhas' => (int) $totalSacolinhas,
				'primeira_entregues' => (int) ($statsMsg1->msg1_entregues ?? 0),
				'primeira_respondidas' => (int) $msg1Respondida,
				'primeira_falhas' => (int) ($statsMsg1->msg1_falhas ?? 0),
			],
			'table' => $rows,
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