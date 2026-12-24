<?php

namespace App\Services\YouTube;

use App\Models\SocialChannelAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class YouTubeService
{
    protected string $clientId;
    protected string $clientSecret;
    protected string $redirectUri;

    public function __construct()
    {
        $this->clientId = config('services.youtube.client_id') ?: env('YOUTUBE_CLIENT_ID', '');
        $this->clientSecret = config('services.youtube.client_secret') ?: env('YOUTUBE_CLIENT_SECRET', '');
        $this->redirectUri = config('services.youtube.redirect_uri') ?: route('admin.youtube.callback');
    }

    /**
     * Verifica se as credenciais do Google Cloud estão configuradas no .env
     */
    public function isConfigured(): bool
    {
        return !empty($this->clientId) && !empty($this->clientSecret);
    }

    /**
     * Gera URL de autorização OAuth do Google
     */
    public function getAuthUrl(?string $state = null): string
    {
        $scopes = [
            'https://www.googleapis.com/auth/youtube.upload',
            'https://www.googleapis.com/auth/youtube',
            'https://www.googleapis.com/auth/youtube.force-ssl',
            'https://www.googleapis.com/auth/userinfo.profile',
        ];

        $params = [
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state ?: csrf_token(),
        ];

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    /**
     * Troca o código de autorização pelos tokens de acesso e refresh
     */
    public function handleCallback(string $code): array
    {
        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri,
        ]);

        if (!$response->successful()) {
            Log::error('[YouTubeService] Erro ao trocar código por token: ' . $response->body());
            return [
                'success' => false,
                'message' => 'Falha ao autenticar com o Google: ' . ($response->json('error_description') ?? $response->body()),
            ];
        }

        $tokenData = $response->json();
        $accessToken = $tokenData['access_token'] ?? null;
        $refreshToken = $tokenData['refresh_token'] ?? null;
        $expiresIn = (int) ($tokenData['expires_in'] ?? 3600);

        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token de acesso não retornado pelo Google.'];
        }

        // Buscar dados do canal no YouTube
        $channelInfo = $this->fetchChannelProfile($accessToken);

        // Desativar qualquer outra conta anterior do YouTube
        SocialChannelAccount::where('provider', 'youtube')->update(['is_active' => false]);

        // Salvar ou atualizar a conta conectada no banco
        $account = SocialChannelAccount::where('provider', 'youtube')
            ->where('channel_id', $channelInfo['id'] ?? 'default')
            ->first() ?? new SocialChannelAccount();

        $account->provider = 'youtube';
        $account->channel_id = $channelInfo['id'] ?? null;
        $account->channel_name = $channelInfo['title'] ?? 'Canal Minha Mania';
        $account->channel_avatar = $channelInfo['avatar'] ?? null;
        $account->access_token = $accessToken;
        if ($refreshToken) {
            $account->refresh_token = $refreshToken;
        }
        $account->token_expires_at = now()->addSeconds($expiresIn - 60);
        $account->is_active = true;
        $account->settings = array_merge($account->settings ?: [], [
            'auto_mark_sold' => true,
            'default_privacy' => 'public',
            'connected_at' => now()->toIso8601String(),
        ]);
        $account->save();

        Log::info("[YouTubeService] Canal '{$account->channel_name}' conectado com sucesso!");

        return [
            'success' => true,
            'message' => "Canal YouTube '{$account->channel_name}' conectado com sucesso!",
            'account' => $account,
        ];
    }

    /**
     * Busca dados do perfil do canal do YouTube autenticado
     */
    protected function fetchChannelProfile(string $accessToken): array
    {
        $res = Http::withToken($accessToken)->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'snippet',
            'mine' => 'true',
        ]);

        if ($res->successful() && !empty($res->json('items.0'))) {
            $item = $res->json('items.0');
            return [
                'id' => $item['id'] ?? null,
                'title' => $item['snippet']['title'] ?? 'Minha Mania',
                'avatar' => $item['snippet']['thumbnails']['default']['url'] ?? null,
            ];
        }

        return ['id' => null, 'title' => 'Minha Mania YouTube', 'avatar' => null];
    }

    /**
     * Obtém um token de acesso válido, renovando automaticamente se expirado
     */
    public function getValidAccessToken(?SocialChannelAccount $account = null): ?string
    {
        $account = $account ?: SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            Log::warning('[YouTubeService] Nenhuma conta do YouTube conectada.');
            return null;
        }

        // Se ainda for válido por pelo menos 2 minutos, usa o atual
        if ($account->token_expires_at && $account->token_expires_at->isAfter(now()->addMinutes(2))) {
            return $account->access_token;
        }

        // Se não tiver refresh token, não é possível renovar
        if (empty($account->refresh_token)) {
            Log::error('[YouTubeService] Refresh token ausente. Reconecte o canal.');
            return null;
        }

        // Renova o token no Google
        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $account->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (!$response->successful()) {
            $errBody = $response->body();
            Log::error('[YouTubeService] Falha ao renovar token de acesso: ' . $errBody);

            $errData = $response->json();
            $errCode = $errData['error'] ?? '';
            // Se o token foi revogado ou expirou no Google, desativa no banco para exigir reconexão
            if (in_array($errCode, ['invalid_grant', 'unauthorized_client', 'invalid_request'])) {
                $account->is_active = false;
                $account->save();
            }
            return null;
        }

        $data = $response->json();
        $account->access_token = $data['access_token'];
        $expiresIn = (int) ($data['expires_in'] ?? 3600);
        $account->token_expires_at = now()->addSeconds($expiresIn - 60);
        $account->save();

        return $account->access_token;
    }

    /**
     * Faz upload do corte de vídeo da peça para o YouTube Shorts
     */
    public function uploadShort($liveItem, array $options = []): array
    {
        $accessToken = $this->getValidAccessToken();
        if (!$accessToken) {
            return [
                'success' => false,
                'needs_reconnect' => true,
                'message' => 'O token do YouTube expirou ou foi revogado pelo Google. Por favor, reconecte o canal.'
            ];
        }

        // 1. Localizar o arquivo de vídeo
        $videoPath = null;
        if (!empty($liveItem->video_cut_path)) {
            $videoPath = Storage::disk('public')->path($liveItem->video_cut_path);
        }

        if (!$videoPath || !file_exists($videoPath) || filesize($videoPath) < 50000) {
            return ['success' => false, 'message' => 'Arquivo de vídeo do corte não encontrado localmente.'];
        }

        // 2. Montar metadados do Short
        $productName = $liveItem->item_nome ?? ($liveItem->item_descricao ?? 'Peça');
        $code = $liveItem->codigo_live ?? $liveItem->id;
        $price = !empty($liveItem->item_price) ? 'R$ ' . number_format($liveItem->item_price, 2, ',', '.') : '';
        $brand = !empty($liveItem->marca) ? $liveItem->marca : '';
        $size = !empty($liveItem->tamanho) ? 'Tam ' . $liveItem->tamanho : '';

        // Título formatado com limite de 100 caracteres e tag #Shorts
        $titleParts = array_filter([$productName, $brand, $size, "#{$code}", '| Brechó Minha Mania #Shorts']);
        $title = implode(' ', $titleParts);
        if (mb_strlen($title) > 100) {
            $title = mb_substr($productName, 0, 45) . " #{$code} - Minha Mania #Shorts";
        }

        // Descrição rica com chamada para ação
        $description = "✨ {$productName}\n";
        if ($brand) $description .= "🏷️ Marca: {$brand}\n";
        if ($size) $description .= "📏 Tamanho: {$size}\n";
        if ($price) $description .= "💰 Valor: {$price}\n";
        $description .= "🔢 Código na Live: #{$code}\n\n";
        $description .= "🛍️ QUER GARANTIR ESSA PEÇA? Comente 'EU QUERO' ou chame no WhatsApp:\n";
        $description .= "👉 https://wa.me/5548984813589?text=" . urlencode("Olá! Vi a peça #{$code} ({$productName}) no YouTube Shorts e quero garantir!") . "\n\n";
        $description .= "🔗 Acesse nossa sacolinha e catálogo: https://minhamania.net\n\n";
        $description .= "#brecho #minhamania #modasustentavel #shorts #lookdodia #desapego";

        $privacyStatus = $options['privacy'] ?? 'public'; // 'public', 'unlisted', 'private'

        $metadata = [
            'snippet' => [
                'title' => $title,
                'description' => $description,
                'tags' => ['brecho', 'minha mania', 'live shopping', 'moda sustentavel', 'desapego', 'shorts', $productName, $brand],
                'categoryId' => '26', // Howto & Style
                'defaultLanguage' => 'pt-BR',
                'defaultAudioLanguage' => 'pt-BR',
            ],
            'status' => [
                'privacyStatus' => $privacyStatus,
                'selfDeclaredMadeForKids' => false,
            ]
        ];

        // 3. Upload Resumable no YouTube Data API v3
        try {
            $fileSize = filesize($videoPath);
            $mimeType = 'video/mp4';

            // 1. Iniciar sessão de upload resumable
            $initResponse = Http::withToken($accessToken)
                ->timeout(60)
                ->connectTimeout(15)
                ->withHeaders([
                    'X-Upload-Content-Type' => $mimeType,
                    'X-Upload-Content-Length' => $fileSize,
                    'Content-Type' => 'application/json; charset=UTF-8',
                ])
                ->post('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', $metadata);

            if (!$initResponse->successful() || !$initResponse->header('Location')) {
                Log::error('[YouTubeService] Falha ao iniciar upload: ' . $initResponse->body());
                return [
                    'success' => false,
                    'message' => 'Erro ao iniciar upload no YouTube: ' . ($initResponse->json('error.message') ?? $initResponse->body())
                ];
            }

            $uploadUrl = $initResponse->header('Location');

            // 2. Enviar o arquivo em blocos (chunks) usando o protocolo oficial Resumable Upload
            // Blocos de 2MB (múltiplo obrigatório de 256KB) e HTTP/1.1 forçado para evitar 'cURL error 56 / connection reset by peer'
            $chunkSize = 2 * 1024 * 1024; // 2MB
            $fileHandle = fopen($videoPath, 'rb');
            $offset = 0;
            $videoId = null;
            $videoData = null;

            while ($offset < $fileSize) {
                $bytesToRead = min($chunkSize, $fileSize - $offset);
                $chunkData = fread($fileHandle, $bytesToRead);
                $rangeEnd = $offset + $bytesToRead - 1;

                $chunkSuccess = false;
                $lastErrorMsg = null;

                for ($attempt = 1; $attempt <= 3; $attempt++) {
                    try {
                        $chunkResponse = Http::withOptions([
                            'version' => 1.1,
                            'timeout' => 120,
                            'connect_timeout' => 20,
                            'allow_redirects' => false,
                        ])->withHeaders([
                            'Content-Type' => $mimeType,
                            'Content-Length' => $bytesToRead,
                            'Content-Range' => "bytes {$offset}-{$rangeEnd}/{$fileSize}",
                        ])->withBody($chunkData, $mimeType)->put($uploadUrl);

                        $statusCode = $chunkResponse->status();

                        if ($statusCode === 308) {
                            // Bloco recebido com sucesso pelo Google, continua para o próximo
                            $chunkSuccess = true;
                            break;
                        } elseif ($statusCode === 200 || $statusCode === 201) {
                            // Upload finalizado!
                            $videoData = $chunkResponse->json();
                            $videoId = $videoData['id'] ?? null;
                            $chunkSuccess = true;
                            break 2;
                        } else {
                            $lastErrorMsg = "HTTP {$statusCode}: " . $chunkResponse->body();
                            Log::warning("[YouTubeService] Erro no chunk {$offset}-{$rangeEnd} (tentativa {$attempt}/3): {$lastErrorMsg}");
                        }
                    } catch (\Throwable $chunkEx) {
                        $lastErrorMsg = $chunkEx->getMessage();
                        Log::warning("[YouTubeService] Exceção no chunk {$offset}-{$rangeEnd} (tentativa {$attempt}/3): {$lastErrorMsg}");
                        usleep(500000); // 500ms
                    }
                }

                if (!$chunkSuccess) {
                    if (is_resource($fileHandle)) {
                        fclose($fileHandle);
                    }
                    return [
                        'success' => false,
                        'message' => 'Falha na conexão com o YouTube durante o envio do vídeo: ' . $lastErrorMsg
                    ];
                }

                $offset += $bytesToRead;
            }

            if (is_resource($fileHandle)) {
                fclose($fileHandle);
            }

            if (!$videoId) {
                return ['success' => false, 'message' => 'YouTube não retornou o ID do vídeo publicado.'];
            }

            $youtubeUrl = "https://youtube.com/shorts/{$videoId}";

            // 3. Gravar dados no banco de dados (live_items)
            DB::table('live_items')
                ->where('id', $liveItem->id)
                ->update([
                    'youtube_video_id' => $videoId,
                    'youtube_url' => $youtubeUrl,
                    'youtube_status' => 'published',
                    'youtube_published_at' => now(),
                    'youtube_error' => null,
                    'updated_at' => now(),
                ]);

            Log::info("[YouTubeService] Vídeo publicado com sucesso! Short: {$youtubeUrl}");

            return [
                'success' => true,
                'message' => "Vídeo publicado com sucesso no YouTube Shorts!",
                'video_id' => $videoId,
                'url' => $youtubeUrl,
            ];

        } catch (\Throwable $e) {
            Log::error('[YouTubeService] Exceção durante upload para o YouTube: ' . $e->getMessage(), [
                'exception' => $e
            ]);

            DB::table('live_items')
                ->where('id', $liveItem->id)
                ->update([
                    'youtube_status' => 'error',
                    'youtube_error' => $e->getMessage(),
                    'updated_at' => now(),
                ]);

            return [
                'success' => false, 
                'message' => 'Instabilidade temporária na conexão com o YouTube (' . $e->getMessage() . '). Por favor, tente novamente.'
            ];
        }
    }

    /**
     * Atualiza o vídeo no YouTube quando o item é vendido (adiciona carimbo de VENDIDO no título, descrição e comentário)
     */
    public function markVideoAsSold($liveItem): array
    {
        $videoId = $liveItem->youtube_video_id ?? null;
        if (!$videoId) {
            return ['success' => false, 'message' => 'Peça não possui vídeo publicado no YouTube.'];
        }

        $accessToken = $this->getValidAccessToken();
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token do YouTube não disponível.'];
        }

        try {
            // 1. Buscar metadados atuais do vídeo no YouTube
            $getRes = Http::withToken($accessToken)->get('https://www.googleapis.com/youtube/v3/videos', [
                'part' => 'snippet,status',
                'id' => $videoId,
            ]);

            if (!$getRes->successful() || empty($getRes->json('items.0'))) {
                return ['success' => false, 'message' => 'Vídeo não encontrado no YouTube.'];
            }

            $currentSnippet = $getRes->json('items.0.snippet');
            $currentStatus = $getRes->json('items.0.status');
            $currentTitle = $currentSnippet['title'] ?? '';

            // Se o título já tem VENDIDO / ESGOTADO, não precisa alterar título
            if (!str_contains($currentTitle, '[🔴 VENDIDO]') && !str_contains($currentTitle, '[🔴 ESGOTADO]')) {
                $newTitle = mb_substr("[🔴 ESGOTADO] " . $currentTitle, 0, 100);
                $currentSnippet['title'] = $newTitle;
            }

            // Atualiza descrição com aviso destacado
            $currentSnippet['description'] = "🚨 AVISO: ESTA PEÇA JÁ FOI VENDIDA / ARREMATADA NA LIVE! 🚨\n" .
                "👉 Para conferir as outras peças disponíveis em nosso catálogo, acesse: https://minhamania.net\n\n" .
                ($currentSnippet['description'] ?? '');

            // Atualiza vídeo via API
            $putRes = Http::withToken($accessToken)->put('https://www.googleapis.com/youtube/v3/videos?part=snippet,status', [
                'id' => $videoId,
                'snippet' => $currentSnippet,
                'status' => $currentStatus,
            ]);

            // 2. Publicar comentário avisando a venda
            $this->postSoldComment($videoId, $liveItem, $accessToken);

            DB::table('live_items')
                ->where('id', $liveItem->id)
                ->update([
                    'youtube_status' => 'sold_updated',
                    'updated_at' => now(),
                ]);

            Log::info("[YouTubeService] Vídeo '{$videoId}' atualizado com status de VENDIDO com sucesso!");

            return [
                'success' => true,
                'message' => "Vídeo do YouTube atualizado com o carimbo de VENDIDO!",
                'video_id' => $videoId,
            ];

        } catch (\Throwable $e) {
            Log::error('[YouTubeService] Erro ao marcar vídeo como vendido no YouTube: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Erro ao atualizar vídeo: ' . $e->getMessage()];
        }
    }

    /**
     * Posta comentário avisando que a peça foi arrematada
     */
    protected function postSoldComment(string $videoId, $liveItem, string $accessToken): void
    {
        try {
            $code = $liveItem->codigo_live ?? $liveItem->id;
            $productName = $liveItem->item_nome ?? 'esta peça';
            $buyer = $liveItem->buyer_name ?? ($liveItem->user_full_name ?? 'uma cliente');

            $commentText = "🔴 Peça #{$code} ({$productName}) ARREMATADA por {$buyer}!\n\n✨ Quer garantir as próximas novidades antes de todo mundo? Acesse nosso catálogo: https://minhamania.net ou chame no WhatsApp (48) 98481-3589.";

            Http::withToken($accessToken)->post('https://www.googleapis.com/youtube/v3/commentThreads?part=snippet', [
                'snippet' => [
                    'videoId' => $videoId,
                    'topLevelComment' => [
                        'snippet' => [
                            'textOriginal' => $commentText,
                        ]
                    ]
                ]
            ]);
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService] Não foi possível postar comentário de venda: ' . $e->getMessage());
        }
    }

    /**
     * Busca os comentários mais recentes postados nos vídeos/shorts do canal
     */
    public function fetchRecentChannelComments(int $maxResults = 50, ?string $pageToken = null): array
    {
        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account || empty($account->channel_id)) {
            return ['success' => false, 'message' => 'Canal do YouTube não conectado ou sem Channel ID.', 'items' => []];
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token do YouTube inválido.', 'items' => []];
        }

        try {
            $params = [
                'part' => 'snippet,replies',
                'allThreadsRelatedToChannelId' => $account->channel_id,
                'maxResults' => min(100, max(1, $maxResults)),
                'order' => 'time',
            ];
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $response = Http::withToken($accessToken)
                ->timeout(20)
                ->get('https://www.googleapis.com/youtube/v3/commentThreads', $params);

            if (!$response->successful()) {
                Log::warning('[YouTubeService] Erro ao buscar comentários do canal: ' . $response->body());
                return [
                    'success' => false,
                    'message' => 'Erro na API do YouTube: ' . ($response->json('error.message') ?? $response->body()),
                    'items' => []
                ];
            }

            $data = $response->json();
            return [
                'success' => true,
                'nextPageToken' => $data['nextPageToken'] ?? null,
                'totalResults' => $data['pageInfo']['totalResults'] ?? 0,
                'items' => $data['items'] ?? []
            ];
        } catch (\Throwable $e) {
            Log::error('[YouTubeService] Exceção ao buscar comentários: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'items' => []];
        }
    }

    /**
     * Busca comentários de um vídeo/short específico
     */
    public function fetchVideoComments(string $videoId, int $maxResults = 50): array
    {
        $accessToken = $this->getValidAccessToken();
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token do YouTube inválido.', 'items' => []];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(20)
                ->get('https://www.googleapis.com/youtube/v3/commentThreads', [
                    'part' => 'snippet,replies',
                    'videoId' => $videoId,
                    'maxResults' => min(100, max(1, $maxResults)),
                    'order' => 'time',
                ]);

            if (!$response->successful()) {
                return ['success' => false, 'message' => $response->body(), 'items' => []];
            }

            return ['success' => true, 'items' => $response->json('items') ?? []];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'items' => []];
        }
    }

    /**
     * Responde a um comentário no YouTube
     */
    public function replyToComment(string $parentCommentId, string $replyText): array
    {
        $accessToken = $this->getValidAccessToken();
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token do YouTube inválido.'];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(20)
                ->post('https://www.googleapis.com/youtube/v3/comments?part=snippet', [
                    'snippet' => [
                        'parentId' => $parentCommentId,
                        'textOriginal' => $replyText,
                    ]
                ]);

            if ($response->successful()) {
                return ['success' => true, 'data' => $response->json()];
            }

            Log::warning('[YouTubeService] Erro ao responder comentário: ' . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::error('[YouTubeService] Exceção ao responder comentário: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Busca estatísticas (visualizações, curtidas e comentários) de um lote de vídeos no YouTube
     */
    public function fetchVideoStatistics($videoIds): array
    {
        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            return [];
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            return [];
        }

        $ids = is_array($videoIds) ? implode(',', array_filter($videoIds)) : trim((string) $videoIds);
        if (empty($ids)) {
            return [];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(15)
                ->get('https://www.googleapis.com/youtube/v3/videos', [
                    'part' => 'statistics,snippet',
                    'id'   => $ids,
                ]);

            if (!$response->successful()) {
                Log::warning('[YouTubeService] Erro ao consultar estatísticas dos vídeos: ' . $response->body());
                return [];
            }

            $items = $response->json('items') ?? [];
            $result = [];
            foreach ($items as $item) {
                $vid = $item['id'] ?? null;
                if (!$vid) continue;
                $stats = $item['statistics'] ?? [];
                $result[$vid] = [
                    'views'    => (int) ($stats['viewCount'] ?? 0),
                    'likes'    => (int) ($stats['likeCount'] ?? 0),
                    'comments' => (int) ($stats['commentCount'] ?? 0),
                ];
            }
            return $result;
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService] Exceção em fetchVideoStatistics: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Localiza a transmissão ao vivo (Live) ativa no canal conectado do YouTube e retorna seu liveChatId.
     */
    public function findActiveLiveBroadcast(bool $forceRefresh = false): ?array
    {
        $cacheKey = 'yt_active_broadcast_v1';
        if ($forceRefresh) {
            \Illuminate\Support\Facades\Cache::forget($cacheKey);
        } elseif (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
            return \Illuminate\Support\Facades\Cache::get($cacheKey);
        }

        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            \Illuminate\Support\Facades\Cache::put($cacheKey, null, now()->addSeconds(60));
            return null;
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            \Illuminate\Support\Facades\Cache::put($cacheKey, null, now()->addSeconds(60));
            return null;
        }

        try {
            $items = [];
            $respAll = Http::withToken($accessToken)
                ->timeout(12)
                ->get('https://www.googleapis.com/youtube/v3/liveBroadcasts', [
                    'part'          => 'snippet,status',
                    'broadcastType' => 'all',
                    'mine'          => 'true',
                    'maxResults'    => 5,
                ]);
            if ($respAll->successful()) {
                foreach (($respAll->json('items') ?? []) as $cand) {
                    $life = strtolower((string) ($cand['status']['lifeCycleStatus'] ?? ''));
                    if (in_array($life, ['live', 'livestarting', 'testing', 'teststarting'], true) && !empty($cand['snippet']['liveChatId'])) {
                        $items[] = $cand;
                        break;
                    }
                }
            }

            if (!empty($items[0]['snippet']['liveChatId'])) {
                $found = [
                    'video_id'     => (string) ($items[0]['id'] ?? ''),
                    'live_chat_id' => (string) $items[0]['snippet']['liveChatId'],
                    'title'        => (string) ($items[0]['snippet']['title'] ?? ''),
                    'status'       => (string) ($items[0]['status']['lifeCycleStatus'] ?? 'live'),
                ];
                \Illuminate\Support\Facades\Cache::put($cacheKey, $found, now()->addMinutes(8));
                return $found;
            }

            \Illuminate\Support\Facades\Cache::put($cacheKey, null, now()->addSeconds(50));
            return null;
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService@findActiveLiveBroadcast] Erro: ' . $e->getMessage());
            \Illuminate\Support\Facades\Cache::put($cacheKey, null, now()->addSeconds(45));
            return null;
        }
    }

    /**
     * Lê novas mensagens do chat ao vivo do YouTube via API oficial (liveChatMessages.list).
     */
    public function fetchLiveChatMessages(string $liveChatId, ?string $pageToken = null): array
    {
        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            return ['success' => false, 'message' => 'Canal YouTube não conectado.'];
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token YouTube inválido ou expirado.'];
        }

        try {
            $params = [
                'liveChatId' => $liveChatId,
                'part'       => 'snippet,authorDetails',
                'maxResults' => 200,
            ];
            if (!empty($pageToken)) {
                $params['pageToken'] = $pageToken;
            }

            $resp = Http::withToken($accessToken)
                ->timeout(12)
                ->get('https://www.googleapis.com/youtube/v3/liveChat/messages', $params);

            if (!$resp->successful()) {
                $errReason = (string) ($resp->json('error.errors.0.reason') ?? '');
                $chatEnded = in_array($errReason, ['liveChatEnded', 'liveChatNotFound', 'liveChatDisabled'], true) || $resp->status() === 404;
                return [
                    'success'    => false,
                    'chat_ended' => $chatEnded,
                    'message'    => (string) ($resp->json('error.message') ?? $resp->body()),
                ];
            }

            $messages = [];
            foreach (($resp->json('items') ?? []) as $item) {
                $snippet = $item['snippet'] ?? [];
                $author = $item['authorDetails'] ?? [];
                $text = trim((string) ($snippet['displayMessage'] ?? ($snippet['textMessageDetails']['messageText'] ?? '')));
                if ($text === '') {
                    continue;
                }
                $messages[] = [
                    'id'            => (string) ($item['id'] ?? ''),
                    'author_name'   => (string) ($author['displayName'] ?? ''),
                    'author_avatar' => $author['profileImageUrl'] ?? null,
                    'is_owner'      => !empty($author['isChatOwner']),
                    'message'       => $text,
                    'published_at'  => $snippet['publishedAt'] ?? null,
                ];
            }

            return [
                'success'             => true,
                'messages'            => $messages,
                'next_page_token'     => $resp->json('nextPageToken'),
                'polling_interval_ms' => (int) ($resp->json('pollingIntervalMillis') ?? 8000),
            ];
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService@fetchLiveChatMessages] Erro: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Consulta espectadores simultâneos (concurrentViewers) e likes (likeCount) da live ativa no YouTube.
     * Custa apenas 1 unidade de cota na YouTube Data API v3 e usa cache de 20s.
     *
     * @return array{viewers: ?int, likes: ?int}
     */
    public function fetchLiveMetrics(string $videoId, bool $forceRefresh = false): array
    {
        $videoId = trim($videoId);
        if ($videoId === '') {
            return ['viewers' => null, 'likes' => null];
        }

        $cacheKey = "yt_live_metrics:{$videoId}";
        if (!$forceRefresh && \Illuminate\Support\Facades\Cache::has($cacheKey)) {
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (is_array($cached)) {
                return [
                    'viewers' => $cached['viewers'] ?? null,
                    'likes'   => $cached['likes'] ?? null,
                ];
            }
        }

        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            return ['viewers' => null, 'likes' => null];
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            return ['viewers' => null, 'likes' => null];
        }

        try {
            $resp = Http::withToken($accessToken)
                ->timeout(8)
                ->get('https://www.googleapis.com/youtube/v3/videos', [
                    'part' => 'liveStreamingDetails,statistics',
                    'id'   => $videoId,
                ]);

            if (!$resp->successful()) {
                return ['viewers' => null, 'likes' => null];
            }

            $item    = $resp->json('items.0');
            $details = is_array($item) ? ($item['liveStreamingDetails'] ?? null) : null;
            $stats   = is_array($item) ? ($item['statistics'] ?? null) : null;

            $likes = (is_array($stats) && isset($stats['likeCount']) && is_numeric($stats['likeCount']))
                ? max(0, (int) $stats['likeCount'])
                : null;

            $viewers = null;
            if (is_array($details) && empty($details['actualEndTime']) && isset($details['concurrentViewers']) && is_numeric($details['concurrentViewers'])) {
                $viewers = max(0, (int) $details['concurrentViewers']);
            }

            $result = ['viewers' => $viewers, 'likes' => $likes];
            \Illuminate\Support\Facades\Cache::put($cacheKey, $result, now()->addSeconds(20));
            return $result;
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService@fetchLiveMetrics] Erro: ' . $e->getMessage());
            return ['viewers' => null, 'likes' => null];
        }
    }

    /**
     * Consulta o número atual de espectadores simultâneos (concurrentViewers) da live ativa no YouTube.
     */
    public function fetchLiveConcurrentViewers(string $videoId, bool $forceRefresh = false): ?int
    {
        return $this->fetchLiveMetrics($videoId, $forceRefresh)['viewers'];
    }

    /**
     * Envia uma mensagem diretamente no chat ao vivo do YouTube como o canal conectado (liveChatMessages.insert).
     */
    public function sendLiveChatMessage(string $liveChatId, string $messageText): array
    {
        $account = SocialChannelAccount::getActiveAccount('youtube');
        if (!$account) {
            return ['success' => false, 'message' => 'Canal YouTube não conectado.'];
        }

        $accessToken = $this->getValidAccessToken($account);
        if (!$accessToken) {
            return ['success' => false, 'message' => 'Token YouTube inválido ou expirado.'];
        }

        $cleanText = mb_substr(trim($messageText), 0, 200);
        if ($cleanText === '') {
            return ['success' => false, 'message' => 'Mensagem vazia.'];
        }

        try {
            $resp = Http::withToken($accessToken)
                ->timeout(12)
                ->post('https://www.googleapis.com/youtube/v3/liveChat/messages?part=snippet', [
                    'snippet' => [
                        'liveChatId' => $liveChatId,
                        'type'       => 'textMessageEvent',
                        'textMessageDetails' => [
                            'messageText' => $cleanText,
                        ],
                    ],
                ]);

            if (!$resp->successful()) {
                $errMsg = (string) ($resp->json('error.message') ?? $resp->body());
                Log::warning("[YouTubeService@sendLiveChatMessage] Falha: {$errMsg}");
                return ['success' => false, 'message' => $errMsg];
            }

            return [
                'success'    => true,
                'message_id' => $resp->json('id'),
            ];
        } catch (\Throwable $e) {
            Log::warning('[YouTubeService@sendLiveChatMessage] Exceção: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}
