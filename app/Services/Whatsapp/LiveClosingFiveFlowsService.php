<?php

namespace App\Services\Whatsapp;

use App\Http\Controllers\LiveController;
use App\Http\Controllers\PortalClienteController;
use App\Models\User;
use App\Services\MelhorEnvioService;
use App\Services\ShippingCalculatorService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Motor de Fechamento de Live em 2 Etapas com os 5 Perfis de Cliente
 * direto no WhatsApp Oficial (Meta Cloud API) + atalho opcional autologin para o Portal.
 *
 * Perfis (PortalClienteController::resolveUserWelcomeFlow):
 * 1. first_purchase — Primeira Compra
 * 2. no_bag         — Cliente Recorrente sem sacolinha aberta
 * 3. regular        — Cliente Recorrente com sacolinha aberta
 * 4. clube          — Membro do Clube Mania
 * 5. pendencies     — Sacolinha Vencida / Bloqueada / Pendências
 */
class LiveClosingFiveFlowsService
{
    public const PIX_KEY_MATRIZ = 'mania@maniademelissa.com';

    protected MetaWhatsappCloudService $cloud;

    public function __construct(MetaWhatsappCloudService $cloud)
    {
        $this->cloud = $cloud;
    }

    /**
     * ETAPA 1 — Dispara o Template Utilitário Oficial (com botão clicável "Ver meu resumo").
     * Custa apenas 1 mensagem Utility (~R$ 0,04) e abre janela GRATUITA de 24h assim que a cliente toca no botão.
     */
    public function sendStage1Template(int $userId, int $liveId, ?string $overridePhone = null, ?int $logUserId = null): array
    {
        $user = User::find($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'Cliente não encontrada.'];
        }

        $targetPhone = $overridePhone ?: ($user->whatsapp ?: ($user->phone ?: ($user->telefone_principal ?: $user->telefone_2)));
        $to = MetaWhatsappCloudService::normalizeBrazilPhone((string) $targetPhone);
        if (strlen($to) < 10) {
            return ['success' => false, 'error' => 'Cliente sem telefone WhatsApp válido.'];
        }

