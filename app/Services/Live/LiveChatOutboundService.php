<?php

namespace App\Services\Live;

use App\Http\Controllers\Admin\LiveChatController;
use App\Models\Live;
use App\Models\LiveMessage;
use App\Models\User;
use App\Services\YouTube\YouTubeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Orquestra exclusivamente para a Matriz (Minha Mania):
 * 1) Auto-início das capturas de chat ao abrir uma live (TikTok 3001, Instagram 3002, YouTube API oficial);
 * 2) Polling oficial do chat ao vivo do YouTube (sem precisar deixar aba aberta no navegador);
 * 3) Envio de mensagens nos chats da live (YouTube via API oficial + fila para Extensão Chrome no Instagram/TikTok);
 * 4) Aviso automático quando cliente nova (sem telefone) é vinculada a uma peça na live (máx 1x por cliente/live);
 * 5) Espelhamento em tempo real das mensagens do WhatsApp Oficial (+55 48 8869-6081) no chat da live + auto-vínculo por @.
 */
class LiveChatOutboundService
{
    public const WHATSAPP_DISPLAY = '(48) 98869-6081';

    protected YouTubeService $youtubeService;

    public function __construct(YouTubeService $youtubeService)
    {
        $this->youtubeService = $youtubeService;
    }

    /**
     * Garante que as capturas sejam iniciadas automaticamente ao abrir uma live ativa no Chat da Transmissão.
     */
    public function startCapturesForLive(Live $live, bool $respectManualStop = true): array
    {
        if (!empty($live->brecho_id) && (int) $live->brecho_id > 1) {
            return ['started' => false, 'reason' => 'partner_brecho'];
        }

        $isLiveActive = ((int) $live->ativo === 1 && is_null($live->encerrada_em));
        if (!$isLiveActive) {
            return ['started' => false, 'reason' => 'live_inactive'];
        }

        // Evita re-disparar conexões Node a cada refresh de tela (throttle de 20s por live)
        $pingKey = "live_autostart_ping:{$live->id}";
        $shouldPingDaemons = Cache::add($pingKey, 1, now()->addSeconds(20));

        Cache::forget('live_capture_paused');

        $status = [
            'started'   => true,
            'instagram' => 'skipped',
            'tiktok'    => 'skipped',
            'youtube'   => 'skipped',
        ];

        // 1) Instagram (serviço Puppeteer 3002 + extensão Chrome)
        if (!$respectManualStop || !Cache::get('instagram_capture_stopped', false)) {
            Cache::forget('instagram_capture_stopped');
            Cache::put('insta_capture_active', true, 86400);
            $status['instagram'] = 'enabled';
            if ($shouldPingDaemons) {
                $this->pingNodeConnect(3002, 'de_minha_mania');
            }
        }

        // 2) TikTok (serviço Node 3001 — sem precisar de navegador!)
        if (!$respectManualStop || !Cache::get('tiktok_capture_stopped', false)) {
            Cache::forget('tiktok_capture_stopped');
            Cache::put('tiktok_capture_active', true, 86400);
            $status['tiktok'] = 'enabled';
            if ($shouldPingDaemons) {
                $this->pingNodeConnect(3001, '_minhamania');
            }
        }

        // 3) YouTube (API oficial do Google — sem precisar de navegador!)
        if (!$respectManualStop || !Cache::get('youtube_capture_stopped', false)) {
            Cache::forget('youtube_capture_stopped');
            Cache::put('youtube_capture_active', true, 86400);
            $broadcast = $this->youtubeService->findActiveLiveBroadcast(false);
            $status['youtube'] = $broadcast ? ('connected:' . ($broadcast['video_id'] ?? 'live')) : 'watching';
        }

        return $status;
    }

