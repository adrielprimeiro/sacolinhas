<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\Instagram\InstagramService;
use App\Models\SocialCutComment;
use App\Models\Live;
use App\Models\LiveItem;
use App\Models\LiveMessage;
use App\Models\LiveCodeRequest;
use Carbon\Carbon;

class CheckInstagramReelsCommentsCommand extends Command
{
    protected $signature = 'app:check-instagram-reels-comments {--media_id= : Filtrar apenas por um Reel/post específico} {--auto_reply=1 : Responder automaticamente comentários de intenção de compra}';

    protected $description = 'Monitora comentários em Reels do Instagram, detecta intenção de compra (QUERO) e vincula às peças e lives.';

    public function handle(InstagramService $instagramService)
    {
        $this->info('Iniciando verificação de comentários nos Reels do Instagram...');

        $targetMediaId = $this->option('media_id');
        $autoReply = (bool) $this->option('auto_reply');

        $commentsList = [];

        if ($targetMediaId) {
            $res = $instagramService->fetchMediaComments($targetMediaId, 50);
            if (!empty($res['success']) && !empty($res['items'])) {
                foreach ($res['items'] as $c) {
                    $c['media_id'] = $targetMediaId;
                    $commentsList[] = $c;
                }
            }
        } else {
            // 1. Buscar comentários das mídias recentes da conta (@de_minha_mania) que possuem comments_count > 0
            $res = $instagramService->fetchRecentAccountMediaWithComments(35);
            if (!empty($res['success']) && !empty($res['items'])) {
                $commentsList = $res['items'];
            }

            // 2. Complementar verificando cortes publicados em live_items com instagram_media_id (apenas Reels)
            $recentCutItems = LiveItem::whereNotNull('instagram_media_id')
                ->where('instagram_status', 'published')
                ->where(function ($q) {
                    $q->whereNull('instagram_url')
                      ->orWhere('instagram_url', 'not like', '%/stories/%');
                })
                ->orderByDesc('id')
                ->limit(25)
                ->get();

            $checkedMediaIds = array_unique(array_filter(array_column($commentsList, 'media_id')));

            foreach ($recentCutItems as $cutItem) {
                $mId = trim((string) $cutItem->instagram_media_id);
                if (!$mId || in_array($mId, $checkedMediaIds, true)) {
                    continue;
                }
                $checkedMediaIds[] = $mId;

                $mRes = $instagramService->fetchMediaComments($mId, 30);
                if (!empty($mRes['success']) && !empty($mRes['items'])) {
                    foreach ($mRes['items'] as $c) {
                        $c['media_id'] = $mId;
                        $c['live_item_id'] = $cutItem->id;
                        $c['media_permalink'] = $cutItem->instagram_url;
                        $commentsList[] = $c;
                    }
                }
            }
        }

        if (empty($commentsList)) {
            $this->line('Nenhum comentário encontrado nos Reels do Instagram.');
            return Command::SUCCESS;
        }

        // Palavras-chave reais de intenção (removidos "meu"/"minha" soltos que causavam falsos positivos em "Meu Deus")
        $intentPattern = '/\b(quero|eu\s+quero|quero\s+essa|quero\s+esse|link|manda\s+o?\s*link|me\s+manda|manda\s+no\s+direct|direct|reserva|reservar|tenho\s+interesse|comprar|ainda\s+tem|t[aá]\s+dispon[ií]vel|dispon[ií]vel|qual\s+o\s+valor|valor|pre[cç]o|quanto\s+custa|quanto\s+[eé]|quanto|tens|vc\s+tem|voc[eê]\s+tem|compro|fica\s+comigo|[eé]\s+minha|[eé]\s+meu|site)\b/iu';

        $account = $instagramService->getActiveAccount();
        $ownUsername = strtolower(ltrim((string) ($account->channel_name ?? 'de_minha_mania'), '@'));
        $canSendDm = $autoReply ? $instagramService->hasMessagingPermission() : false;

        $newCount = 0;
        $updatedCount = 0;
        $intentCount = 0;
        $repliedCount = 0;
        $dmSentCount = 0;

        foreach ($commentsList as $c) {
            $commentId = (string) ($c['id'] ?? '');
            if ($commentId === '') continue;

            $mediaId = (string) ($c['media_id'] ?? 'unknown');
            $text = trim((string) ($c['text'] ?? ''));
            $authorUsername = trim((string) ($c['username'] ?? ($c['from']['username'] ?? '')));

            // Nunca processar/responder comentários da própria conta da loja
            if ($authorUsername !== '' && strtolower(ltrim($authorUsername, '@')) === $ownUsername) {
                continue;
            }

            $authorName = $authorUsername !== '' ? '@' . ltrim($authorUsername, '@') : 'Cliente Instagram';
            $authorId = $c['from']['id'] ?? null;
            $publishedAt = !empty($c['timestamp']) ? Carbon::parse($c['timestamp']) : now();

            $videoUrl = $c['media_permalink'] ?? null;
            $rawCaption = trim(preg_replace('/\s+/', ' ', (string) ($c['media_caption'] ?? '')));
            $videoTitle = $rawCaption !== '' ? mb_substr($rawCaption, 0, 140) : null;
            $videoThumb = $c['media_thumbnail'] ?? null;

            $isPurchaseIntent = (bool) preg_match($intentPattern, $text, $matches);
            $detectedKeyword = $matches[0] ?? null;

            // Detecta se a seguidora comentou um tamanho (ex: "M", "Tam G", "Quero GG", "38")
            $detectedSize = $this->extractRequestedSize($text);
            if ($detectedSize !== null && !$isPurchaseIntent) {
                $isPurchaseIntent = true;
                $detectedKeyword = "Tam {$detectedSize}";
            }

            // 1. Localizar a peça correspondente (pelo instagram_media_id, pelo permalink ou pelo #código na legenda do Reel)
            $liveItem = null;
            if (!empty($c['live_item_id'])) {
                $liveItem = LiveItem::with(['item', 'live'])->find($c['live_item_id']);
            }
            if (!$liveItem && $mediaId !== 'unknown') {
                $liveItem = LiveItem::with(['item', 'live'])
                    ->where('instagram_media_id', $mediaId)
                    ->first();
            }
            if (!$liveItem && $videoUrl) {
                $liveItem = LiveItem::with(['item', 'live'])
                    ->where('instagram_url', $videoUrl)
                    ->first();
            }
            if (!$liveItem && $rawCaption !== '') {
                if (preg_match('/Pe[cç]a\s*#(\d+)/iu', $rawCaption, $capMatch)) {
                    $liveItem = LiveItem::with(['item', 'live'])
                        ->where('codigo_live', $capMatch[1])
                        ->orderByDesc('id')
                        ->first();
                }
            }

            // 2. Se o Reel é a gravação de uma Live inteira, localizar a Live correspondente pela data do Reel
            $matchedLiveId = $liveItem ? $liveItem->live_id : null;
            if (!$matchedLiveId && !empty($c['media_timestamp'])) {
                $mediaDate = Carbon::parse($c['media_timestamp'])->timezone('America/Sao_Paulo');
                $candidateLive = Live::whereBetween('data', [
                    $mediaDate->copy()->subDays(2)->startOfDay(),
                    $mediaDate->copy()->endOfDay()
                ])->orderByDesc('data')->orderByDesc('id')->first();

                if ($candidateLive) {
                    $matchedLiveId = $candidateLive->id;
                }
            }

            // 3. Se o comentário cita um código numérico de peça (ex: "Tens esse 86", "98 vc tem", "Quero 105"), vincula à peça da Live!
            // Ignora números típicos de calçado/numeração (33..46) quando acompanhados de "tam/tamanho/numero" para não confundir com código da live.
            $explicitSizeWord = (bool) preg_match('/\b(tam|tamanho|num|n[uú]mero|cal[cç]o|visto)\b/iu', $text);
            if (!$liveItem && !$explicitSizeWord && preg_match('/\b(\d{2,3})\b/', $text, $codeMatch)) {
                $spokenCode = $codeMatch[1];
                $numVal = (int) $spokenCode;
                // Se o comentário for apenas um número de tamanho (33..46) e NÃO houver live recente associada, trata como tamanho
                $itemQuery = LiveItem::with(['item', 'live'])->where('codigo_live', $spokenCode);
                if ($matchedLiveId) {
                    $liveItem = (clone $itemQuery)->where('live_id', $matchedLiveId)->first();
                } elseif ($numVal < 33 || $numVal > 46) {
                    $liveItem = $itemQuery->orderByDesc('id')->first();
                }
                if ($liveItem) {
                    $matchedLiveId = $liveItem->live_id;
                    $detectedSize = null; // Prioriza a peça exata da live
                    if (!$isPurchaseIntent) {
                        $isPurchaseIntent = true;
                        $detectedKeyword = "#{$spokenCode}";
                    }
                }
            }

            $existing = SocialCutComment::where('platform', 'instagram')
                ->where('comment_id', $commentId)
                ->first();

            if ($existing) {
                $updates = [];
                if ($authorUsername !== '' && ($existing->author_name === 'Cliente Instagram' || empty($existing->author_name))) {
                    $updates['author_name'] = $authorName;
                }
                if ($videoUrl && empty($existing->video_url)) {
                    $updates['video_url'] = $videoUrl;
                }
                if ($videoTitle && empty($existing->video_title)) {
                    $updates['video_title'] = $videoTitle;
                }
                if ($videoThumb && ($existing->video_thumbnail !== $videoThumb)) {
                    $updates['video_thumbnail'] = $videoThumb;
                }
                if ($liveItem && empty($existing->live_item_id)) {
                    $updates['live_item_id'] = $liveItem->id;
                }
                if ($matchedLiveId && empty($existing->live_id)) {
                    $updates['live_id'] = $matchedLiveId;
                }
                if ($isPurchaseIntent && !$existing->is_purchase_intent) {
                    $updates['is_purchase_intent'] = true;
                    $updates['detected_keyword'] = $detectedKeyword;
                }
                if (!empty($updates)) {
                    $existing->update($updates);
                    $updatedCount++;
                }
                continue;
            }

            $igComment = SocialCutComment::create([
                'platform' => 'instagram',
                'comment_id' => $commentId,
                'video_id' => $mediaId,
                'video_url' => $videoUrl,
                'video_title' => $videoTitle,
                'video_thumbnail' => $videoThumb,
                'live_item_id' => $liveItem ? $liveItem->id : null,
                'live_id' => $matchedLiveId,
                'author_name' => $authorName,
                'author_channel_id' => $authorId,
                'author_profile_image' => null,
                'comment_text' => $text,
                'is_purchase_intent' => $isPurchaseIntent,
                'detected_keyword' => $detectedKeyword,
                'published_at' => $publishedAt,
            ]);

            $newCount++;

            if ($isPurchaseIntent) {
                $intentCount++;

                if ($liveItem && $liveItem->live_id) {
                    $liveMessage = LiveMessage::create([
                        'live_id' => $liveItem->live_id,
                        'plataforma' => 'instagram',
                        'host_account' => 'Minha Mania',
                        'username' => $authorName,
                        'message' => $text,
                        'avatar_url' => null,
                        'is_marked' => true,
                        'captured_at' => $publishedAt,
                    ]);

                    $codigo = $liveItem->codigo_live ?: ($liveItem->item ? $liveItem->item->codigo : $liveItem->item_id);
                    LiveCodeRequest::create([
                        'live_id' => $liveItem->live_id,
                        'live_message_id' => $liveMessage->id,
                        'username' => $authorName,
                        'user_id' => null,
                        'item_id' => $liveItem->item_id,
                        'codigo' => $codigo,
                        'message_text' => $text,
                        'status' => 'pending',
                    ]);
                }

                if ($autoReply) {
                    [$dmText, $publicAfterDm, $publicFallback] = $this->buildSmartReplyMessages(
                        $authorName,
                        $liveItem,
                        $detectedSize
                    );

                    $dmDelivered = false;
                    if ($canSendDm) {
                        $dmRes = $instagramService->sendPrivateReplyToComment($commentId, $dmText);
                        if (!empty($dmRes['success'])) {
                            $dmDelivered = true;
                            $dmSentCount++;
                        } elseif (!empty($dmRes['needs_reconnect'])) {
                            $canSendDm = false; // Evita repetir erro de permissão no mesmo lote
                        }
                    }

                    $replyText = $dmDelivered ? $publicAfterDm : $publicFallback;
                    $replyRes = $instagramService->replyToComment($commentId, $replyText);

                    if ($dmDelivered || !empty($replyRes['success'])) {
                        $savedReply = $dmDelivered
                            ? "[Direct enviado] {$dmText}\n---\n[Comentário] {$replyText}"
                            : $replyText;

                        $igComment->update([
                            'reply_sent'    => true,
                            'reply_text'    => mb_substr($savedReply, 0, 1900),
                            'reply_sent_at' => now(),
                        ]);
                        $repliedCount++;
                    }
                }
            }
        }

        $this->info("✅ Instagram Reels sincronizado: {$newCount} novos, {$updatedCount} enriquecidos ({$intentCount} intenções, {$repliedCount} respostas, {$dmSentCount} Directs enviados).");
        return Command::SUCCESS;
    }