        $dadosLive = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('live_id', $liveId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('COUNT(*) as total_rows, SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
            ->first();

        $totalItens = (int) ($dadosLive?->num_items ?: ($dadosLive?->total_rows ?? 0));
        if ($totalItens === 0) {
            $dadosLive = DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('live_id', $liveId)
                ->selectRaw('COUNT(*) as total_rows, SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
                ->first();
            $totalItens = (int) ($dadosLive?->num_items ?: ($dadosLive?->total_rows ?? 0));
        }

        $valorTotalFmt = number_format((float) ($dadosLive?->valor_total ?? 0), 2, ',', '.');
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';

        $isTest = ($overridePhone !== null || ($logUserId !== null && $logUserId !== $userId));

        // Garante que o PDF da live já fique gerado e salvo em live_pdfs
        $this->ensureLivePdfReady($userId, $liveId, !$isTest);

        $templateName = (string) config('services.whatsapp_cloud.closing_template', 'fechamento_live_resumo');
        $lang = (string) config('services.whatsapp_cloud.closing_lang', 'pt_BR');

        // Parâmetros {{1}}=Nome, {{2}}=Live#, {{3}}=Qtd peças, {{4}}=Valor
        $res = $this->cloud->sendTemplate(
            $to,
            $templateName,
            [$primeiroNome, (string) $liveId, (string) $totalItens, $valorTotalFmt],
            $lang
        );

        $this->logOutboundMessage(
            $logUserId ?? $userId,
            $liveId,
            $to,
            ($isTest ? "[TESTE cliente #{$userId} {$primeiroNome}] " : '') . "Template {$templateName}: Oi {$primeiroNome}! Seu resumo da Live #{$liveId} ({$totalItens} peça(s) — R$ {$valorTotalFmt}) está pronto.",
            $isTest ? 'test' : 'first',
            $res
        );

        return array_merge($res, [
            'user_id' => $userId,
            'live_id' => $liveId,
            'to'      => $to,
        ]);
    }

    /**
     * ETAPA 2 — Disparada gratuitamente (janela 24h) quando a cliente toca no botão do Template 1
     * (ou sob demanda em testes). Envia o PDF + mensagem sob medida para o perfil (1 a 5) + botões interativos nativos.
     */
    public function sendStage2Flow(
        int $userId,
        int $liveId,
        string $toPhone,
        ?string $forceFlow = null,
        ?int $logUserId = null
    ): array {
        $isTest = ($logUserId !== null && $logUserId !== $userId) || $forceFlow !== null;
        $user = User::find($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'Cliente não encontrada.'];
        }

        $to = MetaWhatsappCloudService::normalizeBrazilPhone($toPhone);
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';

        $resolved = PortalClienteController::resolveUserWelcomeFlow($userId, $liveId);
        $flow = ($forceFlow && in_array($forceFlow, ['first_purchase', 'no_bag', 'regular', 'clube', 'pendencies'], true))
            ? $forceFlow
            : $resolved['flow'];

        // Resumo dos itens da live atual
        $dadosLive = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('live_id', $liveId)
            ->selectRaw('COUNT(*) as total_rows, SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
            ->first();
        $qtdLive = (int) ($dadosLive?->num_items ?: ($dadosLive?->total_rows ?? 0));
        $valLive = (float) ($dadosLive?->valor_total ?? 0);
        $valLiveFmt = number_format($valLive, 2, ',', '.');

        // Resumo da sacolinha total (incluindo live atual)
        $dadosSacolaTotal = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('status', '!=', 'pedido')
            ->selectRaw('MIN(add_at) as abertura, COUNT(*) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
            ->first();
        $aberturaFmt = !empty($dadosSacolaTotal?->abertura)
            ? Carbon::parse($dadosSacolaTotal->abertura)->format('d/m/Y')
            : date('d/m/Y');
        $qtdSacolaTotal = (int) ($dadosSacolaTotal?->num_items ?? $qtdLive);
        $valSacolaTotal = (float) ($dadosSacolaTotal?->valor_total ?? $valLive);
        $valSacolaTotalFmt = number_format($valSacolaTotal, 2, ',', '.');

        $saldoCliente = (float) ($resolved['saldoCliente'] ?? 0);
        $saldoFmt = number_format(abs($saldoCliente), 2, ',', '.');
        $oldestDateFmt = $resolved['oldestItemDateFmt'] ?? $aberturaFmt;
        $isExpired = !empty($resolved['isExpired']);

        // Link curto autologin sem senha (https://minhamania.net/p/XXXXXXXXXX)
        $portalLink = $this->makeShortPortalLink($userId, "/portal/boas-vindas?flow={$flow}");

        // 1) Garante e envia o PDF da live (prioriza upload direto na Media API da Meta para 100% de confiabilidade)
        $pdfInfo = $this->ensureLivePdfReady($userId, $liveId, !$isTest);
        $pdfRes = null;
        if ($pdfInfo && (!empty($pdfInfo['path']) || !empty($pdfInfo['url']))) {
            $fileSlug = Str::slug($primeiroNome, '_');
            $pdfFilename = "Fechamento_Live_{$liveId}_{$fileSlug}.pdf";
            $pdfCaption = "📄 Fechamento da Live #{$liveId} — {$qtdLive} peça(s) (R$ {$valLiveFmt})";
            $absPath = !empty($pdfInfo['path'])
                ? storage_path('app/public/' . ltrim((string) $pdfInfo['path'], '/'))
                : '';

            if ($absPath !== '' && is_file($absPath)) {
                $pdfRes = $this->cloud->sendDocumentFromFile(
                    $to,
                    $absPath,
                    $pdfFilename,
                    $pdfCaption,
                    $pdfInfo['url'] ?? null
                );
            } else {
                $pdfRes = $this->cloud->sendDocument(
                    $to,
                    (string) $pdfInfo['url'],
                    $pdfFilename,
                    $pdfCaption
                );
            }
            $this->logOutboundMessage(
                $logUserId ?? $userId,
                $liveId,
                $to,
                ($isTest ? "[TESTE {$primeiroNome}] " : '') . $pdfCaption,
                $isTest ? 'test' : 'second',
                $pdfRes,
                $pdfInfo['url'],
                'application/pdf'
            );

            if (!$isTest && !empty($pdfRes['success'])) {
                DB::table('live_pdfs')
                    ->where('live_id', $liveId)
                    ->where('user_id', $userId)
                    ->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
            }
        }

        // 2) Monta o texto + botões nativos clicáveis sob medida para cada um dos 5 fluxos
        $built = $this->buildFlowMessageAndButtons(
            $flow,
            $primeiroNome,
            $liveId,
            $qtdLive,
            $valLiveFmt,
            $qtdSacolaTotal,
            $valSacolaTotalFmt,
            $aberturaFmt,
            $saldoCliente,
            $saldoFmt,
            $oldestDateFmt,
            $isExpired,
            $portalLink
        );

        $msgRes = $this->cloud->sendInteractiveButtons(
            $to,
            $built['body'],
            $built['buttons'],
            $built['header'] ?? null,
            $built['footer'] ?? 'Minha Mania Brechó 💖'
        );

        $this->logOutboundMessage(
            $logUserId ?? $userId,
            $liveId,
            $to,
            ($isTest ? "[TESTE {$flow} • {$primeiroNome}]\n" : '') . $built['body'],
            $isTest ? 'test' : 'second',
            $msgRes
        );

        return [
            'success' => !empty($msgRes['success']),
            'flow'    => $flow,
            'label'   => $resolved['label'] ?? $flow,
            'pdf_res' => $pdfRes,
            'msg_res' => $msgRes,
        ];
    }

    /**
     * ETAPA 3 — Trata o clique da cliente nos botões interativos nativos da Mensagem 2.
     */
    public function handleInteractiveButtonTap(
        int $userId,
        ?int $liveId,
        string $toPhone,
        string $buttonId
    ): array {
        $user = User::find($userId);
        $primeiroNome = trim(explode(' ', trim((string) ($user?->name ?? '')))[0] ?? '') ?: 'amiga';
        $pix = self::PIX_KEY_MATRIZ;

        $portalLink = $this->makeShortPortalLink($userId);

        // Parse formato "acao:liveId" ou "acao"
        $parts = explode(':', $buttonId);
        $action = $parts[0] ?? $buttonId;
        if (!$liveId && !empty($parts[1]) && is_numeric($parts[1])) {
            $liveId = (int) $parts[1];
        }

        if ($action === 'confirmar_resumo' || $action === 'ver_resumo') {
            $targetLiveId = $liveId ?: (int) DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->whereNotNull('live_id')
                ->orderByDesc('live_id')
                ->value('live_id');
            if ($targetLiveId > 0) {
                return $this->sendStage2Flow($userId, $targetLiveId, $toPhone);
            }
        }

        $replySpec = match ($action) {
            'guardar_sacolinha' => [
                'body' => "Perfeito, *{$primeiroNome}*! 🛍️ Suas peças estão reservadas na sua sacolinha (você pode juntar por até 30 dias).\n\n"
                    . "Para confirmar o pagamento:\n"
                    . "• *PIX:* `{$pix}` (envie o comprovante aqui mesmo!)\n"
                    . "• *Cartão de crédito:* me avisa aqui ou toque no botão abaixo para pagar direto no seu portal (entra sem senha).",
                'cta_text' => 'Abrir meu Portal',
                'footer' => 'Acesso direto sem senha • Minha Mania',
            ],

            'confirmar_clube' => [
                'body' => "Tudo certinho, *{$primeiroNome}*! 👑 Suas peças já foram somadas à sua sacolinha do *Clube Mania*.\n\n"
                    . "Quando quiser pedir o envio com o benefício do Clube, é só me chamar por aqui ou tocar no botão abaixo:",
                'cta_text' => 'Portal do Clube',
                'footer' => 'Clube Mania • Acesso sem senha',
            ],

            'quero_envio' => $this->buildShippingQuoteReply($user, $primeiroNome, $liveId),

            'pagar_cartao' => [
                'body' => "Claro, *{$primeiroNome}*! 💳\n\n"
                    . "• Toque no botão abaixo para pagar no cartão de crédito direto pelo seu portal (entra sem senha), ou\n"
                    . "• Aguarde um instante que nossa equipe te manda o link aqui:",
                'cta_text' => 'Pagar no Cartão',
                'footer' => 'Pagamento seguro • Minha Mania',
            ],

            'regularizar_pendencia' => [
                'body' => "Obrigado, *{$primeiroNome}*! 💛\n\n"
                    . "• Você pode regularizar pelo *PIX* (`{$pix}` e mandar o comprovante aqui),\n"
                    . "• Pedir o link do cartão ou\n"
                    . "• Resolver em 1 toque no botão abaixo:",
                'cta_text' => 'Regularizar Agora',
                'footer' => 'Acesso direto sem senha • Minha Mania',
            ],

            'falar_equipe' => [
                'body' => "Combinado, *{$primeiroNome}*! 💬\n\n"
                    . "Pode escrever aqui o que você precisa ajustar ou qual peça deseja revisar que nossa equipe já vai te atender!",
                'cta_text' => null,
                'footer' => null,
            ],

            default => null,
        };

        if ($replySpec === null) {
            return ['success' => false, 'handled' => false];
        }

        if (!empty($replySpec['cta_text'])) {
            $res = $this->cloud->sendCtaUrlButton(
                $toPhone,
                $replySpec['body'],
                $replySpec['cta_text'],
                $portalLink,
                null,
                $replySpec['footer'] ?? 'Minha Mania Brechó 💖'
            );
            $logBody = $replySpec['body'] . "\n[Botão: {$replySpec['cta_text']} → {$portalLink}]";
        } else {
            $res = $this->cloud->sendText($toPhone, $replySpec['body'], false);
            $logBody = $replySpec['body'];
        }

        $this->logOutboundMessage($userId, $liveId, $toPhone, $logBody, 'chat', $res);

        return array_merge($res, ['handled' => true, 'action' => $action]);
    }

    /**
     * Quando a cliente responde digitando apenas o CEP, salva no cadastro e já devolve a cotação real na hora.
     */
    public function handleCepMessage(int $userId, ?int $liveId, string $toPhone, string $cep8): array
    {
        $user = User::find($userId);
        if (!$user) {
            return ['success' => false, 'handled' => false];
        }

        $cep8 = preg_replace('/\D+/', '', $cep8);
        if (strlen($cep8) !== 8) {
            return ['success' => false, 'handled' => false];
        }

        // Atualiza CEP no cadastro se vazio ou diferente
        if (preg_replace('/\D+/', '', (string) $user->cep) !== $cep8) {
            $user->cep = $cep8;
            $user->save();
        }

        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $portalLink = $this->makeShortPortalLink($userId);
        $replySpec = $this->buildShippingQuoteReply($user, $primeiroNome, $liveId, $cep8);

        $res = $this->cloud->sendCtaUrlButton(
            $toPhone,
            $replySpec['body'],
            $replySpec['cta_text'],
            $portalLink,
            null,
            $replySpec['footer']
        );
        $logBody = $replySpec['body'] . "\n[Botão: {$replySpec['cta_text']} → {$portalLink}]";
        $this->logOutboundMessage($userId, $liveId, $toPhone, $logBody, 'chat', $res);

        return array_merge($res, ['handled' => true, 'action' => 'cep_quote', 'cep' => $cep8]);
    }

    /**
     * Calcula opções reais de frete via ShippingCalculatorService (modelo histórico) + MelhorEnvioService
     * para responder instantaneamente no botão "Quitar e Enviar" / "Fechar e Enviar" / envio de CEP.
     */
    protected function buildShippingQuoteReply(?User $user, string $primeiroNome, ?int $liveId, ?string $cepOverride = null): array
    {
        $fallback = [
            'body' => "Ótimo, *{$primeiroNome}*!\n"
                . "📦 Vamos preparar o seu envio.\n\n"
                . "• Me manda aqui o seu *CEP* que eu calculo as opções de frete na hora, ou\n"
                . "• Toque no botão abaixo para calcular e fechar tudo sozinha (PIX ou cartão):",
            'cta_text' => 'Calcular e Enviar',
            'footer'   => 'Acesso direto sem senha • Minha Mania',
        ];

        if (!$user) {
            return $fallback;
        }

        $cepRaw = preg_replace('/\D+/', '', (string) ($cepOverride ?: ($user->cep ?? '')));
        if (strlen($cepRaw) !== 8) {
            $lastPedidoCep = DB::table('pedidos')
                ->where('user_id', $user->id)
                ->whereNotNull('cep_entrega')
                ->where('cep_entrega', '!=', '')
                ->orderByDesc('id')
                ->value('cep_entrega');
            $cepRaw = preg_replace('/\D+/', '', (string) ($lastPedidoCep ?? ''));
        }

        if (strlen($cepRaw) !== 8) {
            return $fallback;
        }

        // Busca itens abertos na sacolinha (ou fallback itens da live atual se já viraram pedido em teste)
        $itemIds = DB::table('sacolinhas')
            ->where('user_id', $user->id)
            ->where('status', '!=', 'pedido')
            ->pluck('item_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        if (empty($itemIds) && $liveId) {
            $itemIds = DB::table('sacolinhas')
                ->where('user_id', $user->id)
                ->where('live_id', $liveId)
                ->pluck('item_id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();
        }

        if (empty($itemIds)) {
            return $fallback;
        }

        try {
            $calculator = app(ShippingCalculatorService::class);
            $melhorEnvio = app(MelhorEnvioService::class);
            $packageData = $calculator->calculateForItems($itemIds);
            $quote = $melhorEnvio->calculateShipping($cepRaw, $packageData);

            if (empty($quote['success']) || empty($quote['options'])) {
                return $fallback;
            }

            // Seleciona até 3 opções mais interessantes (evitando repetir mesma modalidade)
            $validOptions = array_values(array_filter($quote['options'], fn($o) => isset($o['price']) && (float) $o['price'] > 0));
            usort($validOptions, fn($a, $b) => (float) $a['price'] <=> (float) $b['price']);

            $picked = [];
            $seenNames = [];
            foreach ($validOptions as $opt) {
                $company = trim((string) ($opt['company']['name'] ?? ''));
                $name = trim((string) ($opt['name'] ?? ''));
                $label = trim($company !== '' && !str_contains(mb_strtolower($name), mb_strtolower($company)) ? "{$company} {$name}" : $name);
                if ($label === '' || isset($seenNames[$label])) {
                    continue;
                }
                $seenNames[$label] = true;
                $picked[] = [
                    'label' => $label,
                    'price' => number_format((float) $opt['price'], 2, ',', '.'),
                    'days'  => isset($opt['delivery_time']) ? (int) $opt['delivery_time'] : null,
                ];
                if (count($picked) >= 3) {
                    break;
                }
            }

            if (empty($picked)) {
                return $fallback;
            }

            $cepFmt = substr($cepRaw, 0, 5) . '-' . substr($cepRaw, 5, 3);
            $linhas = [];
            foreach ($picked as $p) {
                $prazo = $p['days'] ? " _({$p['days']} dias úteis)_" : '';
                $linhas[] = "• *{$p['label']}:* R$ {$p['price']}{$prazo}";
            }
            $linhas[] = "• *Retirar na Loja:* Grátis";

            $body = "Ótimo, *{$primeiroNome}*!\n"
                . "📦 Já calculei o frete para o CEP *{$cepFmt}* (" . count($itemIds) . " peça(s)):\n\n"
                . implode("\n", $linhas) . "\n\n"
                . "• Toque no botão abaixo para escolher a opção e fechar tudo sozinha (PIX ou cartão), ou me manda outro CEP se quiser alterar:";

            return [
                'body'     => $body,
                'cta_text' => 'Calcular e Enviar',
                'footer'   => 'Acesso direto sem senha • Minha Mania',
            ];
        } catch (\Throwable $e) {
            Log::warning('buildShippingQuoteReply fallback: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'cep'     => $cepRaw,
            ]);
            return $fallback;
        }
    }

    /**
     * Retorna os textos e até 3 botões nativos de cada um dos 5 fluxos.
     */
    public function buildFlowMessageAndButtons(
        string $flow,
        string $primeiroNome,
        int $liveId,
        int $qtdLive,
        string $valLiveFmt,
        int $qtdSacolaTotal,
        string $valSacolaTotalFmt,
        string $aberturaFmt,
        float $saldoCliente,
        string $saldoFmt,
        string $oldestDateFmt,
        bool $isExpired,
        string $portalLink
    ): array {
        $pix = self::PIX_KEY_MATRIZ;
        $pecasTxt = $qtdLive === 1 ? '1 peça' : "{$qtdLive} peças";
        $saldoLinha = $saldoCliente > 0
            ? "💰 *Seu saldo/crédito:* R$ {$saldoFmt}\n"
            : ($saldoCliente < 0 ? "⚠️ *Saldo pendente anterior:* R$ {$saldoFmt}\n" : '');

        return match ($flow) {
            // OPÇÃO 1 — Primeira Compra
            'first_purchase' => [
                'header' => "🎉 Bem-vinda à Minha Mania, {$primeiroNome}!",
                'body' => "Acima está o PDF com seu pedido da *Live #{$liveId}* ({$pecasTxt} — *R$ {$valLiveFmt}*).\n\n"
                    . "Como é sua *primeira compra*, funciona assim:\n"
                    . "• Você pode *guardar na sacolinha* e juntar peças por até *30 dias* para economizar no frete, ou *pedir envio agora*.\n"
                    . "• *PIX:* {$pix}\n"
                    . "• *Cartão de crédito:* toque em *Pagar / Envio* ou peça o link aqui.\n\n"
                    . "📲 Prefere ver fotos, simular frete ou pagar no cartão sozinha? Acesse (sem senha):\n{$portalLink}\n\n"
                    . "Como prefere seguir?",
                'buttons' => [
                    ['id' => "guardar_sacolinha:{$liveId}", 'title' => 'Guardar Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",       'title' => 'Envio / Cartão'],
                    ['id' => "falar_equipe:{$liveId}",      'title' => 'Ajustar / Dúvida'],
                ],
                'footer' => 'Sem retorno em 24h as peças voltam ao estoque',
            ],

            // OPÇÃO 2 — Cliente Recorrente sem sacolinha aberta
            'no_bag' => [
                'header' => "✨ Que bom te ver de novo, {$primeiroNome}!",
                'body' => "Acima está o PDF da *Live #{$liveId}* ({$pecasTxt} — *R$ {$valLiveFmt}*).\n"
                    . $saldoLinha . "\n"
                    . "Agora é hora de escolher:\n"
                    . "• *PIX:* {$pix}\n"
                    . "• *Cartão de crédito:* me pede aqui que te envio o link\n"
                    . "• *Sacolinha:* você pode abrir uma nova e juntar peças por até *30 dias*.\n\n"
                    . "📲 Atalho pro seu portal (cartão/frete sem senha):\n{$portalLink}",
                'buttons' => [
                    ['id' => "guardar_sacolinha:{$liveId}", 'title' => 'Abrir Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",       'title' => 'Cotar Frete/Envio'],
                    ['id' => "falar_equipe:{$liveId}",      'title' => 'Ajustar Pedido'],
                ],
                'footer' => 'Toque na sua opção abaixo',
            ],

            // OPÇÃO 3 — Cliente Recorrente com sacolinha aberta
            'regular' => [
                'header' => "🛍️ Resumo da sua Sacolinha, {$primeiroNome}",
                'body' => "Acima está o PDF da *Live #{$liveId}* ({$pecasTxt} — *R$ {$valLiveFmt}*).\n\n"
                    . "*Sua sacolinha atualizada:*\n"
                    . "• Aberta em: *{$aberturaFmt}*\n"
                    . "• Total acumulado: *{$qtdSacolaTotal} peça(s)* — *R$ {$valSacolaTotalFmt}*\n"
                    . $saldoLinha . "\n"
                    . "• *PIX:* {$pix} | *Cartão:* peça o link ou acesse:\n{$portalLink}\n\n"
                    . "Quer continuar juntando na sacolinha ou já fechar o envio?",
                'buttons' => [
                    ['id' => "guardar_sacolinha:{$liveId}", 'title' => 'Manter Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",       'title' => 'Fechar e Enviar'],
                    ['id' => "falar_equipe:{$liveId}",      'title' => 'Ajustar Pedido'],
                ],
                'footer' => 'Você pode juntar peças por até 30 dias',
            ],

            // OPÇÃO 4 — Membro do Clube Mania
            'clube' => [
                'header' => "👑 Clube Mania — Resumo da Live #{$liveId}",
                'body' => "Oi *{$primeiroNome}*! Acima está o PDF das suas peças de hoje ({$pecasTxt} — *R$ {$valLiveFmt}*).\n\n"
                    . "*Sua sacolinha do Clube:*\n"
                    . "• Aberta em: *{$aberturaFmt}*\n"
                    . "• Total na sacolinha: *{$qtdSacolaTotal} peça(s)* — *R$ {$valSacolaTotalFmt}*\n"
                    . $saldoLinha . "\n"
                    . "Como membro do *Clube Mania*, seus itens já entram direto na sacolinha sem trava! ✨\n"
                    . "📲 Seu portal do Clube (sem senha):\n{$portalLink}",
                'buttons' => [
                    ['id' => "confirmar_clube:{$liveId}", 'title' => 'Somar na Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",     'title' => 'Pedir Envio Agora'],
                    ['id' => "falar_equipe:{$liveId}",    'title' => 'Ajustar Pedido'],
                ],
                'footer' => 'Benefício exclusivo Clube Mania',
            ],

            // OPÇÃO 5 — Sacolinha Vencida / Bloqueada / Pendências
            'pendencies' => [
                'header' => "⚠️ Atenção na sua Sacolinha, {$primeiroNome}",
                'body' => ($isExpired && $saldoCliente >= 0
                        ? "Notamos que sua sacolinha está aberta desde *{$oldestDateFmt}* (passou do prazo de 30 dias).\n"
                          . "💰 *Total na sacolinha:* R$ {$valSacolaTotalFmt}\n\n"
                        : "Notamos um valor em aberto:\n"
                          . "💰 *Seu saldo/Débito:* R$ " . ($saldoCliente < 0 ? $saldoFmt : $valSacolaTotalFmt) . "\n\n")
                    . "Para liberar as peças de hoje sem risco de cancelamento, escolha uma das opções abaixo:\n\n"
                    . "• *PIX:* {$pix}",
                'buttons' => [
                    ['id' => "regularizar_pendencia:{$liveId}", 'title' => 'Regularizar'],
                    ['id' => "quero_envio:{$liveId}",           'title' => 'Quitar e Enviar'],
                    ['id' => "falar_equipe:{$liveId}",          'title' => 'Falar com Equipe'],
                ],
                'footer' => 'Regularize em até 24h para garantir suas peças',
            ],

            default => [
                'header' => "✨ Fechamento da Live #{$liveId}",
                'body' => "Acima está o PDF do seu pedido ({$pecasTxt} — *R$ {$valLiveFmt}*).\n\n"
                    . "• *PIX:* {$pix}\n"
                    . "• *Cartão de crédito:* peça o link aqui ou acesse:\n{$portalLink}",
                'buttons' => [
                    ['id' => "guardar_sacolinha:{$liveId}", 'title' => 'Guardar Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",       'title' => 'Quero Envio'],
                    ['id' => "falar_equipe:{$liveId}",      'title' => 'Ajustar Pedido'],
                ],
                'footer' => 'Minha Mania Brechó 💖',
            ],
        };
    }

    /**
     * Gera ou reaproveita um link curto seguro de autologin (/p/{code}, ~34 chars) válido por 30 dias.
     */
    public function makeShortPortalLink(int $userId, ?string $redirectPath = null): string
    {
        $baseUrl = rtrim((string) config('app.url', 'https://minhamania.net'), '/');
        if ($baseUrl === '' || str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1')) {
            $baseUrl = 'https://minhamania.net';
        }

        try {
            $existing = DB::table('portal_short_links')
                ->where('user_id', $userId)
                ->where('redirect_path', $redirectPath)
                ->where('expires_at', '>', now()->addDays(20))
                ->orderByDesc('id')
                ->first(['code']);

            if ($existing && !empty($existing->code)) {
                return "{$baseUrl}/p/{$existing->code}";
            }

            $code = '';
            for ($i = 0; $i < 5; $i++) {
                $candidate = Str::random(10);
                if (!DB::table('portal_short_links')->where('code', $candidate)->exists()) {
                    $code = $candidate;
                    break;
                }
            }
            if ($code === '') {
                $code = Str::random(12);
            }

            DB::table('portal_short_links')->insert([
                'code'          => $code,
                'user_id'       => $userId,
                'redirect_path' => $redirectPath,
                'expires_at'    => now()->addDays(30),
                'clicks'        => 0,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            return "{$baseUrl}/p/{$code}";
        } catch (\Throwable $e) {
            Log::warning('makeShortPortalLink fallback para signed route: ' . $e->getMessage());
            $params = ['user' => $userId];
            if ($redirectPath) {
                $params['redirect'] = $redirectPath;
            }
            return URL::temporarySignedRoute('portal.autologin', now()->addDays(30), $params);
        }
    }

    protected function ensureLivePdfReady(int $userId, int $liveId, bool $updateLivePdfsTable = true): ?array
    {
        try {
            $pdfInfo = app(LiveController::class)->gerarPdfSacolinhaLiveSalvar($userId, $liveId);
            if ($updateLivePdfsTable) {
                DB::table('live_pdfs')->updateOrInsert(
                    ['live_id' => $liveId, 'user_id' => $userId],
                    [
                        'pdf_path'   => $pdfInfo['path'],
                        'pdf_url'    => $pdfInfo['url'],
                        'status'     => 'ready',
                        'sent_at'    => null,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
            return $pdfInfo;
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFiveFlowsService erro ao gerar PDF: ' . $e->getMessage(), [
                'user_id' => $userId,
                'live_id' => $liveId,
            ]);
            return null;
        }
    }

    protected function logOutboundMessage(
        int $userId,
        ?int $liveId,
        string $to,
        string $body,
        string $messageType,
        array $res,
        ?string $mediaUrl = null,
        ?string $mediaContentType = null
    ): void {
        try {
            $wamid = $res['message_id'] ?? null;
            $status = !empty($res['success']) ? 'sent' : 'failed';
            DB::table('whatsapp_messages')->insert([
                'user_id'            => $userId,
                'live_id'            => $liveId,
                'direction'          => 'outbound',
                'status'             => $status,
                'error_code'         => $res['error_code'] ?? null,
                'message_sid'        => $wamid,
                'account_sid'        => 'meta_cloud',
                'from'               => 'meta:' . $this->cloud->getPhoneNumberId(),
                'to'                 => 'whatsapp:+' . MetaWhatsappCloudService::normalizeBrazilPhone($to),
                'body'               => $body,
                'num_media'          => $mediaUrl ? 1 : 0,
                'media_url'          => $mediaUrl,
                'media_content_type' => $mediaContentType,
                'message_type'       => $messageType,
                'wa_id'              => MetaWhatsappCloudService::normalizeBrazilPhone($to),
                'failed_reason'      => $status === 'failed' ? mb_substr((string) ($res['error'] ?? 'Falha Meta Cloud API'), 0, 250) : null,
                'raw_payload'        => json_encode($res['raw'] ?? $res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at'  => now(),
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('LiveClosingFiveFlowsService logOutboundMessage erro: ' . $e->getMessage());
        }
    }
}