    /**
     * Faz polling oficial do YouTube Live Chat (com throttle seguro de 8s para proteger cota diária do Google)
     * e grava as mensagens novas em `live_messages` sem duplicar caso a extensão do Chrome também esteja aberta.
     */
    public function pollYoutubeLiveChatIfDue(Live $live): array
    {
        if (!empty($live->brecho_id) && (int) $live->brecho_id > 1) {
            return ['polled' => false, 'reason' => 'partner'];
        }

        if ((int) $live->ativo !== 1 || !is_null($live->encerrada_em)) {
            return ['polled' => false, 'reason' => 'inactive'];
        }

        if (Cache::get('youtube_capture_stopped', false) || Cache::get('live_capture_paused', false)) {
            return ['polled' => false, 'reason' => 'stopped'];
        }

        $throttleKey = "yt_live_poll_throttle:{$live->id}";
        if (!Cache::add($throttleKey, 1, now()->addSeconds(8))) {
            return ['polled' => false, 'reason' => 'throttled'];
        }

        try {
            $broadcast = $this->youtubeService->findActiveLiveBroadcast(false);
            if (!$broadcast || empty($broadcast['live_chat_id'])) {
                return ['polled' => false, 'reason' => 'no_active_broadcast'];
            }

            $liveChatId = (string) $broadcast['live_chat_id'];
            $videoId = (string) ($broadcast['video_id'] ?? '');
            $hostAccount = $videoId !== '' ? ('yt_' . $videoId) : 'youtube_api';

            $tokenKey = "yt_live_page_token:{$live->id}:{$liveChatId}";
            $pageToken = Cache::get($tokenKey);

            $res = $this->youtubeService->fetchLiveChatMessages($liveChatId, $pageToken);
            if (empty($res['success'])) {
                // Se o liveChatId expirou ou a live foi trocada, limpa cache do broadcast
                if (!empty($res['chat_ended'])) {
                    Cache::forget('yt_active_broadcast_v1');
                }
                return ['polled' => false, 'reason' => 'api_error', 'error' => $res['message'] ?? null];
            }

            if (!empty($res['next_page_token'])) {
                Cache::put($tokenKey, $res['next_page_token'], now()->addMinutes(45));
            }

            // Respeita intervalo sugerido pelo YouTube se for maior que 8s
            $suggestedSec = (int) ceil(((int) ($res['polling_interval_ms'] ?? 8000)) / 1000);
            if ($suggestedSec > 8) {
                Cache::put($throttleKey, 1, now()->addSeconds(min(30, $suggestedSec)));
            }

            Cache::put('youtube_capture_active', true, 86400);

            $inserted = 0;
            $chatController = app(LiveChatController::class);

            foreach (($res['messages'] ?? []) as $m) {
                $ytMsgId = (string) ($m['id'] ?? '');
                $username = trim((string) ($m['author_name'] ?? ''));
                $text = trim((string) ($m['message'] ?? ''));
                $avatar = $m['author_avatar'] ?? null;
                $isOwner = !empty($m['is_owner']);

                if ($username === '' || $text === '') {
                    continue;
                }

                // Dedup 1: por ID oficial da mensagem do YouTube
                if ($ytMsgId !== '' && !Cache::add("yt_msg_seen:{$ytMsgId}", 1, now()->addHours(6))) {
                    continue;
                }

                $cleanUser = ltrim($username, '@');

                // Dedup 2: evita duplicidade se a extensão do Chrome também capturou a mesma mensagem nos últimos 25s
                $dupExists = DB::table('live_messages')
                    ->where('live_id', $live->id)
                    ->where('plataforma', 'youtube')
                    ->where('message', $text)
                    ->where('created_at', '>=', now()->subSeconds(25))
                    ->where(function ($q) use ($cleanUser, $username) {
                        $q->where('username', $cleanUser)
                            ->orWhere('username', '@' . $cleanUser)
                            ->orWhere('username', $username);
                    })
                    ->exists();

                if ($dupExists) {
                    continue;
                }

                LiveMessage::create([
                    'live_id'      => $live->id,
                    'plataforma'   => 'youtube',
                    'host_account' => $hostAccount,
                    'username'     => $cleanUser,
                    'message'      => $text,
                    'avatar_url'   => $avatar,
                    'is_marked'    => false,
                    'captured_at'  => !empty($m['published_at']) ? \Carbon\Carbon::parse($m['published_at'])->tz('America/Sao_Paulo') : now(),
                ]);
                $inserted++;

                if ($avatar) {
                    try {
                        $chatController->persistUserAvatar($cleanUser, 'youtube', $avatar);
                    } catch (\Throwable $ignore) {
                    }
                }

                // Se a cliente digitou um telefone no chat do YouTube, cadastra e vincula automaticamente!
                $phoneFound = !$isOwner ? $this->extractBrazilianPhone($text) : null;
                if ($phoneFound !== null) {
                    try {
                        $chatController->autoRegisterClientFromLive($cleanUser, $phoneFound, 'youtube', $live->id);
                    } catch (\Throwable $e) {
                        Log::warning('LiveChatOutboundService autoRegister YT erro: ' . $e->getMessage());
                    }
                }
            }

            return [
                'polled'   => true,
                'inserted' => $inserted,
                'video_id' => $videoId,
            ];
        } catch (\Throwable $e) {
            Log::warning('LiveChatOutboundService::pollYoutubeLiveChatIfDue erro: ' . $e->getMessage());
            return ['polled' => false, 'reason' => 'exception'];
        }
    }

