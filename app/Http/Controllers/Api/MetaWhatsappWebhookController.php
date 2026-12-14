<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaReceiptJob;
use App\Models\User;
use App\Services\Whatsapp\LiveClosingFiveFlowsService;
use App\Services\Whatsapp\LiveClosingFollowupService;
use App\Services\Whatsapp\MetaWhatsappCloudService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Webhook oficial da WhatsApp Cloud API Direta da Meta.
 * - GET  /api/webhooks/whatsapp-cloud : verificação hub.challenge da Meta Developers
 * - POST /api/webhooks/whatsapp-cloud : recebimento de mensagens, botões interativos, mídias e ticks (sent/delivered/read/failed)
 */
class MetaWhatsappWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $mode      = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token     = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        $expected = (string) config('services.whatsapp_cloud.verify_token', 'minhamania_wa_cloud_2026');

        if ($mode === 'subscribe' && $token !== '' && hash_equals($expected, $token)) {
            Log::info('Meta WhatsApp Cloud Webhook verificado com sucesso.');
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::warning('Meta WhatsApp Cloud Webhook verificação rejeitada.', [
            'mode' => $mode,
            'token_match' => ($token === $expected),
        ]);

        return response('Forbidden', 403);
    }

    public function handle(
        Request $request,
        MetaWhatsappCloudService $cloud,
        LiveClosingFiveFlowsService $flows
    ) {
        $rawBody = $request->getContent();
        if (!$cloud->verifySignature($rawBody, $request->header('X-Hub-Signature-256'))) {
            Log::warning('Meta WhatsApp Cloud Webhook assinatura inválida.');
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $payload = $request->all();
        $entries = $payload['entry'] ?? [];

        foreach ($entries as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];

                // 1) Atualizações de status (sent, delivered, read, failed)
                foreach (($value['statuses'] ?? []) as $st) {
                    $this->processStatusUpdate($st);
                }

                // 2) Mensagens recebidas (texto, clique em botão de template, botão interativo, mídia)
                $contactsMap = [];
                foreach (($value['contacts'] ?? []) as $c) {
                    if (!empty($c['wa_id'])) {
                        $contactsMap[$c['wa_id']] = $c['profile']['name'] ?? null;
                    }
                }

                foreach (($value['messages'] ?? []) as $msg) {
                    $this->processInboundMessage($msg, $contactsMap, $value['metadata'] ?? [], $cloud, $flows);
                }
            }
        }

        return response()->json(['status' => 'ok'], 200);
    }

    protected function processStatusUpdate(array $st): void
    {
        $wamid = (string) ($st['id'] ?? '');
        $status = strtolower((string) ($st['status'] ?? ''));
        if ($wamid === '' || !in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $update = [
            'status' => $status,
            'status_updated_at' => now(),
            'updated_at' => now(),
        ];

        if ($status === 'delivered') {
            $update['delivery_timestamp'] = now();
        } elseif ($status === 'read') {
            $update['read_timestamp'] = now();
        } elseif ($status === 'failed') {
            $err = $st['errors'][0] ?? [];
            $code = (string) ($err['code'] ?? '');
            $title = (string) ($err['title'] ?? ($err['message'] ?? 'Falha na entrega Meta'));
            $details = (string) ($err['error_data']['details'] ?? '');
            $update['error_code'] = $code !== '' ? $code : null;
            $update['failed_reason'] = mb_substr(trim(($code ? "[{$code}] " : '') . $title . ($details ? " ({$details})" : '')), 0, 250);
        }

        DB::table('whatsapp_messages')
            ->where('message_sid', $wamid)
            ->update($update);
    }

    protected function processInboundMessage(
        array $msg,
        array $contactsMap,
        array $metadata,
        MetaWhatsappCloudService $cloud,
        LiveClosingFiveFlowsService $flows
    ): void {
        $wamid = (string) ($msg['id'] ?? '');
        if ($wamid !== '' && DB::table('whatsapp_messages')->where('message_sid', $wamid)->exists()) {
            return; // Idempotência contra retries da Meta
        }

        $fromWaId = MetaWhatsappCloudService::normalizeBrazilPhone((string) ($msg['from'] ?? ''));
        $profileName = $contactsMap[$msg['from'] ?? ''] ?? ($contactsMap[$fromWaId] ?? null);
        $type = strtolower((string) ($msg['type'] ?? 'text'));

        $body = '';
        $buttonText = null;
        $buttonPayload = null;
        $mediaUrl = null;
        $mediaMime = null;
        $mediaPath = null;

        if ($type === 'text') {
            $body = trim((string) ($msg['text']['body'] ?? ''));
        } elseif ($type === 'button') {
            // Clique no botão Quick Reply de um Template (Etapa 1!)
            $buttonText = trim((string) ($msg['button']['text'] ?? ''));
            $buttonPayload = trim((string) ($msg['button']['payload'] ?? $buttonText));
            $body = $buttonText ?: $buttonPayload;
        } elseif ($type === 'interactive') {
            // Clique em botão interativo nativo da Mensagem 2 (Etapa 3!)
            $btnReply = $msg['interactive']['button_reply'] ?? ($msg['interactive']['list_reply'] ?? []);
            $buttonText = trim((string) ($btnReply['title'] ?? ''));
            $buttonPayload = trim((string) ($btnReply['id'] ?? $buttonText));
            $body = $buttonText ?: $buttonPayload;
        } elseif (in_array($type, ['image', 'document', 'audio', 'video', 'sticker'], true)) {
            $mediaNode = $msg[$type] ?? [];
            $mediaId = (string) ($mediaNode['id'] ?? '');
            $body = trim((string) ($mediaNode['caption'] ?? ($mediaNode['filename'] ?? "[{$type}]")));
            if ($mediaId !== '') {
                $downloaded = $cloud->downloadMediaToPublic($mediaId);
                if ($downloaded) {
                    $mediaUrl = $downloaded['url'];
                    $mediaMime = $downloaded['mime'];
                    $mediaPath = $downloaded['path'] ?? null;
                }
            }
        } else {
            $body = "[{$type}]";
        }

        $user = $this->findUserByPhoneDigits($fromWaId);
        $liveId = $user ? $this->inferLatestLiveIdForUser($user->id) : null;

        DB::table('whatsapp_messages')->insert([
            'user_id'            => $user?->id,
            'live_id'            => $liveId,
            'direction'          => 'inbound',
            'status'             => 'received',
            'message_sid'        => $wamid !== '' ? $wamid : null,
            'account_sid'        => 'meta_cloud',
            'from'               => 'whatsapp:+' . $fromWaId,
            'to'                 => 'meta:' . ($metadata['phone_number_id'] ?? $cloud->getPhoneNumberId()),
            'body'               => $body,
            'num_media'          => $mediaUrl ? 1 : 0,
            'media_url'          => $mediaUrl,
            'media_content_type' => $mediaMime,
            'message_type'       => ($type === 'button' || $type === 'interactive') ? 'button' : 'chat',
            'button_text'        => $buttonText,
            'button_payload'     => $buttonPayload,
            'profile_name'       => $profileName,
            'wa_id'              => $fromWaId,
            'raw_payload'        => json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        // Marca como lida no WhatsApp da cliente
        if ($wamid !== '') {
            $cloud->markAsRead($wamid);
        }

        // Espelha mensagens reais recebidas no WhatsApp ao vivo no Chat da Transmissão (quando há live ativa da Matriz)
        // e vincula automaticamente caso a cliente nova informe seu @ (ex: "sou @fulana")!
        app(\App\Services\Live\LiveChatOutboundService::class)->mirrorInboundWhatsappToActiveLive(
            $fromWaId,
            $body,
            $user,
            $profileName,
            $type
        );

        if (!$user) {
            return;
        }

        // Atualiza relógio real da janela de 24h da Meta para a régua pós-live
        app(LiveClosingFollowupService::class)->recordInboundActivity($user->id, $liveId);

        // Roteamento automático de Etapa 1 -> Etapa 2 (Template Quick Reply) e Etapa 2 -> Etapa 3 (Botões Interativos)
        if ($type === 'button') {
            $lowerBtn = mb_strtolower($buttonText . ' ' . $buttonPayload);
            if (str_contains($lowerBtn, 'não vou ficar') || str_contains($lowerBtn, 'nao vou ficar')) {
                $flows->handleInteractiveButtonTap($user->id, $liveId, $fromWaId, 'nao_vou_ficar:' . ($liveId ?: 0));
            } elseif (str_contains($lowerBtn, 'frete') || str_contains($lowerBtn, 'envio')) {
                $flows->handleInteractiveButtonTap($user->id, $liveId, $fromWaId, 'quero_envio:' . ($liveId ?: 0));
            } elseif (str_contains($lowerBtn, 'equipe') || str_contains($lowerBtn, 'ajustar')) {
                $flows->handleInteractiveButtonTap($user->id, $liveId, $fromWaId, 'falar_equipe:' . ($liveId ?: 0));
            } elseif (str_contains($lowerBtn, 'resumo') || str_contains($lowerBtn, 'confirm') || str_contains($lowerBtn, 'revisar')) {
                if ($liveId) {
                    $flows->sendStage2Flow($user->id, $liveId, $fromWaId);
                }
            }
        } elseif ($type === 'interactive' && $buttonPayload) {
            $flows->handleInteractiveButtonTap($user->id, $liveId, $fromWaId, $buttonPayload);
        } elseif ($type === 'text') {
            $norm = mb_strtolower(trim($body));
            if (in_array($norm, ['ver meu resumo', 'revisar e confirmar', 'resumo', 'pdf'], true) && $liveId) {
                $flows->sendStage2Flow($user->id, $liveId, $fromWaId);
            } elseif (preg_match('/^(?:cep\s*:?\s*)?(\d{5})[\s-]?(\d{3})$/i', trim($body), $cepMatch)) {
                $cep8 = $cepMatch[1] . $cepMatch[2];
                $flows->handleCepMessage($user->id, $liveId, $fromWaId, $cep8);
            }
        } elseif (in_array($type, ['image', 'document'], true) && $mediaPath) {
            $mimeLower = strtolower((string) $mediaMime);
            $isImageOrPdf = str_starts_with($mimeLower, 'image/') || str_contains($mimeLower, 'pdf');
            if ($isImageOrPdf) {
                // Trava imediata anti-falso-devedor: enviou imagem/PDF após a live -> pausa régua de cobrança
                app(LiveClosingFollowupService::class)->markPaused(
                    $user->id,
                    $liveId,
                    'receipt_sent',
                    'Cliente enviou imagem/PDF no WhatsApp após a live'
                );
                ProcessMetaReceiptJob::dispatch(
                    $user->id,
                    $liveId,
                    $fromWaId,
                    $mediaPath,
                    (string) $mediaMime,
                    $body !== "[{$type}]" ? $body : null,
                    $wamid !== '' ? $wamid : null
                )->onQueue('whatsapp');
            }
        }
    }

    protected function findUserByPhoneDigits(string $digits): ?User
    {
        $digits = preg_replace('/\D+/', '', $digits);
        if ($digits === '') {
            return null;
        }
        $without55 = str_starts_with($digits, '55') ? substr($digits, 2) : $digits;
        $with55 = '55' . $without55;
        $candidates = [$digits, $without55, $with55];

        if (strlen($without55) === 10) {
            $com9 = substr($without55, 0, 2) . '9' . substr($without55, 2);
            $candidates[] = $com9;
            $candidates[] = '55' . $com9;
        } elseif (strlen($without55) === 11 && substr($without55, 2, 1) === '9') {
            $sem9 = substr($without55, 0, 2) . substr($without55, 3);
            $candidates[] = $sem9;
            $candidates[] = '55' . $sem9;
        }

        $candidates = array_values(array_unique(array_filter($candidates)));

        $users = User::query()
            ->whereIn('whatsapp', $candidates)
            ->orWhereIn('phone', $candidates)
            ->orWhereIn('telefone_principal', $candidates)
            ->get();

        if ($users->count() <= 1) {
            return $users->first();
        }

        // Desambigua pelo usuário com sacolinha/live mais recente
        return $users->sortByDesc(function ($u) {
            return (int) (DB::table('sacolinhas')->where('user_id', $u->id)->max('live_id') ?? 0);
        })->first();
    }

    protected function inferLatestLiveIdForUser(int $userId): ?int
    {
        $fromSacola = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('status', '!=', 'pedido')
            ->whereNotNull('live_id')
            ->orderByDesc('live_id')
            ->value('live_id');

        if ($fromSacola) {
            return (int) $fromSacola;
        }

        $fromPdf = DB::table('live_pdfs')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->value('live_id');

        return $fromPdf ? (int) $fromPdf : null;
    }
}
