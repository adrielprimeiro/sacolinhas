<?php

namespace App\Services\Whatsapp;

use App\Models\Pedido;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envia automaticamente no WhatsApp Oficial (Meta Cloud API — Exclusivo Matriz)
 * a notificação de pedido enviado com o código de rastreio e link direto do Melhor Rastreio.
 *
 * - Dentro da janela gratuita de 24h da cliente: envia balão interativo com botão URL (R$ 0,00).
 * - Fora da janela de 24h: envia o Template oficial UTILITY `pedido_enviado_rastreio` (~R$ 0,04)
 *   com botão dinâmico "Acompanhar Rastreio" + link clicável no corpo.
 */
class OrderShippedWhatsappService
{
    protected MetaWhatsappCloudService $cloud;

    public function __construct(MetaWhatsappCloudService $cloud)
    {
        $this->cloud = $cloud;
    }

    public static function buildMelhorRastreioUrl(string $trackingCode): string
    {
        return 'https://melhorrastreio.com.br/app/' . rawurlencode(trim($trackingCode));
    }

    /**
     * Dispara a notificação de envio + rastreio de um pedido.
     */
    public function notifyOrderShipped(
        int $pedidoId,
        bool $force = false,
        ?string $overridePhone = null,
        ?int $logUserId = null
    ): array {
        $isTest = ($overridePhone !== null);

        if (!$force && !$isTest && !config('services.whatsapp_cloud.order_shipped_enabled', true)) {
            return ['success' => false, 'skipped' => 'disabled'];
        }

        if (!$this->cloud->isConfigured()) {
            return ['success' => false, 'error' => 'Meta WhatsApp Cloud API não configurada.'];
        }

        $pedido = Pedido::with('user')->find($pedidoId);
        if (!$pedido) {
            return ['success' => false, 'error' => 'Pedido não encontrado.'];
        }

        // Regra 6: Exclusivo Matriz (Minha Mania)
        if (!empty($pedido->brecho_id) && (int) $pedido->brecho_id > 1) {
            return ['success' => false, 'skipped' => 'partner_brecho'];
        }

        $statusLower = strtolower((string) $pedido->status_pedido);
        $isPostedInTransit = !empty($pedido->data_envio)
            && empty($pedido->data_entrega_realizada)
            && $statusLower !== 'cancelado';

        if (!$force && !$isTest && $statusLower !== 'enviado' && !$isPostedInTransit) {
            return ['success' => false, 'skipped' => 'status_not_enviado'];
        }

        $trackingCode = trim((string) ($pedido->codigo_rastreamento ?? ''));
        if ($trackingCode === '') {
            return ['success' => false, 'skipped' => 'missing_tracking_code'];
        }

        $user = $pedido->user;
        if (!$user) {
            return ['success' => false, 'error' => 'Cliente do pedido não encontrada.'];
        }

        [$toPhone, $windowOpen] = $overridePhone
            ? [MetaWhatsappCloudService::normalizeBrazilPhone($overridePhone), $this->isPhoneIn24hWindow($overridePhone)]
            : $this->resolveRecipientAndWindow($user);

        if (strlen($toPhone) < 10) {
            return ['success' => false, 'error' => 'Cliente sem WhatsApp válido para envio do rastreio.'];
        }

        $primeiroNome = trim(explode(' ', trim((string) $user->name))[0] ?? '') ?: 'amiga';
        $numeroPedido = trim((string) ($pedido->numero_pedido ?: ('#' . $pedido->id)));
        $trackingUrl = self::buildMelhorRastreioUrl($trackingCode);

        $header = '📦 Seu pedido foi enviado!';
        $footer = 'Minha Mania Brechó 💖';
        $body = "Oi, *{$primeiroNome}*! Sua caixinha da Minha Mania (*Pedido {$numeroPedido}*) já foi enviada! 🎉\n\n"
            . "🔎 *Código de rastreio:* `{$trackingCode}`\n"
            . "🔗 *Melhor Rastreio:* {$trackingUrl}\n\n"
            . "Toque no botão abaixo para acompanhar cada etapa da sua entrega.";

        $res = null;
        $mode = 'template';
        $loggedHeader = $header;
        $loggedFooter = $footer;
        $loggedBody = $body;

        // 1) Se a janela gratuita de 24h está aberta -> envia balão interativo com botão URL (R$ 0,00)
        if ($windowOpen) {
            $res = $this->cloud->sendCtaUrlButton(
                $toPhone,
                $body,
                'Acompanhar Rastreio',
                $trackingUrl,
                $header,
                $footer
            );
            if (!empty($res['success'])) {
                $mode = 'free_24h_cta';
            } else {
                Log::info('OrderShippedWhatsappService: envio livre na janela 24h falhou, tentando template oficial.', [
                    'pedido_id' => $pedido->id,
                    'error'     => $res['error'] ?? null,
                ]);
            }
        }

        // 2) Fora da janela de 24h (ou fallback) -> Template Oficial UTILITY `pedido_enviado_rastreio`
        if (empty($res['success'])) {
            $templateName = (string) config('services.whatsapp_cloud.order_shipped_template', 'pedido_enviado_rastreio');
            $lang = (string) config('services.whatsapp_cloud.closing_lang', 'pt_BR');

            $extraComponents = [
                [
                    'type'       => 'button',
                    'sub_type'   => 'url',
                    'index'      => '0',
                    'parameters' => [
                        ['type' => 'text', 'text' => rawurlencode($trackingCode)],
                    ],
                ],
            ];

            $res = $this->cloud->sendTemplate(
                $toPhone,
                $templateName,
                [$primeiroNome, $numeroPedido, $trackingCode, rawurlencode($trackingCode)],
                $lang,
                $extraComponents
            );
            $mode = 'utility_template';
            $loggedHeader = 'Seu pedido foi enviado!';
            $loggedFooter = 'Minha Mania Brechó';
            $loggedBody = "Oi {$primeiroNome}! Sua caixinha da Minha Mania (Pedido {$numeroPedido}) já foi enviada!\n\n"
                . "Código de rastreio: {$trackingCode}\n"
                . "Melhor Rastreio: {$trackingUrl}\n\n"
                . "Toque no botão abaixo para acompanhar cada etapa da sua entrega.";
        }

        $waUi = [
            'kind'          => $mode === 'utility_template' ? 'template' : 'cta_url',
            'template_name' => $mode === 'utility_template'
                ? (string) config('services.whatsapp_cloud.order_shipped_template', 'pedido_enviado_rastreio')
                : null,
            'is_test'       => $isTest,
            'test_label'    => $isTest ? "TESTE RASTREIO • {$numeroPedido}" : null,
            'header'        => $loggedHeader,
            'footer'        => $loggedFooter,
            'buttons'       => [
                ['type' => 'url', 'title' => 'Acompanhar Rastreio', 'url' => $trackingUrl],
            ],
        ];

        $this->logOutbound(
            $logUserId ?? ($isTest ? (int) (auth()->id() ?: $user->id) : (int) $user->id),
            $pedido->live_id ? (int) $pedido->live_id : null,
            $toPhone,
            $loggedBody,
            $isTest ? 'test' : 'order_shipped',
            $res,
            $waUi,
            $pedido->id
        );

        if (!empty($res['success'])) {
            if (!$isTest) {
                DB::table('pedidos')
                    ->where('id', $pedido->id)
                    ->update(['rastreio_notificado_em' => now()]);
            }

            Log::info('OrderShippedWhatsappService: aviso de envio + rastreio disparado com sucesso.', [
                'pedido_id'     => $pedido->id,
                'numero_pedido' => $numeroPedido,
                'user_id'       => $user->id,
                'tracking'      => $trackingCode,
                'mode'          => $mode,
                'message_id'    => $res['message_id'] ?? null,
            ]);
        } else {
            Log::warning('OrderShippedWhatsappService: falha ao enviar rastreio no WhatsApp.', [
                'pedido_id'     => $pedido->id,
                'numero_pedido' => $numeroPedido,
                'user_id'       => $user->id,
                'tracking'      => $trackingCode,
                'error'         => $res['error'] ?? null,
            ]);
        }

        return array_merge($res, [
            'pedido_id'    => $pedido->id,
            'tracking'     => $trackingCode,
            'tracking_url' => $trackingUrl,
            'mode'         => $mode,
        ]);
    }