    /**
     * Envia aviso automático no chat da live quando uma cliente selecionada para uma peça
     * não tem WhatsApp cadastrado (máximo 1 aviso por cliente na mesma live).
     */
    public function notifyBuyerMissingPhone(
        int $liveId,
        string $username,
        string $platform = 'instagram',
        ?string $codigoLive = null
    ): array {
        if (!Schema::hasTable('live_chat_outbound_messages')) {
            return ['sent' => false, 'skipped' => 'missing_table'];
        }

        $live = Live::find($liveId);
        if (!$live || (!empty($live->brecho_id) && (int) $live->brecho_id > 1)) {
            return ['sent' => false, 'skipped' => 'partner_or_missing_live'];
        }

        $cleanUser = trim(ltrim($username, '@'));
        if ($cleanUser === '') {
            return ['sent' => false, 'skipped' => 'empty_username'];
        }

        $plat = strtolower(trim($platform));
        if (!in_array($plat, ['youtube', 'instagram', 'tiktok'], true)) {
            $plat = 'instagram';
        }

        $normTarget = mb_strtolower($cleanUser, 'UTF-8');

        // Trava anti-spam: no máximo 1 pedido de cadastro por cliente na mesma live
        $already = DB::table('live_chat_outbound_messages')
            ->where('live_id', $liveId)
            ->where('target_username', $normTarget)
            ->where('reason', 'missing_phone')
            ->whereIn('status', ['pending', 'sent'])
            ->exists();

        if ($already) {
            return ['sent' => false, 'skipped' => 'already_notified_in_live'];
        }

        $pecaTxt = $codigoLive ? "peça #{$codigoLive}" : 'sua peça';
        if ($plat === 'instagram') {
            $msg = "🎉 @{$cleanUser}, {$pecaTxt} reservada! Mande seu WhatsApp c/ DDD no nosso Direct, no Zap " . self::WHATSAPP_DISPLAY
                . " ou aqui no chat p/ cadastrar sua sacolinha 💖";
        } else {
            $msg = "🎉 @{$cleanUser}, {$pecaTxt} reservada! Mande um oi no WhatsApp " . self::WHATSAPP_DISPLAY
                . " com seu @ (ou digite seu número c/ DDD aqui) p/ cadastrar sua sacolinha 💖";
        }

        return $this->dispatchMessage($liveId, $msg, [$plat], 'missing_phone', $normTarget);
    }

