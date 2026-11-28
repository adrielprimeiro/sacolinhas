<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EvolutionMessage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EvolutionWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $payload = $request->all();
        $event = $payload['event'] ?? '';

        Log::info('EVOLUTION_WEBHOOK_RECEIVED', ['event' => $event]);

        if ($event === 'qrcode.updated') {
            $this->handleQrCodeUpdated($payload['data'] ?? []);
        } elseif ($event === 'messages.upsert') {
            $this->handleMessageUpsert($payload['data'] ?? []);
        } elseif ($event === 'messages.update') {
            $this->handleMessageUpdate($payload['data'] ?? []);
        } elseif ($event === 'connection.update') {
            $this->handleConnectionUpdate($payload['data'] ?? []);
        }

        return response()->json(['status' => 'success']);
    }

    protected function handleQrCodeUpdated(array $data)
    {
        $qrcode = $data['qrcode'] ?? [];
        $base64 = $qrcode['base64'] ?? null;
        $pairingCode = $qrcode['pairingCode'] ?? null;
        $instance = $qrcode['instance'] ?? 'sacolinhas';

        if ($base64) {
            \Illuminate\Support\Facades\Cache::put('evolution_qr_code_' . $instance, [
                'base64' => $base64,
                'pairingCode' => $pairingCode,
                'updated_at' => now()->toDateTimeString(),
            ], now()->addMinutes(2));
            Log::info('EVOLUTION_QR_CACHED', ['instance' => $instance]);
        }
    }

    protected function handleConnectionUpdate(array $data)
    {
        $state = $data['state'] ?? '';
        $instance = $data['instance'] ?? 'sacolinhas';
        if ($state === 'open' || $state === 'connected') {
            \Illuminate\Support\Facades\Cache::forget('evolution_qr_code_' . $instance);
        }
    }

    protected function handleMessageUpsert(array $data)
    {
        $key = $data['key'] ?? [];
        $fromMe = $key['fromMe'] ?? false;
        $remoteJid = $key['remoteJid'] ?? '';
        $messageId = $key['id'] ?? null;
        $pushName = $data['pushName'] ?? null;

        // Ignora status de broadcast/stories ou grupos
        if (str_contains($remoteJid, '@broadcast') || str_contains($remoteJid, '@g.us')) {
            return;
        }

        if (!$remoteJid) {
            return;
        }

        $originalJid = $remoteJid;
        $altJid = $key['remoteJidAlt'] ?? ($key['senderPn'] ?? null);
        if (str_contains($remoteJid, '@lid')) {
            if (is_string($altJid) && str_ends_with($altJid, '@s.whatsapp.net')) {
                $remoteJid = $altJid;
                $altPhone = preg_replace('/\D+/', '', explode('@', $altJid)[0] ?? '');
                \App\Models\EvolutionContactMapping::updateOrCreate(
                    ['lid' => $originalJid],
                    ['phone' => $altPhone, 'remote_jid' => $altJid, 'name' => $pushName]
                );
                EvolutionMessage::where('remote_jid', $originalJid)->update(['remote_jid' => $remoteJid]);
            } else {
                $resolved = app(\App\Services\Whatsapp\EvolutionApiService::class)->resolveLidToPhoneNumber($remoteJid, $pushName);
                if ($resolved) {
                    $remoteJid = $resolved;
                    // Unifica mensagens antigas que vieram com o @lid cru
                    EvolutionMessage::where('remote_jid', $originalJid)->update(['remote_jid' => $remoteJid]);
                }
            }
        }

        $digits = preg_replace('/\D+/', '', explode('@', $remoteJid)[0] ?? '');

        // Tenta achar usuário cadastrado pelo WhatsApp
        $user = null;
        if (!str_contains($remoteJid, '@lid') && strlen($digits) >= 8) {
            $user = $this->findUserByDigits($digits);
        }

        if ($fromMe) {
            // Mensagem enviada pelo admin/brechó: o pushName no payload do WhatsApp é o nome do aparelho (ex: Adriel).
            // Recuperamos o nome real do contato/destinatário.
            $pushName = $user?->name 
                ?: \App\Models\EvolutionContactMapping::where('remote_jid', $remoteJid)->orWhere('phone', $digits)->value('name')
                ?: EvolutionMessage::where('remote_jid', $remoteJid)->where('direction', 'inbound')->whereNotNull('push_name')->latest('id')->value('push_name');
        } else {
            // Mensagem recebida do contato: salva/atualiza mapeamento com o nome do cliente (apenas se já for @s.whatsapp.net)
            if ($pushName && $remoteJid && !str_contains($remoteJid, '@lid')) {
                \App\Models\EvolutionContactMapping::updateOrCreate(
                    ['remote_jid' => $remoteJid],
                    ['name' => $user?->name ?: $pushName, 'phone' => $digits]
                );
            }
            if ($user?->name) {
                $pushName = $user->name;
            }
        }

        // Extrai texto e anexos da mensagem (incluindo documentWithCaptionMessage e stickerMessage)
        $messageContent = $data['message'] ?? [];
        $docMsg = $messageContent['documentMessage']
            ?? ($messageContent['documentWithCaptionMessage']['message']['documentMessage'] ?? null);

        $body = $messageContent['conversation'] 
            ?? $messageContent['extendedTextMessage']['text'] 
            ?? $messageContent['imageMessage']['caption'] 
            ?? $messageContent['videoMessage']['caption'] 
            ?? ($docMsg['caption'] ?? null)
            ?? '';

        $mediaType = null;
        $mediaUrl = null;

        if (isset($messageContent['imageMessage'])) {
            $mediaType = 'image';
        } elseif (isset($messageContent['stickerMessage'])) {
            $mediaType = 'image';
        } elseif (isset($messageContent['audioMessage'])) {
            $mediaType = 'audio';
        } elseif (isset($messageContent['videoMessage'])) {
            $mediaType = 'video';
        } elseif (!empty($docMsg)) {
            $mediaType = 'document';
        }

        // Ignora eventos internos de protocolo sem texto e sem mídia
        if (trim((string) $body) === '' && !$mediaType) {
            return;
        }

        // Evita duplicatas pelo messageId (ex: mensagens já gravadas pelo sistema/Severino)
        if ($messageId && (EvolutionMessage::where('message_id', $messageId)->exists() || \Illuminate\Support\Facades\Cache::has('evo_api_sent_' . $messageId))) {
            return;
        }

        // Baixa e salva o anexo (imagem, comprovante Pix, áudio, vídeo, PDF) no disco público
        if ($mediaType) {
            $mediaUrl = $this->downloadAndStoreMedia($data, $messageContent, $mediaType, $messageId);
        }

        // Remove base64 gigante do raw_payload antes de gravar no MySQL (já foi salvo no disco)
        $rawPayloadToSave = $data;
        if (isset($rawPayloadToSave['message']['base64'])) {
            unset($rawPayloadToSave['message']['base64']);
        }
        if (isset($rawPayloadToSave['base64'])) {
            unset($rawPayloadToSave['base64']);
        }

        // Verifica se há um contexto de live/teste ativo para este número
        $testCtx = \App\Services\Ai\SeverinoWhatsappAgentService::getTestContextForPhone($remoteJid);
        $isTestSession = !empty($testCtx) && ($testCtx['is_test'] ?? true);
        if ($testCtx && !empty($testCtx['user_id'])) {
            $testUser = User::find($testCtx['user_id']);
            if ($testUser) {
                $user = $testUser;
                $pushName = $isTestSession
                    ? "🧪 [Teste: {$testUser->name}]"
                    : ($pushName ?: $testUser->name);
            }
        }

        // Se a mensagem veio do próprio aparelho conectado (self-chat de teste) digitada manualmente no celular (não enviada pela API),
        // e existe um contexto de TESTE ativo, tratamos como resposta de teste da cliente para o Severino responder!
        $isSelfChatTestReply = false;
        if ($fromMe && $isTestSession && str_ends_with($digits, '84136870')) {
            $isSelfChatTestReply = true;
            $fromMe = false;
        }

        // Se um operador humano respondeu manualmente pelo celular para outro contato, remove do Severino automaticamente
        if ($fromMe && !$isSelfChatTestReply) {
            $curAssign = \App\Services\Ai\SeverinoWhatsappAgentService::getConversationAssignment($remoteJid, $user?->id);
            if (($curAssign['assigned_type'] ?? 'none') === 'severino') {
                \App\Services\Ai\SeverinoWhatsappAgentService::assignConversation($remoteJid, $user?->id, 'none', null, null);
            } else {
                \App\Services\Ai\SeverinoWhatsappAgentService::setSupervisionMode($remoteJid, $user?->id, 'human', 'Operador respondeu pelo celular');
            }
        }

        EvolutionMessage::create([
            'user_id' => $user?->id,
            'remote_jid' => $remoteJid,
            'push_name' => $pushName,
            'direction' => $fromMe ? 'outbound' : 'inbound',
            'status' => $fromMe ? 'sent' : 'received',
            'message_id' => $messageId,
            'from' => $fromMe ? 'evolution' : ($digits ?: $remoteJid),
            'to' => $fromMe ? ($digits ?: $remoteJid) : 'evolution',
            'body' => $body,
            'media_type' => $mediaType,
            'media_url' => $mediaUrl,
            'raw_payload' => $rawPayloadToSave,
        ]);

        // Se é mensagem recebida da cliente (ou simulação de teste), aciona o Severino se estiver ativo na conversa
        if (!$fromMe && trim((string) $body) !== '') {
            try {
                app(\App\Services\Ai\SeverinoWhatsappAgentService::class)->handleIncomingClientMessage(
                    $remoteJid,
                    $user?->id,
                    trim((string) $body)
                );
            } catch (\Throwable $e) {
                Log::error('Erro ao acionar SeverinoWhatsappAgentService no webhook: ' . $e->getMessage());
            }
        }
    }

    protected function handleMessageUpdate(array $data)
    {
        // Evolution API v2.2.3 pode enviar um objeto único com `keyId` ou uma lista de updates
        $updates = array_is_list($data) ? $data : [$data];

        $rank = [
            'failed' => 0,
            'pending' => 1,
            'sent' => 2,
            'delivered' => 3,
            'read' => 4,
        ];

        foreach ($updates as $item) {
            if (!is_array($item)) {
                continue;
            }

            $key = is_array($item['key'] ?? null) ? $item['key'] : [];
            $messageId = $item['keyId'] ?? ($key['id'] ?? ($item['messageId'] ?? null));
            $rawStatus = $item['status'] ?? ($item['update']['status'] ?? '');

            if (!$messageId) {
                continue;
            }

            $mappedStatus = null;
            if (is_numeric($rawStatus)) {
                $mappedStatus = match ((int) $rawStatus) {
                    0 => 'failed',
                    2 => 'sent',
                    3 => 'delivered',
                    4, 5 => 'read',
                    default => null,
                };
            } else {
                $statusStr = strtolower(trim((string) $rawStatus));
                $mappedStatus = match ($statusStr) {
                    'server_ack', 'sent' => 'sent',
                    'delivery_ack', 'delivered' => 'delivered',
                    'read', 'played' => 'read',
                    'error', 'failed' => 'failed',
                    default => null,
                };
            }

            if (!$mappedStatus) {
                continue;
            }

            $msg = EvolutionMessage::where('message_id', $messageId)->first();
            if (!$msg) {
                continue;
            }

            // Evita downgrade de status (ex: um DELIVERY_ACK atrasado nunca rebaixa READ)
            $currentRank = $rank[$msg->status] ?? 1;
            $newRank = $rank[$mappedStatus] ?? 1;
            if ($mappedStatus === 'failed' || $newRank > $currentRank) {
                $msg->status = $mappedStatus;
                $msg->save();
            }
        }
    }

    protected function findUserByDigits(string $digits): ?User
    {
        $digits = ltrim(preg_replace('/\D+/', '', $digits), '0');
        $without55 = (strlen($digits) >= 12 && str_starts_with($digits, '55')) ? substr($digits, 2) : $digits;
        $with55 = (strlen($without55) === 10 || strlen($without55) === 11) ? ('55' . $without55) : $digits;

        $candidates = [$digits, $without55, $with55];

        // Suporte ao 9º dígito brasileiro (WhatsApp frequentemente omite o 9º dígito em DDDs fora de SP/RJ)
        if (strlen($without55) === 10) {
            $with9 = substr($without55, 0, 2) . '9' . substr($without55, 2);
            $candidates[] = $with9;
            $candidates[] = '55' . $with9;
        } elseif (strlen($without55) === 11 && substr($without55, 2, 1) === '9') {
            $without9 = substr($without55, 0, 2) . substr($without55, 3);
            $candidates[] = $without9;
            $candidates[] = '55' . $without9;
        }

        $candidates = array_values(array_unique(array_filter($candidates)));

        return User::whereIn('whatsapp', $candidates)
            ->orWhereIn('phone', $candidates)
            ->first();
    }

    /**
     * Salva anexo recebido via webhook (base64 embutido ou baixado via Evolution API getBase64FromMediaMessage)
     */
    protected function downloadAndStoreMedia(array $data, array $messageContent, string $mediaType, ?string $messageId): ?string
    {
        try {
            $docMsg = $messageContent['documentMessage']
                ?? ($messageContent['documentWithCaptionMessage']['message']['documentMessage'] ?? null);

            $subNode = $messageContent['imageMessage']
                ?? $messageContent['stickerMessage']
                ?? $messageContent['audioMessage']
                ?? $messageContent['videoMessage']
                ?? $docMsg
                ?? [];

            $base64 = $messageContent['base64'] ?? ($data['base64'] ?? null);
            $mimeType = (string) ($subNode['mimetype'] ?? '');
            $origFileName = (string) ($subNode['fileName'] ?? '');

            // Se o webhook não trouxe base64 embutido, baixa descriptografado pela Evolution API
            if (empty($base64) && !empty($data['key']['id'])) {
                $fetched = app(\App\Services\Whatsapp\EvolutionApiService::class)->getMediaBase64($data['key'], false);
                if ($fetched && !empty($fetched['base64'])) {
                    $base64 = $fetched['base64'];
                    if ($mimeType === '' && !empty($fetched['mimetype'])) {
                        $mimeType = $fetched['mimetype'];
                    }
                    if ($origFileName === '' && !empty($fetched['fileName'])) {
                        $origFileName = $fetched['fileName'];
                    }
                }
            }

            if (empty($base64) || !is_string($base64)) {
                return null;
            }

            // Remove prefixo data:...;base64, caso exista
            if (str_starts_with($base64, 'data:') && str_contains($base64, ';base64,')) {
                $base64 = substr($base64, strpos($base64, ';base64,') + 8);
            }

            $binary = base64_decode($base64, true);
            if ($binary === false || $binary === '') {
                return null;
            }

            $ext = $this->resolveExtension($mimeType, $origFileName, $mediaType);
            $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($messageId ?: uniqid('msg_')));
            $dateDir = now()->format('Y-m');
            $relativePath = "evolution_media/inbound/{$dateDir}/{$safeId}.{$ext}";

            \Illuminate\Support\Facades\Storage::disk('public')->put($relativePath, $binary);

            return rtrim((string) config('app.url', 'https://minhamania.net'), '/') . '/storage/' . $relativePath;
        } catch (\Throwable $e) {
            Log::warning('Erro ao salvar anexo inbound da Evolution API: ' . $e->getMessage(), [
                'message_id' => $messageId,
                'media_type' => $mediaType,
            ]);
            return null;
        }
    }

    protected function resolveExtension(string $mimeType, string $origFileName, string $mediaType): string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0] ?? ''));
        $fromMime = match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            'audio/ogg', 'audio/opus' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/aac', 'audio/m4a' => 'm4a',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'text/plain' => 'txt',
            default => null,
        };
        if ($fromMime) {
            return $fromMime;
        }

        $fromName = strtolower(pathinfo($origFileName, PATHINFO_EXTENSION));
        if ($fromName && preg_match('/^[a-z0-9]{2,5}$/', $fromName)) {
            return $fromName;
        }

        return match ($mediaType) {
            'image' => 'jpg',
            'audio' => 'ogg',
            'video' => 'mp4',
            'document' => 'pdf',
            default => 'bin',
        };
    }
}