    /**
     * Retorna [toPhoneDigits, window24hOpen].
     */
    protected function resolveRecipientAndWindow(User $user): array
    {
        $lastInbound = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->where('account_sid', 'meta_cloud')
            ->where('direction', 'inbound')
            ->whereNotNull('wa_id')
            ->where('wa_id', '!=', '')
            ->orderByDesc('id')
            ->first(['wa_id', 'created_at']);

        if ($lastInbound && !empty($lastInbound->wa_id)) {
            $digits = preg_replace('/\D+/', '', (string) $lastInbound->wa_id);
            $windowOpen = !empty($lastInbound->created_at)
                && Carbon::parse($lastInbound->created_at)->diffInHours(now(), true) < 23;
            return [$digits, $windowOpen];
        }

        $lastOutboundWaId = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->where('account_sid', 'meta_cloud')
            ->whereNotNull('wa_id')
            ->where('wa_id', '!=', '')
            ->orderByDesc('id')
            ->value('wa_id');

        if ($lastOutboundWaId) {
            return [preg_replace('/\D+/', '', (string) $lastOutboundWaId), false];
        }

        $raw = (string) ($user->whatsapp ?: ($user->phone ?: ($user->telefone_principal ?: $user->telefone_2)));
        $digits = MetaWhatsappCloudService::normalizeBrazilPhone($raw);
        return [strlen($digits) >= 10 ? $digits : '', false];
    }

