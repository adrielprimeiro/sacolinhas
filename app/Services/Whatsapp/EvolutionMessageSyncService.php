<?php

namespace App\Services\Whatsapp;

use App\Models\EvolutionContactMapping;
use App\Models\EvolutionMessage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class EvolutionMessageSyncService
{
    public function __construct(protected EvolutionApiService $evolution)
    {
    }

    /**
     * Sincroniza mensagens do WhatsApp real (Evolution API) para a tabela evolution_messages
     * sem duplicar registros, preservando timestamps reais e sem disparar IA retroativa.
     */
    public function sync(?Carbon $since = null, int $maxPages = 30, bool $dryRun = false): array
    {
        $tz = config('app.timezone', 'America/Sao_Paulo');
        $since = $since ? $since->copy()->setTimezone($tz) : now($tz)->subDays(14);
        $sinceTs = $since->timestamp;

        // 1) Carrega contatos da Evolution uma única vez para enriquecer pushName e mapear @lid
        $contacts = $this->evolution->findContacts();
        $contactByJid = [];
        $picPathToPhones = [];

        foreach ($contacts as $c) {
            if (!is_array($c)) {
                continue;
            }
            $jid = (string) ($c['remoteJid'] ?? '');
            if ($jid === '') {
                continue;
            }
            $contactByJid[$jid] = [
                'pushName' => trim((string) ($c['pushName'] ?? '')),
                'profilePicUrl' => (string) ($c['profilePicUrl'] ?? ''),
            ];
            if (str_ends_with($jid, '@s.whatsapp.net') && !empty($c['profilePicUrl'])) {
                $path = parse_url((string) $c['profilePicUrl'], PHP_URL_PATH);
                if ($path && strlen($path) > 10) {
                    $picPathToPhones[$path][$jid] = true;
                }
            }
        }

        // 2) Pagina /chat/findMessages até cobrir todo o período desde $since
        $fetchedRecords = [];
        $pagesFetched = 0;

        for ($page = 1; $page <= $maxPages; $page++) {
            $res = $this->evolution->findMessages($page, 100);
            if (empty($res['success'])) {
                if ($page === 1) {
                    return [
                        'success' => false,
                        'error' => $res['error'] ?? 'Falha ao consultar mensagens da Evolution API.',
                    ];
                }
                break;
            }

            $records = $res['records'] ?? [];
            if (empty($records)) {
                break;
            }

            $pagesFetched++;
            $maxTsOnPage = 0;

            foreach ($records as $rec) {
                if (!is_array($rec)) {
                    continue;
                }
                $ts = (int) ($rec['messageTimestamp'] ?? 0);
                if ($ts > $maxTsOnPage) {
                    $maxTsOnPage = $ts;
                }
                if ($ts < $sinceTs) {
                    continue;
                }

                $key = is_array($rec['key'] ?? null) ? $rec['key'] : [];
                $rawJid = (string) ($key['remoteJid'] ?? '');
                if ($rawJid === '' || str_contains($rawJid, '@g.us') || str_contains($rawJid, '@broadcast')) {
                    continue;
                }

                $fetchedRecords[] = $rec;
            }

            if ($maxTsOnPage > 0 && $maxTsOnPage < $sinceTs) {
                break;
            }
            if ($page >= (int) ($res['pages'] ?? $page)) {
                break;
            }
        }

        // 3) Constrói mapa de resolução @lid -> @s.whatsapp.net
        $lidMap = EvolutionContactMapping::whereNotNull('lid')
            ->where('remote_jid', 'like', '%@s.whatsapp.net')
            ->pluck('remote_jid', 'lid')
            ->all();

        $lidMsgIds = [];
        $allLids = [];
        foreach ($fetchedRecords as $rec) {
            $key = is_array($rec['key'] ?? null) ? $rec['key'] : [];
            $rawJid = (string) ($key['remoteJid'] ?? '');
            if (!str_contains($rawJid, '@lid')) {
                continue;
            }
            $allLids[$rawJid] = true;

            $altJid = $key['remoteJidAlt'] ?? ($key['senderPn'] ?? null);
            if (is_string($altJid) && str_ends_with($altJid, '@s.whatsapp.net') && empty($lidMap[$rawJid])) {
                $lidMap[$rawJid] = $altJid;
                $this->persistLidMapping($rawJid, $altJid, $contactByJid[$rawJid]['pushName'] ?? null, $dryRun);
            }

            $msgId = (string) ($key['id'] ?? '');
            if ($msgId !== '') {
                $lidMsgIds[$msgId] = $rawJid;
            }
        }

        // 3a) Ponte criptográfica exata por message_id já existente no MySQL com @s.whatsapp.net
        if (!empty($lidMsgIds)) {
            $existingByMsgId = EvolutionMessage::whereIn('message_id', array_keys($lidMsgIds))
                ->where('remote_jid', 'like', '%@s.whatsapp.net')
                ->get(['message_id', 'remote_jid', 'push_name']);

            foreach ($existingByMsgId as $ex) {
                $lid = $lidMsgIds[$ex->message_id] ?? null;
                if ($lid && empty($lidMap[$lid])) {
                    $lidMap[$lid] = $ex->remote_jid;
                    $this->persistLidMapping(
                        $lid,
                        $ex->remote_jid,
                        $ex->push_name ?: ($contactByJid[$lid]['pushName'] ?? null),
                        $dryRun
                    );
                }
            }
        }

        // 3b) Match exato pelo caminho da foto de perfil ou fallback seguro do EvolutionApiService
        $lidsResolved = 0;
        foreach (array_keys($allLids) as $lid) {
            if (!empty($lidMap[$lid])) {
                continue;
            }

            $contactInfo = $contactByJid[$lid] ?? ['pushName' => '', 'profilePicUrl' => ''];
            $picUrl = $contactInfo['profilePicUrl'] ?? '';
            $matchedJid = null;

            if ($picUrl !== '') {
                $path = parse_url($picUrl, PHP_URL_PATH);
                if ($path && isset($picPathToPhones[$path]) && count($picPathToPhones[$path]) === 1) {
                    $matchedJid = array_key_first($picPathToPhones[$path]);
                }
            }

            if (!$matchedJid) {
                $matchedJid = $this->evolution->resolveLidToPhoneNumber($lid, $contactInfo['pushName'] ?: null);
            }

            if ($matchedJid && str_ends_with($matchedJid, '@s.whatsapp.net')) {
                $lidMap[$lid] = $matchedJid;
                $lidsResolved++;
                $this->persistLidMapping($lid, $matchedJid, $contactInfo['pushName'] ?: null, $dryRun);
            }
        }

        // Unifica mensagens antigas já salvas no MySQL sob @lid que agora possuem número real
        $migratedLidRows = 0;
        if (!$dryRun) {
            foreach ($lidMap as $lid => $phoneJid) {
                $digits = preg_replace('/\D+/', '', explode('@', $phoneJid)[0] ?? '');
                $user = $digits !== '' ? $this->findUserByDigits($digits) : null;
                $update = ['remote_jid' => $phoneJid];
                if ($user) {
                    $update['user_id'] = $user->id;
                }
                $migratedLidRows += EvolutionMessage::where('remote_jid', $lid)->update($update);
            }
        }

        // 4) Processa mensagens em ordem cronológica (antigas -> recentes)
        usort($fetchedRecords, fn ($a, $b) => ((int) ($a['messageTimestamp'] ?? 0)) <=> ((int) ($b['messageTimestamp'] ?? 0)));

        $statusRank = [
            'failed' => 0,
            'pending' => 1,
            'sent' => 2,
            'delivered' => 3,
            'read' => 4,
        ];

        $imported = 0;
        $importedInbound = 0;
        $importedOutbound = 0;
        $updatedExisting = 0;
        $skippedDuplicates = 0;
        $skippedEmpty = 0;
        $mediaDownloaded = 0;
        $importedSamples = [];
        $instanceName = $this->evolution->getInstanceName();

        foreach ($fetchedRecords as $rec) {
            $key = is_array($rec['key'] ?? null) ? $rec['key'] : [];
            $messageId = trim((string) ($key['id'] ?? ''));
            $fromMe = (bool) ($key['fromMe'] ?? false);
            $rawJid = (string) ($key['remoteJid'] ?? '');

            if ($messageId === '' || $rawJid === '') {
                $skippedEmpty++;
                continue;
            }

            $messageContent = is_array($rec['message'] ?? null) ? $rec['message'] : [];
            $docMsg = $messageContent['documentMessage']
                ?? ($messageContent['documentWithCaptionMessage']['message']['documentMessage'] ?? null);

            $body = $messageContent['conversation']
                ?? $messageContent['extendedTextMessage']['text']
                ?? $messageContent['imageMessage']['caption']
                ?? $messageContent['videoMessage']['caption']
                ?? ($docMsg['caption'] ?? null)
                ?? '';

            $mediaType = null;
            if (isset($messageContent['imageMessage']) || isset($messageContent['stickerMessage'])) {
                $mediaType = 'image';
            } elseif (isset($messageContent['audioMessage'])) {
                $mediaType = 'audio';
            } elseif (isset($messageContent['videoMessage'])) {
                $mediaType = 'video';
            } elseif (!empty($docMsg)) {
                $mediaType = 'document';
            }

            if (trim((string) $body) === '' && !$mediaType) {
                $skippedEmpty++;
                continue;
            }

            $resolvedJid = $lidMap[$rawJid] ?? $rawJid;
            $digits = preg_replace('/\D+/', '', explode('@', $resolvedJid)[0] ?? '');
            $isLid = str_contains($resolvedJid, '@lid');
            $user = (!$isLid && strlen($digits) >= 8) ? $this->findUserByDigits($digits) : null;

            $mappedStatus = $this->resolveStatusFromUpdates($rec, $fromMe);

            $existing = EvolutionMessage::where('message_id', $messageId)->first();
            if ($existing) {
                $dirty = false;

                if ($fromMe && $mappedStatus) {
                    $curRank = $statusRank[$existing->status] ?? 1;
                    $newRank = $statusRank[$mappedStatus] ?? 1;
                    if ($newRank > $curRank) {
                        $existing->status = $mappedStatus;
                        $dirty = true;
                    }
                }

                if (str_contains((string) $existing->remote_jid, '@lid') && !$isLid) {
                    $existing->remote_jid = $resolvedJid;
                    if ($user && !$existing->user_id) {
                        $existing->user_id = $user->id;
                    }
                    $dirty = true;
                }

                if ($mediaType && empty($existing->media_url) && !$dryRun) {
                    $url = $this->downloadAndStoreMedia($key, $messageContent, $mediaType, $messageId, (int) ($rec['messageTimestamp'] ?? time()));
                    if ($url) {
                        $existing->media_url = $url;
                        $mediaDownloaded++;
                        $dirty = true;
                    }
                }

                if ($dirty) {
                    if (!$dryRun) {
                        $existing->timestamps = false;
                        $existing->save();
                    }
                    $updatedExisting++;
                } else {
                    $skippedDuplicates++;
                }
                continue;
            }

            $contactPushName = trim((string) (($contactByJid[$rawJid]['pushName'] ?? '') ?: ($contactByJid[$resolvedJid]['pushName'] ?? '')));
            $recPushName = trim((string) ($rec['pushName'] ?? ''));

            if ($fromMe) {
                $pushName = $user?->name
                    ?: ($contactPushName !== '' ? $contactPushName : null)
                    ?: EvolutionContactMapping::where('remote_jid', $resolvedJid)->value('name')
                    ?: EvolutionMessage::where('remote_jid', $resolvedJid)->where('direction', 'inbound')->whereNotNull('push_name')->latest('id')->value('push_name')
                    ?: ($digits ?: $resolvedJid);
            } else {
                $pushName = $user?->name
                    ?: ($recPushName !== '' ? $recPushName : null)
                    ?: ($contactPushName !== '' ? $contactPushName : null)
                    ?: ($digits ?: $resolvedJid);
            }

            $mediaUrl = null;
            if ($mediaType && !$dryRun) {
                $mediaUrl = $this->downloadAndStoreMedia($key, $messageContent, $mediaType, $messageId, (int) ($rec['messageTimestamp'] ?? time()));
                if ($mediaUrl) {
                    $mediaDownloaded++;
                }
            }

            $ts = (int) ($rec['messageTimestamp'] ?? time());
            $msgTime = Carbon::createFromTimestamp($ts, $tz);

            $rawPayloadToSave = $rec;
            unset($rawPayloadToSave['base64'], $rawPayloadToSave['message']['base64']);
            $rawPayloadToSave['synced_from_evolution'] = true;

            if (!$dryRun) {
                $msg = new EvolutionMessage([
                    'user_id' => $user?->id,
                    'instance_name' => $instanceName,
                    'remote_jid' => $resolvedJid,
                    'push_name' => $pushName,
                    'direction' => $fromMe ? 'outbound' : 'inbound',
                    'status' => $fromMe ? ($mappedStatus ?: 'sent') : 'received',
                    'message_id' => $messageId,
                    'from' => $fromMe ? 'evolution' : ($digits ?: $resolvedJid),
                    'to' => $fromMe ? ($digits ?: $resolvedJid) : 'evolution',
                    'body' => $body,
                    'media_type' => $mediaType,
                    'media_url' => $mediaUrl,
                    'raw_payload' => $rawPayloadToSave,
                ]);
                $msg->timestamps = false;
                $msg->created_at = $msgTime;
                $msg->updated_at = $msgTime;
                $msg->save();
            }

            $imported++;
            if ($fromMe) {
                $importedOutbound++;
            } else {
                $importedInbound++;
            }

            if (count($importedSamples) < 15) {
                $importedSamples[] = [
                    'at' => $msgTime->format('d/m H:i'),
                    'direction' => $fromMe ? 'outbound' : 'inbound',
                    'contact' => $pushName,
                    'jid' => $resolvedJid,
                    'preview' => mb_substr(trim((string) $body) ?: "[{$mediaType}]", 0, 70),
                ];
            }
        }

        return [
            'success' => true,
            'dry_run' => $dryRun,
            'since' => $since->toDateTimeString(),
            'pages_fetched' => $pagesFetched,
            'scanned_private' => count($fetchedRecords),
            'imported' => $imported,
            'imported_inbound' => $importedInbound,
            'imported_outbound' => $importedOutbound,
            'updated_existing' => $updatedExisting,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_empty' => $skippedEmpty,
            'media_downloaded' => $mediaDownloaded,
            'lids_resolved' => $lidsResolved,
            'migrated_lid_rows' => $migratedLidRows,
            'samples' => $importedSamples,
        ];
    }

    protected function persistLidMapping(string $lid, string $phoneJid, ?string $name, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }
        $phone = preg_replace('/\D+/', '', explode('@', $phoneJid)[0] ?? '');
        EvolutionContactMapping::updateOrCreate(
            ['lid' => $lid],
            [
                'phone' => $phone,
                'remote_jid' => $phoneJid,
                'name' => $name ?: null,
            ]
        );
    }

    protected function resolveStatusFromUpdates(array $rec, bool $fromMe): ?string
    {
        if (!$fromMe) {
            return 'received';
        }

        $updates = is_array($rec['MessageUpdate'] ?? null) ? $rec['MessageUpdate'] : [];
        $rank = ['sent' => 2, 'delivered' => 3, 'read' => 4];
        $best = 'sent';

        foreach ($updates as $u) {
            $rawStatus = is_array($u) ? ($u['status'] ?? '') : '';
            $mapped = null;
            if (is_numeric($rawStatus)) {
                $mapped = match ((int) $rawStatus) {
                    2 => 'sent',
                    3 => 'delivered',
                    4, 5 => 'read',
                    default => null,
                };
            } else {
                $mapped = match (strtolower(trim((string) $rawStatus))) {
                    'server_ack', 'sent' => 'sent',
                    'delivery_ack', 'delivered' => 'delivered',
                    'read', 'played' => 'read',
                    default => null,
                };
            }
            if ($mapped && ($rank[$mapped] ?? 0) > ($rank[$best] ?? 0)) {
                $best = $mapped;
            }
        }

        return $best;
    }

    protected function findUserByDigits(string $digits): ?User
    {
        $digits = ltrim(preg_replace('/\D+/', '', $digits), '0');
        $without55 = EvolutionApiService::stripBrazilDdi($digits);
        $with55 = EvolutionApiService::normalizeBrazilPhone($without55);

        $candidates = [$digits, $without55, $with55];

        if (strlen($without55) === 10) {
            $with9 = substr($without55, 0, 2) . '9' . substr($without55, 2);
            $candidates[] = $with9;
            $candidates[] = '55' . $with9;
        } elseif (strlen($without55) === 11 && substr($without55, 2, 1) === '9') {
            $without9 = substr($without55, 0, 2) . substr($without55, 3);
            $candidates[] = $without9;
            $candidates[] = '55' . $without9;
        }

        $candidates = array_values(array_unique(array_filter($candidates)));
        if (empty($candidates)) {
            return null;
        }

        return User::whereIn('whatsapp', $candidates)
            ->orWhereIn('phone', $candidates)
            ->first();
    }

    protected function downloadAndStoreMedia(array $key, array $messageContent, string $mediaType, string $messageId, int $timestamp): ?string
    {
        try {
            $docMsg = $messageContent['documentMessage']
                ?? ($messageContent['documentWithCaptionMessage']['message']['documentMessage'] ?? null);

            $subNode = $messageContent['imageMessage']
                ?? $messageContent['stickerMessage']
                ?? $messageContent['audioMessage']
                ?? $messageContent['videoMessage']
                ?? $docMsg
                ?? [];

            $mimeType = (string) ($subNode['mimetype'] ?? '');
            $origFileName = (string) ($subNode['fileName'] ?? '');

            $fetched = $this->evolution->getMediaBase64($key, false);
            if (!$fetched || empty($fetched['base64'])) {
                return null;
            }

            $base64 = (string) $fetched['base64'];
            if ($mimeType === '' && !empty($fetched['mimetype'])) {
                $mimeType = (string) $fetched['mimetype'];
            }
            if ($origFileName === '' && !empty($fetched['fileName'])) {
                $origFileName = (string) $fetched['fileName'];
            }

            if (str_starts_with($base64, 'data:') && str_contains($base64, ';base64,')) {
                $base64 = substr($base64, strpos($base64, ';base64,') + 8);
            }

            $binary = base64_decode($base64, true);
            if ($binary === false || $binary === '') {
                return null;
            }

            $ext = $this->resolveExtension($mimeType, $origFileName, $mediaType);
            $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $messageId) ?: uniqid('msg_');
            $dateDir = Carbon::createFromTimestamp($timestamp, config('app.timezone', 'America/Sao_Paulo'))->format('Y-m');
            $relativePath = "evolution_media/inbound/{$dateDir}/{$safeId}.{$ext}";

            Storage::disk('public')->put($relativePath, $binary);
            $fullPath = Storage::disk('public')->path($relativePath);
            @chmod(dirname($fullPath), 0777);
            @chmod($fullPath, 0666);

            return rtrim((string) config('app.url', 'https://minhamania.net'), '/') . '/storage/' . $relativePath;
        } catch (\Throwable $e) {
            Log::warning('Evolution sync media download failed: ' . $e->getMessage(), [
                'message_id' => $messageId,
                'media_type' => $mediaType,
            ]);
            return null;
        }
    }

    protected function resolveExtension(string $mimeType, string $origFileName, string $mediaType): string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0] ?? ''));
        $fromMime = match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            'audio/ogg', 'audio/opus' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/aac', 'audio/m4a' => 'm4a',
            'video/mp4' => 'mp4',
            'video/webm' => 'webm',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'text/plain' => 'txt',
            default => null,
        };
        if ($fromMime) {
            return $fromMime;
        }

        $fromName = strtolower(pathinfo($origFileName, PATHINFO_EXTENSION));
        if ($fromName && preg_match('/^[a-z0-9]{2,5}$/', $fromName)) {
            return $fromName;
        }

        return match ($mediaType) {
            'image' => 'jpg',
            'audio' => 'ogg',
            'video' => 'mp4',
            'document' => 'pdf',
            default => 'bin',
        };
    }
}
