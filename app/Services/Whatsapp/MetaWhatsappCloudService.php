<?php

namespace App\Services\Whatsapp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Cliente oficial da WhatsApp Cloud API Direta da Meta (Graph API).
 * Exclusivo da Minha Mania (Matriz) — opera em paralelo sem interferir na Twilio ou Evolution.
 */
class MetaWhatsappCloudService
{
    protected string $apiVersion;
    protected string $phoneNumberId;
    protected string $wabaId;
    protected string $accessToken;
    protected string $appSecret;

    public function __construct()
    {
        $this->apiVersion    = (string) config('services.whatsapp_cloud.api_version', 'v21.0');
        $this->phoneNumberId = trim((string) config('services.whatsapp_cloud.phone_number_id', ''));
        $this->wabaId        = trim((string) config('services.whatsapp_cloud.waba_id', ''));
        $this->accessToken   = trim((string) config('services.whatsapp_cloud.access_token', ''));
        $this->appSecret     = trim((string) config('services.whatsapp_cloud.app_secret', ''));
    }

    public function isConfigured(): bool
    {
        return $this->phoneNumberId !== '' && $this->accessToken !== '';
    }

    public function getPhoneNumberId(): string
    {
        return $this->phoneNumberId;
    }

    protected function endpoint(string $path): string
    {
        return "https://graph.facebook.com/{$this->apiVersion}/" . ltrim($path, '/');
    }

    protected function client()
    {
        return Http::withToken($this->accessToken)
            ->acceptJson()
            ->timeout(25);
    }