    /**
     * Detecta se a seguidora comentou um tamanho de roupa ou calçado (ex: "M", "Tam G", "Quero 38", "GG").
     */
    protected function extractRequestedSize(string $text): ?string
    {
        $clean = trim($text);
        if ($clean === '') {
            return null;
        }

        // 1) Formato explícito com palavra tamanho/tam/numero/calço/visto
        if (preg_match('/\b(?:tam(?:anho)?\.?|n[uú]m(?:ero)?\.?|cal[cç]o|visto)\s*[:\-]?\s*(PP|P|M|G|GG|XG|G1|G2|3[3-9]|4[0-6])\b/iu', $clean, $m)) {
            return strtoupper($m[1]);
        }

        // 2) Comentário curto típico de CTA de Reels ("M", "G!", "Quero M", "Link GG", "38", "M por favor")
        $noEmoji = trim(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $clean) ?? '');
        $noEmoji = preg_replace('/\s+/', ' ', $noEmoji) ?? '';
        if (mb_strlen($noEmoji) <= 26 && preg_match('/^(?:(?:eu\s+)?quero|link|manda(?:\s+o\s+link)?|tam(?:anho)?|meu)?\s*(PP|P|M|G|GG|XG|G1|G2|3[3-9]|4[0-6])(?:\s+(?:pfv|por\s+favor|pls))?$/iu', $noEmoji, $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    /**
     * Monta [dmText, publicReplyAfterDm, publicReplyFallback] sempre apontando para minhamania.net com UTM.
     */
    protected function buildSmartReplyMessages(string $authorName, ?LiveItem $liveItem, ?string $detectedSize): array
    {
        $baseUrl = rtrim((string) config('app.url', 'https://minhamania.net'), '/');
        if (!str_starts_with($baseUrl, 'http')) {
            $baseUrl = 'https://minhamania.net';
        }

        $item = $liveItem?->item;
        $codigo = $liveItem ? ($liveItem->codigo_live ?: ($item ? $item->codigo : $liveItem->item_id)) : '';
        $isSold = false;
        if ($liveItem) {
            $isSold = !empty($liveItem->buyer_name)
                || !empty($liveItem->user_id)
                || ($item && !in_array(strtolower((string) $item->status), ['disponivel', 'loja', 'estoque'], true));
        }

        // Caso 1: Peça específica do Reel AINDA DISPONÍVEL
        if ($liveItem && $item && !$isSold) {
            $itemName = trim((string) ($item->nome_do_produto ?: 'essa peça'));
            $itemSize = strtoupper(trim((string) ($item->tamanho ?? '')));
            $precoFmt = number_format((float) ($item->preco ?? 0), 2, ',', '.');
            $url = "{$baseUrl}/loja/produtos/{$item->id}?" . http_build_query([
                'utm_source'   => 'ig_reels_dm',
                'utm_medium'   => 'comment_dm',
                'utm_campaign' => 'peca_' . $item->id,
            ]);

            $sizeTxt = $itemSize !== '' ? " (Tam {$itemSize})" : '';
            $priceTxt = ((float) ($item->preco ?? 0) > 0) ? " — R$ {$precoFmt}" : '';

            $dmText = "Oi {$authorName}! 💖 Aqui está o link direto da peça *{$itemName}*{$sizeTxt}{$priceTxt} para você ver o vídeo completo e garantir na sua sacolinha:\n\n{$url}\n\nPeça única — quem já tem sacolinha aberta aproveita o mesmo frete! 🛍️✨";
            $publicAfterDm = "Oi {$authorName}! 💌 Te mandei o link direto dessa peça no seu Direct! Confere lá ✨🛍️";
            $publicFallback = "Oi {$authorName}! ✨ Essa peça ({$itemName}{$sizeTxt}) está disponível em minhamania.net — acesse pelo link da bio" . ($codigo ? " e busque por #{$codigo}" : '') . " para garantir na sua sacolinha! 🛍️";

            return [$dmText, $publicAfterDm, $publicFallback];
        }

        // Caso 2: Peça específica do Reel JÁ VENDIDA -> redireciona para peças disponíveis no mesmo tamanho!
        if ($liveItem && $isSold) {
            $fallbackSize = $detectedSize ?: strtoupper(trim((string) ($item->tamanho ?? '')));
            $ignoredSizes = ['', 'U', 'UNICO', 'ÚNICO', 'N/A', '-'];
            $hasSize = !in_array($fallbackSize, $ignoredSizes, true) && mb_strlen($fallbackSize) <= 6;

            if ($hasSize) {
                $url = "{$baseUrl}/?" . http_build_query([
                    'tamanho'       => $fallbackSize,
                    'tamanho_exato' => 1,
                    'com_video'     => 1,
                    'utm_source'    => 'ig_reels_dm',
                    'utm_medium'    => 'sold_fallback',
                    'utm_campaign'  => 'tam_' . strtolower($fallbackSize),
                ]);
                $dmText = "Oi {$authorName}! Essa peça acabou de ser arrematada 💛 Mas separei outras opções lindas *Tam {$fallbackSize}* disponíveis em vídeo agora no site:\n\n{$url}\n\nQuem sabe seu achado está lá! ✨🛍️";
                $publicAfterDm = "Oi {$authorName}! Essa já foi arrematada 💛 Mas te mandei no Direct outras peças *Tam {$fallbackSize}* disponíveis em vídeo! 💌✨";
                $publicFallback = "Oi {$authorName}! Essa já foi arrematada 💛 Mas temos várias opções *Tam {$fallbackSize}* em vídeo em minhamania.net (link na bio)! ✨";
            } else {
                $url = "{$baseUrl}/?" . http_build_query([
                    'com_video'    => 1,
                    'utm_source'   => 'ig_reels_dm',
                    'utm_medium'   => 'sold_fallback',
                    'utm_campaign' => 'vitrine_videos',
                ]);
                $dmText = "Oi {$authorName}! Essa peça acabou de ser arrematada 💛 Mas separei todas as novidades em vídeo disponíveis agora no site:\n\n{$url}\n\nVocê pode filtrar pelo seu tamanho lá! ✨🛍️";
                $publicAfterDm = "Oi {$authorName}! Essa já foi arrematada 💛 Mas te mandei no Direct o link das novidades disponíveis em vídeo! 💌✨";
                $publicFallback = "Oi {$authorName}! Essa já foi arrematada 💛 Mas temos novidades em vídeo todos os dias em minhamania.net (link na bio)! ✨";
            }

            return [$dmText, $publicAfterDm, $publicFallback];
        }

        // Caso 3: Comentou um TAMANHO específico (ex: "M", "Tam G", "38") -> link filtrado no tamanho dela!
        if ($detectedSize !== null) {
            $url = "{$baseUrl}/?" . http_build_query([
                'tamanho'       => $detectedSize,
                'tamanho_exato' => 1,
                'com_video'     => 1,
                'utm_source'    => 'ig_reels_dm',
                'utm_medium'    => 'size_dm',
                'utm_campaign'  => 'tam_' . strtolower($detectedSize),
            ]);
            $dmText = "Oi {$authorName}! 💖 Separei as peças *Tam {$detectedSize}* disponíveis em vídeo agora na Minha Mania para você garimpar:\n\n{$url}\n\nPeças únicas — quem já tem sacolinha aberta coloca no mesmo frete! 🛍️✨";
            $publicAfterDm = "Oi {$authorName}! 💌 Te mandei no Direct o link já filtrado no *Tam {$detectedSize}*! Confere lá ✨🛍️";
            $publicFallback = "Oi {$authorName}! ✨ Todas as peças *Tam {$detectedSize}* em vídeo estão em minhamania.net — acesse pelo link da bio e toque no filtro *{$detectedSize}*! 🛍️";

            return [$dmText, $publicAfterDm, $publicFallback];
        }

        // Caso 4: Intenção genérica ("QUERO", "LINK", "QUAL O VALOR") num Reel geral/compilado
        $url = "{$baseUrl}/?" . http_build_query([
            'com_video'    => 1,
            'utm_source'   => 'ig_reels_dm',
            'utm_medium'   => 'general_dm',
            'utm_campaign' => 'vitrine_videos',
        ]);
        $dmText = "Oi {$authorName}! 💖 Aqui está o link da nossa vitrine em vídeo (você pode filtrar pelo seu tamanho e reservar direto na sacolinha!):\n\n{$url}\n\nSe quiser, me responde aqui seu tamanho que já te mando filtrado! ✨🛍️";
        $publicAfterDm = "Oi {$authorName}! 💌 Te mandei o link da nossa vitrine no seu Direct! Confere lá ✨🛍️";
        $publicFallback = "Oi {$authorName}! ✨ Todas as peças disponíveis em vídeo (com preço e tamanho) estão em minhamania.net — acesse pelo link da bio para reservar na sacolinha! 🛍️";

        return [$dmText, $publicAfterDm, $publicFallback];
    }
}