    protected function isPhoneIn24hWindow(string $phone): bool
    {
        $digits = MetaWhatsappCloudService::normalizeBrazilPhone($phone);
        if (strlen($digits) < 8) {
            return false;
        }
        $suffix8 = substr($digits, -8);
        $lastIn = DB::table('whatsapp_messages')
            ->where('account_sid', 'meta_cloud')
            ->where('direction', 'inbound')
            ->where('wa_id', 'like', "%{$suffix8}")
            ->orderByDesc('id')
            ->value('created_at');

        return !empty($lastIn) && Carbon::parse($lastIn)->diffInHours(now(), true) < 23;
    }

    protected function logOutbound(
        int $userId,
        ?int $liveId,
        string $toPhone,
        string $body,
        string $messageType,
        array $res,
        array $waUi,
        int $pedidoId
    ): void {
        try {
            $status = !empty($res['success']) ? 'sent' : 'failed';
            $rawPayload = $res['raw'] ?? $res;
            if (!is_array($rawPayload)) {
                $rawPayload = ['meta' => $rawPayload];
            }
            $rawPayload['wa_ui'] = $waUi;
            $rawPayload['pedido_id'] = $pedidoId;

            DB::table('whatsapp_messages')->insert([
                'user_id'           => $userId,
                'live_id'           => $liveId,
                'direction'         => 'outbound',
                'status'            => $status,
                'error_code'        => $res['error_code'] ?? null,
                'message_sid'       => $res['message_id'] ?? null,
                'account_sid'       => 'meta_cloud',
                'from'              => 'meta:' . $this->cloud->getPhoneNumberId(),
                'to'                => 'whatsapp:+' . MetaWhatsappCloudService::normalizeBrazilPhone($toPhone),
                'body'              => $body,
                'num_media'         => 0,
                'message_type'      => $messageType,
                'wa_id'             => MetaWhatsappCloudService::normalizeBrazilPhone($toPhone),
                'failed_reason'     => $status === 'failed' ? mb_substr((string) ($res['error'] ?? 'Falha Meta rastreio'), 0, 250) : null,
                'raw_payload'       => json_encode($rawPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status_updated_at' => now(),
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('OrderShippedWhatsappService logOutbound erro: ' . $e->getMessage());
        }
    }
}
