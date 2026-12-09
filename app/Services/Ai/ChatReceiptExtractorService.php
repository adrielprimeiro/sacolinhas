<?php

namespace App\Services\Ai;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatReceiptExtractorService
{
    protected string $geminiApiKey;
    protected string $geminiBaseUrl = 'https://generativelanguage.googleapis.com/v1beta';

    public function __construct()
    {
        $this->geminiApiKey = (string) (
            config('services.gemini.paid_api_key')
            ?: config('services.gemini.api_key')
            ?: env('GEMINI_PAID_API_KEY')
            ?: env('GEMINI_API_KEY', '')
        );
    }

    /**
     * Verifica se uma mensagem tem mídia suportada para extração de comprovante (imagem ou PDF).
     */
    public static function isSupportedMedia(?string $mediaUrl, ?string $mimeType): bool
    {
        if (empty($mediaUrl)) {
            return false;
        }
        $mime = strtolower(trim(explode(';', (string) $mimeType)[0]));
        return in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'application/pdf'], true);
    }

    /**
     * Processa uma mensagem inbound específica e grava o resultado em chat_comprovantes.
     */
    public function extractFromMessageId(int $messageId, bool $force = false): ?array
    {
        if (!$force) {
            $existing = DB::table('chat_comprovantes')->where('whatsapp_message_id', $messageId)->first();
            if ($existing) {
                return (array) $existing;
            }
        }

        $msg = DB::table('whatsapp_messages')->where('id', $messageId)->first();
        if (!$msg || ($msg->direction ?? '') !== 'inbound' || empty($msg->user_id)) {
            return null;
        }

        if (!self::isSupportedMedia($msg->media_url ?? null, $msg->media_content_type ?? null)) {
            return null;
        }

        return $this->extractFromMessage($msg);
    }

    /**
     * Sincroniza comprovantes inbound dos últimos N dias ainda não processados.
     */
    public function syncRecentReceipts(int $days = 7, int $limit = 25): array
    {
        $cutoff = now()->subDays(max(1, $days));

        $pendingMessages = DB::table('whatsapp_messages as wm')
            ->leftJoin('chat_comprovantes as cc', 'cc.whatsapp_message_id', '=', 'wm.id')
            ->whereNull('cc.id')
            ->where('wm.direction', 'inbound')
            ->whereNotNull('wm.user_id')
            ->whereNotNull('wm.media_url')
            ->where('wm.created_at', '>=', $cutoff)
            ->where(function ($q) {
                $q->where('wm.media_content_type', 'like', 'image/%')
                  ->orWhere('wm.media_content_type', 'like', 'application/pdf%');
            })
            ->orderByDesc('wm.id')
            ->limit($limit)
            ->select('wm.*')
            ->get();

        $processed = 0;
        $receiptsFound = 0;
        $errors = 0;

        foreach ($pendingMessages as $msg) {
            try {
                $res = $this->extractFromMessage($msg);
                if ($res !== null) {
                    $processed++;
                    if (!empty($res['is_comprovante'])) {
                        $receiptsFound++;
                    }
                }
            } catch (\Throwable $e) {
                $errors++;
                Log::warning("ChatReceiptExtractorService erro msg #{$msg->id}: " . $e->getMessage());
            }
        }

        return [
            'checked' => $pendingMessages->count(),
            'processed' => $processed,
            'receipts_found' => $receiptsFound,
            'errors' => $errors,
        ];
    }

    /**
     * Baixa a mídia e usa Gemini 2.5 Flash em modo JSON para extrair dados do comprovante.
     */
    public function extractFromMessage(object $msg): ?array
    {
        if (empty($this->geminiApiKey)) {
            return null;
        }

        $inline = $this->downloadMedia($msg);
        if (!$inline) {
            return null;
        }

        $prompt = <<<PROMPT
Analise o arquivo/imagem enviado por uma cliente via WhatsApp para uma loja/brechó (Minha Mania / Eloalef Comercio).
Retorne EXCLUSIVAMENTE um JSON válido com os campos:
{
  "is_comprovante": true ou false (true APENAS se for comprovante de pagamento PIX, transferência bancária, TED, boleto pago ou cartão; false se for foto de roupa, print de live, etiqueta, etc),
  "status_pagamento": "concluido" | "agendado" | "outro" (use "agendado" se estiver escrito PIX agendado, agendamento ou pendente),
  "valor": número decimal com ponto (ex: 150.00) ou null,
  "data_pagamento": "YYYY-MM-DD" ou null,
  "nome_pagador": "nome completo de quem pagou/enviou" ou null,
  "destinatario": "nome/empresa de quem recebeu" ou null,
  "banco_origem": "nome do banco/instituição do pagador" ou null,
  "observacao": "resumo curto em até 100 caracteres, se relevante" ou null
}
PROMPT;

        $url = "{$this->geminiBaseUrl}/models/gemini-2.5-flash:generateContent?key={$this->geminiApiKey}";
        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                        $inline,
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.0,
                'maxOutputTokens' => 350,
                'responseMimeType' => 'application/json',
            ],
        ];

        $resp = Http::withoutVerifying()->timeout(20)->post($url, $payload);
        if (!$resp->successful()) {
            Log::warning("ChatReceiptExtractorService HTTP {$resp->status()} msg #{$msg->id}: " . substr($resp->body(), 0, 250));
            return null;
        }

        $rawText = (string) ($resp->json('candidates.0.content.parts.0.text') ?? '');
        $decoded = json_decode(trim($rawText), true);
        if (!is_array($decoded)) {
            if (preg_match('/\{.*\}/s', $rawText, $m)) {
                $decoded = json_decode($m[0], true);
            }
        }
        if (!is_array($decoded)) {
            return null;
        }

        $isComprovante = !empty($decoded['is_comprovante']);
        $valor = isset($decoded['valor']) && is_numeric($decoded['valor']) ? round((float) $decoded['valor'], 2) : null;
        if ($valor !== null && $valor <= 0) {
            $valor = null;
        }

        $dataPag = null;
        if (!empty($decoded['data_pagamento']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $decoded['data_pagamento'])) {
            $dataPag = (string) $decoded['data_pagamento'];
        } elseif ($isComprovante && !empty($msg->created_at)) {
            try {
                $dataPag = Carbon::parse($msg->created_at)->toDateString();
            } catch (\Throwable $e) {
                $dataPag = now()->toDateString();
            }
        }

        $statusPag = in_array($decoded['status_pagamento'] ?? '', ['concluido', 'agendado', 'outro'], true)
            ? $decoded['status_pagamento']
            : ($isComprovante ? 'concluido' : null);

        $record = [
            'whatsapp_message_id' => (int) $msg->id,
            'user_id' => (int) $msg->user_id,
            'is_comprovante' => $isComprovante && $valor !== null,
            'status_pagamento' => $statusPag,
            'valor' => $valor,
            'data_pagamento' => $dataPag,
            'nome_pagador' => !empty($decoded['nome_pagador']) ? mb_substr(trim((string) $decoded['nome_pagador']), 0, 180) : null,
            'destinatario' => !empty($decoded['destinatario']) ? mb_substr(trim((string) $decoded['destinatario']), 0, 180) : null,
            'banco_origem' => !empty($decoded['banco_origem']) ? mb_substr(trim((string) $decoded['banco_origem']), 0, 100) : null,
            'observacao' => !empty($decoded['observacao']) ? mb_substr(trim((string) $decoded['observacao']), 0, 255) : null,
            'updated_at' => now(),
        ];

        $existing = DB::table('chat_comprovantes')->where('whatsapp_message_id', $msg->id)->first();
        if ($existing) {
            DB::table('chat_comprovantes')->where('id', $existing->id)->update($record);
            $record['id'] = $existing->id;
        } else {
            $record['created_at'] = now();
            $record['id'] = DB::table('chat_comprovantes')->insertGetId($record);
        }

        return $record;
    }

    protected function downloadMedia(object $message): ?array
    {
        $mediaUrl = trim((string) ($message->media_url ?? ''));
        $mime = strtolower(trim(explode(';', (string) ($message->media_content_type ?? ''))[0]));
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }
        if ($mediaUrl === '' || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            return null;
        }

        try {
            $bytes = null;
            $path = (string) parse_url($mediaUrl, PHP_URL_PATH);
            $host = (string) parse_url($mediaUrl, PHP_URL_HOST);

            if ($path !== '' && str_starts_with($path, '/storage/')) {
                $localFile = storage_path('app/public/' . ltrim(substr($path, strlen('/storage/')), '/'));
                if (is_file($localFile) && filesize($localFile) <= 5 * 1024 * 1024) {
                    $bytes = @file_get_contents($localFile);
                }
            } elseif ($host !== '' && str_contains($host, 'twilio.com')) {
                $sid = (string) config('services.twilio.account_sid', '');
                $token = (string) config('services.twilio.auth_token', '');
                if ($sid === '' || $token === '') {
                    return null;
                }
                $resp = Http::timeout(15)->withBasicAuth($sid, $token)->withoutVerifying()->get($mediaUrl);
                if ($resp->successful()) {
                    $bytes = $resp->body();
                }
            } else {
                $resp = Http::timeout(15)->withoutVerifying()->get($mediaUrl);
                if ($resp->successful()) {
                    $bytes = $resp->body();
                }
            }

            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 5 * 1024 * 1024) {
                return null;
            }

            return [
                'inlineData' => [
                    'mimeType' => $mime,
                    'data' => base64_encode($bytes),
                ],
            ];
        } catch (\Throwable $e) {
            Log::warning("ChatReceiptExtractorService download erro #{$message->id}: " . $e->getMessage());
            return null;
        }
    }
}
