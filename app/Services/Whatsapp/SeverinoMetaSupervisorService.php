<?php

namespace App\Services\Whatsapp;

use App\Models\TransacaoExtrato;
use App\Models\User;
use App\Services\ConciliacaoService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Supervisão inteligente do Severino sobre a Meta WhatsApp Cloud API (exclusivo Matriz):
 * 1. Liga via Twilio Voice para o telefone do supervisor quando a cliente clica em "Falar com Equipe".
 * 2. Analisa imagens/PDFs recebidos via Gemini 2.5 Flash Multimodal; se for comprovante de pagamento,
 *    responde de forma natural e segura conforme o contexto exato da conversa.
 */
class SeverinoMetaSupervisorService
{
    protected MetaWhatsappCloudService $cloud;
    protected string $geminiApiKey;
    protected string $geminiBaseUrl = 'https://generativelanguage.googleapis.com/v1beta';

    public function __construct(MetaWhatsappCloudService $cloud)
    {
        $this->cloud = $cloud;
        $this->geminiApiKey = (string) (
            config('services.gemini.paid_api_key')
            ?: (config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''))
        );
    }

    /**
     * Dispara alerta ao supervisor apenas se META_WA_SUPERVISOR_ALERTS_ENABLED=true.
     * Desativado por padrão por decisão operacional (sem ntfy nem alerta no WhatsApp pessoal).
     */
    public function notifyAdminAllChannels(
        int $clientUserId,
        ?int $liveId = null,
        string $reason = 'clicou em Falar com Equipe',
        bool $bypassCooldown = false
    ): array {
        if (!config('services.whatsapp_cloud.supervisor_alerts_enabled', false)) {
            Log::info('SeverinoMetaSupervisor: alertas externos (ntfy/WhatsApp) desativados por configuração.', [
                'client_user_id' => $clientUserId,
                'reason'         => $reason,
            ]);
            return ['success' => true, 'skipped' => 'alerts_disabled'];
        }

        $cooldownKey = "severino_alert_cooldown_{$clientUserId}";
        if (!$bypassCooldown && !Cache::add($cooldownKey, now()->toDateTimeString(), now()->addSeconds(60))) {
            Log::info('SeverinoMetaSupervisor: alerta ignorado por cooldown de 60s.', [
                'client_user_id' => $clientUserId,
            ]);
            return ['success' => true, 'skipped' => 'cooldown'];
        }

        $ntfyRes = $this->sendNtfyAlert($clientUserId, $liveId, $reason);
        $waRes = $this->alertAdminViaWhatsapp($clientUserId, $liveId, $reason, true);

        return [
            'success' => !empty($ntfyRes['success']) || !empty($waRes['success']),
            'ntfy'    => $ntfyRes,
            'wa'      => $waRes,
        ];
    }

    /**
     * Envia notificação push urgente via ntfy.sh para o celular do supervisor (< 1s, custo R$ 0,00).
     */
    public function sendNtfyAlert(
        int $clientUserId,
        ?int $liveId = null,
        string $reason = 'clicou em Falar com Equipe'
    ): array {
        if (!config('services.whatsapp_cloud.supervisor_alerts_enabled', false)) {
            return ['success' => true, 'skipped' => 'alerts_disabled'];
        }

        $topic = trim((string) config('services.whatsapp_cloud.ntfy_topic', ''));
        if ($topic === '') {
            return ['success' => false, 'skipped' => 'ntfy_topic_not_configured'];
        }

        if (!config('services.whatsapp_cloud.supervisor_alerts_enabled', false)) {
            return ['success' => true, 'skipped' => 'alerts_disabled'];
        }

        $client = User::find($clientUserId);
        $clientName = trim((string) ($client?->name ?? "Cliente #{$clientUserId}"));
        $clientPhone = trim((string) ($client?->whatsapp ?: ($client?->phone ?: '')));

        $livePart = $liveId ? " (Live #{$liveId})" : '';
        $body = "A cliente {$clientName} {$reason}{$livePart}."
            . ($clientPhone !== '' ? "\nWhatsApp: {$clientPhone}" : '')
            . "\nToque para abrir o /admin/chat.";

        try {
            $resp = Http::withHeaders([
                'Title'    => 'Falar com Equipe - Minha Mania',
                'Priority' => '5',
                'Tags'     => 'rotating_light,shopping_bags',
                'Click'    => 'https://minhamania.net/admin/chat',
            ])->withBody($body, 'text/plain; charset=utf-8')
              ->timeout(10)
              ->post('https://ntfy.sh/' . rawurlencode($topic));

            if ($resp->successful()) {
                Log::info('SeverinoMetaSupervisor: alerta ntfy enviado com sucesso.', [
                    'topic'          => $topic,
                    'client_user_id' => $clientUserId,
                    'client_name'    => $clientName,
                ]);
                return ['success' => true, 'status' => $resp->status()];
            }

            Log::warning('SeverinoMetaSupervisor: falha ntfy HTTP ' . $resp->status(), [
                'body' => mb_substr($resp->body(), 0, 150),
            ]);
            return ['success' => false, 'error' => 'HTTP ' . $resp->status()];
        } catch (\Throwable $e) {
            Log::warning('SeverinoMetaSupervisor: exceção ntfy: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Envia alerta imediato no WhatsApp do supervisor (+55 48 98413-6870) pelo próprio +55 48 8869-6081
     * quando uma cliente clica em "Falar com Equipe" / "Ajustar Pedido" (ou comprovante suspeito).
     *
     * - Dentro da janela gratuita de 24h do supervisor: envia balão interativo com botão "Abrir Chat Agora" (R$ 0,00).
     * - Fora da janela de 24h: dispara o template oficial UTILITY `alerta_atendimento_equipe` (~R$ 0,04).
     * - NÃO grava em whatsapp_messages para não poluir a lista de clientes do /admin/chat.
     */
    public function alertAdminViaWhatsapp(
        int $clientUserId,
        ?int $liveId = null,
        string $reason = 'clicou em Falar com Equipe',
        bool $bypassCooldown = false
    ): array {
        if (!config('services.whatsapp_cloud.supervisor_alerts_enabled', false)) {
            return ['success' => true, 'skipped' => 'alerts_disabled'];
        }

        $client = User::find($clientUserId);
        $clientName = trim((string) ($client?->name ?? "Cliente #{$clientUserId}"));
        $clientPhone = trim((string) ($client?->whatsapp ?: ($client?->phone ?: '')));

        // Cooldown curto (60s) por cliente para evitar spam por duplo clique
        $cooldownKey = "severino_wa_alert_cooldown_{$clientUserId}";
        if (!$bypassCooldown && !Cache::add($cooldownKey, now()->toDateTimeString(), now()->addSeconds(60))) {
            Log::info('SeverinoMetaSupervisor: alerta WhatsApp ignorado por cooldown de 60s.', [
                'client_user_id' => $clientUserId,
                'client_name'    => $clientName,
            ]);
            return ['success' => true, 'skipped' => 'cooldown'];
        }

        $supervisorRaw = trim((string) config('services.whatsapp_cloud.supervisor_phone', '+5548984136870'));
        $supervisorDigits = MetaWhatsappCloudService::normalizeBrazilPhone($supervisorRaw);
        if (strlen($supervisorDigits) < 10) {
            return ['success' => false, 'error' => 'Telefone do supervisor não configurado.'];
        }

        // Prefere o wa_id real já recebido pela Meta (resolve 9º dígito BR) e checa se janela 24h está aberta
        $suffix8 = substr($supervisorDigits, -8);
        $lastInboundSupervisor = DB::table('whatsapp_messages')
            ->where('account_sid', 'meta_cloud')
            ->where('direction', 'inbound')
            ->whereNotNull('wa_id')
            ->where('wa_id', 'like', "%{$suffix8}")
            ->orderByDesc('id')
            ->first(['wa_id', 'created_at']);

        $targetTo = !empty($lastInboundSupervisor?->wa_id)
            ? preg_replace('/\D+/', '', (string) $lastInboundSupervisor->wa_id)
            : $supervisorDigits;

        $windowOpen = $lastInboundSupervisor
            && !empty($lastInboundSupervisor->created_at)
            && now()->diffInHours(\Carbon\Carbon::parse($lastInboundSupervisor->created_at), true) < 23;

        $liveLabel = $liveId ? "Live #{$liveId}" : 'Atendimento WhatsApp';
        $chatUrl = 'https://minhamania.net/admin/chat';

        // 1) Se janela 24h do supervisor está aberta -> envia mensagem interativa GRÁTIS com botão direto pro chat!
        if ($windowOpen) {
            $body = "A cliente *{$clientName}* {$reason}" . ($liveId ? " (*Live #{$liveId}*)" : '') . "."
                . ($clientPhone !== '' ? "\n📱 WhatsApp: {$clientPhone}" : '')
                . "\n\nToque abaixo para abrir o chat e responder:";

            $res = $this->cloud->sendCtaUrlButton(
                $targetTo,
                $body,
                'Abrir Chat Agora',
                $chatUrl,
                '🚨 Falar com Equipe',
                'Supervisão Severino • Minha Mania'
            );

            if (!empty($res['success'])) {
                Log::info('SeverinoMetaSupervisor: alerta WhatsApp (janela 24h grátis) enviado.', [
                    'to'             => $targetTo,
                    'message_id'     => $res['message_id'] ?? null,
                    'client_user_id' => $clientUserId,
                    'client_name'    => $clientName,
                    'live_id'        => $liveId,
                ]);
                return array_merge($res, ['mode' => 'free_24h_window']);
            }

            // Se falhou por janela expirada (131047), cai para o template abaixo
            Log::warning('SeverinoMetaSupervisor: envio livre falhou, tentando template oficial.', [
                'error' => $res['error'] ?? null,
            ]);
        }

        // 2) Fora da janela de 24h (ou fallback) -> Template oficial UTILITY `alerta_atendimento_equipe`
        $alertTemplate = (string) config('services.whatsapp_cloud.alert_template', 'alerta_atendimento_equipe');
        $tplRes = $this->cloud->sendTemplate(
            $targetTo,
            $alertTemplate,
            [$clientName, $liveLabel],
            'pt_BR'
        );

        Log::info('SeverinoMetaSupervisor: alerta WhatsApp via template oficial.', [
            'success'        => !empty($tplRes['success']),
            'to'             => $targetTo,
            'template'       => $alertTemplate,
            'message_id'     => $tplRes['message_id'] ?? null,
            'error'          => $tplRes['error'] ?? null,
            'client_user_id' => $clientUserId,
        ]);

        return array_merge($tplRes, ['mode' => 'utility_template']);
    }

    /**
     * Dispara uma ligação de voz real (Twilio Voice) para o telefone do supervisor (mantido como opção).
     */
    public function callAdminForTeamSupport(
        int $clientUserId,
        ?int $liveId = null,
        string $reason = 'clicou em Falar com Equipe',
        bool $bypassCooldown = false
    ): array {
        if (!config('services.whatsapp_cloud.supervisor_alerts_enabled', false)) {
            return ['success' => true, 'skipped' => 'alerts_disabled'];
        }

        $client = User::find($clientUserId);
        $clientName = trim((string) ($client?->name ?? "Cliente #{$clientUserId}"));

        // Cooldown de 3 minutos por cliente para evitar ligações repetidas por duplo clique
        $cooldownKey = "severino_voice_call_cooldown_{$clientUserId}";
        if (!$bypassCooldown && !Cache::add($cooldownKey, now()->toDateTimeString(), now()->addMinutes(3))) {
            Log::info('SeverinoMetaSupervisor: ligação ignorada por cooldown de 3 min.', [
                'client_user_id' => $clientUserId,
                'client_name'    => $clientName,
            ]);
            return ['success' => true, 'skipped' => 'cooldown'];
        }

        $sid = trim((string) config('services.twilio.account_sid', ''));
        $token = trim((string) config('services.twilio.auth_token', ''));
        $fromRaw = trim((string) (
            config('services.twilio.voice_from')
            ?: config('services.twilio.whatsapp_from', '')
        ));
        $from = preg_replace('/^whatsapp:/i', '', $fromRaw);

        $toRaw = trim((string) config('services.whatsapp_cloud.supervisor_phone', '+5548984136870'));
        $toDigits = MetaWhatsappCloudService::normalizeBrazilPhone($toRaw);
        $to = '+' . $toDigits;

        if ($sid === '' || $token === '' || $from === '' || strlen($toDigits) < 12) {
            Log::warning('SeverinoMetaSupervisor: Twilio Voice não configurado para ligação.', [
                'has_sid' => $sid !== '',
                'has_from' => $from !== '',
                'to' => $to,
            ]);
            return ['success' => false, 'error' => 'Configuração Twilio Voice incompleta.'];
        }

        $safeName = htmlspecialchars($clientName, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $livePart = $liveId ? " na Live {$liveId}" : '';
        $safeReason = htmlspecialchars($reason, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $twiml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Response>'
            . '<Say voice="Polly.Camila" language="pt-BR">'
            . "Olá Adriel, aqui é o Severino da Minha Mania. "
            . "A cliente {$safeName} {$safeReason}{$livePart} no WhatsApp. "
            . "Acesse o chat do painel para atender. "
            . "Repetindo: cliente {$safeName} aguardando atendimento no WhatsApp."
            . '</Say>'
            . '</Response>';

        try {
            $resp = Http::withBasicAuth($sid, $token)
                ->asForm()
                ->timeout(20)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Calls.json", [
                    'To'      => $to,
                    'From'    => $from,
                    'Twiml'   => $twiml,
                    'Timeout' => 25,
                ]);

            $json = $resp->json() ?? [];
            $callSid = $json['sid'] ?? null;

            if ($resp->successful() && $callSid) {
                Log::info('SeverinoMetaSupervisor: ligação Twilio disparada com sucesso.', [
                    'call_sid'       => $callSid,
                    'to'             => $to,
                    'from'           => $from,
                    'client_user_id' => $clientUserId,
                    'client_name'    => $clientName,
                    'live_id'        => $liveId,
                ]);
                return [
                    'success'  => true,
                    'call_sid' => $callSid,
                    'to'       => $to,
                    'status'   => $json['status'] ?? 'queued',
                ];
            }

            Log::error('SeverinoMetaSupervisor: falha ao iniciar ligação Twilio.', [
                'http' => $resp->status(),
                'body' => $resp->body(),
                'to'   => $to,
            ]);
            return [
                'success' => false,
                'error'   => $json['message'] ?? ('HTTP ' . $resp->status()),
            ];
        } catch (\Throwable $e) {
            Log::error('SeverinoMetaSupervisor: exceção na ligação Twilio: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Analisa uma imagem ou PDF enviado pela cliente usando Gemini 2.5 Flash Multimodal.
     * - Se NÃO for comprovante de pagamento (ex: foto de produto, dúvida), não responde (deixa para humano).
     * - Se FOR comprovante de pagamento, responde de acordo com o contexto exato da conversa.
     */
    public function handleInboundReceiptMedia(
        int $userId,
        ?int $liveId,
        string $fromWaId,
        string $relativePath,
        string $mimeType,
        ?string $caption = null,
        ?string $wamid = null,
        bool $dryRun = false
    ): array {
        if ($this->geminiApiKey === '') {
            Log::warning('SeverinoMetaSupervisor: GEMINI_API_KEY ausente para leitura de comprovante.');
            return ['success' => false, 'handled' => false, 'error' => 'Gemini API key ausente.'];
        }

        if ($wamid && !$dryRun && !Cache::add("severino_receipt_wamid_" . md5($wamid), true, now()->addHours(24))) {
            return ['success' => true, 'handled' => false, 'skipped' => 'duplicate_wamid'];
        }

        $absPath = storage_path('app/public/' . ltrim($relativePath, '/'));
        if (!is_file($absPath) || !is_readable($absPath)) {
            return ['success' => false, 'handled' => false, 'error' => 'Arquivo de mídia não encontrado.'];
        }

        $fileSize = (int) filesize($absPath);
        if ($fileSize <= 0 || $fileSize > 8 * 1024 * 1024) {
            return ['success' => false, 'handled' => false, 'error' => 'Arquivo vazio ou maior que 8MB.'];
        }

        $cleanMime = strtolower(trim(explode(';', $mimeType)[0]));
        $allowedMimes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'application/pdf'];
        if (!in_array($cleanMime, $allowedMimes, true)) {
            return ['success' => true, 'handled' => false, 'skipped' => 'unsupported_mime'];
        }
        if ($cleanMime === 'image/jpg') {
            $cleanMime = 'image/jpeg';
        }

        $user = User::find($userId);
        if (!$user) {
            return ['success' => false, 'handled' => false, 'error' => 'Usuário não encontrado.'];
        }

        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $context = $this->buildReceiptConversationContext($user, $liveId);

        $analysis = $this->analyzeReceiptWithGemini($absPath, $cleanMime, $primeiroNome, $caption, $context);
        if (empty($analysis['success'])) {
            return ['success' => false, 'handled' => false, 'error' => $analysis['error'] ?? 'Falha Gemini'];
        }

        $data = $analysis['data'];
        $isReceipt = !empty($data['is_receipt']);
        $confidence = strtolower((string) ($data['confidence'] ?? 'low'));

        Log::info('SeverinoMetaSupervisor: análise de mídia concluída.', [
            'user_id'    => $userId,
            'is_receipt' => $isReceipt,
            'confidence' => $confidence,
            'amount'     => $data['amount_formatted'] ?? null,
            'recipient'  => $data['recipient_name'] ?? null,
            'matches'    => $data['recipient_matches_store'] ?? null,
            'intent'     => $data['context_intent'] ?? null,
        ]);

        // Trava de segurança: só responde automaticamente se for comprovante com confiança média/alta
        if (!$isReceipt || $confidence === 'low') {
            return [
                'success'  => true,
                'handled'  => false,
                'analysis' => $data,
                'reason'   => 'not_a_receipt',
            ];
        }

        $replyText = trim((string) ($data['reply_text'] ?? ''));
        if ($replyText === '') {
            return ['success' => false, 'handled' => false, 'analysis' => $data, 'error' => 'Resposta vazia'];
        }

        // Converte qualquer **negrito** markdown para *negrito* nativo do WhatsApp
        $replyText = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $replyText);

        // Conferência em tempo real no extrato bancário (Banco Inter) quando é um comprovante válido para a loja
        $bankMatch = null;
        $amountNum = isset($data['amount']) && is_numeric($data['amount']) ? (float) $data['amount'] : 0.0;
        $recipientOk = !isset($data['recipient_matches_store']) || $data['recipient_matches_store'] !== false;
        $amountIsShort = !empty($data['amount_is_short']);

        if ($recipientOk && !$amountIsShort && $amountNum > 0) {
            $bankMatch = $this->verifyReceiptInBankStatement(
                $user,
                $amountNum,
                isset($data['payer_name']) ? (string) $data['payer_name'] : null
            );

            if ($bankMatch) {
                $valorFmt = 'R$ ' . number_format($amountNum, 2, ',', '.');
                $intent = (string) ($data['context_intent'] ?? 'pagamento_geral');
                $vencimentoFmt = (string) ($context['sacolinha_vencimento_fmt'] ?? now()->addDays(30)->format('d/m'));

                if ($intent === 'quitar_e_enviar') {
                    $replyText = "Obrigado, *{$primeiroNome}*! 💖 Pagamento de *{$valorFmt}* confirmado! "
                        . "Nossa equipe já vai separar e preparar o envio da sua caixinha! 📦";
                } elseif ($intent === 'clube_mania') {
                    $replyText = "Obrigado, *{$primeiroNome}*! 💖 Pagamento de *{$valorFmt}* confirmado! "
                        . "Suas peças já estão garantidas e ficarão na sua sacolinha do Clube até o dia *{$vencimentoFmt}*! 👑🛍️";
                } else {
                    $replyText = "Obrigado, *{$primeiroNome}*! 💖 Pagamento de *{$valorFmt}* confirmado! "
                        . "Seus itens ficarão guardadinhos na sua sacolinha até o dia *{$vencimentoFmt}*! 🛍️";
                }
            }
        }

        if ($dryRun) {
            return [
                'success'    => true,
                'handled'    => true,
                'dry_run'    => true,
                'analysis'   => $data,
                'bank_match' => $bankMatch,
                'reply_text' => $replyText,
            ];
        }

        $sendRes = $this->cloud->sendText($fromWaId, $replyText, false);

        // Registra no histórico oficial (/admin/chat)
        try {
            $status = !empty($sendRes['success']) ? 'sent' : 'failed';
            DB::table('whatsapp_messages')->insert([
                'user_id'           => $userId,
                'live_id'           => $liveId,
                'direction'         => 'outbound',
                'status'            => $status,
                'error_code'        => $sendRes['error_code'] ?? null,
                'message_sid'       => $sendRes['message_id'] ?? null,
                'account_sid'       => 'meta_cloud',
                'from'              => 'meta:' . $this->cloud->getPhoneNumberId(),
                'to'                => 'whatsapp:+' . MetaWhatsappCloudService::normalizeBrazilPhone($fromWaId),
                'body'              => $replyText,
                'message_type'      => 'chat',
                'wa_id'             => MetaWhatsappCloudService::normalizeBrazilPhone($fromWaId),
                'failed_reason'     => $status === 'failed' ? mb_substr((string) ($sendRes['error'] ?? 'Falha envio Severino'), 0, 250) : null,
                'raw_payload'       => json_encode([
                    'severino_receipt_analysis' => $data,
                    'bank_statement_match'      => $bankMatch,
                    'meta_send'                 => $sendRes['raw'] ?? $sendRes,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at' => now(),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('SeverinoMetaSupervisor: erro ao gravar resposta de comprovante: ' . $e->getMessage());
        }

        // Se o comprovante parece ter sido pago para OUTRO destinatário, alerta o supervisor!
        if (isset($data['recipient_matches_store']) && $data['recipient_matches_store'] === false) {
            $this->notifyAdminAllChannels($userId, $liveId, 'enviou um comprovante com destinatário diferente');
        } elseif (!empty($sendRes['success'])) {
            // Se a cliente pagou direto sem clicar em "Guardar Sacolinha" (contexto de manter sacolinha / pagamento geral / clube),
            // dispara o convite único da loja no tamanho dela (deduplicado por live/24h)!
            $intent = (string) ($data['context_intent'] ?? 'pagamento_geral');
            if (in_array($intent, ['manter_sacolinha', 'clube_mania', 'pagamento_geral'], true)) {
                app(LiveClosingFiveFlowsService::class)->maybeSendPostReceiptSizeUpsell($userId, $liveId, $fromWaId);
            }
        }

        return [
            'success'    => !empty($sendRes['success']),
            'handled'    => true,
            'message_id' => $sendRes['message_id'] ?? null,
            'analysis'   => $data,
            'reply_text' => $replyText,
        ];
    }

    /**
     * Reúne histórico recente do WhatsApp + situação real da sacolinha e carteira da cliente.
     */
    protected function buildReceiptConversationContext(User $user, ?int $liveId): array
    {
        $recentMsgs = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->where('account_sid', 'meta_cloud')
            ->orderByDesc('id')
            ->limit(12)
            ->get(['direction', 'message_type', 'button_text', 'button_payload', 'body', 'created_at'])
            ->reverse()
            ->values();

        $history = [];
        foreach ($recentMsgs as $m) {
            $who = $m->direction === 'inbound' ? 'CLIENTE' : 'LOJA';
            $txt = trim((string) ($m->button_text ?: $m->body));
            if ($txt === '') {
                continue;
            }
            $history[] = "[{$m->created_at}] {$who}: " . mb_substr($txt, 0, 350);
        }

        $sacola = DB::table('sacolinhas')
            ->where('user_id', $user->id)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as qtd, COALESCE(SUM(COALESCE(quantity,1) * COALESCE(price,0)), 0) as total, MIN(add_at) as abertura')
            ->first();

        $saldoCarteira = (float) (DB::table('conta_corrente')
            ->where('user_id', $user->id)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0);

        $isClube = DB::table('clube_assinaturas')
            ->where('user_id', $user->id)
            ->where('status', 'ativa')
            ->exists();

        $aberturaCarbon = !empty($sacola?->abertura) ? Carbon::parse($sacola->abertura) : now();

        return [
            'cliente_nome'             => $user->name,
            'live_id'                  => $liveId,
            'clube_mania'              => $isClube,
            'sacolinha_qtd_pecas'      => (int) ($sacola?->qtd ?? 0),
            'sacolinha_valor'          => round((float) ($sacola?->total ?? 0), 2),
            'sacolinha_abertura_fmt'   => $aberturaCarbon->format('d/m/Y'),
            'sacolinha_vencimento_fmt' => $aberturaCarbon->copy()->addDays(30)->format('d/m'),
            'saldo_carteira'           => round($saldoCarteira, 2),
            'cep_cadastrado'           => $user->cep ?: null,
            'ultimas_mensagens'        => $history,
        ];
    }

    /**
     * Confere em tempo real se o PIX/entrada do comprovante já caiu no extrato bancário (Banco Inter).
     * Se ainda não estiver em transacoes_extrato, sincroniza os últimos 2 dias do Inter na hora.
     */
    public function verifyReceiptInBankStatement(User $user, float $amount, ?string $payerName = null): ?array
    {
        if ($amount <= 0) {
            return null;
        }

        $match = $this->findMatchingBankTransaction($user, $amount, $payerName);
        if ($match) {
            return $match;
        }

        // Ainda não apareceu no banco local: consulta o extrato do Banco Inter em tempo real (ontem e hoje)
        try {
            $conciliacao = app(ConciliacaoService::class);
            $start = now()->subDay()->toDateString();
            $end = now()->toDateString();
            $conciliacao->sincronizarBancoInter($start, $end);
        } catch (\Throwable $e) {
            Log::warning('SeverinoMetaSupervisor: falha ao sincronizar extrato Inter em tempo real: ' . $e->getMessage());
            return null;
        }

        return $this->findMatchingBankTransaction($user, $amount, $payerName);
    }

    protected function findMatchingBankTransaction(User $user, float $amount, ?string $payerName = null): ?array
    {
        $candidates = TransacaoExtrato::where('tipo', 'entrada')
            ->where('data', '>=', now()->subDays(2)->startOfDay())
            ->whereRaw('ABS(valor - ?) <= 0.01', [round($amount, 2)])
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'origem', 'data', 'valor', 'descricao', 'status']);

        if ($candidates->isEmpty()) {
            return null;
        }

        $tokens = $this->extractNameTokens(trim((string) $user->name . ' ' . (string) $payerName));

        foreach ($candidates as $tx) {
            $descNorm = Str::upper(Str::ascii((string) $tx->descricao));
            foreach ($tokens as $tok) {
                if (str_contains($descNorm, $tok)) {
                    return [
                        'id'        => $tx->id,
                        'origem'    => $tx->origem,
                        'data'      => (string) $tx->data,
                        'valor'     => (float) $tx->valor,
                        'descricao' => $tx->descricao,
                        'status'    => $tx->status,
                    ];
                }
            }
        }

        return null;
    }

    protected function extractNameTokens(string $raw): array
    {
        $norm = Str::upper(Str::ascii($raw));
        $parts = preg_split('/[^A-Z]+/', $norm) ?: [];
        $stop = ['DAS', 'DOS', 'COM', 'PARA', 'LTDA', 'MEI', 'PIX'];
        $tokens = [];
        foreach ($parts as $p) {
            if (strlen($p) >= 3 && !in_array($p, $stop, true)) {
                $tokens[] = $p;
            }
        }
        return array_values(array_unique($tokens));
    }

    /**
     * Chama o Gemini 2.5 Flash Multimodal com o arquivo (imagem/PDF) + contexto real da conversa.
     */
    protected function analyzeReceiptWithGemini(
        string $absPath,
        string $mimeType,
        string $primeiroNome,
        ?string $caption,
        array $context
    ): array {
        $base64Data = base64_encode((string) file_get_contents($absPath));

        $prompt = "Você é o Severino, supervisor de atendimento da loja *Minha Mania* (também conhecida nos dados bancários como *Mania de Melissa*, *Eloalef Comercio*, *Grasielle França Correa*, *Adriel Correa*, chave PIX `mania@maniademelissa.com`).\n\n"
            . "Sua tarefa tem 2 etapas rigorosas:\n"
            . "ETAPA 1 — IDENTIFICAÇÃO: Analise a imagem/PDF anexada e diga com precisão se é um **comprovante real de pagamento** (PIX, transferência bancária, TED, boleto pago ou comprovante de cartão/link de pagamento).\n"
            . "- Se for foto de roupa, Melissa, print de conversa, foto de catálogo, dúvida, etiqueta ou qualquer coisa que NÃO seja comprovante de pagamento, retorne `is_receipt: false`.\n\n"
            . "ETAPA 2 — RESPOSTA CONTEXTUAL (SOMENTE se `is_receipt: true`):\n"
            . "Leia atentamente o histórico recente da conversa da cliente *{$primeiroNome}* e os dados da sacolinha abaixo para identificar EXATAMENTE o que ela combinou (manter na sacolinha, quitar e enviar com frete, regularizar pendência, Clube Mania, ou pagamento geral).\n\n"
            . "REGRAS INVIOLÁVEIS PARA `reply_text`:\n"
            . "1. Use português natural, simpático e curto (máximo 3 a 4 linhas), com formatação nativa do WhatsApp (*negrito* com 1 asterisco só, NUNCA use **dois asteriscos**).\n"
            . "2. Cite o valor exato lido no comprovante (ex: *R$ 145,00*).\n"
            . "3. NUNCA diga que o pagamento já foi 'baixado no sistema' ou 'aprovado automaticamente' — sempre diga que recebemos o comprovante e nossa equipe vai conferir no extrato.\n"
            . "4. Adapte a ação ao CONTEXTO EXATO da conversa:\n"
            . "   - Se no histórico ela clicou em *Quitar e Enviar* / *Fechar e Enviar* / *Envio imediato* / recebeu cotação de frete: confirme o recebimento do comprovante de *R$ XX,XX* e avise que vamos conferir no extrato para já separar e preparar o envio da caixinha dela! 📦\n"
            . "   - Se no histórico ela clicou em *Manter Sacolinha* / *Guardar Sacolinha* / *Abrir Sacolinha* / *Quitar*: confirme o recebimento do comprovante de *R$ XX,XX* e avise que vamos conferir no extrato e deixar as peças separadinhas na sacolinha dela! 🛍️\n"
            . "   - Se no histórico ela estava em *Pendências / Regularizar*: agradeça a regularização de *R$ XX,XX* e avise que nossa equipe vai conferir no extrato e liberar as peças dela! 💛\n"
            . "   - Se for *Clube Mania*: confirme o recebimento de *R$ XX,XX* e mencione a sacolinha/envio do Clube! 👑\n"
            . "   - Se NÃO estiver claro no histórico se ela quer guardar na sacolinha ou pedir envio agora: confirme o recebimento de *R$ XX,XX* e pergunte gentilmente se ela prefere guardar na sacolinha ou já pedir o envio.\n"
            . "5. CONFERÊNCIA DE VALOR E DESTINATÁRIO:\n"
            . "   - Compare o valor do comprovante com o Valor Total mencionado nas últimas mensagens da LOJA (se houver). Se o valor do comprovante for claramente MENOR que o total combinado (diferença > R$ 1,00), ainda agradeça o comprovante de *R$ XX,XX*, mas mencione de forma educada que notou a diferença de valor e que nossa equipe vai conferir direitinho com ela.\n"
            . "   - Se o destinatário legível no comprovante claramente NÃO for a Minha Mania / Mania de Melissa / Eloalef / Grasielle / Adriel (marque `recipient_matches_store: false`), avise gentilmente que parece ter sido feito para outro destinatário e que nossa equipe vai verificar com ela.\n"
            . "6. NUNCA invente prazos de entrega, descontos, códigos de rastreio ou informações que não estão no contexto.\n\n"
            . "LEGENDA ENVIADA PELA CLIENTE COM A MÍDIA: " . ($caption ?: '(sem legenda)') . "\n\n"
            . "CONTEXTO REAL DA CLIENTE:\n"
            . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
            . "Retorne APENAS um JSON válido com esta estrutura exata:\n"
            . '{"is_receipt": boolean, "confidence": "high"|"medium"|"low", "payment_method": string|null, "amount": number|null, "amount_formatted": string|null, "payer_name": string|null, "recipient_name": string|null, "recipient_matches_store": boolean|null, "amount_is_short": boolean, "context_intent": "manter_sacolinha"|"quitar_e_enviar"|"regularizar_pendencia"|"clube_mania"|"pagamento_geral", "reply_text": string}';

        $models = ['gemini-2.5-flash', 'gemini-2.0-flash'];
        $lastErr = 'Nenhum modelo Gemini respondeu.';

        foreach ($models as $model) {
            try {
                $url = "{$this->geminiBaseUrl}/models/{$model}:generateContent?key={$this->geminiApiKey}";
                $payload = [
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                [
                                    'inline_data' => [
                                        'mime_type' => $mimeType,
                                        'data'      => $base64Data,
                                    ],
                                ],
                                [
                                    'text' => $prompt,
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'temperature'      => 0.15,
                        'maxOutputTokens'  => 700,
                        'responseMimeType' => 'application/json',
                    ],
                ];

                $resp = Http::timeout(35)->post($url, $payload);
                if (!$resp->successful()) {
                    $lastErr = "HTTP {$resp->status()}: " . mb_substr($resp->body(), 0, 200);
                    Log::warning("SeverinoMetaSupervisor Gemini ({$model}) erro: {$lastErr}");
                    continue;
                }

                $rawText = (string) ($resp->json('candidates.0.content.parts.0.text') ?? '');
                $cleanJson = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $rawText));
                $decoded = json_decode($cleanJson, true);

                if (is_array($decoded) && array_key_exists('is_receipt', $decoded)) {
                    return ['success' => true, 'data' => $decoded, 'model' => $model];
                }

                $lastErr = 'JSON inválido retornado pelo Gemini: ' . mb_substr($rawText, 0, 180);
            } catch (\Throwable $e) {
                $lastErr = $e->getMessage();
                Log::error("SeverinoMetaSupervisor Gemini ({$model}) exceção: {$lastErr}");
            }
        }

        return ['success' => false, 'error' => $lastErr];
    }
}
