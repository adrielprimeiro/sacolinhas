<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Whatsapp\AutoReplyService;
use App\Services\Whatsapp\EvolutionApiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class WhatsappController extends Controller
{
	public function in(Request $request)
	{
		Log::info('TWILIO_INBOUND', $request->all());
		
		$messageSid = (string) $request->input('MessageSid', '');
		$fromRaw    = (string) $request->input('From', '');
		$body       = trim((string) $request->input('Body', ''));
		$buttonId = trim((string) (
			$request->input('ButtonPayload')
			?? $request->input('ButtonId')
			?? $request->input('button_id')
			?? ''
		));

		$buttonText = trim((string) (
			$request->input('ButtonText')
			?? $request->input('button_text')
			?? ''
		));

		// 0) Dedupe inbound (Twilio pode reenviar)
		if ($messageSid !== '') {
			$key = 'twilio_inbound_processed:' . $messageSid;
			if (Cache::has($key)) return $this->emptyTwiml();
			Cache::put($key, true, now()->addHours(6));
		}

		$to = $this->normalizeToWhatsapp($fromRaw);
		if (!$to) return $this->emptyTwiml();

		// Encaminha webhook de teste para ambiente dev local se configurado
		$devForwardUrl = Cache::get('twilio_dev_forward_url');
		if ($devForwardUrl) {
			$digitsOnly = preg_replace('/\D+/', '', $fromRaw);
			// Telefone de teste do desenvolvedor (Adriel)
			if (str_contains($digitsOnly, '84136870')) {
				try {
					Log::info('TWILIO_FORWARD_TO_DEV', ['url' => $devForwardUrl, 'from' => $fromRaw]);
					$forwardResp = Http::timeout(10)->asForm()->withoutVerifying()->post($devForwardUrl, $request->all());
					return response($forwardResp->body(), $forwardResp->status())
						->header('Content-Type', 'text/xml');
				} catch (\Throwable $e) {
					Log::error('Erro ao encaminhar webhook para dev local', ['error' => $e->getMessage()]);
				}
			}
		}

		$intent = $this->detectIntent($body);
		$digits = $this->normalizeDigits($fromRaw);

		$repliedSid = trim((string) (
			$request->input('OriginalRepliedMessageSid')
			?? $request->input('original_replied_message_sid')
			?? ''
		));

		$user = null;
		$contextLiveId = null;

		if ($repliedSid !== '') {
			$origMsg = DB::table('whatsapp_messages')->where('message_sid', $repliedSid)->first();
			if ($origMsg && $origMsg->user_id) {
				$user = User::find($origMsg->user_id);
				if ($user && $origMsg->live_id) {
					$contextLiveId = (int) $origMsg->live_id;
				}
			}
		}

		// 1) Se não identificado pela mensagem original, busca por telefone
		if (!$user) {
			$matchedUsers = $digits ? $this->findUsersByPhoneDigits($digits) : collect();
			$realUsers = $matchedUsers->where('id', '!=', 1); // ignora Sistema

			if ($realUsers->count() > 1) {
				// Desambigua pelo usuário com atividade mais recente (sacolinhas, live_pdfs ou mensagens)
				$userWithActivity = $realUsers->sortByDesc(function ($u) {
					$lastPdf = DB::table('live_pdfs')->where('user_id', $u->id)->max('id') ?? 0;
					$lastSacola = DB::table('sacolinhas')->where('user_id', $u->id)->max('id') ?? 0;
					$lastMsg = DB::table('whatsapp_messages')->where('user_id', $u->id)->where('direction', 'outbound')->max('id') ?? 0;
					return max($lastPdf, $lastSacola, $lastMsg, $u->id);
				})->first();

				if ($userWithActivity) {
					$user = $userWithActivity;
				} else {
					// BLOQUEIA: registra conflito e NÃO responde
					$this->recordPhoneConflict($fromRaw, $digits, $realUsers);
					return $this->emptyTwiml();
				}
			} else {
				$user = $realUsers->first();
			}
		}

		if (!$user && $digits) {
			// Se não existe, cria um usuário temporário para garantir o vínculo no chat
			try {
				$emailTemp = 'temp_' . $digits . '@example.com';
				
				// Verifica se já existe um usuário temporário com esse email (evita duplicata)
				$user = User::where('email', $emailTemp)->first();
				
				if (!$user) {
					$user = User::create([
						'name'     => 'Novo: ' . $digits,
						'email'    => $emailTemp,
						'password' => bcrypt(str()->random(16)),
						'whatsapp' => $digits,
						// Campos obrigatórios preenchidos; outros ficam com default ou null
						'role' => 'client', // default
						'total_pedidos' => 0, // default
						'bloqueado' => 0, // default
					]);
				}
				
				Log::info('Usuário temporário identificado/criado via WhatsApp', ['user_id' => $user->id, 'phone' => $digits]);
			} catch (\Throwable $e) {
				Log::error('Erro ao criar/identificar usuário temporário: ' . $e->getMessage());
				// Se falhar, o fluxo segue com $user = null (comportamento antigo)
			}
		}

		// 2) Infere contexto
		$context = $this->inferContextFromUser($user?->id);
		if (!empty($contextLiveId)) {
			$context['live_id'] = $contextLiveId;
		}

		// 3) Grava inbound (mantém como está)
		$this->logInboundMessage($request, $user, $context);





		//----------------------------------------------------------------------------------------------------------------------
		//Novo fluxo para vencidos (não altera o fluxo atual)
		$isVencidosManter =
			(($buttonId !== '' && mb_strtolower($buttonId) === 'manter') || (mb_strtolower($body) === 'manter'));

		if ($isVencidosManter) {
			if (!$user) {
				$this->sendWhatsappText($to, 'Recebemos sua opção ✅, mas não localizamos seu cadastro.', null, null, 'vencidos');
				return $this->emptyTwiml();
			}

			// Busca PDF de vencidos
			$pdfRow = DB::table('live_pdfs')
				->where('user_id', $user->id)
				->where('context', 'vencidos')
				->whereIn('status', ['ready', 'sent'])
				->orderByDesc('id')
				->first();

			// Se não tem PDF, gera agora (igual ao seu controller)
			if (!$pdfRow) {
				try {
					$pdfData = app(\App\Http\Controllers\SacolinhaVencidaController::class)->gerarPdfVencidosSalvar($user->id);
					
					// Verifica se já existe registro para evitar duplicidade
					$existingPdf = DB::table('live_pdfs')
						->where('user_id', $user->id)
						->where('live_id', 1)
						->where('context', 'vencidos')
						->first();

					if ($existingPdf) {
						DB::table('live_pdfs')
							->where('id', $existingPdf->id)
							->update([
								'pdf_path' => $pdfData['path'],
								'pdf_url' => $pdfData['url'],
								'status' => 'ready',
								'updated_at' => now(),
							]);
						$pdfRow = (object) ['pdf_url' => $pdfData['url']];
					} else {
						DB::table('live_pdfs')->insert([
							'user_id' => $user->id,
							'live_id' => 1,
							'pdf_path' => $pdfData['path'],
							'pdf_url' => $pdfData['url'],
							'status' => 'ready',
							'context' => 'vencidos',
							'created_at' => now(),
							'updated_at' => now(),
						]);
						$pdfRow = (object) ['pdf_url' => $pdfData['url']];
					}
				} catch (\Throwable $e) {
					Log::error('Erro ao gerar PDF vencidos (manter)', ['user_id' => $user->id, 'err' => $e->getMessage()]);
					$this->sendWhatsappText($to, 'Entendido! Vamos manter os itens armazenados. (Erro ao gerar o PDF)', $user->id, 0, 'vencidos');
					return $this->emptyTwiml();
				}
			}

			// ✅ MENSAGEM COMPLETA (igual à que você quer)
			// Precisamos calcular o custo armazenagem aqui também
			$prazoDias = 31;
			$hoje = Carbon::today()->toDateString();
			
			/*$itensCount = DB::table('sacolinhas as s')
				->where('s.user_id', $user->id)
				->whereNotNull('s.add_at')
				->whereRaw("DATE(DATE_ADD(s.add_at, INTERVAL {$prazoDias} DAY)) < ?", [$hoje])
				->count();

			$custoArmazenagem = number_format($itensCount * 5.00, 2, ',', '.');
			*/
			// Busca a data de vencimento mais antiga
			$vencimentoRow = DB::table('sacolinhas as s')
				->where('s.user_id', $user->id)
				->where('s.status', '!=', 'pedido')
				->whereNotNull('s.add_at')
				->whereRaw("DATE(DATE_ADD(s.add_at, INTERVAL {$prazoDias} DAY)) < ?", [$hoje])
				->selectRaw("MIN(DATE(DATE_ADD(s.add_at, INTERVAL {$prazoDias} DAY))) as vencimento_mais_antigo")
				->first();

			$vencimentoDia = $vencimentoRow && $vencimentoRow->vencimento_mais_antigo 
				? Carbon::parse($vencimentoRow->vencimento_mais_antigo)->format('d/m/Y')
				: '--/--/----';

			// Mensagem completa   				 
			//. "2. Manter os itens armazenados. Condição: pagamento do custo de armazenagem por mais 30 dias no valor de R$ {$custoArmazenagem}\n"
			$msg = "No dia {$vencimentoDia} vence em 31 dias dos items do anexo na sacolinha.\n\n"
				 . "Você pode:\n"
				 . "1. Fazer o envio total ou parcial da sacolinha. Condição: pagamento do que for enviado.\n"
				 . "2. Liberar os itens para venda.\n\n"
				 . "⏰ Sem resposta em 24h, os itens serão liberados para venda. ";

			// Envia com anexo
			$this->sendWhatsappMedia($to, $msg, (string) $pdfRow->pdf_url, $user->id, 0, 'vencidos');

			return $this->emptyTwiml();
		}

		//----------------------------------------------------------------------------------------------------------------------



		// 4) Trata "confirm" (botão Revisar e Confirmar) ou "pdf"
		$normalizedBody = mb_strtolower(trim($body));
		$isConfirm = ($intent === 'confirm')
			|| ($intent === 'pdf')
			|| ($normalizedBody === mb_strtolower('Revisar e Confirmar'))
			|| ($normalizedBody === 'pdf')
			|| ($buttonId !== '' && in_array(mb_strtolower($buttonId), ['confirmar', 'confirm', 'pdf']));

		if ($isConfirm) {
			if (str_ends_with($digits ?? '', '84136870')) {
				$testContext = \Illuminate\Support\Facades\Cache::get('portal_welcome_test_context');
				// Prioriza a mensagem original clicada no botão "Revisar e Confirmar"; senão usa o último contexto de teste
				$testUserId = ($repliedSid !== '' && !empty($user?->id))
					? $user->id
					: ($testContext['user_id'] ?? ($user->id ?? null));
				$testLiveId = ($repliedSid !== '' && !empty($contextLiveId))
					? $contextLiveId
					: ($testContext['live_id'] ?? ($contextLiveId ?? null));

				if ($testUserId) {
					$resolved = \App\Http\Controllers\PortalClienteController::resolveUserWelcomeFlow((int) $testUserId, $testLiveId ? (int) $testLiveId : null);
					$flow = $resolved['flow'];

					\Illuminate\Support\Facades\Cache::put('portal_welcome_test_context', [
						'user_id' => (int) $testUserId,
						'live_id' => $testLiveId ? (int) $testLiveId : null,
						'flow' => $flow,
						'updated_at' => now()->toDateTimeString(),
					], now()->addHours(24));

					$dadosSacola = DB::table('sacolinhas')
						->selectRaw('MIN(add_at) as abertura, COUNT(*) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
						->where('user_id', $testUserId)
						->where('status', '!=', 'pedido')
						->first();

					$abertura = !empty($dadosSacola?->abertura) ? Carbon::parse($dadosSacola->abertura)->format('d/m/Y') : '-';
					$numItems = $dadosSacola?->num_items ?? 0;
					$valorTotal = number_format((float) ($dadosSacola?->valor_total ?? 0), 2, ',', '.');
					$saldo = number_format((float) ($resolved['saldoCliente'] ?? 0), 2, ',', '.');

					$msgTeste = match ($flow) {
						'first_purchase' => "👉 Confira o pedido.\n"
							. "Seja muito bem-vinda à Minha Mania! 💖\n\n"
							. "Acesse o link abaixo para revisar seu primeiro pedido, conhecer como funciona a nossa sacolinha e prosseguir para o pagamento:\n"
							. "👉 https://minhamania.net/portal/boas-vindas?flow=first_purchase\n\n"
							. "⏰ Sem resposta em 24h, o pedido é cancelado.",

						'no_bag' => "👉 Confira o pedido.\n"
							. "Que bom ter você de volta! 🛍️\n\n"
							. "Acesse o link abaixo para revisar seu pedido da live e escolher entre *Guardar em Nova Sacolinha* (até 30 dias) ou *Receber Envio Imediato*:\n"
							. "👉 https://minhamania.net/portal/boas-vindas?flow=no_bag\n\n"
							. "⏰ Sem resposta em 24h, o pedido é cancelado.",

						'regular' => "👉 Confira o pedido\n"
							. "Se estiver ok → os itens serão incluídos em sua sacolinha.\n\n"
							. "Sua sacolinha (com o pedido de hoje):\n"
							. "*Aberta em:* {$abertura}\n"
							. "*Número de itens:* {$numItems}\n"
							. "*Valor total:* R$ {$valorTotal}\n\n"
							. "*Valor pago:* R$ {$saldo}\n\n"
							. "Acesse o link abaixo para pagar e guardar na sacolinha ou solicitar o envio:\n"
							. "👉 https://minhamania.net/portal/boas-vindas?flow=regular",

						'clube' => "🌟 *Membro VIP do Clube Mania*\n"
							. "👉 Confira o pedido\n\n"
							. "Sua sacolinha (com o pedido de hoje):\n"
							. "*Aberta em:* {$abertura}\n"
							. "*Número de itens:* {$numItems}\n"
							. "*Valor total:* R$ {$valorTotal}\n\n"
							. "*Saldo em carteira:* R$ {$saldo}\n\n"
							. "Acesse o link abaixo para confirmar seu pedido:\n"
							. "👉 https://minhamania.net/portal/boas-vindas?flow=clube",

						'pendencies' => "👉 Confira o pedido\n"
							. "(ajustes pendentes na sua sacolinha acumulada).\n\n"
							. "Acesse o link abaixo para escolher entre finalizar e enviar tudo ou desfazer os itens antigos:\n"
							. "👉 https://minhamania.net/portal/boas-vindas?flow=pendencies\n\n"
							. "⏰ Sem resposta em 24h, itens cancelados.",
					};

					$this->sendWhatsappText($to, $msgTeste, $testUserId, $testLiveId, 'second');
					return $this->emptyTwiml();
				}
			}

			if (!$user) {
				$this->sendWhatsappText($to, 'Recebemos sua confirmação ✅, mas não localizamos seu cadastro.', null, null, 'chat');
				return $this->emptyTwiml();
			}

			// 4.1) Pega o PDF pronto mais recente (status 'ready')
			$pdfRow = DB::table('live_pdfs')
				->where('user_id', $user->id)
				->where('status', 'ready')
				->orderByDesc('id')
				->first();

			// Fallback 1: se já foi marcado como 'sent' (ex: usuário clicou de novo ou reenvio)
			if (!$pdfRow) {
				$pdfRow = DB::table('live_pdfs')
					->where('user_id', $user->id)
					->where('status', 'sent')
					->orderByDesc('id')
					->first();
			}

			// Verificação física em disco: se o registro existe em live_pdfs mas o arquivo PDF sumiu/falhou ao gravar, força regeneração na hora
			if ($pdfRow && !empty($pdfRow->pdf_path)) {
				$physPath = storage_path('app/public/' . ltrim((string) $pdfRow->pdf_path, '/'));
				if (!file_exists($physPath) || filesize($physPath) === 0) {
					Log::warning('PDF ausente em disco no confirm; regenerando on-the-fly', [
						'user_id' => $user->id,
						'live_id' => $pdfRow->live_id,
						'pdf_path' => $pdfRow->pdf_path,
					]);
					$pdfRow = null;
				}
			}

			// Fallback 2: se não tem registro em live_pdfs, tenta gerar na hora para a última live com sacolinha
			if (!$pdfRow) {
				$liveIdParaGerar = $context['live_id'] ?? DB::table('sacolinhas')
					->where('user_id', $user->id)
					->whereNotNull('live_id')
					->orderByDesc('live_id')
					->value('live_id');

				if (!$liveIdParaGerar) {
					$liveIdParaGerar = DB::table('whatsapp_messages')
						->where('user_id', $user->id)
						->whereNotNull('live_id')
						->orderByDesc('id')
						->value('live_id');
				}

				if ($liveIdParaGerar) {
					try {
						$pdfInfo = app(\App\Http\Controllers\LiveController::class)->gerarPdfSacolinhaLiveSalvar($user->id, (int)$liveIdParaGerar);
						DB::table('live_pdfs')->updateOrInsert(
							['live_id' => (int)$liveIdParaGerar, 'user_id' => $user->id],
							[
								'pdf_path' => $pdfInfo['path'],
								'pdf_url' => $pdfInfo['url'],
								'status' => 'ready',
								'sent_at' => null,
								'updated_at' => now(),
								'created_at' => now(),
							]
						);
						$pdfRow = DB::table('live_pdfs')
							->where('live_id', (int)$liveIdParaGerar)
							->where('user_id', $user->id)
							->first();
					} catch (\Throwable $e) {
						Log::error('Erro ao gerar PDF live on-the-fly em confirm', [
							'user_id' => $user->id,
							'live_id' => $liveIdParaGerar,
							'error' => $e->getMessage()
						]);
					}
				}
			}

			if (!$pdfRow) {
				$liveIdParaErro = $context['live_id'] ?? DB::table('whatsapp_messages')
					->where('user_id', $user->id)
					->where('direction', 'outbound')
					->whereNotNull('live_id')
					->orderByDesc('id')
					->value('live_id');

				$this->sendWhatsappText(
					$to,
					'Recebemos sua confirmação ✅, mas não encontramos um PDF pronto. Responda *PDF*.',
					$user->id,
					$liveIdParaErro,
					'chat'
				);

				return $this->emptyTwiml();
			}

			$liveIdAtual = (int) $pdfRow->live_id;
			$liveRow = DB::table('lives')->where('id', $liveIdAtual)->first();
			$brecho = null;
			if ($liveRow && !empty($liveRow->brecho_id) && $liveRow->brecho_id > 1) {
				$brecho = DB::table('brechos')->where('id', $liveRow->brecho_id)->first();
			}
			$chavePix = (!empty($brecho->chave_pix)) ? $brecho->chave_pix : 'mania@maniademelissa.com';

			// 4.2) CONDIÇÕES
			// Sacolinha existe se existe registro em sacolinhas para o user (escopado ao brechó se aplicável)
			$hasSacolinhaQuery = DB::table('sacolinhas')
				->where('user_id', $user->id)
				->where('status', '!=', 'pedido')
				->where('live_id', '!=', $liveIdAtual);

			if ($liveRow && !empty($liveRow->brecho_id)) {
				$hasSacolinhaQuery->where('brecho_id', $liveRow->brecho_id);
			}

			$hasSacolinha = $hasSacolinhaQuery->exists();

			// Limite disponível (vem de cliente_limites). Se não existir registro, assume 0
			$limiteDisponivel = (float) (DB::table('cliente_limites')
				->where('user_id', $user->id)
				->where('ativo', 1)
				->value('limite_disponivel') ?? 0);
				
			// Saldo do cliente (vem de conta_corrente). Se não existir registro, assume 0
			$saldoCliente = (float) (DB::table('conta_corrente')
				->where('user_id', $user->id)
				->orderByDesc('data_movimentacao')
				->orderByDesc('id')
				->value('saldo_atual') ?? 0);			

			$limiteFinal = $limiteDisponivel + $saldoCliente;
			
			// Dados para msg2 (resumo da sacolinha na live atual)
			$dadosSacolaQuery = DB::table('sacolinhas')
				->selectRaw('MIN(add_at) as abertura, COUNT(*) as num_items, SUM(quantity * price) as valor_total')
				->where('user_id', $user->id)
				->where('status', '!=', 'pedido');

			if ($liveRow && !empty($liveRow->brecho_id)) {
				$dadosSacolaQuery->where('brecho_id', $liveRow->brecho_id);
			}

			$dadosSacola = $dadosSacolaQuery->first();

			// 4.3) Decide msg1/msg2/msg3
			//Não tem sacolinha?
			if (!$hasSacolinha) {
				// msg1
				$msg = "👉 Confira o pedido.\n"
					. "Se estiver ok:\n\n"
					. "*Pagamento:* PIX {$chavePix} ou cartão (peça o link)\n"
					. "*Envio:* sacolinha(até 30 dias) ou envio (cotação de frete)\n\n"
					. "É só escolher sua opção para prosseguirmos.\n"
					. "⏰ Sem resposta em 24h, o pedido é cancelado.";
				$this->sendWhatsappMedia($to, $msg, (string) $pdfRow->pdf_url, $user->id, $liveIdAtual, 'second');
			// Tem sacolinha
			} else {
					//Tem limite disponivel?
				if ($limiteFinal > 0) {
					// msg2
					$abertura = $dadosSacola?->abertura ? Carbon::parse($dadosSacola->abertura)->format('d/m/Y') : '-';
					$numItems = $dadosSacola?->num_items ?? '-';
					$valorTotal = ($dadosSacola?->valor_total !== null)
						? number_format((float) $dadosSacola->valor_total, 2, ',', '.')
						: '-';
					$saldo = number_format($saldoCliente, 2, ',', '.');	

					$msg ="👉 Confira o pedido\n"
						. "Se estiver ok → os itens serão incluídos em sua sacolinha.\n\n"
						. "Sua sacolinha (com o pedido de hoje):\n"
						. "*Aberta em:* " . $abertura . "\n"
						. "*Número de itens:* " . $numItems . "\n"
						. "*Valor total:* R$ " . $valorTotal . "\n\n"
						. "*Valor pago:* R$ " . $saldo . "\n\n"
						. "Quando quiser o envio do pedido é só falar!";

					$this->sendWhatsappMedia($to, $msg, (string) $pdfRow->pdf_url, $user->id, $liveIdAtual, 'second');
				} else {
					// msg3 
					$msg ="👉 Confira o pedido\n"
						. "(itens em análise passaram do limite).\n\n"
						. "Opções: pagar à vista, pedir aumento de limite ou retirar algum item.\n\n"
						. "Escolha para seguir.\n"
						. "⏰ Sem resposta em 24h, itens cancelados.";

					$this->sendWhatsappMedia($to, $msg, (string) $pdfRow->pdf_url, $user->id, $liveIdAtual, 'second');
				}
			}

			// Se for brechó parceiro, atribui conversa no chat ao operador deste brechó
			if ($brecho && $brecho->id > 1) {
				$brechoAdmin = DB::table('users')
					->where('brecho_id', $brecho->id)
					->where(function ($q) {
						$q->where('role', 'brecho_admin')
						  ->orWhere('is_admin', 1);
					})
					->first();

				if ($brechoAdmin) {
					DB::table('chat_assignments')->updateOrInsert(
						['user_id' => $user->id],
						[
							'assigned_admin_id' => $brechoAdmin->id,
							'assigned_by_admin_id' => $brechoAdmin->id,
							'assigned_at' => now(),
							'expires_at' => now()->addHours(24),
							'updated_at' => now(),
						]
					);
				}
			}

			// 4.4) Marca PDF como enviado (mantém)
			DB::table('live_pdfs')->where('id', $pdfRow->id)->update([
				'status' => 'sent',
				'sent_at' => now(),
				'updated_at' => now(),
			]);

			return $this->emptyTwiml();
		}

		// 5) Assistente IA do Chat (Piloto Automático com debounce de 6s — exclusivo Minha Mania Matriz)
		try {
			if ($user && \App\Services\Ai\ChatAssistantService::shouldAutoReplyForUser($user, $fromRaw)) {
				$debounceToken = $messageSid !== '' ? $messageSid : (string) \Illuminate\Support\Str::uuid();
				Cache::put("chat_ai_debounce_user_{$user->id}", $debounceToken, now()->addMinutes(2));
				\App\Jobs\ProcessChatAiReplyJob::dispatch($user->id, $debounceToken)->delay(now()->addSeconds(6));
			}
		} catch (\Throwable $e) {
			Log::error('Erro ao agendar resposta IA no Twilio inbound: ' . $e->getMessage());
		}

		return $this->emptyTwiml();
	}	

    // --- MÉTODOS DE APOIO (Atualizados com StatusCallback) ---
	private function sendWhatsappText($to, $body, $userId = null, $liveId = null, $messageType = 'chat')
	{
		$accountSid = (string) config('services.twilio.account_sid', '');
		$authToken  = (string) config('services.twilio.auth_token', '');
		$from       = trim((string) config('services.twilio.whatsapp_from', ''));

		$from = preg_replace('/\s+/', '', $from);
		if ($from !== '' && !str_starts_with($from, 'whatsapp:')) {
			$from = 'whatsapp:' . $from;
		}

		if (empty($accountSid) || empty($authToken) || empty($from)) {
			DB::table('whatsapp_messages')->insert([
				'user_id' => $userId,
				'live_id' => $liveId,
				'direction' => 'outbound',
				'status' => 'failed',
				'message_sid' => null,
				'account_sid' => $accountSid,
				'from' => $from,
				'to' => $to,
				'body' => $body,
				'message_type' => $messageType,
				'failed_reason' => 'Credenciais Twilio ausentes (services.twilio.*)',
				'raw_payload' => null,
				'status_updated_at' => now(),
				'created_at' => now(),
				'updated_at' => now(),
			]);
			return null;
		}

		$statusCallback = rtrim((string) config('app.url'), '/') . '/twilio-status';
		$hasLocalhost = str_contains($statusCallback, 'localhost') || str_contains($statusCallback, '127.0.0.1');

		$payload = [
			'From' => $from,
			'To' => $to,
			'Body' => $body,
		];
		if (!$hasLocalhost) {
			$payload['StatusCallback'] = $statusCallback;
		}

		$resp = Http::withBasicAuth($accountSid, $authToken)
			->asForm()
			->withoutVerifying()
			->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", $payload);

		$respJson = $resp->json();
		$sid = $respJson['sid'] ?? null;

		$status = ($resp->successful() && $sid) ? 'queued' : 'failed';

		$failedReason = null;
		if ($status === 'failed') {
			$errorCode = $respJson['error_code'] ?? $respJson['code'] ?? null;
			$errorMessage = $respJson['message'] ?? $resp->body();
			$failedReason = "HTTP {$resp->status()}: {$errorMessage}" . ($errorCode ? " (code {$errorCode})" : "");
		}

		DB::table('whatsapp_messages')->insert([
			'user_id' => $userId,
			'live_id' => $liveId,
			'direction' => 'outbound',
			'status' => $status,
			'message_sid' => $sid,
			'account_sid' => $accountSid,
			'from' => $from,
			'to' => $to,
			'body' => $body,
			'message_type' => $messageType,
			'failed_reason' => $failedReason,
			'raw_payload' => json_encode($respJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'status_updated_at' => now(),
			'created_at' => now(),
			'updated_at' => now(),
		]);

		return $sid;
	}
	
	private function sendWhatsappMedia($to, $body, $mediaUrl, $userId = null, $liveId = null, $messageType = 'second')
	{
		$accountSid = (string) config('services.twilio.account_sid', '');
		$authToken  = (string) config('services.twilio.auth_token', '');
		$from       = trim((string) config('services.twilio.whatsapp_from', ''));

		$from = preg_replace('/\s+/', '', $from);
		if ($from !== '' && !str_starts_with($from, 'whatsapp:')) {
			$from = 'whatsapp:' . $from;
		}

		if (empty($accountSid) || empty($authToken) || empty($from)) {
			DB::table('whatsapp_messages')->insert([
				'user_id' => $userId,
				'live_id' => $liveId,
				'direction' => 'outbound',
				'status' => 'failed',
				'message_sid' => null,
				'account_sid' => $accountSid,
				'from' => $from,
				'to' => $to,
				'body' => $body,
				'message_type' => $messageType,
				'failed_reason' => 'Credenciais Twilio ausentes (services.twilio.*)',
				'raw_payload' => null,
				'status_updated_at' => now(),
				'created_at' => now(),
				'updated_at' => now(),
			]);
			return null;
		}

		// Se a URL contiver localhost ou 127.0.0.1, substitui pelo host público (ngrok/tunnel) para que a Twilio consiga fazer o download
		if (str_contains($mediaUrl, 'localhost') || str_contains($mediaUrl, '127.0.0.1')) {
			$publicHost = config('app.public_media_url') ?? env('NGROK_URL') ?? env('APP_PUBLIC_URL');
			if ($publicHost) {
				$parsed = parse_url($mediaUrl);
				$mediaUrl = rtrim($publicHost, '/') . ($parsed['path'] ?? '') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
			}
		}

		$statusCallback = rtrim((string) config('app.url'), '/') . '/twilio-status';
		$hasLocalhost = str_contains($statusCallback, 'localhost') || str_contains($statusCallback, '127.0.0.1');

		$payload = [
			'From' => $from,
			'To' => $to,
			'Body' => $body,
			'MediaUrl' => $mediaUrl,
		];
		if (!$hasLocalhost) {
			$payload['StatusCallback'] = $statusCallback;
		}

		$resp = Http::withBasicAuth($accountSid, $authToken)
			->asForm()
			->withoutVerifying()
			->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", $payload);

		$respJson = $resp->json();
		$sid = $respJson['sid'] ?? null;
		$status = ($resp->successful() && $sid) ? 'queued' : 'failed';

		$failedReason = null;
		if ($status === 'failed') {
			$errorCode = $respJson['error_code'] ?? $respJson['code'] ?? null;
			$errorMessage = $respJson['message'] ?? $resp->body();
			$failedReason = "HTTP {$resp->status()}: {$errorMessage}" . ($errorCode ? " (code {$errorCode})" : "");
		}

		DB::table('whatsapp_messages')->insert([
			'user_id' => $userId,
			'live_id' => $liveId,
			'direction' => 'outbound',
			'status' => $status,
			'message_sid' => $sid,
			'account_sid' => $accountSid,
			'from' => $from,
			'to' => $to,
			'body' => $body,
			'media_url' => $mediaUrl ?: null,
			'media_content_type' => $mediaUrl ? 'application/pdf' : null,
			'message_type' => $messageType,
			'failed_reason' => $failedReason,
			'raw_payload' => json_encode($respJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'status_updated_at' => now(),
			'created_at' => now(),
			'updated_at' => now(),
		]);

		return $sid;
	}

    private function logInboundMessage($request, $user, $context)
    {
        $sid = trim((string) $request->input('MessageSid', ''));

        // ADICIONADO: Captura de mídia inbound (Twilio: NumMedia + MediaUrl0/MediaContentType0)
        $numMedia = (int) $request->input('NumMedia', 0);
        $mediaUrl = null;
        $mediaContentType = null;

        if ($numMedia > 0) {
            $mediaUrl = (string) $request->input('MediaUrl0', '');
            $mediaContentType = (string) $request->input('MediaContentType0', '');

            if ($mediaUrl === '') {
                $mediaUrl = null;
            }
            if ($mediaContentType === '') {
                $mediaContentType = null;
            }
        }

        $msgId = DB::table('whatsapp_messages')->insertGetId([
            'user_id' => $user?->id,
            'live_id' => $context['live_id'], // Usa o live_id inferido do contexto
            'direction' => 'inbound',
            'status' => 'received',
            'message_sid' => $sid !== '' ? $sid : null,
            'from' => (string) $request->input('From', ''),
            'to' => (string) $request->input('To', ''),
            'body' => (string) $request->input('Body', ''),
            'message_type' => 'chat',
            'num_media' => $numMedia,  // ADICIONADO
            'media_url' => $mediaUrl,  // ADICIONADO
            'media_content_type' => $mediaContentType,  // ADICIONADO
            'raw_payload' => json_encode($request->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Extrai dados de comprovante automaticamente em background para a Conciliação (imagem/PDF)
        try {
            if ($user && \App\Services\Ai\ChatReceiptExtractorService::isSupportedMedia($mediaUrl, $mediaContentType)) {
                \App\Jobs\ExtractChatReceiptJob::dispatch((int) $msgId);
            }
        } catch (\Throwable $e) {
            Log::warning('Erro ao agendar ExtractChatReceiptJob: ' . $e->getMessage());
        }
    }

    private function detectIntent($body)
    {
        $b = mb_strtolower(trim($body));
        if ($b === 'confirmar' || $b === 'confirmado' || $b === 'revisar e confirmar' || str_contains($b, 'confirm')) return 'confirm';
        if ($b === 'ajuda' || str_contains($b, 'ajud')) return 'help';
        if ($b === 'pdf' || str_contains($b, 'pedido')) return 'pdf';
        return 'unknown';
    }

    private function normalizeDigits($value)
    {
        return preg_replace('/\D+/', '', $value);
    }

    private function normalizeToWhatsapp($fromRaw)
    {
        $digits = EvolutionApiService::normalizeBrazilPhone((string) $fromRaw);
        if (!$digits) return null;
        return 'whatsapp:+' . $digits;
    }

	private function findUsersByPhoneDigits(string $digits)
	{
		$digits = preg_replace('/\D+/', '', $digits);
		if ($digits === '') return collect();

		// normaliza com e sem DDI 55 (preservando DDD 55 quando 10/11 dígitos)
		$without55 = EvolutionApiService::stripBrazilDdi($digits); // ex: DDD+numero
		$with55 = EvolutionApiService::normalizeBrazilPhone($without55);

		$candidates = collect([$digits, $without55, $with55])->filter()->unique()->values()->all();

		// --- variações BR: inserir/remover '9' após DDD (celular) ---
		// aqui trabalhamos no formato sem 55: DDD + numero
		// sem55 tem tipicamente 10 (fixo/antigo) ou 11 (celular novo) dígitos
		$sem55 = $without55;

		if (strlen($sem55) === 10) {
			// DDD(2) + 8 dígitos -> vira DDD + 9 + 8 dígitos
			$ddd = substr($sem55, 0, 2);
			$num = substr($sem55, 2); // 8 dígitos
			$com9 = $ddd . '9' . $num;

			$candidates[] = $com9;
			$candidates[] = '55' . $com9;
		}

		if (strlen($sem55) === 11) {
			// DDD(2) + 9 + 8 dígitos -> remove o 9 se existir na posição correta
			$ddd = substr($sem55, 0, 2);
			$primeiro = substr($sem55, 2, 1);
			$resto = substr($sem55, 3); // 8 dígitos

			if ($primeiro === '9') {
				$sem9 = $ddd . $resto;
				$candidates[] = $sem9;
				$candidates[] = '55' . $sem9;
			}
		}

		$candidates = array_values(array_unique(array_filter($candidates)));

		return User::query()
			->whereIn('whatsapp', $candidates)
			->orWhereIn('phone', $candidates)
			->orWhereIn('telefone_principal', $candidates)
			->get();
	}

	private function findSingleUserByPhoneDigitsOrNull(string $digits)
	{
		$users = $this->findUsersByPhoneDigits($digits);
		if ($users->count() === 1) return $users->first();
		return null;
	}

    private function buildSecondMessage($nome, $tipoCliente, $intent)
    {
        return "Olá, {$nome}! Tudo bem?\n\n😊 Nosso Atendimento aqui é de 8h às 18h! 🌞🌙\nAssim que possível, alguém da equipe vai te chamar!\nDica: Se quiser já ir adiantando o assunto, é só mandar bala! 🔥🚀";
    }

    private function emptyTwiml()
    {
        return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200)
            ->header('Content-Type', 'text/xml');
    }

    private function inferContextFromUser($userId)
    {
        if (!$userId) return ['live_id' => null, 'pedido_id' => null];
        
        // Primeiro, tenta do PDF mais recente (independente do status)
        $row = DB::table('live_pdfs')->where('user_id', $userId)->orderByDesc('id')->first();
        if ($row && $row->live_id) {
            return ['live_id' => $row->live_id, 'pedido_id' => null];
        }
        
        // Se não encontrou PDF, tenta da última mensagem outbound com live_id (ex.: Msg1 enviada)
        $lastOutbound = DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('direction', 'outbound')
            ->whereNotNull('live_id')
            ->orderByDesc('id')
            ->first();
        
        return ['live_id' => $lastOutbound?->live_id, 'pedido_id' => null];
    }


	private function recordPhoneConflict(string $fromRaw, string $digits, $realUsers): void
	{
		$liveId = $this->inferLiveIdFromPhoneDigits($digits);

		DB::table('whatsapp_conflicts')->insert([
			'live_id' => $liveId,
			'from_whatsapp' => $fromRaw,
			'digits' => $digits,
			'matched_user_ids' => implode(',', $realUsers->pluck('id')->all()),
			'matched_user_names' => implode(' | ', $realUsers->pluck('name')->all()),
			'reason' => 'Telefone duplicado no cadastro (inbound bloqueado)',
			'resolved' => 0,
			'created_at' => now(),
			'updated_at' => now(),
		]);

		Log::warning('WHATSAPP_DUPLICATE_PHONE_BLOCKED', [
			'from' => $fromRaw,
			'digits' => $digits,
			'live_id_inferred' => $liveId,
			'matched_user_ids' => $realUsers->pluck('id')->all(),
			'matched_user_names' => $realUsers->pluck('name')->all(),
		]);
	}

	private function inferLiveIdFromPhoneDigits(string $digits): ?int
	{
		$digits = preg_replace('/\D+/', '', $digits);
		if ($digits === '') return null;

		$without55 = EvolutionApiService::stripBrazilDdi($digits);
		$with55 = EvolutionApiService::normalizeBrazilPhone($without55);

		$userIds = User::query()
			->whereIn('whatsapp', array_values(array_unique(array_filter([$digits, $with55, $without55]))))
			->where('id', '<>', 1)
			->pluck('id');

		if ($userIds->isEmpty()) return null;

		return DB::table('live_pdfs')
			->whereIn('user_id', $userIds->all())
			->orderByDesc('id')
			->value('live_id');
	}


    public function status(Request $request)
    {
        Log::info('TWILIO_STATUS_UPDATE', $request->all());
        $messageSid = $request->input('MessageSid');
        $status     = $request->input('MessageStatus');
        $errorCode  = $request->input('ErrorCode');

        if ($messageSid && $status) {
            $existing = DB::table('whatsapp_messages')->where('message_sid', $messageSid)->first();
            if ($existing) {
                $currentStatus = strtolower((string) ($existing->status ?? ''));
                $incomingStatus = strtolower((string) $status);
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

                if (!$ignoreDowngrade) {
                    $updateData = [
                        'status' => $status,
                        'status_updated_at' => now(),
                        'updated_at' => now(),
                    ];
                    if ($errorCode) {
                        $updateData['error_code'] = $errorCode;
                        $updateData['failed_reason'] = "Twilio Error Code: {$errorCode}";
                    }
                    DB::table('whatsapp_messages')->where('id', $existing->id)->update($updateData);
                }
            }
        }
        return response('OK', 200);
    }	
}