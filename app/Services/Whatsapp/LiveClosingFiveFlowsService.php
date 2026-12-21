<?php

namespace App\Services\Whatsapp;

use App\Http\Controllers\LiveController;
use App\Http\Controllers\LojaController;
use App\Http\Controllers\PortalClienteController;
use App\Jobs\AlertAdminTeamSupportJob;
use App\Models\Item;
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

    protected function includePortalLinks(): bool
    {
        return (bool) config('services.whatsapp_cloud.include_portal_links', false);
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

        $templateBody = "Oi {$primeiroNome}! Seu resumo da Live #{$liveId} ({$totalItens} peça(s) — R$ {$valorTotalFmt}) já está pronto.\n\n"
            . "Toque no botão abaixo para receber seu PDF e escolher como deseja prosseguir.";

        $waUi = [
            'kind'          => 'template',
            'template_name' => $templateName,
            'is_test'       => $isTest,
            'test_label'    => $isTest ? "TESTE • cliente #{$userId} ({$primeiroNome})" : null,
            'header'        => null,
            'footer'        => null,
            'buttons'       => [
                ['type' => 'reply', 'title' => 'Ver meu resumo'],
            ],
        ];

        $this->logOutboundMessage(
            $logUserId ?? $userId,
            $liveId,
            $to,
            $templateBody,
            $isTest ? 'test' : 'first',
            $res,
            null,
            null,
            $waUi
        );

        if (!$isTest && !empty($res['success'])) {
            app(LiveClosingFollowupService::class)->registerStage1Sent(
                $userId,
                $liveId,
                $totalItens,
                (float) ($dadosLive?->valor_total ?? 0)
            );
        }

        return array_merge($res, [
            'user_id' => $userId,
            'live_id' => $liveId,
            'to'      => $to,
        ]);
    }

    /**
     * FECHAMENTO DE SACOLINHA DO SITE (sem live — ex: cliente comprou direto na loja online).
     * - Se já houver janela gratuita de 24h aberta na Meta: envia direto a Etapa 2 (PDF da sacolinha + botões).
     * - Se a janela estiver fechada: envia o Template UTILITY `resumo_sacolinha_site` com botão "Ver meu resumo".
     */
    public function sendSiteBagClosing(int $userId, ?string $overridePhone = null): array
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

        // Prioriza itens recém-adicionados pelo SITE (live_id = 1 nas últimas 48h) para não confundir com peças antigas de lives já pagas
        $dadosSite = DB::table('sacolinhas')
            ->where('user_id', $userId)
            ->where('status', '!=', 'pedido')
            ->where('live_id', 1)
            ->where('add_at', '>=', now()->subHours(48))
            ->where(function ($q) {
                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->selectRaw('COUNT(*) as total_rows, SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
            ->first();

        $totalItens = (int) ($dadosSite?->num_items ?: ($dadosSite?->total_rows ?? 0));
        $valorTemplate = (float) ($dadosSite?->valor_total ?? 0);

        if ($totalItens <= 0) {
            $dadosSacola = DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('status', '!=', 'pedido')
                ->where(function ($q) {
                    $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                })
                ->selectRaw('COUNT(*) as total_rows, SUM(COALESCE(quantity, 1)) as num_items, SUM(COALESCE(quantity, 1) * COALESCE(price, 0)) as valor_total')
                ->first();

            $totalItens = (int) ($dadosSacola?->num_items ?: ($dadosSacola?->total_rows ?? 0));
            $valorTemplate = (float) ($dadosSacola?->valor_total ?? 0);
        }

        if ($totalItens <= 0) {
            return ['success' => false, 'error' => 'Esta cliente não possui peças abertas na sacolinha.'];
        }

        // Verifica se a janela de 24h da Meta está aberta (mensagem inbound recente)
        $hasOpenWindow = !$overridePhone && DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('account_sid', 'meta_cloud')
            ->where('direction', 'inbound')
            ->where('created_at', '>=', now()->subHours(23)->subMinutes(50))
            ->exists();

        if ($hasOpenWindow) {
            $res = $this->sendSiteStage2Flow($userId, $to);
            return array_merge($res, ['mode' => 'direct_24h']);
        }

        $valorTotalFmt = number_format($valorTemplate, 2, ',', '.');
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $templateName = (string) config('services.whatsapp_cloud.site_closing_template', 'resumo_sacolinha_site_v2');
        $lang = (string) config('services.whatsapp_cloud.closing_lang', 'pt_BR');

        // Parâmetros {{1}}=Nome, {{2}}=Qtd peças, {{3}}=Valor
        $res = $this->cloud->sendTemplate(
            $to,
            $templateName,
            [$primeiroNome, (string) $totalItens, $valorTotalFmt],
            $lang
        );

        // Se o template ainda está pendente de aprovação na Meta, não polui o chat com mensagem falha
        $errCode = (int) ($res['error_code'] ?? 0);
        if (empty($res['success']) && in_array($errCode, [132001, 132000], true)) {
            return array_merge($res, [
                'mode'    => 'template_pending',
                'user_id' => $userId,
                'to'      => $to,
                'error'   => "Template '{$templateName}' ainda aguardando aprovação da Meta (tente novamente em alguns minutos).",
            ]);
        }

        $templateBody = "Oi {$primeiroNome}! Aqui é a equipe do brechó Minha Mania (minhamania.net). Vimos que você separou {$totalItens} peça(s) (R$ {$valorTotalFmt}) na sua sacolinha em nosso site.\n\n"
            . "Toque no botão abaixo para receber o resumo em PDF e escolher como deseja finalizar (PIX, cartão ou envio).";

        $waUi = [
            'kind'          => 'template',
            'template_name' => $templateName,
            'site_bag'      => true,
            'header'        => null,
            'footer'        => null,
            'buttons'       => [
                ['type' => 'reply', 'title' => 'Ver meu resumo'],
            ],
        ];

        $this->logOutboundMessage(
            $userId,
            null,
            $to,
            $templateBody,
            'first',
            $res,
            null,
            null,
            $waUi
        );

        return array_merge($res, [
            'mode'    => 'template_stage1',
            'user_id' => $userId,
            'to'      => $to,
        ]);
    }

    /**
     * ETAPA 2 PARA COMPRA NO SITE — Envia o PDF atualizado da sacolinha + mensagem personalizada
     * com os mesmos botões interativos do fechamento de live (Guardar Sacolinha / Envio imediato / Falar com Equipe).
     */
    public function sendSiteStage2Flow(int $userId, string $toPhone, ?string $forceFlow = null): array
    {
        $user = User::find($userId);
        if (!$user) {
            return ['success' => false, 'error' => 'Cliente não encontrada.'];
        }

        $to = MetaWhatsappCloudService::normalizeBrazilPhone($toPhone);
        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';

        $itens = DB::table('sacolinhas as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->where('s.user_id', $userId)
            ->where('s.status', '!=', 'pedido')
            ->where(function ($q) {
                $q->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            })
            ->orderBy('s.add_at', 'asc')
            ->select([
                's.id as sacolinha_id', 's.item_id', 's.live_id', 's.quantity', 's.price',
                's.preco_manual', 's.add_at', 's.status as sacolinha_status',
                'i.codigo', 'i.nome_do_produto', 'i.tamanho', 'i.marca',
            ])
            ->get();

        if ($itens->isEmpty()) {
            return ['success' => false, 'error' => 'Esta cliente não possui itens abertos na sacolinha.'];
        }

        $total = (float) $itens->sum(fn ($it) => (float) $it->price * max(1, (int) ($it->quantity ?? 1)));
        $qtdSacolaTotal = (int) $itens->sum(fn ($it) => max(1, (int) ($it->quantity ?? 1)));
        $aberturaRaw = $itens->min('add_at');
        $aberturaFmt = $aberturaRaw ? Carbon::parse($aberturaRaw)->format('d/m/Y') : date('d/m/Y');
        $valSacolaTotalFmt = number_format($total, 2, ',', '.');

        // Separa o que foi adicionado no SITE (live_id = 1) para exibir o resumo do pedido do site sem confundir com peças antigas
        $itensSite = $itens->filter(fn ($it) => (int) ($it->live_id ?? 0) === 1);
        $qtdSite = (int) $itensSite->sum(fn ($it) => max(1, (int) ($it->quantity ?? 1)));
        $valSite = (float) $itensSite->sum(fn ($it) => (float) $it->price * max(1, (int) ($it->quantity ?? 1)));
        if ($qtdSite <= 0) {
            $qtdSite = $qtdSacolaTotal;
            $valSite = $total;
        }
        $valSiteFmt = number_format($valSite, 2, ',', '.');

        // Passa liveId = 1 para que os itens recém-adicionados no site NÃO sejam tratados como pendência de lives anteriores!
        $resolved = PortalClienteController::resolveUserWelcomeFlow($userId, 1);
        $flow = ($forceFlow && in_array($forceFlow, ['first_purchase', 'no_bag', 'regular', 'clube', 'pendencies'], true))
            ? $forceFlow
            : $resolved['flow'];

        $saldoCliente = (float) ($resolved['saldoCliente'] ?? 0);
        $saldoFmt = number_format(abs($saldoCliente), 2, ',', '.');
        $valorEmAberto = (float) ($resolved['valorEmAberto'] ?? max(0.0, round($total - $saldoCliente, 2)));
        $valorEmAbertoFmt = number_format($valorEmAberto, 2, ',', '.');
        $oldestDateFmt = $resolved['oldestItemDateFmt'] ?? $aberturaFmt;
        $isExpired = !empty($resolved['isExpired']);

        // 1) Gera e envia o PDF completo da sacolinha
        $valorPago = $saldoCliente;
        $isParceiro = false;
        $brechoAtual = DB::table('brechos')->where('id', 1)->first();
        $pdfOutput = \Barryvdh\DomPDF\Facade\Pdf::loadView(
            'admin.sacolinhas.pdf',
            compact('user', 'itens', 'total', 'valorPago', 'isParceiro', 'brechoAtual')
        )->output();

        $fileSlug = Str::slug($primeiroNome, '_') ?: 'cliente';
        $pdfFilename = "Sacolinha_Site_{$fileSlug}.pdf";
        $relativePath = 'pedidos/chat_uploads/sacolinha_site_' . $userId . '_' . time() . '.pdf';
        \Illuminate\Support\Facades\Storage::disk('public')->put($relativePath, $pdfOutput);
        $absPath = storage_path('app/public/' . $relativePath);
        $publicUrl = asset('storage/' . $relativePath);
        $pdfCaption = "📄 Resumo da sua Sacolinha no Site — {$qtdSacolaTotal} peça(s) (R$ {$valSacolaTotalFmt})";

        $pdfRes = $this->cloud->sendDocumentFromFile($to, $absPath, $pdfFilename, $pdfCaption, $publicUrl, 'application/pdf');
        $this->logOutboundMessage($userId, null, $to, $pdfCaption, 'second_pdf', $pdfRes, $publicUrl, 'application/pdf');

        // 2) Monta mensagem personalizada (reaproveita os 5 fluxos trocando "Live #0" por "sua compra no site")
        $portalLink = $this->includePortalLinks() ? $this->makeShortPortalLink($userId, "/portal/boas-vindas?flow={$flow}") : '';
        $spec = $this->buildFlowMessageAndButtons(
            $flow,
            $primeiroNome,
            0,
            $qtdSite,
            $valSiteFmt,
            $qtdSacolaTotal,
            $valSacolaTotalFmt,
            $aberturaFmt,
            $saldoCliente,
            $saldoFmt,
            $oldestDateFmt,
            $isExpired,
            $portalLink,
            $valorEmAbertoFmt
        );

        $spec['body'] = str_replace(
            ['da Live #0', 'Live #0'],
            ['do seu pedido no site', 'sua compra no site'],
            $spec['body']
        );
        if (!empty($spec['header'])) {
            $spec['header'] = str_replace('Live #0', 'Compra no Site', $spec['header']);
        }

        $msgRes = $this->cloud->sendInteractiveButtons(
            $to,
            $spec['body'],
            $spec['buttons'],
            $spec['header'] ?? null,
            $spec['footer'] ?? null
        );

        $waUi = [
            'kind'    => 'interactive_buttons',
            'flow'    => $flow,
            'site_bag'=> true,
            'header'  => $spec['header'] ?? null,
            'footer'  => $spec['footer'] ?? null,
            'buttons' => array_values(array_map(
                fn ($b) => ['type' => 'reply', 'title' => (string) ($b['title'] ?? '')],
                $spec['buttons'] ?? []
            )),
        ];

        $this->logOutboundMessage($userId, null, $to, $spec['body'], 'second', $msgRes, null, null, $waUi);

        return [
            'success' => !empty($msgRes['success']),
            'flow'    => $flow,
            'pdf'     => $pdfRes,
            'message' => $msgRes,
            'error'   => $msgRes['error'] ?? null,
        ];
    }

    /**
     * Verifica se o último Template Etapa 1 enviado para a cliente foi de fechamento de sacolinha do site.
     */
    public function isLatestStage1SiteBag(int $userId): bool
    {
        $lastFirst = DB::table('whatsapp_messages')
            ->where('user_id', $userId)
            ->where('account_sid', 'meta_cloud')
            ->where('message_type', 'first')
            ->orderByDesc('id')
            ->first(['live_id', 'raw_payload']);

        if (!$lastFirst) {
            return false;
        }

        return empty($lastFirst->live_id)
            || str_contains((string) ($lastFirst->raw_payload ?? ''), 'resumo_sacolinha_site')
            || str_contains((string) ($lastFirst->raw_payload ?? ''), '"site_bag":true');
    }

    /**
     * Quando a cliente adiciona uma peça diretamente pela loja online e já possui janela gratuita de 24h
     * aberta na Meta Cloud API, envia confirmação imediata no WhatsApp (custo R$ 0) para ela saber que a
     * peça do site entrou na sacolinha junto com as da live.
     */
    public function notifySiteItemAddedIfWindowOpen(int $userId, int $itemId, float $price): void
    {
        try {
            $user = User::find($userId);
            if (!$user || !empty($user->brecho_id) && (int) $user->brecho_id > 1) {
                return;
            }

            $lastInbound = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('account_sid', 'meta_cloud')
                ->where('direction', 'inbound')
                ->where('created_at', '>=', now()->subHours(23)->subMinutes(45))
                ->orderByDesc('id')
                ->first(['wa_id', 'from']);

            if (!$lastInbound) {
                return;
            }

            $to = preg_replace('/\D+/', '', (string) ($lastInbound->wa_id ?: $lastInbound->from));
            if (strlen($to) < 10) {
                return;
            }

            $item = DB::table('items')->where('id', $itemId)->first(['nome_do_produto', 'tamanho', 'codigo']);
            if (!$item) {
                return;
            }

            $sacola = DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('status', '!=', 'pedido')
                ->where(function ($q) {
                    $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                })
                ->selectRaw('SUM(COALESCE(quantity, 1)) as qtd, COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as total')
                ->first();

            $saldoCarteira = (float) (DB::table('conta_corrente')
                ->where('user_id', $userId)
                ->orderByDesc('data_movimentacao')
                ->orderByDesc('id')
                ->value('saldo_atual') ?? 0);

            $qtdTotal = (int) ($sacola?->qtd ?? 1);
            $valTotal = round((float) ($sacola?->total ?? $price), 2);
            $faltaPagar = round(max(0.0, $valTotal - $saldoCarteira), 2);

            $nomePeca = trim((string) ($item->nome_do_produto ?: 'Peça'));
            $tamTxt = !empty($item->tamanho) ? " (Tam {$item->tamanho})" : '';
            $precoFmt = number_format($price, 2, ',', '.');
            $totalFmt = number_format($valTotal, 2, ',', '.');
            $faltaFmt = number_format($faltaPagar, 2, ',', '.');

            $body = "🛍️ *Peça do site incluída na sua sacolinha!*\n"
                . "• *{$nomePeca}*{$tamTxt} — *R$ {$precoFmt}*\n\n"
                . "Sua sacolinha agora tem *{$qtdTotal} peça(s)* — total *R$ {$totalFmt}*"
                . ($faltaPagar > 0.009 ? " (falta pagar: *R$ {$faltaFmt}*)" : ' (*100% quitada!*)')
                . ".\nAproveita o mesmo frete! 💖";

            $res = $this->cloud->sendText($to, $body, false);
            $this->logOutboundMessage($userId, null, $to, $body, 'site_item_added', $res);
        } catch (\Throwable $e) {
            Log::debug('notifySiteItemAddedIfWindowOpen erro: ' . $e->getMessage());
        }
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
        $valorEmAberto = (float) ($resolved['valorEmAberto'] ?? max(0.0, round($valSacolaTotal - $saldoCliente, 2)));
        $valorEmAbertoFmt = number_format($valorEmAberto, 2, ',', '.');
        $oldestDateFmt = $resolved['oldestItemDateFmt'] ?? $aberturaFmt;
        $isExpired = !empty($resolved['isExpired']);

        // Link curto autologin sem senha (apenas quando META_WA_INCLUDE_PORTAL_LINKS=true)
        $portalLink = $this->includePortalLinks()
            ? $this->makeShortPortalLink($userId, "/portal/boas-vindas?flow={$flow}")
            : '';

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
                $pdfCaption,
                $isTest ? 'test' : 'second',
                $pdfRes,
                $pdfInfo['url'],
                'application/pdf',
                [
                    'kind'       => 'document',
                    'filename'   => $pdfFilename,
                    'is_test'    => $isTest,
                    'test_label' => $isTest ? "TESTE • {$primeiroNome}" : null,
                ]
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
            $portalLink,
            $valorEmAbertoFmt
        );

        $msgRes = $this->cloud->sendInteractiveButtons(
            $to,
            $built['body'],
            $built['buttons'],
            $built['header'] ?? null,
            $built['footer'] ?? 'Minha Mania Brechó 💖'
        );

        $stage2Ui = [
            'kind'       => 'interactive_buttons',
            'flow'       => $flow,
            'is_test'    => $isTest,
            'test_label' => $isTest ? "TESTE {$flow} • {$primeiroNome}" : null,
            'header'     => $built['header'] ?? null,
            'footer'     => $built['footer'] ?? 'Minha Mania Brechó 💖',
            'buttons'    => array_values(array_map(
                fn($b) => ['type' => 'reply', 'title' => (string) ($b['title'] ?? '')],
                $built['buttons'] ?? []
            )),
        ];

        $this->logOutboundMessage(
            $logUserId ?? $userId,
            $liveId,
            $to,
            $built['body'],
            $isTest ? 'test' : 'second',
            $msgRes,
            null,
            null,
            $stage2Ui
        );

        if (!$isTest) {
            app(LiveClosingFollowupService::class)->markStage2Opened($userId, $liveId, $flow);
        }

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

        $includePortal = $this->includePortalLinks();
        $portalLink = $includePortal ? $this->makeShortPortalLink($userId) : '';

        // Parse formato "acao:liveId" ou "acao"
        $parts = explode(':', $buttonId);
        $action = $parts[0] ?? $buttonId;
        if (!$liveId && !empty($parts[1]) && is_numeric($parts[1])) {
            $liveId = (int) $parts[1];
        }

        if ($action === 'confirmar_resumo' || $action === 'ver_resumo') {
            if (!$liveId && $this->isLatestStage1SiteBag($userId)) {
                return $this->sendSiteStage2Flow($userId, $toPhone);
            }
            $targetLiveId = $liveId ?: (int) DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->whereNotNull('live_id')
                ->orderByDesc('live_id')
                ->value('live_id');
            if ($targetLiveId > 0) {
                return $this->sendStage2Flow($userId, $targetLiveId, $toPhone);
            }
            return $this->sendSiteStage2Flow($userId, $toPhone);
        }

        $replySpec = match ($action) {
            'guardar_sacolinha' => $this->buildKeepBagReply($user, $primeiroNome, $liveId, $portalLink),

            'quitar_sacolinha' => [
                'body' => "Perfeito, *{$primeiroNome}*! ✅\n\n"
                    . "Assim que você enviar o comprovante do *PIX* ({$pix}) ou pedir o link do cartão aqui, nossa equipe já deixa seus itens separadinhos na sua sacolinha! 🛍️",
                'cta_text' => null,
                'footer' => null,
            ],

            'confirmar_clube' => $includePortal
                ? [
                    'body' => "Tudo certinho, *{$primeiroNome}*! 👑\n"
                        . "Suas peças já foram adicionadas à sua sacolinha do *Clube Mania*.\n\n"
                        . "Quando quiser pedir o envio com o benefício do Clube, é só me chamar por aqui!\n\n"
                        . "Para acompanhar suas compras toque no botão abaixo:",
                    'cta_text' => 'Portal do Clube',
                    'footer' => 'Clube Mania • Acesso sem senha',
                ]
                : [
                    'body' => "Tudo certinho, *{$primeiroNome}*! 👑\n"
                        . "Suas peças já foram adicionadas à sua sacolinha do *Clube Mania*.\n\n"
                        . "Quando quiser pedir o envio com o benefício do Clube, é só me chamar por aqui!",
                    'cta_text' => null,
                    'footer' => null,
                ],

            'quero_envio' => $this->buildShippingQuoteReply($user, $primeiroNome, $liveId, null, $portalLink),

            'confirmar_envio_final' => $this->buildConfirmShippingReply($user, $primeiroNome),

            'pagar_cartao' => $includePortal
                ? [
                    'body' => "Claro, *{$primeiroNome}*! 💳\n\n"
                        . "• Toque no botão abaixo para pagar no cartão de crédito direto pelo seu portal (entra sem senha), ou\n"
                        . "• Aguarde um instante que nossa equipe te manda o link aqui:",
                    'cta_text' => 'Pagar no Cartão',
                    'footer' => 'Pagamento seguro • Minha Mania',
                ]
                : [
                    'body' => "Claro, *{$primeiroNome}*! 💳\n\n"
                        . "Aguarde um instante que nossa equipe já te envia o link do cartão por aqui!",
                    'cta_text' => null,
                    'footer' => null,
                ],

            'regularizar_pendencia' => $includePortal
                ? [
                    'body' => "Obrigado, *{$primeiroNome}*! 💛\n\n"
                        . "• Você pode regularizar pelo *PIX* ({$pix} e mandar o comprovante aqui),\n"
                        . "• Pedir o link do cartão ou\n"
                        . "• Resolver em 1 toque no botão abaixo:",
                    'cta_text' => 'Regularizar Agora',
                    'footer' => 'Acesso direto sem senha • Minha Mania',
                ]
                : [
                    'body' => "Obrigado, *{$primeiroNome}*! 💛\n\n"
                        . "• Você pode regularizar pelo *PIX* ({$pix} e mandar o comprovante aqui)\n"
                        . "• Ou pedir o link do cartão por aqui que nossa equipe te envia!",
                    'cta_text' => null,
                    'footer' => null,
                ],

            'falar_equipe' => [
                'body' => "Combinado, *{$primeiroNome}*! 💬\n\n"
                    . "Pode escrever aqui o que você precisa ajustar ou qual peça deseja revisar que nossa equipe já vai te atender!",
                'cta_text' => null,
                'footer' => null,
            ],

            'ja_paguei' => [
                'body' => "Oba, *{$primeiroNome}*! 💚\n\n"
                    . "Pode mandar a foto ou PDF do comprovante aqui mesmo que nossa equipe já confere no extrato e dá baixa na sua sacolinha!",
                'cta_text' => null,
                'footer' => null,
            ],

            'nao_vou_ficar' => [
                'body' => "Tudo bem, *{$primeiroNome}*! Sem problema nenhum 💛\n\n"
                    . "Você confirma que podemos liberar as suas peças" . ($liveId ? " da *Live #{$liveId}*" : '') . " de volta para o estoque?",
                'buttons' => [
                    ['id' => 'confirmar_desistencia:' . ($liveId ?: 0), 'title' => 'Sim, liberar peças'],
                    ['id' => 'manter_pedido:' . ($liveId ?: 0),         'title' => 'Não, quero ficar'],
                ],
                'footer' => 'Minha Mania Brechó 💖',
            ],

            'confirmar_desistencia' => [
                'body' => "Combinado, *{$primeiroNome}*! ✅\n\n"
                    . "Já avisei nossa equipe para liberar suas peças" . ($liveId ? " da *Live #{$liveId}*" : '') . " sem nenhum problema.\n\n"
                    . "Obrigada por avisar a gente! Te esperamos na próxima live 💖",
                'cta_text' => null,
                'footer' => null,
            ],

            'manter_pedido' => [
                'body' => "Que bom, *{$primeiroNome}*! 💖 Suas peças continuam reservadas.\n\n"
                    . "Para confirmar o pagamento:\n"
                    . "• *PIX:* {$pix} (envie o comprovante aqui mesmo!)\n"
                    . "• *Cartão de crédito:* me avisa aqui que te envio o link",
                'buttons' => [
                    ['id' => 'quitar_sacolinha:' . ($liveId ?: 0), 'title' => 'Quitar'],
                    ['id' => 'quero_envio:' . ($liveId ?: 0),      'title' => 'Cotar Frete/Envio'],
                    ['id' => 'falar_equipe:' . ($liveId ?: 0),     'title' => 'Falar com Equipe'],
                ],
                'footer' => 'Minha Mania Brechó 💖',
            ],

            'vou_juntar_mais' => [
                'body' => "Combinado, *{$primeiroNome}*! 🛍️💖\n\n"
                    . "Aproveite as próximas lives para completar a sua caixinha dentro do prazo de 30 dias. Quando quiser calcular o frete e fechar o envio, é só me chamar por aqui!",
                'cta_text' => null,
                'footer' => null,
            ],

            default => null,
        };

        if ($replySpec === null) {
            return ['success' => false, 'handled' => false];
        }

        if ($action === 'falar_equipe') {
            app(LiveClosingFollowupService::class)->markPaused($userId, $liveId, 'human_support', 'Cliente clicou em Falar com Equipe');
        } elseif ($action === 'pagar_cartao') {
            app(LiveClosingFollowupService::class)->markPaused($userId, $liveId, 'human_support', 'Cliente solicitou pagamento no cartão');
        } elseif ($action === 'confirmar_desistencia') {
            $followupSvc = app(LiveClosingFollowupService::class);
            $followupSvc->markPaused($userId, $liveId, 'declined', 'Cliente confirmou Não vou ficar');
            $followupSvc->assignConversationToSamira(
                $userId,
                $liveId,
                'Cliente confirmou Não vou ficar — retirar itens fisicamente da sacolinha'
            );
        }

        $res = $this->dispatchReplySpec($userId, $liveId, $toPhone, $replySpec, $portalLink, $action);

        // Frente 1 (Custo R$ 0 na janela de 24h): convite pré-PIX (Perfis 1-3) ou pós-confirmação (Clube)
        // com link autologin sem senha filtrado no tamanho mais comprado da cliente.
        if (!empty($res['success']) && in_array($action, ['guardar_sacolinha', 'confirmar_clube'], true)) {
            $this->maybeSendPrePixSizeUpsell($userId, $liveId, $toPhone, $action);
        }

        return $res;
    }

    /**
     * Dispara (no máximo 1x por live/24h) o convite da loja no tamanho da cliente logo após
     * ela enviar um comprovante válido direto no chat (caso tenha pulado o botão Guardar/Manter Sacolinha).
     */
    public function maybeSendPostReceiptSizeUpsell(int $userId, ?int $liveId, string $toPhone): void
    {
        try {
            if (!config('services.whatsapp_cloud.sacolinha_size_upsell_enabled', true)) {
                return;
            }

            // Não dispara se a cliente pediu envio imediato, suporte humano ou desistência nas últimas 24h
            $blockedButton = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('account_sid', 'meta_cloud')
                ->where('direction', 'inbound')
                ->where('message_type', 'button')
                ->where('created_at', '>=', now()->subHours(24))
                ->where(function ($q) {
                    $q->where('button_payload', 'like', 'quero_envio:%')
                        ->orWhere('button_payload', 'like', 'confirmar_envio_final:%')
                        ->orWhere('button_payload', 'like', 'falar_equipe:%')
                        ->orWhere('button_payload', 'like', 'regularizar_pendencia:%')
                        ->orWhere('button_payload', 'like', 'nao_vou_ficar:%')
                        ->orWhere('button_payload', 'like', 'confirmar_desistencia:%');
                })
                ->exists();

            if ($blockedButton) {
                return;
            }

            // Garante que existe sacolinha aberta para aproveitar o mesmo frete
            $hasOpenBag = DB::table('sacolinhas')
                ->where('user_id', $userId)
                ->where('status', '!=', 'pedido')
                ->exists();

            if (!$hasOpenBag) {
                return;
            }

            $this->maybeSendPrePixSizeUpsell($userId, $liveId, $toPhone, 'pos_comprovante');
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFiveFlowsService::maybeSendPostReceiptSizeUpsell erro: ' . $e->getMessage(), [
                'user_id' => $userId,
                'live_id' => $liveId,
            ]);
        }
    }

    /**
     * Dispara (no máximo 1x por live/24h) o 2º balão gratuito na janela de 24h com link autologin
     * direto para a loja filtrada no tamanho mais comprado da cliente (ou sobras em vídeo).
     */
    protected function maybeSendPrePixSizeUpsell(int $userId, ?int $liveId, string $toPhone, string $triggerAction): void
    {
        try {
            if (!config('services.whatsapp_cloud.sacolinha_size_upsell_enabled', true)) {
                return;
            }

            // Dedup: no máximo 1 convite por cliente na mesma live ou dentro de 24h
            $alreadySent = DB::table('whatsapp_messages')
                ->where('user_id', $userId)
                ->where('account_sid', 'meta_cloud')
                ->where('message_type', 'upsell_size')
                ->where('status', '!=', 'failed')
                ->where(function ($q) use ($liveId) {
                    $q->where('created_at', '>=', now()->subHours(24));
                    if ($liveId) {
                        $q->orWhere('live_id', $liveId);
                    }
                })
                ->exists();

            if ($alreadySent) {
                return;
            }

            $this->sendPrePixSizeUpsell($userId, $liveId, $toPhone, $triggerAction, false);
        } catch (\Throwable $e) {
            Log::warning('LiveClosingFiveFlowsService::maybeSendPrePixSizeUpsell erro: ' . $e->getMessage(), [
                'user_id' => $userId,
                'live_id' => $liveId,
            ]);
        }
    }

    /**
     * Monta e envia o balão gratuito (janela 24h) levando a cliente logada direto para a loja
     * no tamanho mais comprado dela (ou sobras em vídeo da última live).
     */
    public function sendPrePixSizeUpsell(
        int $userId,
        ?int $liveId,
        string $toPhone,
        string $triggerAction = 'guardar_sacolinha',
        bool $isTest = false,
        ?int $logUserId = null
    ): array {
        $sizeInfo = $this->resolveCustomerFavoriteSize($userId, $liveId);
        $utmMedium = match ($triggerAction) {
            'confirmar_clube' => 'clube_sacolinha',
            'pos_comprovante' => 'pos_comprovante',
            default           => 'pre_pix',
        };

        if ($sizeInfo !== null) {
            $size = $sizeInfo['size'];
            $count = $sizeInfo['count'];
            $comVideo = !empty($sizeInfo['com_video']);

            $params = [
                'tamanho'       => $size,
                'tamanho_exato' => 1,
            ];
            if ($comVideo) {
                $params['com_video'] = 1;
            }
            $params['utm_source'] = 'wa_sacolinha';
            $params['utm_medium'] = $utmMedium;
            $params['utm_campaign'] = 'live_' . ($liveId ?: 0) . '_tam_' . strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $size));

            $targetPath = '/?' . http_build_query($params);
            $emVideoTxt = $comVideo ? ' em vídeo' : '';

            $body = match ($triggerAction) {
                'confirmar_clube' => "👑 *Aproveite o frete único da sua sacolinha do Clube!*\n\n"
                    . "Separei *{$count} peças Tam {$size}*{$emVideoTxt} disponíveis agora na loja (já entra logada sem senha):",
                'pos_comprovante' => "🛍️ *Sua sacolinha está aberta (aproveita o mesmo frete!)*\n\n"
                    . "Separei *{$count} peças Tam {$size}*{$emVideoTxt} disponíveis agora na loja caso queira garimpar mais alguma coisa (já entra logada sem senha):",
                default => "💡 *Antes de fazer o PIX:* sua sacolinha já está aberta (aproveita o mesmo frete!).\n\n"
                    . "Separei *{$count} peças Tam {$size}*{$emVideoTxt} disponíveis agora se quiser incluir mais alguma coisa e pagar tudo junto:",
            };

            $btnTitle = mb_substr("Ver peças Tam {$size}", 0, 20);
        } else {
            $liveVideoCount = 0;
            if ($liveId) {
                $leftoverIds = DB::table('live_items')
                    ->where('live_id', $liveId)
                    ->whereNull('user_id')
                    ->where(function ($sub) {
                        $sub->whereNull('buyer_name')
                            ->orWhere('buyer_name', '')
                            ->orWhere('buyer_name', '0');
                    })
                    ->pluck('item_id')
                    ->unique()
                    ->all();

                if (!empty($leftoverIds)) {
                    $liveVideoCount = LojaController::applyEligibleScope(Item::query())
                        ->whereIn('items.id', $leftoverIds)
                        ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
                        ->count();
                }
            }

            if ($liveId && $liveVideoCount >= 3) {
                $targetPath = '/?' . http_build_query([
                    'live_id'      => $liveId,
                    'com_video'    => 1,
                    'utm_source'   => 'wa_sacolinha',
                    'utm_medium'   => $utmMedium,
                    'utm_campaign' => 'sobras_live_' . $liveId,
                ]);
                $body = match ($triggerAction) {
                    'confirmar_clube' => "👑 *Aproveite o frete único da sua sacolinha do Clube!*\n\n"
                        . "Separei as *{$liveVideoCount} peças em vídeo* que sobraram da Live #{$liveId} (já entra logada sem senha):",
                    'pos_comprovante' => "🛍️ *Sua sacolinha está aberta (aproveita o mesmo frete!)*\n\n"
                        . "Separei as *{$liveVideoCount} peças em vídeo* que sobraram da Live #{$liveId} caso queira garimpar mais alguma coisa (já entra logada sem senha):",
                    default => "💡 *Antes de fazer o PIX:* sua sacolinha já está aberta (aproveita o mesmo frete!).\n\n"
                        . "Separei as *{$liveVideoCount} peças em vídeo* que sobraram da Live #{$liveId} se quiser incluir algo antes de pagar tudo junto:",
                };
                $btnTitle = 'Ver sobras da live';
            } else {
                $targetPath = '/?' . http_build_query([
                    'com_video'    => 1,
                    'utm_source'   => 'wa_sacolinha',
                    'utm_medium'   => $utmMedium,
                    'utm_campaign' => 'vitrine_videos',
                ]);
                $body = match ($triggerAction) {
                    'confirmar_clube' => "👑 *Aproveite o frete único da sua sacolinha do Clube!*\n\n"
                        . "Dá uma olhadinha nas novidades em vídeo da loja — já entra logada sem senha e vai na mesma caixinha:",
                    'pos_comprovante' => "🛍️ *Sua sacolinha está aberta (aproveita o mesmo frete!)*\n\n"
                        . "Quer dar uma olhadinha nas novidades em vídeo da loja? Já entra logada sem senha e vai na mesma caixinha:",
                    default => "💡 *Antes de fazer o PIX:* sua sacolinha já está aberta (aproveita o mesmo frete!).\n\n"
                        . "Quer dar uma olhadinha rápida nas peças em vídeo disponíveis para incluir antes de pagar tudo junto?",
                };
                $btnTitle = 'Ver peças em vídeo';
            }
        }

        $shortUrl = $this->makeShortPortalLink($userId, $targetPath);
        $footer = 'Entra sem senha • Mesmo frete 💖';

        $res = $this->cloud->sendCtaUrlButton(
            $toPhone,
            $body,
            $btnTitle,
            $shortUrl,
            null,
            $footer
        );

        $waUi = [
            'kind'       => 'cta_url',
            'is_test'    => $isTest,
            'test_label' => $isTest ? 'TESTE CONVITE PRÉ-PIX' : null,
            'header'     => null,
            'footer'     => $footer,
            'buttons'    => [
                ['type' => 'url', 'title' => $btnTitle, 'url' => $shortUrl],
            ],
        ];

        $this->logOutboundMessage(
            $logUserId ?? $userId,
            $liveId,
            $toPhone,
            $body,
            $isTest ? 'test' : 'upsell_size',
            $res,
            null,
            null,
            $waUi
        );

        return array_merge($res, [
            'size_info'   => $sizeInfo,
            'target_path' => $targetPath,
            'short_url'   => $shortUrl,
            'button'      => $btnTitle,
        ]);
    }

    /**
     * Identifica tamanhos genéricos ou faixas largas (ex: "34 AO 40", "34-40", "P AO G", "ÚNICO")
     * preservando tamanhos duplos reais de calçado Melissa (ex: "33/34", "39/40") e roupa ("P/M", "M/G").
     */
    public static function isGenericOrWideRangeSize(string $rawSize): bool
    {
        $tam = strtoupper(trim($rawSize));
        if ($tam === '' || mb_strlen($tam) > 8) {
            return true;
        }

        $ignored = ['U', 'UN', 'UNICO', 'ÚNICO', 'TAMANHO UNICO', 'TAMANHO ÚNICO', 'N/A', 'NA', '-', '0', 'VARIOS', 'VÁRIOS', 'TU'];
        if (in_array($tam, $ignored, true)) {
            return true;
        }

        // Qualquer faixa com "AO", "ATÉ" ou "A" (ex: "34 AO 40", "34 A 40", "P AO G")
        if (preg_match('/\b(?:AO|ATE|ATÉ|A)\b/u', $tam)) {
            return true;
        }

        // Faixas numéricas largas (ex: "34-40", "34/40") -> ignora se diferença >= 2; preserva "33/34" e "39/40" (diferença = 1)
        if (preg_match('/^(\d{1,2})\s*([-~\/])\s*(\d{1,2})$/', $tam, $m)) {
            $diff = abs((int) $m[3] - (int) $m[1]);
            if ($diff >= 2 || $m[2] !== '/') {
                return true;
            }
        }

        return false;
    }

    /**
     * Descobre o tamanho mais comprado/reservado da cliente (dando peso maior à live atual)
     * e só retorna se houver pelo menos 3 peças elegíveis disponíveis na loja nesse tamanho.
     */
    public function resolveCustomerFavoriteSize(int $userId, ?int $liveId = null): ?array
    {
        $scores = [];

        // 1) Itens na sacolinha (live atual tem peso 3; outras sacolinhas abertas peso 2)
        $bagSizes = DB::table('sacolinhas as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->where('s.user_id', $userId)
            ->whereNotNull('i.tamanho')
            ->where('i.tamanho', '!=', '')
            ->select(['i.tamanho', 's.live_id', 's.status'])
            ->get();

        foreach ($bagSizes as $row) {
            $tam = strtoupper(trim((string) $row->tamanho));
            if (self::isGenericOrWideRangeSize($tam)) {
                continue;
            }
            $weight = ($liveId && (int) $row->live_id === $liveId) ? 3 : 2;
            $scores[$tam] = ($scores[$tam] ?? 0) + $weight;
        }

        // 2) Histórico de pedidos da Matriz (peso 1 por peça comprada)
        $histSizes = DB::table('items_pedido as ip')
            ->join('pedidos as p', 'p.id', '=', 'ip.pedido_id')
            ->join('items as i', 'i.id', '=', 'ip.item_id')
            ->where('p.user_id', $userId)
            ->where(function ($q) {
                $q->whereNull('p.brecho_id')->orWhere('p.brecho_id', 1);
            })
            ->where('p.status_pedido', '!=', 'cancelado')
            ->whereNotNull('i.tamanho')
            ->where('i.tamanho', '!=', '')
            ->selectRaw('UPPER(TRIM(i.tamanho)) as tam, COUNT(*) as total')
            ->groupBy('tam')
            ->orderByDesc('total')
            ->limit(12)
            ->get();

        foreach ($histSizes as $row) {
            $tam = strtoupper(trim((string) $row->tam));
            if (self::isGenericOrWideRangeSize($tam)) {
                continue;
            }
            $scores[$tam] = ($scores[$tam] ?? 0) + (int) $row->total;
        }

        if (empty($scores)) {
            return null;
        }

        arsort($scores);

        foreach (array_slice(array_keys($scores), 0, 3) as $candidateSize) {
            $baseSizeQuery = LojaController::applyEligibleScope(Item::query())
                ->whereRaw('UPPER(TRIM(tamanho)) = ?', [$candidateSize]);

            $videoCount = (clone $baseSizeQuery)
                ->whereHas('medias', fn($q) => $q->where('media_type', 'video'))
                ->count();

            if ($videoCount >= 3) {
                return [
                    'size'      => $candidateSize,
                    'count'     => $videoCount,
                    'com_video' => true,
                ];
            }

            $totalCount = (clone $baseSizeQuery)->count();
            if ($totalCount >= 3) {
                return [
                    'size'      => $candidateSize,
                    'count'     => $totalCount,
                    'com_video' => false,
                ];
            }
        }

        return null;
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
        $portalLink = $this->includePortalLinks() ? $this->makeShortPortalLink($userId) : '';
        $replySpec = $this->buildShippingQuoteReply($user, $primeiroNome, $liveId, $cep8, $portalLink);

        $res = $this->dispatchReplySpec($userId, $liveId, $toPhone, $replySpec, $portalLink, 'cep_quote');

        return array_merge($res, ['cep' => $cep8]);
    }

    /**
     * Envia uma resposta interativa (botões reply, botão cta_url ou texto simples) e registra no log.
     */
    protected function dispatchReplySpec(
        int $userId,
        ?int $liveId,
        string $toPhone,
        array $replySpec,
        string $portalLink,
        string $action
    ): array {
        $waUi = null;
        if (!empty($replySpec['buttons']) && is_array($replySpec['buttons'])) {
            $res = $this->cloud->sendInteractiveButtons(
                $toPhone,
                $replySpec['body'],
                $replySpec['buttons'],
                $replySpec['header'] ?? null,
                $replySpec['footer'] ?? null
            );
            $logBody = $replySpec['body'];
            $waUi = [
                'kind'    => 'interactive_buttons',
                'header'  => $replySpec['header'] ?? null,
                'footer'  => $replySpec['footer'] ?? null,
                'buttons' => array_values(array_map(
                    fn($b) => ['type' => 'reply', 'title' => (string) ($b['title'] ?? '')],
                    $replySpec['buttons']
                )),
            ];
        } elseif (!empty($replySpec['cta_text']) && $this->includePortalLinks() && $portalLink !== '') {
            $res = $this->cloud->sendCtaUrlButton(
                $toPhone,
                $replySpec['body'],
                $replySpec['cta_text'],
                $portalLink,
                $replySpec['header'] ?? null,
                $replySpec['footer'] ?? 'Minha Mania Brechó 💖'
            );
            $logBody = $replySpec['body'];
            $waUi = [
                'kind'    => 'cta_url',
                'header'  => $replySpec['header'] ?? null,
                'footer'  => $replySpec['footer'] ?? 'Minha Mania Brechó 💖',
                'buttons' => [
                    ['type' => 'url', 'title' => (string) $replySpec['cta_text'], 'url' => $portalLink],
                ],
            ];
        } else {
            $res = $this->cloud->sendText($toPhone, $replySpec['body'], false);
            $logBody = $replySpec['body'];
        }

        $this->logOutboundMessage($userId, $liveId, $toPhone, $logBody, 'chat', $res, null, null, $waUi);

        return array_merge($res, ['handled' => true, 'action' => $action]);
    }

    /**
     * Monta a resposta de "Manter/Guardar Sacolinha" com prazo real de 30 dias,
     * resumo financeiro da sacolinha aberta (com saldo da carteira) e botões Quitar / Falar com Equipe.
     */
    protected function buildKeepBagReply(?User $user, string $primeiroNome, ?int $liveId, string $portalLink): array
    {
        $pix = self::PIX_KEY_MATRIZ;
        $liveSuffix = $liveId ? (string) $liveId : '0';

        $sacolaRows = collect();
        if ($user) {
            $sacolaRows = DB::table('sacolinhas')
                ->where('user_id', $user->id)
                ->where('status', '!=', 'pedido')
                ->get(['add_at', 'quantity', 'price']);

            if ($sacolaRows->isEmpty() && $liveId) {
                $sacolaRows = DB::table('sacolinhas')
                    ->where('user_id', $user->id)
                    ->where('live_id', $liveId)
                    ->get(['add_at', 'quantity', 'price']);
            }
        }

        $valorSacolinha = 0.0;
        $oldestAddAt = null;
        foreach ($sacolaRows as $row) {
            $valorSacolinha += max(1, (int) ($row->quantity ?? 1)) * (float) ($row->price ?? 0);
            if (!empty($row->add_at)) {
                $dt = Carbon::parse($row->add_at);
                if ($oldestAddAt === null || $dt->lt($oldestAddAt)) {
                    $oldestAddAt = $dt;
                }
            }
        }

        $abertura = $oldestAddAt ?: now();
        $vencimento = $abertura->copy()->addDays(30);
        $vencimentoFmt = $vencimento->format('d/m');
        $diasRestantes = (int) now()->startOfDay()->diffInDays($vencimento->copy()->startOfDay(), false);

        if ($diasRestantes > 1) {
            $prazoTxt = "até o dia *{$vencimentoFmt}* (vence em {$diasRestantes} dias)";
        } elseif ($diasRestantes === 1) {
            $prazoTxt = "até o dia *{$vencimentoFmt}* (vence amanhã)";
        } elseif ($diasRestantes === 0) {
            $prazoTxt = "até hoje (*{$vencimentoFmt}*)";
        } else {
            $prazoTxt = "*(prazo de 30 dias venceu em {$vencimentoFmt})*";
        }

        $saldoCliente = $user ? (float) (DB::table('conta_corrente')
            ->where('user_id', $user->id)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->value('saldo_atual') ?? 0) : 0.0;

        $resumoLinhas = [
            'Valor da Sacolinha: R$ ' . number_format($valorSacolinha, 2, ',', '.'),
        ];

        if ($saldoCliente < -0.009) {
            $debitoAnterior = round(abs($saldoCliente), 2);
            $valorTotal = round($valorSacolinha + $debitoAnterior, 2);
            $resumoLinhas[] = 'Saldo Pendente Anterior: R$ ' . number_format($debitoAnterior, 2, ',', '.');
            $resumoLinhas[] = '*Valor Total: R$ ' . number_format($valorTotal, 2, ',', '.') . '*';
        } elseif ($saldoCliente > 0.009) {
            $creditoAplicado = round(min($valorSacolinha, $saldoCliente), 2);
            $valorTotal = round(max(0.0, $valorSacolinha - $creditoAplicado), 2);
            $resumoLinhas[] = 'Saldo na Carteira: - R$ ' . number_format($creditoAplicado, 2, ',', '.');
            $resumoLinhas[] = '*Valor Total: R$ ' . number_format($valorTotal, 2, ',', '.') . '*';
        }

        $includePortal = $this->includePortalLinks();
        $body = "Perfeito, *{$primeiroNome}*! 🛍️\n"
            . "Para manter suas peças reservadas na sacolinha {$prazoTxt}:\n\n"
            . implode("\n", $resumoLinhas) . "\n\n"
            . "Para confirmar o pagamento:\n"
            . "• *PIX:* {$pix} (envie o comprovante aqui mesmo!)\n"
            . ($includePortal && $portalLink !== ''
                ? "• *Cartão de crédito:* me avisa aqui ou\n• *Acesse:* {$portalLink}"
                : "• *Cartão de crédito:* me avisa aqui que te envio o link");

        return [
            'body'    => $body,
            'buttons' => [
                ['id' => "quitar_sacolinha:{$liveSuffix}", 'title' => 'Quitar'],
                ['id' => "falar_equipe:{$liveSuffix}",     'title' => 'Falar com Equipe'],
            ],
            'footer'  => $includePortal ? 'Acesso direto sem senha • Minha Mania' : null,
        ];
    }

    /**
     * Calcula o frete (Jadlog .Package) sobre TODA a sacolinha aberta da cliente via
     * ShippingCalculatorService (modelo histórico) + MelhorEnvioService, somando o total da sacolinha
     * (considerando crédito/débito em conta corrente) para responder na hora.
     */
    protected function buildShippingQuoteReply(?User $user, string $primeiroNome, ?int $liveId, ?string $cepOverride = null, ?string $portalLink = null): array
    {
        $pix = self::PIX_KEY_MATRIZ;
        $includePortal = $this->includePortalLinks();

        $profileLink = ($includePortal && $user) ? $this->makeShortPortalLink($user->id, '/portal/perfil') : '';
        $missingReminder = $user ? \App\Services\ShippingProfileValidator::formatWhatsappReminder($user, $profileLink) : null;

        $fallbackBody = $includePortal
            ? "Ótimo, *{$primeiroNome}*!\n"
                . "📦 Vamos preparar o seu envio.\n\n"
                . "• Me manda aqui o seu *CEP* que eu calculo o frete na hora, ou\n"
                . "• Toque no botão abaixo para calcular e fechar tudo sozinha (PIX ou cartão):"
            : "Ótimo, *{$primeiroNome}*!\n"
                . "📦 Vamos preparar o seu envio.\n\n"
                . "Me manda aqui o seu *CEP* (apenas os 8 números) que eu calculo o frete na hora pra você!";

        if ($missingReminder) {
            $fallbackBody .= "\n\n{$missingReminder}";
        }

        $fallback = $includePortal
            ? [
                'body' => $fallbackBody,
                'cta_text' => 'Calcular e Enviar',
                'footer'   => 'Acesso direto sem senha • Minha Mania',
            ]
            : [
                'body' => $fallbackBody,
                'cta_text' => null,
                'footer'   => null,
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

        // Busca TODA a sacolinha aberta da cliente (todas as lives com status != 'pedido')
        $sacolaRows = DB::table('sacolinhas')
            ->where('user_id', $user->id)
            ->where('status', '!=', 'pedido')
            ->get(['item_id', 'quantity', 'price']);

        // Fallback apenas para testes onde os itens da live já viraram pedido
        if ($sacolaRows->isEmpty() && $liveId) {
            $sacolaRows = DB::table('sacolinhas')
                ->where('user_id', $user->id)
                ->where('live_id', $liveId)
                ->get(['item_id', 'quantity', 'price']);
        }

        $itemIds = $sacolaRows->pluck('item_id')->filter()->unique()->values()->toArray();
        if (empty($itemIds)) {
            return $fallback;
        }

        $valorSacolinha = 0.0;
        foreach ($sacolaRows as $row) {
            $valorSacolinha += max(1, (int) ($row->quantity ?? 1)) * (float) ($row->price ?? 0);
        }

        try {
            $calculator = app(ShippingCalculatorService::class);
            $melhorEnvio = app(MelhorEnvioService::class);
            $packageData = $calculator->calculateForItems($itemIds);
            // Garante que o valor segurado cubra o valor real da sacolinha aberta
            if ($valorSacolinha > 0) {
                $packageData['insurance_value'] = round(max(10.0, $valorSacolinha), 2);
            }

            $quote = $melhorEnvio->calculateShipping($cepRaw, $packageData);
            if (empty($quote['success']) || empty($quote['options'])) {
                return $fallback;
            }

            $validOptions = array_values(array_filter(
                $quote['options'],
                fn($o) => isset($o['price']) && (float) $o['price'] > 0
            ));
            if (empty($validOptions)) {
                return $fallback;
            }

            // Prioridade absoluta: Jadlog .Package (padrão da expedição Minha Mania)
            $chosen = null;
            foreach ($validOptions as $opt) {
                $company = mb_strtolower((string) ($opt['company']['name'] ?? ''));
                $name = mb_strtolower((string) ($opt['name'] ?? ''));
                if (str_contains($name, 'package') && (str_contains($company, 'jadlog') || str_contains($name, '.package'))) {
                    $chosen = $opt;
                    break;
                }
            }
            // Fallback 1: qualquer outra modalidade Jadlog (ex: .Com) caso .Package não atenda o CEP
            if (!$chosen) {
                foreach ($validOptions as $opt) {
                    $company = mb_strtolower((string) ($opt['company']['name'] ?? ''));
                    if (str_contains($company, 'jadlog')) {
                        $chosen = $opt;
                        break;
                    }
                }
            }
            // Fallback 2: opção mais econômica disponível (ex: PAC)
            if (!$chosen) {
                usort($validOptions, fn($a, $b) => (float) $a['price'] <=> (float) $b['price']);
                $chosen = $validOptions[0];
            }

            $valorFrete = round((float) $chosen['price'], 2);
            $cepFmt = substr($cepRaw, 0, 5) . '-' . substr($cepRaw, 5, 3);

            // Consulta saldo em conta corrente (crédito já pago ou débito pendente anterior)
            $saldoCliente = (float) (DB::table('conta_corrente')
                ->where('user_id', $user->id)
                ->orderByDesc('data_movimentacao')
                ->orderByDesc('id')
                ->value('saldo_atual') ?? 0);

            $totalBruto = round($valorSacolinha + $valorFrete, 2);
            $resumoLinhas = [
                'Valor da Sacolinha: R$ ' . number_format($valorSacolinha, 2, ',', '.'),
            ];

            if ($saldoCliente < -0.009) {
                $debitoAnterior = round(abs($saldoCliente), 2);
                $valorTotal = round($totalBruto + $debitoAnterior, 2);
                $resumoLinhas[] = 'Saldo Pendente Anterior: R$ ' . number_format($debitoAnterior, 2, ',', '.');
                $resumoLinhas[] = 'Valor do Frete: R$ ' . number_format($valorFrete, 2, ',', '.');
                $resumoLinhas[] = '*Valor Total: R$ ' . number_format($valorTotal, 2, ',', '.') . '*';
            } elseif ($saldoCliente > 0.009) {
                $creditoAplicado = round(min($totalBruto, $saldoCliente), 2);
                $valorTotal = round(max(0.0, $totalBruto - $creditoAplicado), 2);
                $resumoLinhas[] = 'Valor do Frete: R$ ' . number_format($valorFrete, 2, ',', '.');
                $resumoLinhas[] = 'Saldo da Carteira: - R$ ' . number_format($creditoAplicado, 2, ',', '.');
                $resumoLinhas[] = '*Valor Total: R$ ' . number_format($valorTotal, 2, ',', '.') . '*';
            } else {
                $resumoLinhas[] = 'Valor do Frete: R$ ' . number_format($valorFrete, 2, ',', '.');
                $resumoLinhas[] = '*Valor Total: R$ ' . number_format($totalBruto, 2, ',', '.') . '*';
            }

            $freteFmt = number_format($valorFrete, 2, ',', '.');
            $liveSuffix = $liveId ? (string) $liveId : '0';
            $linkSite = $includePortal ? ($portalLink ?: $this->makeShortPortalLink($user->id)) : '';

            $body = "Ótimo, *{$primeiroNome}*!\n"
                . "📦 Já calculei o valor do frete.\n"
                . "Para o CEP *{$cepFmt}*: *R$ {$freteFmt}*\n\n"
                . implode("\n", $resumoLinhas) . "\n\n"
                . "Para confirmar o pagamento:\n"
                . "• *PIX:* {$pix} (envie o comprovante aqui mesmo!)\n"
                . ($includePortal && $linkSite !== ''
                    ? "• *Cartão de crédito:* me avisa aqui ou\n• *Acesse:* {$linkSite}"
                    : "• *Cartão de crédito:* me avisa aqui que te envio o link");

            if ($missingReminder) {
                $body .= "\n\n{$missingReminder}";
            }

            return [
                'body'    => $body,
                'buttons' => [
                    ['id' => "confirmar_envio_final:{$liveSuffix}", 'title' => 'Quitar e Enviar'],
                    ['id' => "falar_equipe:{$liveSuffix}",          'title' => 'Falar com Equipe'],
                ],
                'footer'  => $includePortal ? 'Acesso direto sem senha • Minha Mania' : null,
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
     * Resposta ao confirmar o envio final: confirma anotação do envio e, se houver dados faltantes no cadastro,
     * solicita atualização imediatamente para agilizar a emissão da etiqueta.
     */
    protected function buildConfirmShippingReply(?User $user, string $primeiroNome): array
    {
        $pix = self::PIX_KEY_MATRIZ;
        $body = "Perfeito, *{$primeiroNome}*! ✅\n\n"
            . "Já deixamos anotado o seu pedido de envio. Assim que você enviar o comprovante do *PIX* ({$pix}) ou pedir o link do cartão aqui, nossa equipe já prepara a sua caixinha! 📦";

        if ($user) {
            $profileLink = $this->includePortalLinks() ? $this->makeShortPortalLink($user->id, '/portal/perfil') : '';
            $missingReminder = \App\Services\ShippingProfileValidator::formatWhatsappReminder($user, $profileLink);
            if ($missingReminder) {
                $body .= "\n\n{$missingReminder}";
            }
        }

        return [
            'body'     => $body,
            'cta_text' => null,
            'footer'   => null,
        ];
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
        string $portalLink,
        ?string $valorEmAbertoFmt = null
    ): array {
        $pix = self::PIX_KEY_MATRIZ;
        $includePortal = $this->includePortalLinks();
        $pecasTxt = $qtdLive === 1 ? '1 peça' : "{$qtdLive} peças";
        $saldoLinha = $saldoCliente > 0
            ? "💰 *Seu saldo/crédito:* R$ {$saldoFmt}\n"
            : ($saldoCliente < 0 ? "⚠️ *Saldo pendente anterior:* R$ {$saldoFmt}\n" : '');

        return match ($flow) {
            // OPÇÃO 1 — Primeira Compra
            'first_purchase' => [
                'header' => "🎉 Bem-vinda à Minha Mania, {$primeiroNome}!",
                'body' => "Acima está o PDF com seu pedido da *Live #{$liveId}*\n"
                    . "{$pecasTxt} — *R$ {$valLiveFmt}*\n\n"
                    . "Como é sua *primeira compra*, funciona assim:\n"
                    . "• Você pode *guardar na sacolinha* e juntar peças por até *30 dias* para economizar no frete, ou *pedir envio agora*.\n\n"
                    . "Pagamento:\n"
                    . "• *PIX:* {$pix}\n"
                    . "• *Cartão de crédito:* me pede aqui que te envio o link\n\n"
                    . ($includePortal && $portalLink !== ''
                        ? "📲 Prefere ver fotos, simular frete ou pagar no cartão sozinha? Acesse (sem senha):\n{$portalLink}\n\n"
                        : '')
                    . "Como prefere seguir?",
                'buttons' => [
                    ['id' => "guardar_sacolinha:{$liveId}", 'title' => 'Guardar Sacolinha'],
                    ['id' => "quero_envio:{$liveId}",       'title' => 'Envio imediato'],
                    ['id' => "falar_equipe:{$liveId}",      'title' => 'Falar com Equipe'],
                ],
                'footer' => 'Sem retorno em 24h as peças voltam ao estoque',
            ],

            // OPÇÃO 2 — Cliente Recorrente sem sacolinha aberta
            'no_bag' => [
                'header' => "✨ Que bom te ver de novo, {$primeiroNome}!",
                'body' => "Acima está o PDF da *Live #{$liveId}*\n"
                    . "{$pecasTxt} — *R$ {$valLiveFmt}*\n\n"
                    . "Agora é hora de escolher:\n"
                    . "• *PIX:* {$pix}\n"
                    . "• *Cartão de crédito:* me pede aqui que te envio o link\n"
                    . "• *Sacolinha:* você pode abrir uma nova e juntar peças por até *30 dias*."
                    . ($includePortal && $portalLink !== ''
                        ? "\n\n📲 Atalho pro seu portal (sem senha):\n{$portalLink}"
                        : ''),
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
                'body' => "Acima está o PDF da *Live #{$liveId}*\n"
                    . "{$pecasTxt} — *R$ {$valLiveFmt}*\n\n"
                    . "*Sua sacolinha atualizada:*\n"
                    . "• Aberta em: *{$aberturaFmt}*\n"
                    . "• Total acumulado: *{$qtdSacolaTotal} peça(s)* — *R$ {$valSacolaTotalFmt}*\n"
                    . $saldoLinha . "\n"
                    . "Pagamento:\n"
                    . "• *PIX:* {$pix}\n"
                    . ($includePortal && $portalLink !== ''
                        ? "• *Cartão:* peça o link ou\n• *Acesse:* {$portalLink}\n\n"
                        : "• *Cartão:* me pede aqui que te envio o link\n\n")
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
                'body' => trim(
                    "Oi *{$primeiroNome}*!\n"
                    . "Como membro do *Clube Mania*, seus itens já entram direto na sacolinha sem trava! ✨\n\n"
                    . "*Sua sacolinha do Clube:*\n"
                    . "• Aberta em: *{$aberturaFmt}*\n"
                    . "• Total na sacolinha: *{$qtdSacolaTotal} peça(s)* — *R$ {$valSacolaTotalFmt}*\n"
                    . ($saldoCliente > 0
                        ? "💰 *Saldo carteira:* R$ {$saldoFmt}\n"
                        : ($saldoCliente < 0 ? "⚠️ *Saldo carteira:* - R$ {$saldoFmt}\n" : ''))
                    . ($includePortal && $portalLink !== ''
                        ? "\n📲 Seu portal do Clube (sem senha):\n{$portalLink}"
                        : '')
                ),
                'buttons' => [
                    ['id' => "confirmar_clube:{$liveId}", 'title' => 'Adicionar na Sacola'],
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
                          . "💰 *Seu saldo/Débito:* R$ " . ($saldoCliente < 0 ? $saldoFmt : ($valorEmAbertoFmt ?: $valSacolaTotalFmt)) . "\n\n")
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
                    . ($includePortal && $portalLink !== ''
                        ? "• *Cartão de crédito:* peça o link aqui ou acesse:\n{$portalLink}"
                        : "• *Cartão de crédito:* me pede aqui que te envio o link"),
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
        ?string $mediaContentType = null,
        ?array $waUi = null
    ): void {
        try {
            $wamid = $res['message_id'] ?? null;
            $status = !empty($res['success']) ? 'sent' : 'failed';
            $rawPayload = $res['raw'] ?? $res;
            if ($waUi !== null) {
                if (!is_array($rawPayload)) {
                    $rawPayload = ['meta' => $rawPayload];
                }
                $rawPayload['wa_ui'] = $waUi;
            }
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
                'raw_payload'        => json_encode($rawPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at'  => now(),
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('LiveClosingFiveFlowsService logOutboundMessage erro: ' . $e->getMessage());
        }
    }
}