    /**
     * Normaliza telefone brasileiro para formato internacional sem "+" exigido pela Meta Cloud API (ex: 5548984136870).
     */
    public static function normalizeBrazilPhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', explode('@', $raw)[0] ?? '');
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '';
        }
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            return '55' . $digits;
        }
        return $digits;
    }

    /**
     * Valida assinatura X-Hub-Signature-256 do webhook da Meta (quando META_WA_APP_SECRET estiver configurado).
     */
    public function verifySignature(string $rawBody, ?string $signatureHeader): bool
    {
        if ($this->appSecret === '') {
            return true;
        }
        if (!$signatureHeader || !str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $this->appSecret);
        return hash_equals($expected, $signatureHeader);
    }

    /**
     * Consulta dados e reputação (quality_rating) do número oficial na Meta.
     */
    public function getPhoneNumberInfo(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Credenciais META_WA_PHONE_NUMBER_ID / META_WA_ACCESS_TOKEN ausentes.'];
        }

        try {
            $resp = $this->client()->get($this->endpoint($this->phoneNumberId), [
                'fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status,name_status',
            ]);
            return [
                'success' => $resp->successful(),
                'data'    => $resp->json(),
                'error'   => $resp->successful() ? null : $this->extractMetaError($resp->json(), $resp->body()),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Envia Template oficial aprovado pela Meta (ex: fechamento_live_resumo — Utility).
     *
     * @param array<int, string> $bodyParams Parâmetros ordenados {{1}}, {{2}}, ...
     * @param array<int, array> $extraComponents Componentes extras (ex: button payload)
     */
    public function sendTemplate(
        string $to,
        string $templateName,
        array $bodyParams = [],
        string $languageCode = 'pt_BR',
        array $extraComponents = []
    ): array {
        $components = [];
        if (!empty($bodyParams)) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn($val) => [
                    'type' => 'text',
                    'text' => (string) $val,
                ], array_values($bodyParams)),
            ];
        }
        foreach ($extraComponents as $comp) {
            $components[] = $comp;
        }

        $template = [
            'name' => $templateName,
            'language' => ['code' => $languageCode],
        ];
        if (!empty($components)) {
            $template['components'] = $components;
        }

        return $this->dispatchMessage($to, [
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * Envia mensagem de texto livre (dentro da janela oficial de 24h gratuita).
     */
    public function sendText(string $to, string $text, bool $previewUrl = false): array
    {
        return $this->dispatchMessage($to, [
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => $text,
            ],
        ]);
    }

    /**
     * Faz upload direto do arquivo local para a Media API da Meta (POST /{phone_number_id}/media).
     * Muito mais confiável que link externo (evita erro [2] Service temporarily unavailable do crawler da Meta).
     */
    public function uploadLocalMedia(string $absolutePath, string $mimeType = 'application/pdf', ?string $filename = null): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Meta WhatsApp Cloud API não configurada.'];
        }
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            return ['success' => false, 'error' => "Arquivo local não encontrado ou ilegível: {$absolutePath}"];
        }

        $uploadName = $filename ?: basename($absolutePath);
        try {
            $resp = Http::withToken($this->accessToken)
                ->timeout(35)
                ->attach('file', file_get_contents($absolutePath), $uploadName, ['Content-Type' => $mimeType])
                ->post($this->endpoint("{$this->phoneNumberId}/media"), [
                    'messaging_product' => 'whatsapp',
                    'type' => $mimeType,
                ]);

            $json = $resp->json() ?? [];
            if ($resp->successful() && !empty($json['id'])) {
                return [
                    'success'  => true,
                    'media_id' => (string) $json['id'],
                    'raw'      => $json,
                ];
            }

            $errMsg = $this->extractMetaError($json, $resp->body());
            Log::warning('Meta WhatsApp Cloud uploadLocalMedia erro', [
                'file'   => $uploadName,
                'status' => $resp->status(),
                'error'  => $errMsg,
            ]);
            return [
                'success' => false,
                'error'   => $errMsg,
                'raw'     => $json,
            ];
        } catch (\Throwable $e) {
            Log::error('Meta WhatsApp Cloud uploadLocalMedia exceção: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Envia documento (ex: PDF da sacolinha da live) fazendo upload direto para a Meta (com fallback para URL pública).
     */
    public function sendDocumentFromFile(
        string $to,
        string $absolutePath,
        string $filename,
        string $caption = '',
        ?string $fallbackUrl = null,
        string $mimeType = 'application/pdf'
    ): array {
        $upload = $this->uploadLocalMedia($absolutePath, $mimeType, $filename);
        if (!empty($upload['success']) && !empty($upload['media_id'])) {
            $doc = [
                'id'       => $upload['media_id'],
                'filename' => $filename,
            ];
            if (trim($caption) !== '') {
                $doc['caption'] = $caption;
            }
            return $this->dispatchMessage($to, [
                'type'     => 'document',
                'document' => $doc,
            ]);
        }

        if ($fallbackUrl) {
            return $this->sendDocument($to, $fallbackUrl, $filename, $caption);
        }

        return [
            'success' => false,
            'status'  => 'failed',
            'error'   => $upload['error'] ?? 'Falha no upload do documento para a Meta.',
        ];
    }

    /**
     * Envia documento por URL pública (fallback).
     */
    public function sendDocument(string $to, string $documentUrl, string $filename, string $caption = ''): array
    {
        $doc = [
            'link' => $documentUrl,
            'filename' => $filename,
        ];
        if (trim($caption) !== '') {
            $doc['caption'] = $caption;
        }

        return $this->dispatchMessage($to, [
            'type' => 'document',
            'document' => $doc,
        ]);
    }

    /**
     * Envia imagem fazendo upload direto para a Meta Media API (com fallback para URL pública).
     */
    public function sendImageFromFile(
        string $to,
        string $absolutePath,
        string $caption = '',
        ?string $fallbackUrl = null,
        string $mimeType = 'image/jpeg'
    ): array {
        $upload = $this->uploadLocalMedia($absolutePath, $mimeType, basename($absolutePath));
        if (!empty($upload['success']) && !empty($upload['media_id'])) {
            $img = ['id' => $upload['media_id']];
            if (trim($caption) !== '') {
                $img['caption'] = $caption;
            }
            return $this->dispatchMessage($to, [
                'type'  => 'image',
                'image' => $img,
            ]);
        }

        if ($fallbackUrl) {
            return $this->sendImage($to, $fallbackUrl, $caption);
        }

        return [
            'success' => false,
            'status'  => 'failed',
            'error'   => $upload['error'] ?? 'Falha no upload da imagem para a Meta.',
        ];
    }

    /**
     * Envia imagem pública com legenda opcional.
     */
    public function sendImage(string $to, string $imageUrl, string $caption = ''): array
    {
        $img = ['link' => $imageUrl];
        if (trim($caption) !== '') {
            $img['caption'] = $caption;
        }

        return $this->dispatchMessage($to, [
            'type' => 'image',
            'image' => $img,
        ]);
    }

    /**
     * Envia mensagem interativa com até 3 botões nativos clicáveis do WhatsApp!
     * Cada item de $buttons deve ser ['id' => 'acao_id', 'title' => 'Texto até 20 chars'].
     */
    public function sendInteractiveButtons(
        string $to,
        string $bodyText,
        array $buttons,
        ?string $headerText = null,
        ?string $footerText = null
    ): array {
        $formattedButtons = [];
        foreach (array_slice($buttons, 0, 3) as $btn) {
            $id = trim((string) ($btn['id'] ?? ''));
            $title = mb_substr(trim((string) ($btn['title'] ?? '')), 0, 20);
            if ($id === '' || $title === '') {
                continue;
            }
            $formattedButtons[] = [
                'type' => 'reply',
                'reply' => [
                    'id' => $id,
                    'title' => $title,
                ],
            ];
        }

        if (empty($formattedButtons)) {
            return $this->sendText($to, $bodyText);
        }

        $interactive = [
            'type' => 'button',
            'body' => ['text' => $bodyText],
            'action' => ['buttons' => $formattedButtons],
        ];
        if ($headerText !== null && trim($headerText) !== '') {
            $interactive['header'] = [
                'type' => 'text',
                'text' => mb_substr(trim($headerText), 0, 60),
            ];
        }
        if ($footerText !== null && trim($footerText) !== '') {
            $interactive['footer'] = [
                'text' => mb_substr(trim($footerText), 0, 60),
            ];
        }

        return $this->dispatchMessage($to, [
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    /**
     * Envia mensagem interativa com botão nativo de URL (cta_url) da Meta Cloud API.
     * Oculta completamente a URL no corpo da mensagem, exibindo um botão clicável limpo (até 20 chars).
     */
    public function sendCtaUrlButton(
        string $to,
        string $bodyText,
        string $buttonText,
        string $url,
        ?string $headerText = null,
        ?string $footerText = null
    ): array {
        $displayText = mb_substr(trim($buttonText), 0, 20);
        if ($displayText === '' || trim($url) === '') {
            return $this->sendText($to, trim($bodyText . "\n\n" . $url));
        }

        $interactive = [
            'type' => 'cta_url',
            'body' => ['text' => $bodyText],
            'action' => [
                'name' => 'cta_url',
                'parameters' => [
                    'display_text' => $displayText,
                    'url' => trim($url),
                ],
            ],
        ];
        if ($headerText !== null && trim($headerText) !== '') {
            $interactive['header'] = [
                'type' => 'text',
                'text' => mb_substr(trim($headerText), 0, 60),
            ];
        }
        if ($footerText !== null && trim($footerText) !== '') {
            $interactive['footer'] = [
                'text' => mb_substr(trim($footerText), 0, 60),
            ];
        }

        return $this->dispatchMessage($to, [
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    /**
     * Marca mensagem recebida como lida no WhatsApp (checks azuis imediatos para a cliente).
     */
    public function markAsRead(string $wamid): void
    {
        if (!$this->isConfigured() || $wamid === '') {
            return;
        }
        try {
            $this->client()->timeout(8)->post($this->endpoint("{$this->phoneNumberId}/messages"), [
                'messaging_product' => 'whatsapp',
                'status' => 'read',
                'message_id' => $wamid,
            ]);
        } catch (\Throwable $e) {
            // Não interrompe o fluxo
        }
    }

    /**
     * Baixa mídia recebida pela cliente (comprovante PIX, foto, áudio, PDF) e salva em storage público.
     */
    public function downloadMediaToPublic(string $mediaId, ?string $fallbackExt = null): ?array
    {
        if (!$this->isConfigured() || $mediaId === '') {
            return null;
        }

        try {
            $metaResp = $this->client()->get($this->endpoint($mediaId));
            if (!$metaResp->successful()) {
                return null;
            }
            $metaJson = $metaResp->json();
            $downloadUrl = $metaJson['url'] ?? null;
            $mime = $metaJson['mime_type'] ?? 'application/octet-stream';
            if (!$downloadUrl) {
                return null;
            }

            $binResp = Http::withToken($this->accessToken)->timeout(30)->get($downloadUrl);
            if (!$binResp->successful()) {
                return null;
            }

            $ext = $this->extensionFromMime($mime) ?: ($fallbackExt ?: 'bin');
            $relPath = 'whatsapp_cloud_media/' . date('Y-m') . '/' . time() . '_' . substr(md5($mediaId), 0, 10) . '.' . $ext;
            $fullPath = storage_path('app/public/' . $relPath);
            if (!is_dir(dirname($fullPath))) {
                @mkdir(dirname($fullPath), 0777, true);
            }
            @chmod(dirname($fullPath), 0777);
            Storage::disk('public')->put($relPath, $binResp->body());
            @chmod($fullPath, 0666);

            return [
                'path' => $relPath,
                'url'  => asset('storage/' . $relPath),
                'mime' => $mime,
            ];
        } catch (\Throwable $e) {
            Log::warning('MetaWhatsappCloudService downloadMediaToPublic erro: ' . $e->getMessage(), ['media_id' => $mediaId]);
            return null;
        }
    }

    protected function dispatchMessage(string $to, array $messageFields): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'status'  => 'failed',
                'error'   => 'WhatsApp Cloud API não configurada (META_WA_PHONE_NUMBER_ID / META_WA_ACCESS_TOKEN ausentes).',
            ];
        }

        $number = self::normalizeBrazilPhone($to);
        if (strlen($number) < 10) {
            return [
                'success' => false,
                'status'  => 'failed',
                'error'   => 'Telefone WhatsApp inválido ou ausente.',
            ];
        }

        $payload = array_merge([
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $number,
        ], $messageFields);

        try {
            $resp = $this->client()->post($this->endpoint("{$this->phoneNumberId}/messages"), $payload);
            $json = $resp->json();
            $wamid = $json['messages'][0]['id'] ?? null;

            if (!$resp->successful() || !$wamid) {
                $err = $this->extractMetaError($json, $resp->body());
                $errCode = $json['error']['code'] ?? null;
                Log::warning('Meta Cloud API send error', [
                    'to' => $number,
                    'http' => $resp->status(),
                    'code' => $errCode,
                    'error' => $err,
                ]);
                return [
                    'success'    => false,
                    'status'     => 'failed',
                    'error'      => $err,
                    'error_code' => $errCode ? (string) $errCode : null,
                    'raw'        => $json ?? $resp->body(),
                ];
            }

            return [
                'success'    => true,
                'status'     => 'sent',
                'message_id' => $wamid,
                'to'         => $number,
                'raw'        => $json,
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API exception: ' . $e->getMessage(), ['to' => $number]);
            return [
                'success' => false,
                'status'  => 'failed',
                'error'   => $e->getMessage(),
            ];
        }
    }

    protected function extractMetaError(?array $json, string $rawBody): string
    {
        if (!empty($json['error'])) {
            $msg = $json['error']['message'] ?? '';
            $details = $json['error']['error_data']['details'] ?? '';
            $code = $json['error']['code'] ?? '';
            return trim(($code ? "[{$code}] " : '') . $msg . ($details ? " ({$details})" : ''));
        }
        return mb_substr($rawBody, 0, 240);
    }

    protected function extensionFromMime(string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        return match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png'               => 'png',
            'image/webp'              => 'webp',
            'application/pdf'         => 'pdf',
            'audio/ogg'               => 'ogg',
            'audio/mpeg'              => 'mp3',
            'audio/mp4', 'audio/aac'  => 'm4a',
            'video/mp4'               => 'mp4',
            default                   => null,
        };
    }
}