    /**
     * Envia ou enfileira uma mensagem para um ou mais chats da live (YouTube via API oficial; Instagram/TikTok via extensão Chrome).
     */
    public function dispatchMessage(
        int $liveId,
        string $message,
        array $platforms = ['youtube', 'instagram'],
        string $reason = 'manual_broadcast',
        ?string $targetUsername = null
    ): array {
        if (!Schema::hasTable('live_chat_outbound_messages')) {
            return ['success' => false, 'message' => 'Tabela live_chat_outbound_messages não migrada.'];
        }

        $text = trim($message);
        if ($text === '') {
            return ['success' => false, 'message' => 'Mensagem vazia.'];
        }

        $results = [];
        $anySuccess = false;

        foreach (array_values(array_unique($platforms)) as $plat) {
            $plat = strtolower(trim((string) $plat));
            if (!in_array($plat, ['youtube', 'instagram', 'tiktok'], true)) {
                continue;
            }

            if ($plat === 'youtube') {
                $broadcast = $this->youtubeService->findActiveLiveBroadcast(false);
                if (!$broadcast || empty($broadcast['live_chat_id'])) {
                    $id = DB::table('live_chat_outbound_messages')->insertGetId([
                        'live_id'         => $liveId,
                        'platform'        => 'youtube',
                        'target_username' => $targetUsername,
                        'message'         => mb_substr($text, 0, 200),
                        'reason'          => $reason,
                        'status'          => 'failed',
                        'error_message'   => 'Nenhuma live ativa encontrada no canal YouTube Minha Mania.',
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]);
                    $results['youtube'] = ['success' => false, 'id' => $id, 'message' => 'Live do YouTube não está ao vivo na API no momento.'];
                    continue;
                }

                $ytRes = $this->youtubeService->sendLiveChatMessage((string) $broadcast['live_chat_id'], $text);
                $ok = !empty($ytRes['success']);
                $id = DB::table('live_chat_outbound_messages')->insertGetId([
                    'live_id'         => $liveId,
                    'platform'        => 'youtube',
                    'target_username' => $targetUsername,
                    'message'         => mb_substr($text, 0, 200),
                    'reason'          => $reason,
                    'status'          => $ok ? 'sent' : 'failed',
                    'external_id'     => $ytRes['message_id'] ?? null,
                    'error_message'   => $ok ? null : mb_substr((string) ($ytRes['message'] ?? 'Erro API YouTube'), 0, 250),
                    'sent_at'         => $ok ? now() : null,
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);

                if ($ok) {
                    $anySuccess = true;
                }
                $results['youtube'] = [
                    'success' => $ok,
                    'id'      => $id,
                    'mode'    => 'api_direct',
                    'message' => $ok ? 'Enviado no chat do YouTube!' : ($ytRes['message'] ?? 'Falha no YouTube'),
                ];
            } else {
                // Instagram / TikTok -> entra na fila de saída para a Extensão Chrome publicar na aba da live aberta
                $id = DB::table('live_chat_outbound_messages')->insertGetId([
                    'live_id'         => $liveId,
                    'platform'        => $plat,
                    'target_username' => $targetUsername,
                    'message'         => mb_substr($text, 0, 280),
                    'reason'          => $reason,
                    'status'          => 'pending',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
                $anySuccess = true;
                $results[$plat] = [
                    'success' => true,
                    'id'      => $id,
                    'mode'    => 'extension_queue',
                    'message' => "Enfileirado para a extensão enviar no chat do " . ucfirst($plat) . ".",
                ];
            }
        }

        return [
            'success' => $anySuccess,
            'results' => $results,
        ];
    }

    /**
     * Espelha mensagens humanas recebidas no WhatsApp Oficial (+55 48 8869-6081) direto no feed da live ativa
     * e, se a cliente mencionar seu @ (ex: "sou @maria_silva"), vincula automaticamente o WhatsApp à peça da live!
     */
    public function mirrorInboundWhatsappToActiveLive(
        string $fromWaId,
        string $body,
        ?User $user,
        ?string $profileName,
        string $msgType
    ): ?array {
        try {
            $profileName = trim((string) ($profileName ?? ''));

            // Não poluir o chat da live com cliques de botão de fechamento de lives antigas
            if (in_array($msgType, ['button', 'interactive'], true)) {
                return null;
            }

            $trimmedBody = trim($body);
            $normLower = mb_strtolower($trimmedBody, 'UTF-8');
            if (in_array($normLower, ['ver meu resumo', 'revisar e confirmar', 'guardar sacolinha', 'adicionar na sacola', 'manter sacolinha', 'quitar', 'falar com equipe'], true)) {
                return null;
            }

            $activeLive = Live::where('ativo', 1)
                ->whereNull('encerrada_em')
                ->where(function ($q) {
                    $q->whereNull('brecho_id')->orWhere('brecho_id', 1);
                })
                ->orderByDesc('id')
                ->first();

            if (!$activeLive) {
                return null;
            }

            $digits = preg_replace('/\D+/', '', $fromWaId);
            $localPhone = str_starts_with($digits, '55') && strlen($digits) >= 12 ? substr($digits, 2) : $digits;
            $formattedPhone = $this->formatBrazilPhoneDisplay($localPhone);

            $displayName = $user
                ? trim((string) ($user->name ?: ($user->apelido ?: $profileName ?: $formattedPhone)))
                : trim((string) ($profileName !== '' ? $profileName : $formattedPhone));

            $displayBody = $trimmedBody !== '' ? $trimmedBody : "[{$msgType} no WhatsApp]";
            if ($msgType === 'image' && ($trimmedBody === '' || $trimmedBody === '[image]')) {
                $displayBody = '📷 [Imagem/Comprovante enviado no WhatsApp]';
            } elseif ($msgType === 'audio' && ($trimmedBody === '' || $trimmedBody === '[audio]')) {
                $displayBody = '🎤 [Áudio enviado no WhatsApp]';
            } elseif ($msgType === 'document' && ($trimmedBody === '' || $trimmedBody === '[document]')) {
                $displayBody = '📄 [Documento/Comprovante enviado no WhatsApp]';
            }

            // Dedup contra retries rápidos
            $recentDup = DB::table('live_messages')
                ->where('live_id', $activeLive->id)
                ->where('plataforma', 'whatsapp')
                ->where('host_account', $formattedPhone)
                ->where('message', $displayBody)
                ->where('created_at', '>=', now()->subSeconds(10))
                ->exists();

            if ($recentDup) {
                return null;
            }

            $lm = LiveMessage::create([
                'live_id'      => $activeLive->id,
                'plataforma'   => 'whatsapp',
                'host_account' => $formattedPhone,
                'username'     => $displayName,
                'message'      => $displayBody,
                'avatar_url'   => null,
                'is_marked'    => false,
                'captured_at'  => now(),
            ]);

            // Auto-vínculo inteligente:
            // Caso 1: cliente escreveu seu @ (ex: "sou @fulana" ou "@fulana") no Zap durante a live
            // Caso 2: cliente escreveu "Peça 134" / "#134" + seu nome nas mensagens recentes
            // Caso 3: cliente informou seu nome (ex: "Sou Maria Ferreira") ou o próprio handle sem "@"
            //         e bate de forma inequívoca com uma compradora pendente sem telefone na live ativa!
            $autoLinked = null;
            $registeredUser = null;
            $candidateHandle = null;

            if ($localPhone !== '' && preg_match('/@([a-zA-Z0-9._\-]{2,40})/', $trimmedBody, $handleMatch)) {
                $candidateHandle = ltrim($handleMatch[1], '@');
            } elseif ($localPhone !== '' && preg_match('/(?:pe[cç]a|c[oó]d(?:igo)?|item|#)\s*#?\s*(\d{1,4})\b/iu', $trimmedBody, $codeMatch)) {
                $spokenCode = ltrim($codeMatch[1], '0') ?: '0';
                $pendingByCode = DB::table('live_items')
                    ->where('live_id', $activeLive->id)
                    ->whereNull('user_id')
                    ->whereNotNull('buyer_username')
                    ->whereIn('codigo_live', array_values(array_unique([$codeMatch[1], $spokenCode])))
                    ->first();

                if ($pendingByCode && !empty($pendingByCode->buyer_username)) {
                    $buyerCompact = \Illuminate\Support\Str::ascii(mb_strtolower(preg_replace('/[^a-zA-Z0-9\p{L}]/u', '', (string) $pendingByCode->buyer_username), 'UTF-8'));
                    $recentTexts = DB::table('live_messages')
                        ->where('live_id', $activeLive->id)
                        ->where('plataforma', 'whatsapp')
                        ->where('host_account', $formattedPhone)
                        ->orderByDesc('id')
                        ->limit(6)
                        ->pluck('message')
                        ->implode(' ');

                    $combinedText = \Illuminate\Support\Str::ascii(mb_strtolower($profileName . ' ' . $recentTexts . ' ' . $trimmedBody, 'UTF-8'));
                    preg_match_all('/[a-z]{4,}/', $combinedText, $wordMatches);
                    $stopWords = ['peca', 'codigo', 'item', 'live', 'mania', 'minha', 'quero', 'esse', 'essa', 'hoje', 'noite', 'tarde', 'bomdia', 'boanoite'];
                    foreach (($wordMatches[0] ?? []) as $token) {
                        if (!in_array($token, $stopWords, true) && $buyerCompact !== '' && str_contains($buyerCompact, $token)) {
                            $candidateHandle = ltrim((string) $pendingByCode->buyer_username, '@');
                            break;
                        }
                    }
                }
            }

            // Caso 3: match seguro por nome completo / handle sem "@" contra pendentes da live ativa
            if ($candidateHandle === null && $localPhone !== '') {
                $candidateHandle = $this->matchPendingLiveBuyerByWhatsappContext(
                    (int) $activeLive->id,
                    $formattedPhone,
                    $profileName,
                    $trimmedBody
                );
            }

            if ($candidateHandle !== null && $candidateHandle !== '') {
                $pendingLiveItem = DB::table('live_items')
                    ->where('live_id', $activeLive->id)
                    ->whereNull('user_id')
                    ->whereRaw("LOWER(TRIM(LEADING '@' FROM COALESCE(buyer_username, ''))) = ?", [mb_strtolower($candidateHandle, 'UTF-8')])
                    ->first();

                if ($pendingLiveItem) {
                    $origPlat = (string) (DB::table('live_messages')
                        ->where('live_id', $activeLive->id)
                        ->whereIn('plataforma', ['instagram', 'youtube', 'tiktok'])
                        ->whereRaw("LOWER(TRIM(LEADING '@' FROM username)) = ?", [mb_strtolower($candidateHandle, 'UTF-8')])
                        ->orderByDesc('id')
                        ->value('plataforma') ?: 'instagram');

                    try {
                        $registeredUser = app(LiveChatController::class)->autoRegisterClientFromLive(
                            $candidateHandle,
                            $localPhone,
                            $origPlat,
                            $activeLive->id
                        );
                        $autoLinked = $candidateHandle;

                        if ($registeredUser) {
                            $this->sendWhatsappAutoLinkConfirmation(
                                $registeredUser,
                                $fromWaId,
                                $candidateHandle,
                                (int) $activeLive->id
                            );
                        }
                    } catch (\Throwable $e) {
                        Log::warning("LiveChatOutboundService auto-link @{$candidateHandle} erro: " . $e->getMessage());
                    }
                }
            }

            return [
                'live_id'         => $activeLive->id,
                'live_message_id' => $lm->id,
                'auto_linked'     => $autoLinked,
                'user_id'         => $registeredUser?->id ?? $user?->id,
            ];
        } catch (\Throwable $e) {
            Log::warning('LiveChatOutboundService::mirrorInboundWhatsappToActiveLive erro: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Tenta identificar de forma inequívoca uma compradora pendente (sem telefone) na live ativa
     * a partir das mensagens enviadas por ela no WhatsApp (ex: "Sou Maria Ferreira" -> MariaFerreira-qn7it)
     * ou do handle digitado sem "@".
     */
    protected function matchPendingLiveBuyerByWhatsappContext(
        int $liveId,
        string $formattedPhone,
        string $profileName,
        string $currentBody
    ): ?string {
        $pendingHandles = DB::table('live_items')
            ->where('live_id', $liveId)
            ->whereNull('user_id')
            ->whereNotNull('buyer_username')
            ->where('buyer_username', '!=', '')
            ->pluck('buyer_username')
            ->map(fn ($h) => trim(ltrim((string) $h, '@')))
            ->filter()
            ->unique(fn ($h) => mb_strtolower($h, 'UTF-8'))
            ->values();

        if ($pendingHandles->isEmpty()) {
            return null;
        }

        $recentTexts = DB::table('live_messages')
            ->where('live_id', $liveId)
            ->where('plataforma', 'whatsapp')
            ->where('host_account', $formattedPhone)
            ->orderByDesc('id')
            ->limit(6)
            ->pluck('message')
            ->implode(' ');

        $msgTextAscii = \Illuminate\Support\Str::ascii(mb_strtolower(trim($recentTexts . ' ' . $currentBody), 'UTF-8'));
        $allTextAscii = \Illuminate\Support\Str::ascii(mb_strtolower(trim($profileName . ' ' . $recentTexts . ' ' . $currentBody), 'UTF-8'));
        $msgCompact = preg_replace('/[^a-z0-9]/', '', $msgTextAscii);

        $stopWords = [
            'oi', 'ola', 'bom', 'boa', 'dia', 'tarde', 'noite', 'sou', 'aqui', 'meu', 'minha',
            'nome', 'chamo', 'numero', 'num', 'zap', 'whats', 'whatsapp', 'telefone', 'celular',
            'live', 'mania', 'peca', 'codigo', 'item', 'quero', 'esse', 'essa', 'favor', 'por',
            'para', 'pra', 'com', 'que', 'nao', 'sim', 'uma', 'uns', 'dos', 'das', 'del',
            'mandei', 'enviei', 'recebeu', 'cadastro', 'sacolinha', 'obrigada', 'obrigado',
            'youtube', 'instagram', 'tiktok', 'perfil', 'conta', 'arroba',
        ];

        preg_match_all('/[a-z]{3,}/', $msgTextAscii, $msgWordMatches);
        $msgTokens = array_values(array_unique(array_filter(
            $msgWordMatches[0] ?? [],
            fn ($w) => !in_array($w, $stopWords, true)
        )));

        preg_match_all('/[a-z]{3,}/', $allTextAscii, $allWordMatches);
        $allTokens = array_values(array_unique(array_filter(
            $allWordMatches[0] ?? [],
            fn ($w) => !in_array($w, $stopWords, true)
        )));

        if (empty($msgTokens) && $msgCompact === '') {
            return null;
        }

        $isIntroContext = (bool) preg_match('/\b(sou|me\s+chamo|meu\s+nome|aqui\s+e|perfil|youtube|insta|instagram|tiktok)\b/', $msgTextAscii);

        $scores = [];
        foreach ($pendingHandles as $handle) {
            $handleAscii = \Illuminate\Support\Str::ascii(mb_strtolower($handle, 'UTF-8'));
            $handleCompact = preg_replace('/[^a-z0-9]/', '', $handleAscii);
            if (strlen($handleCompact) < 4) {
                continue;
            }

            // 1) Handle inteiro (sem @) presente na mensagem
            if (strlen($handleCompact) >= 5 && $msgCompact !== '' && str_contains($msgCompact, $handleCompact)) {
                $scores[$handle] = 100;
                continue;
            }

            // 2) Múltiplas palavras do nome presentes no handle (ex: "maria" + "ferreira" em "mariaferreiraqn7it")
            $matchedTokens = [];
            $matchedChars = 0;
            foreach ($allTokens as $tok) {
                if (str_contains($handleCompact, $tok)) {
                    $matchedTokens[] = $tok;
                    $matchedChars += strlen($tok);
                }
            }

            // Exige ao menos 1 token vindo da própria mensagem (não só do nome do perfil do WhatsApp)
            $msgMatchedTokens = array_values(array_filter($msgTokens, fn ($tok) => str_contains($handleCompact, $tok)));

            if (count($matchedTokens) >= 2 && count($msgMatchedTokens) >= 1 && $matchedChars >= 7) {
                $scores[$handle] = 50 + (count($matchedTokens) * 10) + min(20, $matchedChars);
                continue;
            }

            // 3) Token único longo (≥ 6 chars) digitado explicitamente em contexto de apresentação ("Sou Claudete")
            if ($isIntroContext && !empty($msgMatchedTokens)) {
                $longestMsgTok = max(array_map('strlen', $msgMatchedTokens));
                if ($longestMsgTok >= 6) {
                    $scores[$handle] = 30 + min(15, $longestMsgTok);
                }
            }
        }

        if (empty($scores)) {
            return null;
        }

        arsort($scores);
        $topHandles = array_keys($scores);
        $topScore = $scores[$topHandles[0]];

        // Só vincula se houver vencedor único sem empate
        if (count($topHandles) >= 2 && $scores[$topHandles[1]] === $topScore) {
            return null;
        }

        return $topHandles[0];
    }

    /**
     * Envia confirmação gratuita (janela 24h aberta pela mensagem da cliente) no WhatsApp oficial
     * avisando que o perfil da live foi vinculado à sacolinha.
     */
    protected function sendWhatsappAutoLinkConfirmation(
        User $user,
        string $toWaId,
        string $linkedHandle,
        int $liveId
    ): void {
        try {
            if (!Cache::add("wa_autolink_ack:{$liveId}:{$user->id}", 1, now()->addHours(6))) {
                return;
            }

            $cloud = app(\App\Services\Whatsapp\MetaWhatsappCloudService::class);
            if (!$cloud->isConfigured()) {
                return;
            }

            $codes = DB::table('live_items')
                ->where('live_id', $liveId)
                ->where('user_id', $user->id)
                ->whereNotNull('codigo_live')
                ->orderBy('id')
                ->pluck('codigo_live')
                ->filter()
                ->map(fn ($c) => '#' . ltrim((string) $c, '#'))
                ->values()
                ->all();

            $pecasTxt = '';
            if (count($codes) === 1) {
                $pecasTxt = " (peça {$codes[0]})";
            } elseif (count($codes) > 1) {
                $pecasTxt = ' (peças ' . implode(', ', $codes) . ')';
            }

            $rawName = trim((string) ($user->name ?: ''));
            $cleanFirst = preg_match('/\p{L}{2,}/u', $rawName, $nameMatch) ? $nameMatch[0] : '';
            $saudacao = $cleanFirst !== '' ? "Oi {$cleanFirst}" : 'Oi';

            $text = "✅ {$saudacao}! Recebemos seu contato e já vinculamos o seu perfil @{$linkedHandle} à sua sacolinha da live{$pecasTxt}! 💖🛍️";

            $res = $cloud->sendText($toWaId, $text, false);
            $normTo = \App\Services\Whatsapp\MetaWhatsappCloudService::normalizeBrazilPhone($toWaId);

            DB::table('whatsapp_messages')->insert([
                'user_id'           => $user->id,
                'live_id'           => $liveId,
                'direction'         => 'outbound',
                'status'            => !empty($res['success']) ? 'sent' : 'failed',
                'message_sid'       => $res['wamid'] ?? null,
                'account_sid'       => 'meta_cloud',
                'from'              => 'meta:' . $cloud->getPhoneNumberId(),
                'to'                => 'whatsapp:+' . $normTo,
                'body'              => $text,
                'num_media'         => 0,
                'message_type'      => 'chat',
                'wa_id'             => $normTo,
                'failed_reason'     => !empty($res['success']) ? null : mb_substr((string) ($res['error'] ?? 'Erro envio'), 0, 250),
                'raw_payload'       => json_encode($res['raw'] ?? $res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at'        => now(),
                'updated_at'        => now(),
                'status_updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveChatOutboundService::sendWhatsappAutoLinkConfirmation erro: ' . $e->getMessage());
        }
    }

    /**
     * Faz polling oficial do Direct do Instagram (@de_minha_mania) durante live ativa da Matriz (throttle 12s):
     * - Espelha mensagens novas do Direct direto no feed da live (`plataforma = 'instagram_dm'`);
     * - Se a cliente mandou o número de WhatsApp pelo Direct, já cadastra e vincula automaticamente ao @ dela
     *   (sem ela precisar digitar o @!) e confirma no Direct!
     */
    public function pollInstagramDirectIfDue(Live $live): array
    {
        if (!empty($live->brecho_id) && (int) $live->brecho_id > 1) {
            return ['polled' => false, 'reason' => 'partner'];
        }

        if ((int) $live->ativo !== 1 || !is_null($live->encerrada_em)) {
            return ['polled' => false, 'reason' => 'inactive'];
        }

        if (Cache::get('live_capture_paused', false) || Cache::get('ig_dm_auth_backoff_v1', false)) {
            return ['polled' => false, 'reason' => 'paused_or_needs_reconnect'];
        }

        $throttleKey = "ig_dm_poll_throttle:{$live->id}";
        if (!Cache::add($throttleKey, 1, now()->addSeconds(18))) {
            return ['polled' => false, 'reason' => 'throttled'];
        }

        try {
            $igService = app(\App\Services\Instagram\InstagramService::class);
            $res = $igService->fetchRecentDirectMessages(8);

            if (empty($res['success'])) {
                if (!empty($res['needs_reconnect'])) {
                    // Evita bater na API da Meta com token expirado/sem permissão por 5 min (limpo automaticamente ao reconectar)
                    Cache::put('ig_dm_auth_backoff_v1', true, now()->addMinutes(5));
                }
                return ['polled' => false, 'reason' => 'api_error', 'needs_reconnect' => !empty($res['needs_reconnect'])];
            }

            $cutoff = $live->created_at
                ? \Carbon\Carbon::parse($live->created_at)->subMinutes(10)
                : now()->subHours(2);

            $inserted = 0;
            $autoRegistered = 0;
            $chatController = app(LiveChatController::class);

            // Processa da mais antiga para a mais nova
            $msgs = array_reverse($res['messages'] ?? []);

            foreach ($msgs as $m) {
                $msgId = (string) ($m['id'] ?? '');
                $username = trim(ltrim((string) ($m['username'] ?? ''), '@'));
                $text = trim((string) ($m['message'] ?? ''));
                $fromId = (string) ($m['from_id'] ?? '');
                if ($msgId === '' || $username === '' || $text === '') {
                    continue;
                }

                $createdAt = !empty($m['created_time'])
                    ? \Carbon\Carbon::parse($m['created_time'])->tz('America/Sao_Paulo')
                    : now();

                if ($createdAt->lt($cutoff)) {
                    continue;
                }

                if (!Cache::add("ig_dm_seen:{$msgId}", 1, now()->addHours(12))) {
                    continue;
                }

                $dupExists = DB::table('live_messages')
                    ->where('live_id', $live->id)
                    ->where('plataforma', 'instagram_dm')
                    ->where('username', $username)
                    ->where('message', $text)
                    ->where('created_at', '>=', now()->subMinutes(2))
                    ->exists();

                if ($dupExists) {
                    continue;
                }

                LiveMessage::create([
                    'live_id'      => $live->id,
                    'plataforma'   => 'instagram_dm',
                    'host_account' => 'ig_direct',
                    'username'     => $username,
                    'message'      => $text,
                    'avatar_url'   => null,
                    'is_marked'    => false,
                    'captured_at'  => $createdAt,
                ]);
                $inserted++;

                // Se mandou o WhatsApp pelo Direct, cadastra e vincula automaticamente ao @username exato da API!
                $phoneFound = $this->extractBrazilianPhone($text);
                if ($phoneFound !== null) {
                    try {
                        $chatController->autoRegisterClientFromLive($username, $phoneFound, 'instagram', $live->id);
                        $autoRegistered++;

                        // Confirmação automática no Direct (máx 1x por pessoa/live)
                        if ($fromId !== '' && Cache::add("ig_dm_phone_ack:{$live->id}:{$fromId}", 1, now()->addHours(6))) {
                            $fmtPhone = $this->formatBrazilPhoneDisplay($phoneFound);
                            $igService->sendDirectMessageToUser(
                                $fromId,
                                "✅ Oi @{$username}! Recebemos seu WhatsApp ({$fmtPhone}) e já vinculamos ao seu cadastro da live para garantir sua sacolinha! 💖🛍️"
                            );
                        }
                    } catch (\Throwable $e) {
                        Log::warning("LiveChatOutboundService autoRegister IG Direct @{$username} erro: " . $e->getMessage());
                    }
                }
            }

            return [
                'polled'          => true,
                'inserted'        => $inserted,
                'auto_registered' => $autoRegistered,
            ];
        } catch (\Throwable $e) {
            Log::warning('LiveChatOutboundService::pollInstagramDirectIfDue erro: ' . $e->getMessage());
            return ['polled' => false, 'reason' => 'exception'];
        }
    }

    protected function pingNodeConnect(int $port, string $username): void
    {
        try {
            $status = Http::timeout(1)->get("http://172.17.0.1:{$port}/status");
            if ($status->successful() && (!empty($status->json('connected')) || !empty($status->json('connecting')))) {
                return;
            }
        } catch (\Throwable $ignore) {
        }

        try {
            Http::timeout(2)->post("http://172.17.0.1:{$port}/connect", ['username' => $username]);
        } catch (\Throwable $ignore) {
        }
    }

    protected function extractBrazilianPhone(string $text): ?string
    {
        $digits = preg_replace('/\D+/', '', $text);
        if (strlen($digits) === 13 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && $digits[2] === '9' && (int) substr($digits, 0, 2) >= 11) {
            return $digits;
        }
        if (strlen($digits) === 10 && (int) substr($digits, 0, 2) >= 11) {
            return $digits;
        }
        return null;
    }

    protected function formatBrazilPhoneDisplay(string $digits): string
    {
        $digits = preg_replace('/\D+/', '', $digits);
        if (str_starts_with($digits, '55') && strlen($digits) >= 12) {
            $digits = substr($digits, 2);
        }
        // Celular brasileiro vindo da Meta/WhatsApp sem o 9º dígito (ex: 3187148103 -> 31987148103)
        if (strlen($digits) === 10 && in_array($digits[2], ['6', '7', '8', '9'], true)) {
            $digits = substr($digits, 0, 2) . '9' . substr($digits, 2);
        }
        if (strlen($digits) === 11) {
            return sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 5), substr($digits, 7));
        }
        if (strlen($digits) === 10) {
            return sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 4), substr($digits, 6));
        }
        return $digits;
    }
}
