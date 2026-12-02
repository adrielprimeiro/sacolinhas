<?php

namespace App\Services\Whatsapp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EvolutionApiService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $instanceName;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.evolution.base_url', env('EVOLUTION_API_URL', 'http://127.0.0.1:8085')), '/');
        $this->apiKey = (string) config('services.evolution.api_key', env('EVOLUTION_API_KEY', 'B65C47B090475C1104914E6E33EA643F'));
        $this->instanceName = (string) config('services.evolution.instance', env('EVOLUTION_INSTANCE_NAME', 'sacolinhas'));
    }

    protected function client()
    {
        return Http::withHeaders([
            'apikey' => $this->apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(15)->withoutVerifying();
    }

    /**
     * Verifica status da conexão da instância
     */
    public function getConnectionStatus(): array
    {
        try {
            $resp = $this->client()->get("{$this->baseUrl}/instance/connectionState/{$this->instanceName}");
            if ($resp->successful()) {
                return [
                    'success' => true,
                    'state' => $resp->json('instance.state') ?? $resp->json('state') ?? 'disconnected',
                    'data' => $resp->json(),
                ];
            }
            return [
                'success' => false,
                'state' => 'error',
                'message' => $resp->body(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'state' => 'unreachable',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Cria a instância se não existir e gera/retorna QR Code
     */
    public function getOrConnectQrCode(): array
    {
        // 1) Primeiro verifica se o Webhook recebeu o QR Code recente no Cache
        $cached = \Illuminate\Support\Facades\Cache::get('evolution_qr_code_' . $this->instanceName);
        if ($cached && !empty($cached['base64'])) {
            return [
                'success' => true,
                'base64' => $cached['base64'],
                'pairingCode' => $cached['pairingCode'] ?? null,
            ];
        }

        try {
            // Tenta conectar instância existente
            $connectResp = $this->client()->get("{$this->baseUrl}/instance/connect/{$this->instanceName}");
            if ($connectResp->successful()) {
                $data = $connectResp->json();
                if (!empty($data['base64'])) {
                    \Illuminate\Support\Facades\Cache::put('evolution_qr_code_' . $this->instanceName, [
                        'base64' => $data['base64'],
                        'pairingCode' => $data['pairingCode'] ?? null,
                        'updated_at' => now()->toDateTimeString(),
                    ], now()->addSeconds(45));

                    return [
                        'success' => true,
                        'base64' => $data['base64'],
                        'code' => $data['code'] ?? null,
                        'pairingCode' => $data['pairingCode'] ?? null,
                    ];
                }
            }

            // Só força restart com cooldown de 25s para não derrubar o WebSocket antes do QR ser gerado
            if (\Illuminate\Support\Facades\Cache::add('evolution_restart_cooldown_' . $this->instanceName, true, 25)) {
                $this->client()->post("{$this->baseUrl}/instance/restart/{$this->instanceName}");
            }

            return [
                'success' => true,
                'base64' => null,
                'message' => 'Gerando QR Code... aguarde 2 segundos e atualize.',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Desconecta (logout) da instância
     */
    public function logout(): array
    {
        try {
            $resp = $this->client()->delete("{$this->baseUrl}/instance/logout/{$this->instanceName}");
            return ['success' => $resp->successful(), 'body' => $resp->json()];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Mapeia um LID do WhatsApp (@lid) para o número real (@s.whatsapp.net) de forma SEGURA.
     * NUNCA chuta um contato aleatório da agenda só pelo primeiro nome!
     */
    public function resolveLidToPhoneNumber(string $remoteJid, ?string $fallbackPushName = null): ?string
    {
        if (!str_contains($remoteJid, '@lid')) {
            return $remoteJid;
        }

        // 1) Checa primeiro no banco persistente
        $existing = \App\Models\EvolutionContactMapping::where('lid', $remoteJid)->first();
        if ($existing && $existing->remote_jid && str_ends_with($existing->remote_jid, '@s.whatsapp.net')) {
            return $existing->remote_jid;
        }

        $cacheKey = 'evolution_lid_map_v2_' . $remoteJid;
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (is_string($cached) && str_ends_with($cached, '@s.whatsapp.net')) {
            return $cached;
        }

        try {
            $resp = $this->client()->post("{$this->baseUrl}/chat/findContacts/{$this->instanceName}", []);
            $contacts = $resp->successful() ? ($resp->json() ?: []) : [];

            $target = null;
            foreach ($contacts as $c) {
                if (($c['remoteJid'] ?? '') === $remoteJid) {
                    $target = $c;
                    break;
                }
            }

            $targetPic = $target['profilePicUrl'] ?? null;
            $targetName = trim((string) (($target['pushName'] ?? '') ?: ($fallbackPushName ?? '')));
            $matchedJid = null;

            // 1) Match por PATH da profilePicUrl (identificador único real no WhatsApp)
            if ($targetPic && !empty($contacts)) {
                $targetPath = parse_url($targetPic, PHP_URL_PATH);
                if ($targetPath && strlen($targetPath) > 10) {
                    foreach ($contacts as $c) {
                        $jid = $c['remoteJid'] ?? '';
                        if (str_ends_with($jid, '@s.whatsapp.net')) {
                            $cPath = parse_url($c['profilePicUrl'] ?? '', PHP_URL_PATH);
                            if ($cPath && $cPath === $targetPath) {
                                $matchedJid = $jid;
                                break;
                            }
                        }
                    }
                }
            }

            // 2) Match seguro por CONVERSA OUTBOUND RECENTE (últimas 48h em evolution_messages):
            //    Compara normalizando acentos e suportando handles @instagram/@tiktok (ex: "Érika Simões" <-> "@simoes.erika").
            //    Só aceita se houver match ÚNICO entre as pessoas contatadas recentemente!
            if (!$matchedJid && $targetName !== '') {
                $normTarget = mb_strtolower(\Illuminate\Support\Str::ascii($targetName));
                $targetTokens = array_values(array_filter(
                    preg_split('/[^a-z0-9]+/', $normTarget) ?: [],
                    fn($t) => strlen($t) >= 3
                ));
                $targetFirst = $targetTokens[0] ?? '';

                if ($targetFirst !== '') {
                    $recentOutbound = \App\Models\EvolutionMessage::where('direction', 'outbound')
                        ->where('status', '!=', 'failed')
                        ->where('remote_jid', 'like', '%@s.whatsapp.net')
                        ->where('created_at', '>=', now()->subDays(7))
                        ->orderByDesc('id')
                        ->get(['remote_jid', 'user_id', 'push_name', 'created_at']);

                    $strongCandidates = []; // Todos os tokens (>=2) batem (ex: "erika" e "simoes" em "@simoes.erika")
                    $candidates = [];       // Primeiro nome bate
                    $veryRecentCandidates = [];
                    $fiveMinAgo = now()->subMinutes(5);

                    $userIds = $recentOutbound->pluck('user_id')->filter()->unique()->values()->toArray();
                    $usersById = !empty($userIds)
                        ? \App\Models\User::whereIn('id', $userIds)->get(['id', 'name', 'apelido', 'instagram', 'tiktok'])->keyBy('id')
                        : collect();

                    foreach ($recentOutbound as $row) {
                        $jid = (string) $row->remote_jid;
                        if (isset($candidates[$jid]) || isset($strongCandidates[$jid])) {
                            continue;
                        }
                        $u = $row->user_id ? $usersById->get($row->user_id) : null;
                        $namesToCheck = array_filter([
                            trim((string) ($row->push_name ?? '')),
                            trim((string) ($u?->name ?? '')),
                            trim((string) ($u?->apelido ?? '')),
                            trim((string) ($u?->instagram ?? '')),
                            trim((string) ($u?->tiktok ?? '')),
                        ]);

                        $matchedStrong = false;
                        $matchedFirst = false;
                        foreach ($namesToCheck as $candName) {
                            $candAscii = mb_strtolower(\Illuminate\Support\Str::ascii($candName));
                            $candCompact = preg_replace('/[^a-z0-9]+/', '', $candAscii);
                            $candTokens = array_values(array_filter(preg_split('/[^a-z0-9]+/', $candAscii) ?: []));
                            $candFirst = $candTokens[0] ?? '';

                            if (count($targetTokens) >= 2) {
                                $allFound = true;
                                foreach ($targetTokens as $tk) {
                                    if (!str_contains($candCompact, $tk)) {
                                        $allFound = false;
                                        break;
                                    }
                                }
                                if ($allFound) {
                                    $matchedStrong = true;
                                    break;
                                }
                            }

                            if (
                                $candAscii === $normTarget
                                || $candFirst === $targetFirst
                                || (strlen($targetFirst) >= 4 && str_starts_with($candCompact, $targetFirst))
                            ) {
                                $matchedFirst = true;
                            }
                        }

                        if ($matchedStrong) {
                            $strongCandidates[$jid] = $row;
                        }
                        if ($matchedStrong || $matchedFirst) {
                            $candidates[$jid] = $row;
                            if ($row->created_at && $row->created_at->gte($fiveMinAgo)) {
                                $veryRecentCandidates[$jid] = $row;
                            }
                        }
                    }

                    if (count($strongCandidates) === 1) {
                        $matchedJid = array_key_first($strongCandidates);
                    } elseif (count($candidates) === 1) {
                        $matchedJid = array_key_first($candidates);
                    } elseif (count($veryRecentCandidates) === 1) {
                        $matchedJid = array_key_first($veryRecentCandidates);
                    }
                }
            }

            // 3) Match na agenda completa APENAS se o nome tiver sobrenome (>= 2 palavras) e for EXATO e ÚNICO!
            //    (Proibido chutar por primeiro nome em toda a agenda!)
            if (!$matchedJid && $targetName !== '' && str_contains($targetName, ' ') && !empty($contacts)) {
                $exactMatches = [];
                foreach ($contacts as $c) {
                    $jid = $c['remoteJid'] ?? '';
                    if (str_ends_with($jid, '@s.whatsapp.net')) {
                        $name = trim((string) ($c['pushName'] ?? ''));
                        if ($name !== '' && strcasecmp($name, $targetName) === 0) {
                            $exactMatches[$jid] = true;
                        }
                    }
                }
                if (count($exactMatches) === 1) {
                    $matchedJid = array_key_first($exactMatches);
                }
            }

            if ($matchedJid) {
                $phone = preg_replace('/\D+/', '', explode('@', $matchedJid)[0] ?? '');
                \App\Models\EvolutionContactMapping::updateOrCreate(
                    ['lid' => $remoteJid],
                    [
                        'phone' => $phone,
                        'remote_jid' => $matchedJid,
                        'name' => $targetName ?: null,
                    ]
                );
                \Illuminate\Support\Facades\Cache::put($cacheKey, $matchedJid, now()->addHours(24));
                return $matchedJid;
            }

            return null;
        } catch (\Throwable $e) {
            Log::warning('Error resolving LID to phone', ['lid' => $remoteJid, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Configura Webhook da instância para apontar para o Laravel
     */
    public function setWebhook(string $webhookUrl): array
    {
        try {
            $payload = [
                'enabled' => true,
                'url' => $webhookUrl,
                'byEvents' => false,
                'base64' => false,
                'events' => [
                    'MESSAGES_UPSERT',
                    'MESSAGES_UPDATE',
                    'CONNECTION_UPDATE',
                ],
            ];

            $resp = $this->client()->post("{$this->baseUrl}/webhook/set/{$this->instanceName}", $payload);
            return [
                'success' => $resp->successful(),
                'data' => $resp->json(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Normaliza telefone brasileiro garantindo o DDI 55 corretamente — inclusive para DDD 55 (interior do RS)!
     * - 10 ou 11 dígitos (DDD + número): sempre adiciona '55' (ex: 55991810652 -> 5555991810652)
     * - 12 ou 13 dígitos começando com 55: já possui DDI (ex: 5548984136870 ou 5555991810652)
     */
    public static function normalizeBrazilPhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', explode('@', $raw)[0] ?? '');
        if ($digits === '') {
            return '';
        }

        // Remove zeros à esquerda (ex: 055991810652 -> 55991810652, 04898474293 -> 4898474293)
        $digits = ltrim($digits, '0');

        // Remove zero imediatamente após DDI 55 (ex: 5504898474293 -> 554898474293)
        if (str_starts_with($digits, '550') && (strlen($digits) === 13 || strlen($digits) === 14)) {
            $digits = '55' . ltrim(substr($digits, 2), '0');
        }

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            return '55' . $digits;
        }

        return $digits;
    }

    /**
     * Remove o DDI 55 apenas quando o número possui 12+ dígitos, preservando o DDD 55 (10/11 dígitos).
     */
    public static function stripBrazilDdi(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', explode('@', $raw)[0] ?? '');
        if ($digits === '') {
            return '';
        }

        $digits = ltrim($digits, '0');

        if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
            return ltrim(substr($digits, 2), '0');
        }

        return $digits;
    }

    /**
     * Verifica rapidamente se a instância está conectada (open) antes de tentar enviar.
     * Evita travamentos de 30s (cURL error 28) quando o WhatsApp está desconectado aguardando QR Code.
     */
    protected function ensureConnectedForSend(): ?array
    {
        $st = $this->getConnectionStatus();
        if (!empty($st['success'])) {
            $state = strtolower((string) ($st['state'] ?? ''));
            if ($state !== '' && !in_array($state, ['open', 'connected'], true)) {
                return [
                    'success' => false,
                    'status' => 'failed',
                    'error' => "WhatsApp desconectado (status: {$state}). Abra o Chat Evolution → Conectar e escaneie o QR Code no celular.",
                ];
            }
        }
        return null;
    }

    /**
     * Envia mensagem de texto
     */
    public function sendText(string $to, string $text, int $delay = 1500): array
    {
        if ($connErr = $this->ensureConnectedForSend()) {
            return $connErr;
        }

        $target = $to;
        if (str_contains($target, '@lid')) {
            $resolved = $this->resolveLidToPhoneNumber($target);
            if ($resolved) {
                $target = $resolved;
            }
        }

        $digits = self::normalizeBrazilPhone($target);
        $number = $digits ?: $target;

        try {
            $payload = [
                'number' => $number,
                'text' => $text,
                'delay' => $delay, // delay de digitação em ms
                'linkPreview' => true,
            ];

            $resp = $this->client()->post("{$this->baseUrl}/message/sendText/{$this->instanceName}", $payload);
            $json = $resp->json();

            $errorMessage = null;
            if (!$resp->successful()) {
                $errorObj = $json['response']['message'] ?? $json['message'] ?? $json['error'] ?? null;
                if (is_array($errorObj)) {
                    $errorMessage = json_encode($errorObj, JSON_UNESCAPED_UNICODE);
                } else {
                    $errorMessage = (string) ($errorObj ?: $resp->body());
                }
            }

            $msgId = $json['key']['id'] ?? null;
            if ($msgId) {
                \Illuminate\Support\Facades\Cache::put('evo_api_sent_' . $msgId, true, 600);
            }

            return [
                'success' => $resp->successful(),
                'message_id' => $msgId,
                'remote_jid' => $json['key']['remoteJid'] ?? ($digits ? $digits . '@s.whatsapp.net' : $target),
                'status' => $resp->successful() ? 'sent' : 'failed',
                'error' => $errorMessage,
                'raw' => $json ?? $resp->body(),
            ];
        } catch (\Throwable $e) {
            Log::error('Evolution API sendText error', ['error' => $e->getMessage(), 'to' => $number]);
            return [
                'success' => false,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Envia arquivo ou mídia (imagem, pdf, audio, doc) via URL pública ou Base64 puro
     */
    public function sendMedia(
        string $to,
        string $mediaUrlOrBase64,
        string $caption = '',
        string $mediaType = 'document',
        string $fileName = 'arquivo.pdf',
        int $delay = 1500
    ): array {
        if ($connErr = $this->ensureConnectedForSend()) {
            return $connErr;
        }

        $target = $to;
        if (str_contains($target, '@lid')) {
            $resolved = $this->resolveLidToPhoneNumber($target);
            if ($resolved) {
                $target = $resolved;
            }
        }

        $digits = self::normalizeBrazilPhone($target);
        $number = $digits ?: $target;

        // Evolution API v2 aceita URL ou base64 puro (sem prefixo data:...;base64,)
        $mediaPayload = $mediaUrlOrBase64;
        if (str_starts_with($mediaPayload, 'data:') && str_contains($mediaPayload, ';base64,')) {
            $mediaPayload = substr($mediaPayload, strpos($mediaPayload, ';base64,') + 8);
        }

        try {
            $payload = [
                'number' => $number,
                'mediatype' => $mediaType,
                'mimetype' => $this->guessMimeType($fileName),
                'caption' => $caption,
                'media' => $mediaPayload,
                'fileName' => $fileName,
                'delay' => max(0, $delay),
            ];

            $resp = $this->client()->timeout(45)->post("{$this->baseUrl}/message/sendMedia/{$this->instanceName}", $payload);
            $json = $resp->json();

            $errorMessage = null;
            if (!$resp->successful()) {
                $errorObj = $json['response']['message'] ?? $json['message'] ?? $json['error'] ?? null;
                if (is_array($errorObj)) {
                    $errorMessage = json_encode($errorObj, JSON_UNESCAPED_UNICODE);
                } else {
                    $errorMessage = (string) ($errorObj ?: $resp->body());
                }
            }

            $msgId = $json['key']['id'] ?? null;
            if ($msgId) {
                \Illuminate\Support\Facades\Cache::put('evo_api_sent_' . $msgId, true, 600);
            }

            return [
                'success' => $resp->successful(),
                'message_id' => $msgId,
                'remote_jid' => $json['key']['remoteJid'] ?? ($digits ? $digits . '@s.whatsapp.net' : $target),
                'status' => $resp->successful() ? 'sent' : 'failed',
                'error' => $errorMessage,
                'raw' => $json ?? $resp->body(),
            ];
        } catch (\Throwable $e) {
            Log::error('Evolution API sendMedia error', ['error' => $e->getMessage(), 'to' => $number]);
            return [
                'success' => false,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Lista contatos conhecidos pela Evolution API v2
     */
    public function findContacts(array $where = []): array
    {
        try {
            $payload = empty($where) ? (object) [] : ['where' => $where];
            $resp = $this->client()->timeout(25)->post("{$this->baseUrl}/chat/findContacts/{$this->instanceName}", $payload);
            if ($resp->successful()) {
                $json = $resp->json();
                return is_array($json) ? $json : [];
            }
        } catch (\Throwable $e) {
            Log::warning('Evolution API findContacts exception: ' . $e->getMessage());
        }

        return [];
    }

    /**
     * Lista mensagens paginadas do banco da Evolution API v2 (/chat/findMessages)
     */
    public function findMessages(int $page = 1, int $offset = 100, array $where = []): array
    {
        try {
            $resp = $this->client()->timeout(30)->post("{$this->baseUrl}/chat/findMessages/{$this->instanceName}", [
                'where' => empty($where) ? (object) [] : $where,
                'page' => $page,
                'offset' => $offset,
            ]);

            if ($resp->successful()) {
                $json = $resp->json();
                if (isset($json['messages']['records']) && is_array($json['messages']['records'])) {
                    return [
                        'success' => true,
                        'records' => $json['messages']['records'],
                        'total' => (int) ($json['messages']['total'] ?? count($json['messages']['records'])),
                        'pages' => (int) ($json['messages']['pages'] ?? 1),
                        'currentPage' => (int) ($json['messages']['currentPage'] ?? $page),
                    ];
                }
                if (is_array($json) && array_is_list($json)) {
                    return [
                        'success' => true,
                        'records' => $json,
                        'total' => count($json),
                        'pages' => 1,
                        'currentPage' => $page,
                    ];
                }
            }

            return [
                'success' => false,
                'records' => [],
                'error' => mb_substr((string) $resp->body(), 0, 300),
            ];
        } catch (\Throwable $e) {
            Log::warning('Evolution API findMessages exception: ' . $e->getMessage());
            return [
                'success' => false,
                'records' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    public function getInstanceName(): string
    {
        return $this->instanceName;
    }

    /**
     * Baixa a mídia descriptografada em base64 da Evolution API v2
     */
    public function getMediaBase64(array $messageKey, bool $convertToMp4 = false): ?array
    {
        if (empty($messageKey['id'])) {
            return null;
        }

        try {
            $resp = $this->client()->timeout(30)->post("{$this->baseUrl}/chat/getBase64FromMediaMessage/{$this->instanceName}", [
                'message' => [
                    'key' => $messageKey,
                ],
                'convertToMp4' => $convertToMp4,
            ]);

            if (!$resp->successful()) {
                Log::warning('Evolution API getMediaBase64 failed', [
                    'status' => $resp->status(),
                    'key' => $messageKey,
                    'body' => mb_substr($resp->body(), 0, 250),
                ]);
                return null;
            }

            $json = $resp->json();
            if (empty($json['base64'])) {
                return null;
            }

            return [
                'base64' => (string) $json['base64'],
                'mimetype' => (string) ($json['mimetype'] ?? ''),
                'fileName' => (string) ($json['fileName'] ?? ''),
                'mediaType' => (string) ($json['mediaType'] ?? ''),
            ];
        } catch (\Throwable $e) {
            Log::warning('Evolution API getMediaBase64 exception: ' . $e->getMessage());
            return null;
        }
    }

    private function guessMimeType(string $fileName): string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'mp3' => 'audio/mpeg',
            'ogg' => 'audio/ogg',
            default => 'application/octet-stream',
        };
    }
}
