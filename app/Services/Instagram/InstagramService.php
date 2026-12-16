<?php

namespace App\Services\Instagram;

use App\Models\SocialChannelAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class InstagramService
{
    protected string $appId;
    protected string $appSecret;
    protected string $redirectUri;
    protected string $graphVersion = 'v20.0';

    public function __construct()
    {
        $this->appId = trim((string) (config('services.instagram.app_id') ?: env('INSTAGRAM_APP_ID', '')));
        $this->appSecret = trim((string) (config('services.instagram.app_secret') ?: env('INSTAGRAM_APP_SECRET', '')));
        $this->redirectUri = trim((string) (config('services.instagram.redirect_uri') ?: env('INSTAGRAM_REDIRECT_URI', 'https://minhamania.net/admin/instagram/callback')));
    }

    /**
     * Verifica se as credenciais da Meta/Instagram estão configuradas
     */
    public function isConfigured(): bool
    {
        return !empty($this->appId) && !empty($this->appSecret);
    }

    /**
     * Gera URL de autorização OAuth da Meta (Facebook Login / Instagram Graph API)
     */
    public function getAuthUrl(?string $state = null): string
    {
        $scopes = [
            'instagram_basic',
            'instagram_content_publish',
            'instagram_manage_comments',
            'instagram_manage_messages',
            'instagram_manage_insights',
            'pages_show_list',
            'pages_read_engagement',
            'pages_messaging',
            'business_management',
        ];

        $params = [
            'client_id' => $this->appId,
            'redirect_uri' => $this->redirectUri,
            'scope' => implode(',', $scopes),
            'response_type' => 'code',
            'auth_type' => 'rerequest',
            'state' => $state ?: csrf_token(),
        ];

        return "https://www.facebook.com/{$this->graphVersion}/dialog/oauth?" . http_build_query($params);
    }

    /**
     * Troca o código de autorização pelos tokens de acesso e localiza a conta do Instagram Business
     */
    public function handleCallback(string $code): array
    {
        Log::info('[InstagramService] Iniciando troca de código por token.', [
            'redirect_uri' => $this->redirectUri,
            'app_id' => $this->appId,
        ]);

        try {
            // 1. Troca code por short-lived user access token
            $tokenRes = Http::get("https://graph.facebook.com/{$this->graphVersion}/oauth/access_token", [
                'client_id' => $this->appId,
                'client_secret' => $this->appSecret,
                'redirect_uri' => $this->redirectUri,
                'code' => $code,
            ]);

            if (!$tokenRes->successful()) {
                Log::error('[InstagramService] Falha ao obter short-lived token: ' . $tokenRes->body());
                return [
                    'success' => false,
                    'message' => 'Erro ao obter token da Meta: ' . ($tokenRes->json('error.message') ?? $tokenRes->body()),
                ];
            }

            $shortToken = $tokenRes->json('access_token');

            // 2. Troca short-lived por long-lived user token (duração de 60 dias)
            $longTokenRes = Http::get("https://graph.facebook.com/{$this->graphVersion}/oauth/access_token", [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $this->appId,
                'client_secret' => $this->appSecret,
                'fb_exchange_token' => $shortToken,
            ]);

            $userToken = $longTokenRes->successful() ? $longTokenRes->json('access_token') : $shortToken;
            $expiresIn = (int) ($longTokenRes->json('expires_in') ?? 5184000); // 60 dias padrão

            // 3. Buscar as Páginas do Facebook vinculadas para encontrar o Instagram Business Account
            $accountsRes = Http::get("https://graph.facebook.com/{$this->graphVersion}/me/accounts", [
                'fields' => 'id,name,access_token,instagram_business_account{id,username,name,profile_picture_url}',
                'access_token' => $userToken,
            ]);

            if (!$accountsRes->successful()) {
                Log::error('[InstagramService] Falha ao listar contas/páginas: ' . $accountsRes->body());
                return [
                    'success' => false,
                    'message' => 'Erro ao listar páginas da Meta: ' . ($accountsRes->json('error.message') ?? $accountsRes->body()),
                ];
            }

            $pages = $accountsRes->json('data') ?? [];
            $targetPage = null;
            $igAccount = null;

            foreach ($pages as $p) {
                if (!empty($p['instagram_business_account'])) {
                    $targetPage = $p;
                    $igAccount = $p['instagram_business_account'];
                    break;
                }
            }

            if (!$igAccount || empty($igAccount['id'])) {
                Log::warning('[InstagramService] Nenhuma conta do Instagram Business encontrada vinculada às páginas: ' . json_encode($pages));
                return [
                    'success' => false,
                    'message' => 'Nenhuma conta do Instagram Comercial/Criador encontrada vinculada à Página do Facebook. Verifique se o perfil do Instagram está conectado a uma Página do Facebook.',
                ];
            }

            $igId = $igAccount['id'];
            $igUsername = $igAccount['username'] ?? 'minhamania';
            $pageAccessToken = $targetPage['access_token'] ?? $userToken;
            $avatar = $igAccount['profile_picture_url'] ?? null;

            // 4. Salvar ou atualizar conta em SocialChannelAccount
            $account = SocialChannelAccount::where('provider', 'instagram')->first() ?? new SocialChannelAccount();
            $account->provider = 'instagram';
            $account->channel_id = $igId;
            $account->channel_name = '@' . $igUsername;
            $account->channel_avatar = $avatar;
            $account->access_token = $pageAccessToken;
            $account->token_expires_at = now()->addSeconds($expiresIn);
            $account->is_active = true;
            $account->settings = [
                'user_token' => $userToken,
                'page_id' => $targetPage['id'] ?? null,
                'page_name' => $targetPage['name'] ?? null,
                'username' => $igUsername,
                'connected_at' => now()->toIso8601String(),
            ];
            $account->save();
            \Illuminate\Support\Facades\Cache::forget('ig_messaging_permission_v1');
            \Illuminate\Support\Facades\Cache::forget('ig_dm_auth_backoff_v1');

            Log::info("[InstagramService] Conta @{$igUsername} (ID: {$igId}) conectada com sucesso!");

            return [
                'success' => true,
                'message' => "Conta do Instagram @{$igUsername} conectada com sucesso!",
                'account' => $account,
            ];

        } catch (\Throwable $e) {
            Log::error('[InstagramService] Exceção durante callback: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Exceção ao autenticar com Instagram: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Retorna a conta ativa do Instagram
     */
    public function getActiveAccount(): ?SocialChannelAccount
    {
        return SocialChannelAccount::where('provider', 'instagram')
            ->where('is_active', true)
            ->first();
    }

    /**
     * Publica o corte de vídeo no Instagram (Reels, Stories ou Ambos via Instagram Graph API)
     */
    public function publishVideo($liveItem, array $options = []): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token) || empty($account->channel_id)) {
            return ['success' => false, 'message' => 'Conta do Instagram não conectada ou sem token ativo.'];
        }

        $igUserId = $account->channel_id;
        $accessToken = $account->access_token;
        $igUsername = $account->settings['username'] ?? ltrim((string) ($account->channel_name ?? 'minhamania'), '@');

        $requestedType = strtoupper(trim((string) ($options['media_type'] ?? 'REELS')));
        if (!in_array($requestedType, ['REELS', 'STORIES', 'BOTH'], true)) {
            $requestedType = 'REELS';
        }

        // 1. Validar existência do arquivo local de vídeo (permite override exclusivo, ex: cópia com selo para Stories)
        $videoPath = null;
        if (!empty($options['video_path_override'])) {
            $override = (string) $options['video_path_override'];
            $candidate = file_exists($override) ? $override : Storage::disk('public')->path(ltrim($override, '/'));
            if ($candidate && file_exists($candidate)) {
                $videoPath = $candidate;
            }
        }

        if (!$videoPath && !empty($liveItem->video_cut_path)) {
            $videoPath = Storage::disk('public')->path($liveItem->video_cut_path);
            if (!file_exists($videoPath)) {
                $videoPath = $liveItem->video_cut_path;
            }
        }

        if (!$videoPath || !file_exists($videoPath)) {
            return ['success' => false, 'message' => 'Arquivo de vídeo do corte não encontrado no servidor.'];
        }

        // Garante que o arquivo MP4 possua moov atom no início (+faststart) para ingestão da Meta sem erro 2207077
        $videoPath = $this->ensureFaststartVideo($videoPath);

        // 2. Montar Título / Legenda Dinâmica da Peça (usada no Reels)
        $code = $liveItem->codigo_live ?: $liveItem->item_id;
        $productName = $liveItem->item_nome ?: ($liveItem->item_descricao ?: "Peça #{$code}");
        $price = !empty($liveItem->item_price) ? 'R$ ' . number_format($liveItem->item_price, 2, ',', '.') : '';
        $brand = !empty($liveItem->marca) ? "Marca: {$liveItem->marca}" : '';
        $size = !empty($liveItem->tamanho) ? "Tam: {$liveItem->tamanho}" : '';

        $titleParts = ["✨ Peça #{$code}: {$productName}"];
        if ($price) $titleParts[] = "por {$price}";
        $title = implode(' ', $titleParts);

        $caption = "{$title}!\n";
        if ($brand || $size) {
            $caption .= implode(' | ', array_filter([$brand, $size])) . "\n";
        }
        $caption .= "Garanta pelo WhatsApp da Minha Mania ou no link da bio! #minhamania #brecho #modacircular #achadinhos #reels #live";

        // Limite de legenda do Instagram: 2200 caracteres
        if (mb_strlen($caption) > 2100) {
            $caption = mb_substr($caption, 0, 2095) . '...';
        }

        // 3. Montar URL pública absoluta HTTPS do vídeo (sem query params que causem rejeição de ingestão na Meta)
        $storageBasePath = Storage::disk('public')->path('');
        $storageRelative = str_replace([$storageBasePath, '\\'], ['', '/'], $videoPath);
        $storageRelative = ltrim($storageRelative, '/');
        $publicVideoUrl = url('storage/' . $storageRelative);
        if (str_starts_with($publicVideoUrl, 'http://')) {
            $publicVideoUrl = str_replace('http://', 'https://', $publicVideoUrl);
        }

        DB::table('live_items')
            ->where('id', $liveItem->id)
            ->update([
                'instagram_status' => 'uploading',
                'updated_at' => now(),
            ]);

        $typesToPublish = $requestedType === 'BOTH' ? ['REELS', 'STORIES'] : [$requestedType];
        $results = [];
        $lastMediaId = null;
        $lastPermalink = null;

        try {
            foreach ($typesToPublish as $mediaType) {
                $typeLabel = $mediaType === 'STORIES' ? 'Story' : 'Reel';

                // PASSO 1: Criar Container de Vídeo na Meta (REELS ou STORIES)
                Log::info("[InstagramService] Criando container de {$typeLabel} ({$mediaType}) para peça #{$code}...", [
                    'video_url' => $publicVideoUrl,
                    'ig_user_id' => $igUserId,
                ]);

                $containerPayload = [
                    'media_type' => $mediaType,
                    'video_url' => $publicVideoUrl,
                    'access_token' => $accessToken,
                ];

                if ($mediaType === 'REELS') {
                    $containerPayload['caption'] = $caption;
                    $containerPayload['share_to_feed'] = true;
                }

                $createRes = Http::post("https://graph.facebook.com/{$this->graphVersion}/{$igUserId}/media", $containerPayload);

                if (!$createRes->successful() || empty($createRes->json('id'))) {
                    $err = $createRes->json('error.message') ?? $createRes->body();
                    Log::error("[InstagramService] Erro ao criar container de {$typeLabel}: {$err}");
                    throw new \Exception("Erro ao iniciar publicação de {$typeLabel} no Instagram: {$err}");
                }

                $containerId = $createRes->json('id');
                Log::info("[InstagramService] Container {$typeLabel} criado (ID: {$containerId}). Aguardando processamento da Meta...");

                // PASSO 2: Aguardar a Meta processar o vídeo (Polling até 75s)
                // Nota: A API da Meta frequentemente retorna status_code=ERROR (2207077) de forma transitória
                // nos primeiros 15-25s enquanto os workers baixam/transcodificam o vídeo, mudando depois para FINISHED.
                $isReady = false;
                $lastErrorMsg = null;
                $maxAttempts = 40;
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    sleep(3);

                    $statusRes = Http::get("https://graph.facebook.com/{$this->graphVersion}/{$containerId}", [
                        'fields' => 'status_code,status',
                        'access_token' => $accessToken,
                    ]);

                    $statusCode = $statusRes->json('status_code');
                    $statusDetail = $statusRes->json('status') ?? '';
                    Log::info("[InstagramService] [{$typeLabel}] Tentativa {$attempt}/{$maxAttempts}: status={$statusCode} ({$statusDetail})");

                    if ($statusCode === 'FINISHED') {
                        $isReady = true;
                        break;
                    }

                    if ($statusCode === 'EXPIRED') {
                        throw new \Exception("Container do Instagram expirou ({$typeLabel}).");
                    }

                    if ($statusCode === 'ERROR') {
                        $lastErrorMsg = $statusDetail ?: 'Erro durante processamento do vídeo pela Meta.';
                        throw new \Exception("Instagram falhou ao processar o vídeo ({$typeLabel}): {$lastErrorMsg}");
                    }
                }

                if (!$isReady) {
                    $extra = $lastErrorMsg ? " ({$lastErrorMsg})" : '';
                    throw new \Exception("O vídeo demorou para ser processado pelos servidores do Instagram ({$typeLabel}){$extra}. Tente novamente em instantes.");
                }

                // PASSO 3: Publicar o Container no Instagram
                Log::info("[InstagramService] Publicando container {$containerId} ({$typeLabel}) no Instagram...");
                $publishRes = Http::post("https://graph.facebook.com/{$this->graphVersion}/{$igUserId}/media_publish", [
                    'creation_id' => $containerId,
                    'access_token' => $accessToken,
                ]);

                if (!$publishRes->successful() || empty($publishRes->json('id'))) {
                    $err = $publishRes->json('error.message') ?? $publishRes->body();
                    Log::error("[InstagramService] Erro no media_publish ({$typeLabel}): {$err}");
                    throw new \Exception("Erro ao concluir publicação de {$typeLabel} no Instagram: {$err}");
                }

                $mediaId = $publishRes->json('id');

                // PASSO 4: Obter permalink
                $permalink = $mediaType === 'STORIES'
                    ? "https://www.instagram.com/stories/{$igUsername}/"
                    : "https://www.instagram.com/reel/{$mediaId}/";

                try {
                    $infoRes = Http::get("https://graph.facebook.com/{$this->graphVersion}/{$mediaId}", [
                        'fields' => 'permalink',
                        'access_token' => $accessToken,
                    ]);
                    if ($infoRes->successful() && !empty($infoRes->json('permalink'))) {
                        $permalink = $infoRes->json('permalink');
                    }
                } catch (\Throwable $t) {
                    // mantém link fallback
                }

                // Se publicou ambos (REELS + STORIES), prioriza guardar o media_id e permalink do Reel (que recebe comentários públicos e não expira em 24h)
                if (!$lastMediaId || $mediaType === 'REELS') {
                    $lastMediaId = $mediaId;
                }
                if (!$lastPermalink || $mediaType === 'REELS') {
                    $lastPermalink = $permalink;
                }

                $results[$mediaType] = [
                    'media_id' => $mediaId,
                    'url' => $permalink,
                ];

                Log::info("[InstagramService] {$typeLabel} da peça #{$code} publicado com sucesso! Media ID: {$mediaId} | Link: {$permalink}");
            }

            DB::table('live_items')
                ->where('id', $liveItem->id)
                ->update([
                    'instagram_media_id' => $lastMediaId,
                    'instagram_url' => $lastPermalink,
                    'instagram_status' => 'published',
                    'instagram_published_at' => now(),
                    'instagram_error' => null,
                    'updated_at' => now(),
                ]);

            $msgLabel = match ($requestedType) {
                'STORIES' => "Story da peça #{$code} publicado com sucesso no Instagram!",
                'BOTH' => "Peça #{$code} publicada no Reels e nos Stories do Instagram!",
                default => "Reel da peça #{$code} publicado com sucesso no Instagram!",
            };

            return [
                'success' => true,
                'message' => $msgLabel,
                'media_type' => $requestedType,
                'media_id' => $lastMediaId,
                'url' => $lastPermalink,
                'results' => $results,
            ];

        } catch (\Throwable $e) {
            Log::error("[InstagramService] Exceção durante publicação de corte: " . $e->getMessage());

            DB::table('live_items')
                ->where('id', $liveItem->id)
                ->update([
                    'instagram_status' => 'error',
                    'instagram_error' => $e->getMessage(),
                    'updated_at' => now(),
                ]);

            return [
                'success' => false,
                'message' => 'Erro ao publicar no Instagram: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Busca comentários de um vídeo/Reel específico no Instagram
     */
    public function fetchMediaComments(string $mediaId, int $limit = 50): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return ['success' => false, 'message' => 'Conta do Instagram não conectada.', 'items' => []];
        }

        try {
            $res = Http::get("https://graph.facebook.com/{$this->graphVersion}/{$mediaId}/comments", [
                'fields' => 'id,text,username,timestamp,from',
                'limit' => $limit,
                'access_token' => $account->access_token,
            ]);

            if (!$res->successful()) {
                return [
                    'success' => false,
                    'message' => $res->json('error.message') ?? 'Falha ao buscar comentários do Reel.',
                    'items' => [],
                ];
            }

            return [
                'success' => true,
                'items' => $res->json('data') ?? [],
            ];
        } catch (\Throwable $e) {
            Log::error("[InstagramService@fetchMediaComments] Erro no media {$mediaId}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'items' => []];
        }
    }

    /**
     * Busca as publicações/Reels recentes da conta do Instagram que possuem comentários
     */
    public function fetchRecentAccountMediaWithComments(int $limit = 35): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token) || empty($account->channel_id)) {
            return ['success' => false, 'message' => 'Conta do Instagram não conectada.', 'items' => []];
        }

        try {
            $res = Http::get("https://graph.facebook.com/{$this->graphVersion}/{$account->channel_id}/media", [
                'fields' => 'id,caption,media_type,media_product_type,permalink,timestamp,comments_count,thumbnail_url,media_url',
                'limit' => $limit,
                'access_token' => $account->access_token,
            ]);

            if (!$res->successful()) {
                return [
                    'success' => false,
                    'message' => $res->json('error.message') ?? 'Falha ao listar Reels da conta.',
                    'items' => [],
                ];
            }

            $mediaList = $res->json('data') ?? [];
            $allComments = [];

            foreach ($mediaList as $media) {
                $commentsCount = (int) ($media['comments_count'] ?? 0);
                if ($commentsCount <= 0) {
                    continue;
                }

                $mediaId = $media['id'] ?? null;
                if (!$mediaId) continue;

                $cRes = $this->fetchMediaComments($mediaId, 50);
                if (!empty($cRes['success']) && !empty($cRes['items'])) {
                    foreach ($cRes['items'] as $comment) {
                        $comment['media_id'] = $mediaId;
                        $comment['media_permalink'] = $media['permalink'] ?? null;
                        $comment['media_caption'] = $media['caption'] ?? '';
                        $comment['media_thumbnail'] = $media['thumbnail_url'] ?? ($media['media_url'] ?? null);
                        $comment['media_timestamp'] = $media['timestamp'] ?? null;
                        $allComments[] = $comment;
                    }
                }
            }

            return [
                'success' => true,
                'items' => $allComments,
            ];
        } catch (\Throwable $e) {
            Log::error('[InstagramService@fetchRecentAccountMediaWithComments] Erro: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'items' => []];
        }
    }

    /**
     * Verifica (com cache de 10 min) se o token atual do Instagram possui permissão para enviar Direct (Private Reply).
     */
    public function hasMessagingPermission(bool $fresh = false): bool
    {
        if ($fresh) {
            \Illuminate\Support\Facades\Cache::forget('ig_messaging_permission_v1');
        }

        return (bool) \Illuminate\Support\Facades\Cache::remember('ig_messaging_permission_v1', now()->addMinutes(10), function () {
            $account = $this->getActiveAccount();
            if (!$account || empty($account->access_token)) {
                return false;
            }
            $settings = is_array($account->settings) ? $account->settings : (json_decode((string) $account->settings, true) ?: []);
            $tokenToCheck = $settings['user_token'] ?? $account->access_token;

            try {
                $res = Http::timeout(10)->get("https://graph.facebook.com/{$this->graphVersion}/me/permissions", [
                    'access_token' => $tokenToCheck,
                ]);
                if (!$res->successful()) {
                    return false;
                }
                $granted = collect($res->json('data') ?? [])
                    ->filter(fn($p) => ($p['status'] ?? '') === 'granted')
                    ->pluck('permission')
                    ->all();

                return in_array('instagram_manage_messages', $granted, true);
            } catch (\Throwable $e) {
                return false;
            }
        });
    }

    /**
     * Envia uma mensagem privada no Direct (Instagram Private Reply) respondendo a um comentário de Reel/Post.
     * Requer permissões `instagram_manage_messages` e `pages_messaging` no token conectado.
     */
    public function sendPrivateReplyToComment(string $commentId, string $messageText): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return ['success' => false, 'needs_reconnect' => true, 'message' => 'Conta do Instagram não conectada.'];
        }

        $settings = is_array($account->settings) ? $account->settings : (json_decode((string) $account->settings, true) ?: []);
        $pageId = trim((string) ($settings['page_id'] ?? ''));
        $endpointOwner = $pageId !== '' ? $pageId : (string) $account->channel_id;

        if ($endpointOwner === '') {
            return ['success' => false, 'needs_reconnect' => true, 'message' => 'Page ID / IG ID ausente na conta conectada.'];
        }

        try {
            $res = Http::timeout(15)->post("https://graph.facebook.com/{$this->graphVersion}/{$endpointOwner}/messages", [
                'recipient'    => ['comment_id' => $commentId],
                'message'      => ['text' => $messageText],
                'access_token' => $account->access_token,
            ]);

            if ($res->successful()) {
                return [
                    'success'      => true,
                    'message_id'   => $res->json('message_id'),
                    'recipient_id' => $res->json('recipient_id'),
                ];
            }

            $errCode = (int) ($res->json('error.code') ?? 0);
            $errMsg = (string) ($res->json('error.message') ?? $res->body());
            $needsReconnect = in_array($errCode, [10, 190, 200], true)
                || str_contains(strtolower($errMsg), 'permission')
                || str_contains(strtolower($errMsg), 'instagram_manage_messages');

            Log::warning("[InstagramService@sendPrivateReplyToComment] Falha no DM para comentário {$commentId} (code={$errCode}): {$errMsg}");

            return [
                'success'         => false,
                'needs_reconnect' => $needsReconnect,
                'error_code'      => $errCode,
                'message'         => $errMsg,
            ];
        } catch (\Throwable $e) {
            Log::error("[InstagramService@sendPrivateReplyToComment] Exceção: " . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Lista mensagens recentes recebidas no Direct do Instagram (via Meta Conversations API).
     * Requer permissões `instagram_manage_messages` e `pages_messaging` no token conectado.
     */
    public function fetchRecentDirectMessages(int $limitConversations = 10): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return ['success' => false, 'needs_reconnect' => true, 'messages' => [], 'message' => 'Instagram desconectado.'];
        }

        $settings = is_array($account->settings) ? $account->settings : (json_decode((string) $account->settings, true) ?: []);
        $pageId = trim((string) ($settings['page_id'] ?? ''));
        $ownIgId = (string) ($account->channel_id ?? '');
        $ownUsername = strtolower(ltrim((string) ($settings['username'] ?? ($account->channel_name ?? 'de_minha_mania')), '@'));

        if ($pageId === '') {
            return ['success' => false, 'needs_reconnect' => true, 'messages' => [], 'message' => 'Page ID ausente.'];
        }

        try {
            $res = Http::timeout(12)->get("https://graph.facebook.com/{$this->graphVersion}/{$pageId}/conversations", [
                'platform'     => 'instagram',
                'fields'       => 'id,updated_time,participants,messages.limit(5){id,message,from,created_time}',
                'limit'        => $limitConversations,
                'access_token' => $account->access_token,
            ]);

            if (!$res->successful()) {
                $errCode = (int) ($res->json('error.code') ?? 0);
                $errMsg = (string) ($res->json('error.message') ?? $res->body());
                $needsReconnect = in_array($errCode, [10, 190, 200], true)
                    || str_contains(strtolower($errMsg), 'permission')
                    || str_contains(strtolower($errMsg), 'session has been invalidated');

                return [
                    'success'         => false,
                    'needs_reconnect' => $needsReconnect,
                    'error_code'      => $errCode,
                    'messages'        => [],
                    'message'         => $errMsg,
                ];
            }

            $out = [];
            foreach (($res->json('data') ?? []) as $conv) {
                $convId = (string) ($conv['id'] ?? '');
                $participantsById = [];
                foreach (($conv['participants']['data'] ?? []) as $p) {
                    if (!empty($p['id'])) {
                        $participantsById[(string) $p['id']] = [
                            'username' => trim((string) ($p['username'] ?? '')),
                            'name'     => trim((string) ($p['name'] ?? '')),
                        ];
                    }
                }

                foreach (($conv['messages']['data'] ?? []) as $m) {
                    $msgId = (string) ($m['id'] ?? '');
                    $text = trim((string) ($m['message'] ?? ''));
                    $fromId = (string) ($m['from']['id'] ?? '');
                    $fromUsername = trim((string) ($m['from']['username'] ?? ($participantsById[$fromId]['username'] ?? '')));
                    $fromName = trim((string) ($m['from']['name'] ?? ($participantsById[$fromId]['name'] ?? '')));

                    if ($msgId === '' || $text === '') {
                        continue;
                    }

                    // Ignora mensagens enviadas pela própria loja (@de_minha_mania)
                    if (($ownIgId !== '' && $fromId === $ownIgId) || ($fromUsername !== '' && strtolower(ltrim($fromUsername, '@')) === $ownUsername)) {
                        continue;
                    }

                    $out[] = [
                        'id'              => $msgId,
                        'conversation_id' => $convId,
                        'from_id'         => $fromId,
                        'username'        => ltrim($fromUsername !== '' ? $fromUsername : ($fromName ?: ('ig_' . substr($fromId, -6))), '@'),
                        'name'            => $fromName,
                        'message'         => $text,
                        'created_time'    => $m['created_time'] ?? null,
                    ];
                }
            }

            return [
                'success'  => true,
                'messages' => $out,
            ];
        } catch (\Throwable $e) {
            Log::warning('[InstagramService@fetchRecentDirectMessages] Erro: ' . $e->getMessage());
            return ['success' => false, 'messages' => [], 'message' => $e->getMessage()];
        }
    }

    /**
     * Envia resposta no Direct do Instagram para uma cliente que acabou de enviar mensagem (janela 24h).
     */
    public function sendDirectMessageToUser(string $recipientIgsid, string $messageText): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return ['success' => false, 'message' => 'Instagram desconectado.'];
        }

        $settings = is_array($account->settings) ? $account->settings : (json_decode((string) $account->settings, true) ?: []);
        $pageId = trim((string) ($settings['page_id'] ?? ''));
        $endpointOwner = $pageId !== '' ? $pageId : (string) $account->channel_id;

        if ($endpointOwner === '' || trim($recipientIgsid) === '') {
            return ['success' => false, 'message' => 'Destinatário ou Page ID inválido.'];
        }

        try {
            $res = Http::timeout(12)->post("https://graph.facebook.com/{$this->graphVersion}/{$endpointOwner}/messages", [
                'recipient'    => ['id' => $recipientIgsid],
                'message'      => ['text' => mb_substr(trim($messageText), 0, 950)],
                'access_token' => $account->access_token,
            ]);

            if ($res->successful()) {
                return ['success' => true, 'message_id' => $res->json('message_id')];
            }

            return ['success' => false, 'message' => (string) ($res->json('error.message') ?? $res->body())];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Responde diretamente a um comentário de Reel/Post no Instagram
     */
    public function replyToComment(string $commentId, string $replyText): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return ['success' => false, 'message' => 'Conta do Instagram não conectada.'];
        }

        try {
            $res = Http::post("https://graph.facebook.com/{$this->graphVersion}/{$commentId}/replies", [
                'message' => $replyText,
                'access_token' => $account->access_token,
            ]);

            if (!$res->successful()) {
                $errMsg = $res->json('error.message') ?? $res->body();
                Log::warning("[InstagramService@replyToComment] Falha ao responder comentário {$commentId}: {$errMsg}");
                return [
                    'success' => false,
                    'message' => $errMsg,
                ];
            }

            return [
                'success' => true,
                'reply_id' => $res->json('id'),
            ];
        } catch (\Throwable $e) {
            Log::error("[InstagramService@replyToComment] Exceção: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Busca estatísticas (curtidas, comentários e visualizações/alcance) de uma mídia do Instagram
     */
    public function fetchMediaStatistics(string $mediaId): array
    {
        $account = $this->getActiveAccount();
        if (!$account || empty($account->access_token)) {
            return [];
        }

        try {
            $res = Http::timeout(15)->get("https://graph.facebook.com/{$this->graphVersion}/{$mediaId}", [
                'fields'       => 'id,like_count,comments_count,media_type,media_product_type',
                'access_token' => $account->access_token,
            ]);

            if (!$res->successful()) {
                return [];
            }

            $data = $res->json();
            $likes = (int) ($data['like_count'] ?? 0);
            $comments = (int) ($data['comments_count'] ?? 0);
            $mediaProductType = strtoupper($data['media_product_type'] ?? '');
            $views = 0;

            // Busca dados de alcance/views via Insights da Meta
            try {
                // Stories aceitam 'reach,impressions'. Reels aceitam 'reach,total_interactions'.
                $metrics = ($mediaProductType === 'STORY')
                    ? 'reach,impressions'
                    : 'reach,total_interactions';

                $insightRes = Http::timeout(10)->get("https://graph.facebook.com/{$this->graphVersion}/{$mediaId}/insights", [
                    'metric'       => $metrics,
                    'access_token' => $account->access_token,
                ]);

                if ($insightRes->successful()) {
                    foreach ($insightRes->json('data') ?? [] as $metric) {
                        $val = (int) ($metric['values'][0]['value'] ?? ($metric['value'] ?? 0));
                        if (($metric['name'] ?? '') === 'reach' && $val > 0) {
                            $views = $val;
                        } elseif (($metric['name'] ?? '') === 'impressions' && $views === 0) {
                            $views = $val;
                        }
                    }
                } else {
                    // Fallback para tentar 'reach' isolado
                    $fallbackRes = Http::timeout(8)->get("https://graph.facebook.com/{$this->graphVersion}/{$mediaId}/insights", [
                        'metric'       => 'reach',
                        'access_token' => $account->access_token,
                    ]);
                    if ($fallbackRes->successful()) {
                        foreach ($fallbackRes->json('data') ?? [] as $metric) {
                            $val = (int) ($metric['values'][0]['value'] ?? ($metric['value'] ?? 0));
                            if ($val > 0) {
                                $views = $val;
                                break;
                            }
                        }
                    }
                }
            } catch (\Throwable $t) {
                // Silencioso se permissões de insights não estiverem ativas
            }

            return [
                'likes'    => $likes,
                'comments' => $comments,
                'views'    => $views,
            ];
        } catch (\Throwable $e) {
            Log::warning("[InstagramService@fetchMediaStatistics] Erro no media {$mediaId}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Otimiza o arquivo MP4 movendo o moov atom para o início (+faststart)
     * Isso é OBRIGATÓRIO pela Meta Graph API para evitar o erro 2207077
     */
    protected function ensureFaststartVideo(string $filePath): string
    {
        if (!file_exists($filePath) || !str_ends_with(strtolower($filePath), '.mp4')) {
            return $filePath;
        }

        $dir = dirname($filePath);
        $filename = pathinfo($filePath, PATHINFO_FILENAME);
        if (str_ends_with($filename, '_faststart')) {
            return $filePath;
        }

        $faststartPath = $dir . '/' . $filename . '_faststart.mp4';
        if (file_exists($faststartPath) && (filemtime($faststartPath) >= filemtime($filePath)) && filesize($faststartPath) > 0) {
            return $faststartPath;
        }

        // Executa normalização de codec, GOP e moov atom (+faststart) para 100% de compatibilidade com os servidores da Meta
        $cmd = "ffmpeg -y -i " . escapeshellarg($filePath) . " -c:v libx264 -preset veryfast -profile:v main -level 3.1 -pix_fmt yuv420p -g 50 -keyint_min 25 -c:a aac -b:a 128k -ar 44100 -movflags +faststart " . escapeshellarg($faststartPath) . " 2>&1";
        @exec($cmd, $out, $exitCode);

        if ($exitCode === 0 && file_exists($faststartPath) && filesize($faststartPath) > 0) {
            return $faststartPath;
        }

        return $filePath;
    }
}
