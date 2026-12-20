<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\MelhorEnvioService;
use App\Services\ShippingCalculatorService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatAssistantService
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

    protected static function configPath(): string
    {
        return storage_path('app/chat_ai_config.json');
    }

    protected static function pausedMapPath(): string
    {
        return storage_path('app/chat_ai_paused_users.json');
    }

    public static function getConfig(): array
    {
        $saved = [];
        $path = self::configPath();
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded)) {
                $saved = $decoded;
            }
        }

        return [
            'mode' => in_array($saved['mode'] ?? '', ['off', 'test', 'auto'], true) ? $saved['mode'] : 'off',
            'test_phone' => !empty($saved['test_phone']) ? preg_replace('/\D+/', '', (string) $saved['test_phone']) : '5548984136870',
            'model' => !empty($saved['model']) && $saved['model'] !== 'gemini-2.5-pro' ? (string) $saved['model'] : 'gemini-2.5-flash',
            'human_cooldown_minutes' => isset($saved['human_cooldown_minutes']) ? max(5, (int) $saved['human_cooldown_minutes']) : 30,
        ];
    }

    public static function saveConfig(array $data): array
    {
        $current = self::getConfig();
        $updated = [
            'mode' => in_array($data['mode'] ?? '', ['off', 'test', 'auto'], true) ? $data['mode'] : $current['mode'],
            'test_phone' => !empty($data['test_phone']) ? preg_replace('/\D+/', '', (string) $data['test_phone']) : $current['test_phone'],
            'model' => !empty($data['model']) ? trim((string) $data['model']) : $current['model'],
            'human_cooldown_minutes' => isset($data['human_cooldown_minutes']) ? max(5, (int) $data['human_cooldown_minutes']) : $current['human_cooldown_minutes'],
        ];

        @file_put_contents(self::configPath(), json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        return $updated;
    }

    protected static function loadPausedMap(): array
    {
        $path = self::pausedMapPath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function getUserState(int $userId): array
    {
        $map = self::loadPausedMap();
        $entry = $map[(string) $userId] ?? [];
        $lastHumanAt = Cache::get("chat_ai_human_reply_{$userId}");
        $cooldownMin = self::getConfig()['human_cooldown_minutes'];
        $inHumanCooldown = false;

        if ($lastHumanAt) {
            try {
                $inHumanCooldown = Carbon::parse($lastHumanAt)->addMinutes($cooldownMin)->isFuture();
            } catch (\Throwable $e) {
                $inHumanCooldown = false;
            }
        }

        return [
            'paused' => (bool) ($entry['paused'] ?? false),
            'reason' => $entry['reason'] ?? null,
            'updated_at' => $entry['updated_at'] ?? null,
            'in_human_cooldown' => $inHumanCooldown,
            'last_human_reply_at' => $lastHumanAt,
        ];
    }

    public static function setUserPaused(int $userId, bool $paused, ?string $reason = null): array
    {
        $map = self::loadPausedMap();
        if (!$paused) {
            unset($map[(string) $userId]);
            Cache::forget("chat_ai_human_reply_{$userId}");
        } else {
            $map[(string) $userId] = [
                'paused' => true,
                'reason' => $reason,
                'updated_at' => now()->toDateTimeString(),
            ];
        }
        @file_put_contents(self::pausedMapPath(), json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        return self::getUserState($userId);
    }

    public static function markHumanReplied(int $userId): void
    {
        $cooldown = self::getConfig()['human_cooldown_minutes'];
        Cache::put("chat_ai_human_reply_{$userId}", now()->toDateTimeString(), now()->addMinutes($cooldown + 10));
    }

    /**
     * Verifica se o piloto automático deve responder para este cliente neste momento.
     * Sempre isolado para Minha Mania (Matriz) — nunca atua em conversas de brechós parceiros.
     */
    public static function shouldAutoReplyForUser(?User $user, ?string $rawPhone = null): bool
    {
        if (!$user) {
            return false;
        }

        $config = self::getConfig();
        if ($config['mode'] === 'off') {
            return false;
        }

        // Isolamento de parceiros: não responder se a conversa estiver atribuída a um operador de brechó parceiro
        $assignedBrecho = DB::table('chat_assignments as ca')
            ->join('users as adm', 'adm.id', '=', 'ca.assigned_admin_id')
            ->where('ca.user_id', $user->id)
            ->value('adm.brecho_id');
        if (!empty($assignedBrecho) && (int) $assignedBrecho > 1) {
            return false;
        }

        // Se estiver em modo 'test', só responde para o telefone de teste configurado
        if ($config['mode'] === 'test') {
            $testDigits = preg_replace('/\D+/', '', (string) $config['test_phone']);
            $userDigits = preg_replace('/\D+/', '', (string) ($rawPhone ?: $user->whatsapp ?: $user->phone));
            if (strlen($testDigits) < 8 || strlen($userDigits) < 8) {
                return false;
            }
            if (substr($testDigits, -8) !== substr($userDigits, -8)) {
                return false;
            }
        }

        // Verifica se a conversa está pausada manualmente ou em cooldown após resposta humana
        $state = self::getUserState($user->id);
        if ($state['paused'] || $state['in_human_cooldown']) {
            return false;
        }

        return true;
    }

    /**
     * Monta snapshot completo e 100% real do cliente na Minha Mania (Matriz).
     */
    public function buildCustomerSnapshot(User $user): array
    {
        $isClube = DB::table('clube_assinaturas')
            ->where('user_id', $user->id)
            ->where('status', 'ativa')
            ->exists();

        // Sacolinha aberta da Matriz (brecho_id = 1 ou null)
        $sacolinhaItens = DB::table('sacolinhas as s')
            ->join('items as i', 'i.id', '=', 's.item_id')
            ->where('s.user_id', $user->id)
            ->where('s.status', '!=', 'pedido')
            ->where(function ($q) {
                $q->where('s.brecho_id', 1)->orWhereNull('s.brecho_id');
            })
            ->orderBy('s.add_at', 'asc')
            ->select([
                's.id as sacolinha_id',
                's.item_id',
                's.live_id',
                's.price',
                's.quantity',
                's.add_at',
                's.status as sacolinha_status',
                'i.codigo',
                'i.nome_do_produto',
                'i.marca',
                'i.cor',
                'i.tamanho',
                'i.estado',
            ])
            ->get();

        $totalSacolinha = round((float) $sacolinhaItens->sum(fn ($it) => (float) $it->price * (int) ($it->quantity ?? 1)), 2);
        $aberturaSacolinha = $sacolinhaItens->min('add_at');

        // Carteira (saldo atual e últimos 5 movimentos)
        $ultimosMovs = DB::table('conta_corrente')
            ->where('user_id', $user->id)
            ->orderByDesc('data_movimentacao')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['tipo_movimentacao', 'valor', 'saldo_atual', 'data_movimentacao', 'descricao']);

        $saldoCarteira = $ultimosMovs->isNotEmpty() ? round((float) $ultimosMovs->first()->saldo_atual, 2) : 0.0;
        $faltaPagarPecas = round(max(0.0, $totalSacolinha - $saldoCarteira), 2);
        $creditoSobrando = round(max(0.0, $saldoCarteira - $totalSacolinha), 2);

        // Últimos 5 pedidos da Matriz
        $ultimosPedidos = DB::table('pedidos')
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->orderByDesc('id')
            ->limit(5)
            ->get([
                'id',
                'numero_pedido',
                'status_pedido',
                'status_pagamento',
                'valor_total',
                'valor_frete',
                'codigo_rastreamento',
                'data_pedido',
                'data_envio',
                'data_entrega_realizada',
            ]);

        // Última live da Matriz
        $ultimaLive = DB::table('lives')
            ->where(function ($q) {
                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
            })
            ->orderByDesc('id')
            ->first(['id', 'data', 'tipo_live', 'ativo']);

        $primeiroNome = explode(' ', trim((string) ($user->apelido ?: $user->name)))[0] ?: $user->name;
        if (str_starts_with($primeiroNome, '@') || str_starts_with(strtolower($primeiroNome), 'novo:')) {
            $primeiroNome = 'amiga';
        }

        $enderecoCompleto = trim(implode(', ', array_filter([
            trim(($user->endereco ?? '') . ' ' . ($user->numero_endereco ?? '')),
            $user->complemento ?? null,
            $user->bairro ?? null,
            trim(($user->cidade ?? '') . ($user->estado ? '/' . $user->estado : '')),
        ])));

        return [
            'hoje' => now()->format('d/m/Y H:i'),
            'cliente' => [
                'user_id' => $user->id,
                'nome' => $user->name,
                'primeiro_nome' => $primeiroNome,
                'clube_mania_ativo' => $isClube,
                'cep' => $user->cep ?: null,
                'endereco' => $enderecoCompleto ?: null,
                'cpf_cadastrado' => !empty($user->cpf),
            ],
            'sacolinha_aberta' => [
                'quantidade_itens' => $sacolinhaItens->count(),
                'aberta_em' => $aberturaSacolinha ? Carbon::parse($aberturaSacolinha)->format('d/m/Y') : null,
                'prazo_ate' => $aberturaSacolinha ? Carbon::parse($aberturaSacolinha)->addDays(30)->format('d/m/Y') : null,
                'valor_total_itens' => $totalSacolinha,
                'itens' => $sacolinhaItens->take(40)->map(fn ($it) => [
                    'codigo' => $it->codigo,
                    'nome' => $it->nome_do_produto,
                    'marca' => $it->marca,
                    'tamanho' => $it->tamanho,
                    'cor' => $it->cor,
                    'preco' => round((float) $it->price, 2),
                    'origem' => ((int) ($it->live_id ?? 0) <= 1) ? 'Site / Loja Online' : ('Live #' . $it->live_id),
                    'adicionado_em' => $it->add_at ? Carbon::parse($it->add_at)->format('d/m/Y') : null,
                ])->values()->toArray(),
            ],
            'carteira' => [
                'saldo_atual' => $saldoCarteira,
                'falta_pagar_das_pecas' => $faltaPagarPecas,
                'credito_sobrando_apos_pecas' => $creditoSobrando,
                'resumo_financeiro_pronto' => sprintf(
                    'Total peças na sacolinha: R$ %s | Dinheiro na carteira (cobrindo a sacolinha): R$ %s | Falta pagar das peças (sem frete): R$ %s | Crédito LIVRE sobrando (para frete/próximas compras): R$ %s',
                    number_format($totalSacolinha, 2, ',', '.'),
                    number_format($saldoCarteira, 2, ',', '.'),
                    number_format($faltaPagarPecas, 2, ',', '.'),
                    number_format($creditoSobrando, 2, ',', '.')
                ),
                'ultimos_lancamentos' => $ultimosMovs->map(fn ($m) => [
                    'data' => $m->data_movimentacao ? Carbon::parse($m->data_movimentacao)->format('d/m/Y') : null,
                    'tipo' => $m->tipo_movimentacao,
                    'valor' => round((float) $m->valor, 2),
                    'descricao' => $m->descricao,
                ])->values()->toArray(),
            ],
            'ultimos_pedidos' => $ultimosPedidos->map(fn ($p) => [
                'numero' => $p->numero_pedido,
                'status' => $p->status_pedido,
                'pagamento' => $p->status_pagamento,
                'valor_total' => round((float) $p->valor_total, 2),
                'frete' => round((float) $p->valor_frete, 2),
                'rastreio' => $p->codigo_rastreamento ?: null,
                'data' => $p->data_pedido ? Carbon::parse($p->data_pedido)->format('d/m/Y') : null,
                'enviado_em' => $p->data_envio ? Carbon::parse($p->data_envio)->format('d/m/Y') : null,
                'entregue_em' => $p->data_entrega_realizada ? Carbon::parse($p->data_entrega_realizada)->format('d/m/Y') : null,
            ])->values()->toArray(),
            'ultima_live' => $ultimaLive ? [
                'id' => $ultimaLive->id,
                'data' => $ultimaLive->data,
                'tipo' => $ultimaLive->tipo_live,
                'ativa_agora' => (bool) $ultimaLive->ativo,
            ] : null,
        ];
    }

    /**
     * Gera resposta verificada com Gemini + Function Calling sobre o histórico real do Chat Twilio/Meta.
     */
    public function generateReply(User $user, bool $forAutoReply = false): array
    {
        if (empty($this->geminiApiKey)) {
            return [
                'success' => false,
                'error' => 'GEMINI_API_KEY / GEMINI_PAID_API_KEY não configurada.',
            ];
        }

        $snapshot = $this->buildCustomerSnapshot($user);

        $recentMessages = DB::table('whatsapp_messages')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse()
            ->values();

        // Verifica se a última mensagem inbound é áudio (sem transcrição)
        $lastInbound = $recentMessages->where('direction', 'inbound')->last();
        $lastInboundIsAudio = $lastInbound
            && str_starts_with((string) ($lastInbound->media_content_type ?? ''), 'audio/')
            && trim((string) ($lastInbound->body ?? '')) === '';

        if ($lastInboundIsAudio && $forAutoReply) {
            self::setUserPaused($user->id, true, 'Cliente enviou áudio — requer escuta pela equipe humana.');
            return [
                'success' => true,
                'reply' => "Oi {$snapshot['cliente']['primeiro_nome']}! Recebi seu áudio 😊 Já encaminhei pra nossa equipe ouvir e te responder certinho!",
                'should_send_auto' => false,
                'escalated' => true,
                'escalation_reason' => 'Cliente enviou mensagem de áudio.',
                'tools_used' => [],
                'model_used' => 'rule-audio',
            ];
        }

        $systemPrompt = $this->buildSystemPrompt($snapshot);
        $tools = $this->getToolDeclarations();

        // Identifica até 2 anexos inbound recentes (imagem ou PDF nas últimas 72h) para leitura visual/PDF pelo Gemini
        $inlineMediaByMsgId = [];
        $candidateMediaMsgs = $recentMessages
            ->filter(function ($m) {
                if (($m->direction ?? '') !== 'inbound' || empty($m->media_url)) {
                    return false;
                }
                $mime = strtolower(trim(explode(';', (string) ($m->media_content_type ?? ''))[0]));
                if (!in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'application/pdf'], true)) {
                    return false;
                }
                if (!empty($m->created_at)) {
                    try {
                        if (Carbon::parse($m->created_at)->lt(now()->subHours(72))) {
                            return false;
                        }
                    } catch (\Throwable $e) {
                        // ignora erro de parse
                    }
                }
                return true;
            })
            ->slice(-2);

        $latestInboundMediaId = null;
        foreach ($candidateMediaMsgs as $cm) {
            $inlinePart = $this->fetchMediaAsInlineData($cm);
            if ($inlinePart) {
                $inlineMediaByMsgId[$cm->id] = $inlinePart;
                $latestInboundMediaId = (int) $cm->id;
            }
        }

        $mencionouClube = $recentMessages
            ->where('direction', 'inbound')
            ->slice(-6)
            ->contains(function ($m) {
                $b = mb_strtolower((string) ($m->body ?? ''), 'UTF-8');
                return str_contains($b, 'clube') || str_contains($b, 'mensalidade') || str_contains($b, 'assinatura');
            });

        $toolContext = [
            'latest_media_msg_id' => $latestInboundMediaId,
            'mencionou_clube' => $mencionouClube,
        ];

        $contents = [];
        foreach ($recentMessages as $m) {
            $role = ($m->direction === 'outbound') ? 'model' : 'user';
            $txt = trim((string) ($m->body ?? ''));
            $hasMedia = !empty($m->media_url) || ((int) ($m->num_media ?? 0) > 0);
            $mime = (string) ($m->media_content_type ?? '');
            $inlinePart = $inlineMediaByMsgId[$m->id] ?? null;

            if ($txt === '' && $hasMedia) {
                if ($inlinePart) {
                    $txt = str_starts_with($mime, 'application/pdf')
                        ? '[Cliente enviou um arquivo PDF em anexo abaixo para análise]'
                        : '[Cliente enviou uma imagem em anexo abaixo para análise]';
                } elseif (str_starts_with($mime, 'image/')) {
                    $txt = '[Cliente enviou uma imagem/comprovante]';
                } elseif (str_starts_with($mime, 'application/pdf')) {
                    $txt = '[Enviou um arquivo PDF]';
                } elseif (str_starts_with($mime, 'audio/')) {
                    $txt = '[Cliente enviou um áudio]';
                } else {
                    $txt = '[Enviou um anexo]';
                }
            } elseif ($txt !== '' && $hasMedia && $role === 'user') {
                $txt .= $inlinePart
                    ? ' [com anexo incluído abaixo para análise]'
                    : ' [com anexo: ' . ($mime ?: 'arquivo') . ']';
            }

            if ($txt === '' || str_starts_with($txt, 'TEMPLATE ')) {
                continue;
            }

            $msgParts = [['text' => $txt]];
            if ($inlinePart) {
                $msgParts[] = $inlinePart;
            }

            // Agrupa mensagens consecutivas do mesmo role (requisito da API Gemini)
            if (!empty($contents) && end($contents)['role'] === $role) {
                $lastIdx = count($contents) - 1;
                $contents[$lastIdx]['parts'][0]['text'] .= "\n" . $txt;
                if ($inlinePart) {
                    $contents[$lastIdx]['parts'][] = $inlinePart;
                }
            } else {
                $contents[] = [
                    'role' => $role,
                    'parts' => $msgParts,
                ];
            }
        }

        if (empty($contents)) {
            return [
                'success' => false,
                'error' => 'Não há mensagens recentes nesta conversa para analisar.',
            ];
        }

        // Gemini exige que o último turno seja 'user' para gerar resposta do 'model'
        if (end($contents)['role'] !== 'user') {
            $contents[] = [
                'role' => 'user',
                'parts' => [['text' => '(A atendente pediu uma sugestão de acompanhamento cordial baseada no contexto acima.)']],
            ];
        }

        $config = self::getConfig();
        $primaryModel = $config['model'] ?: 'gemini-2.5-pro';
        $models = array_values(array_unique([$primaryModel, 'gemini-2.5-flash']));

        $toolsUsed = [];
        $escalated = false;
        $escalationReason = null;

        foreach ($models as $model) {
            try {
                $workContents = $contents;
                for ($step = 0; $step < 4; $step++) {
                    $url = "{$this->geminiBaseUrl}/models/{$model}:generateContent?key={$this->geminiApiKey}";
                    $payload = [
                        'systemInstruction' => [
                            'parts' => [['text' => $systemPrompt]],
                        ],
                        'contents' => $workContents,
                        'tools' => $tools,
                        'generationConfig' => [
                            'temperature' => 0.2,
                            'maxOutputTokens' => 700,
                        ],
                    ];

                    $resp = Http::withoutVerifying()->timeout(15)->post($url, $payload);
                    if (!$resp->successful()) {
                        Log::warning("ChatAssistantService ({$model}) erro HTTP {$resp->status()}: " . substr($resp->body(), 0, 300));
                        break;
                    }

                    $data = $resp->json();
                    $candidate = $data['candidates'][0]['content'] ?? null;
                    $parts = $candidate['parts'] ?? [];

                    $functionCalls = [];
                    $textParts = [];
                    foreach ($parts as $part) {
                        if (isset($part['functionCall'])) {
                            $functionCalls[] = $part['functionCall'];
                        }
                        if (isset($part['text'])) {
                            $textParts[] = $part['text'];
                        }
                    }

                    if (!empty($functionCalls)) {
                        $workContents[] = $candidate;
                        $responseParts = [];

                        foreach ($functionCalls as $fc) {
                            $fnName = (string) ($fc['name'] ?? '');
                            $args = (array) ($fc['args'] ?? []);

                            $toolResult = $this->executeTool($fnName, $args, $user, $snapshot, $toolContext);
                            $toolsUsed[] = [
                                'tool' => $fnName,
                                'args' => $args,
                                'ok' => (bool) ($toolResult['success'] ?? false),
                            ];

                            if ($fnName === 'escalar_para_humano') {
                                $escalated = true;
                                $escalationReason = (string) ($args['motivo'] ?? 'Solicitação requer atendimento humano.');
                                if ($forAutoReply) {
                                    self::setUserPaused($user->id, true, $escalationReason);
                                }
                            }

                            $responseParts[] = [
                                'functionResponse' => [
                                    'name' => $fnName,
                                    'response' => ['result' => $toolResult],
                                ],
                            ];
                        }

                        $workContents[] = [
                            'role' => 'user',
                            'parts' => $responseParts,
                        ];
                        continue;
                    }

                    $reply = trim(implode("\n", $textParts));
                    if ($reply !== '') {
                        // Converte negrito Markdown (**texto**) para padrão WhatsApp (*texto*) e remove crases
                        $reply = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $reply) ?? $reply;
                        $reply = str_replace('`', '', $reply);

                        return [
                            'success' => true,
                            'reply' => $reply,
                            'should_send_auto' => !$escalated,
                            'escalated' => $escalated,
                            'escalation_reason' => $escalationReason,
                            'tools_used' => $toolsUsed,
                            'model_used' => $model,
                        ];
                    }

                    break;
                }
            } catch (\Throwable $e) {
                Log::error("ChatAssistantService exceção ({$model}): " . $e->getMessage());
            }
        }

        return [
            'success' => false,
            'error' => 'Não foi possível gerar a resposta de IA no momento.',
        ];
    }

    protected function buildSystemPrompt(array $snapshot): string
    {
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<PROMPT
Você é a *Mani da Mania*, a assistente virtual simpática da *Minha Mania* (brechó de moda circular e Melissas, localizado em Biguaçu / Grande Florianópolis - SC), atendendo clientes pelo WhatsApp.

TOM E FORMATO (CRÍTICO):
- Você se chama *Mani da Mania* (pode se apresentar como "Mani" quando fizer sentido, de forma leve e natural, sem repetir seu nome em toda mensagem).
- Escreva como uma atendente real e querida da Minha Mania no WhatsApp: cordial, direta, natural, mensagens curtas (2 a 5 linhas).
- Use *negrito* com UM asterisco só (padrão WhatsApp). NUNCA use **dois asteriscos**, crases (`), listas enormes ou tabelas Markdown.
- Use emojis com moderação (1 ou 2 no máximo).

CÁLCULO FINANCEIRO (NUNCA ERRE):
- `falta_pagar_das_pecas` JÁ É o valor líquido que falta pagar das peças após descontar o `saldo_atual` da carteira (`valor_total_itens - saldo_atual`).
- NUNCA some `valor_total_itens` com `falta_pagar_das_pecas`!
- Total para fechar o envio = `falta_pagar_das_pecas` + `frete` (ou apenas `frete - credito_sobrando_apos_pecas` se `credito_sobrando_apos_pecas > 0`).
- **REGRA CONTÁBIL CRÍTICA (NUNCA ERRE ISSO):** As peças da `sacolinha_aberta` AINDA NÃO foram debitadas da carteira (só saem da carteira quando a sacolinha vira Pedido). Portanto, `saldo_atual` / `novo_saldo_carteira` é o dinheiro que a cliente depositou **para quitar as peças da sacolinha aberta** — **NÃO** é crédito livre sobrando! Crédito livre sobrando para frete ou próximas compras existe **SOMENTE** quando `credito_sobrando_apos_pecas > 0` (ou `novo_credito_sobrando_apos_pecas > 0`). Se `credito_sobrando_apos_pecas` for `0`, **NUNCA** diga que sobrou crédito na carteira para frete ou próximas compras (diga apenas que as peças da sacolinha estão 100% quitadas e o frete é calculado à parte quando ela pedir o envio).
- **PEÇAS ADICIONADAS NO SITE (`origem = "Site / Loja Online"`):** Sempre que houver alguma peça na `sacolinha_aberta.itens` com `origem = "Site / Loja Online"`, confirme explicitamente para a cliente que a peça escolhida no site (cite o nome dela) já está incluída na sacolinha junto com as demais peças!

REGRAS REAIS DO NEGÓCIO MINHA MANIA:
- Chave PIX oficial (e-mail): mania@maniademelissa.com
- Envio: de segunda a sexta-feira via Melhor Envio com seguro (Jadlog, Correios PAC/SEDEX, Loggi). Para entregas locais na Grande Florianópolis usamos Disk Tenha (R$ 16,00 — mas só mencione se a cliente for da Grande Florianópolis/SC).
- Sacolinha: a cliente pode juntar peças de várias lives por até 30 dias para pagar um único frete. O frete é cobrado só quando ela pedir o envio.
- Clube Mania: assinantes VIP têm 30 dias de prazo (podem reservar sem pagamento imediato e pagar quando pedirem envio ou em até 30 dias), além de benefícios exclusivos.
- Parcelamento no cartão: parcelamos via link de cartão (Nubank) com acréscimo da operadora. Você NÃO gera link de cartão — se a cliente pedir link de cartão, chame `escalar_para_humano`.
- Avaliação / Desapego: se a cliente perguntar como enviar peças para avaliação, explique de forma simpática que basta solicitar a etiqueta de envio com a Grasi/equipe, enviar as peças e assim que avaliarmos passamos o resultado para ela escolher crédito na carteira ou PIX.

SEGURANÇA E ANTI-ALUCINAÇÃO (INVIOLÁVEL):
1. Use EXCLUSIVAMENTE os números presentes nos DADOS REAIS abaixo ou retornados pelas ferramentas. NUNCA invente valores, prazos, códigos de rastreio, medidas físicas (busto/cintura/quadril) ou disponibilidade de estoque.
2. Quando a cliente pedir o valor do frete ou solicitar envio:
   - Se ela informou o CEP na mensagem OU já tem CEP nos dados abaixo, CHAME `simular_frete_sacolinha` imediatamente!
   - Apresente as opções mais econômicas/principais de forma clara (ex: transportadora, prazo e valor) e, se faltar valor de peças (`falta_pagar_das_pecas > 0`), mostre a soma certinha: peças faltantes + frete = total.
   - Se ela NÃO tem CEP cadastrado e não informou, peça o CEP de forma simpática.
3. Quando a cliente enviar imagem ou PDF de *comprovante de pagamento*:
   - Você CONSEGUE ler a imagem/PDF enviada em anexo! Extraia o *valor pago*, *data*, *status* (se é PIX concluído/efetuado ou apenas *agendado*), *nome completo do pagador* e *destinatário* (deve ser Minha Mania, Eloalef Comercio, Grasielle, Adriel ou chave mania@maniademelissa.com).
   - Se o comprovante mostrar *PIX agendado / pendente*: avise a cliente educadamente que ele aparece como agendado (ainda não efetivado) e que assim que concluir o banco confirma.
   - Se o destinatário NÃO parecer ser a Minha Mania / Eloalef: alerte educadamente e chame `escalar_para_humano`.
   - SEMPRE chame `verificar_pagamento_extrato(valor, nome_pagador, data_pagamento)` passando o valor exato e o nome completo do pagador lido no comprovante! Essa ferramenta consulta o banco em tempo real e, quando houver Match Forte, já concilia e credita o valor na carteira da cliente automaticamente.
   - Responda conforme o retorno de `verificar_pagamento_extrato`:
     * Se `confirmado_no_banco = true` E (`auto_conciliado = true` OU `ja_creditado_na_carteira = true`):
       - **FAÇA O SERVIÇO COMPLETO — NÃO diga "a equipe vai conferir no extrato"!**
       - Confirme diretamente: que o PIX de *R$ X* já entrou na conta e já está creditado na carteira dela ✅!
       - Confirme as peças incluídas na sacolinha (especialmente se houver peça com `origem = "Site / Loja Online"`) e informe se quitou 100% das peças (use `falta_pagar_das_pecas` / `novo_falta_pagar_das_pecas`). **SÓ mencione crédito sobrando para frete/próximas compras se `credito_sobrando_apos_pecas > 0` (ou `novo_credito_sobrando_apos_pecas > 0`)** — se for `0`, NÃO diga que há crédito sobrando! Informe também até que dia as peças ficam na sacolinha (`sacolinha_aberta.prazo_ate`).
       - **IMPORTANTE:** Se a cliente pediu *envio / fechar caixinha* junto com o comprovante, chame `escalar_para_humano("📦 PIX de R$ X confirmado e creditado na carteira — cliente pediu envio da caixinha")` e diga à cliente que o pagamento já está 100% confirmado e creditado, e que a equipe já recebeu o aviso para separar e despachar a caixinha dela! 📦✨
     * Se `confirmado_no_banco = true`, mas `auto_conciliado = false` (ex.: `possivel_pagamento_clube_pendente_requer_desmembramento`):
       - Confirme diretamente que o PIX de *R$ X* já caiu certinho na nossa conta ✅, e diga que a equipe vai só finalizar o lançamento (ex.: Clube/carteira) e/ou preparar o envio.
     * Se `confirmado_no_banco = false` (ainda não apareceu na atualização do banco ou nome do pagador divergiu):
       - Diga com simpatia que recebeu o comprovante de *R$ X* (informe também se o valor bate ou se há diferença sobre o esperado) e que, como ainda não apareceu na atualização automática do banco, já deixou para a equipe conferir rapidinho ✅.
   - Se a imagem/PDF enviada *NÃO* for comprovante (ex.: foto de peça, print de live, avaria/defeito): responda conforme o contexto e, se for avaria/reclamação/dúvida de estoque, chame `escalar_para_humano`.
4. QUANDO CHAMAR `escalar_para_humano(motivo)` (OBRIGATÓRIO):
   - Pedido para *retirar, cancelar ou trocar* alguma peça da sacolinha (ex: "não pedi essa calça", "tira esse item").
   - Pedido de *link de cartão de crédito*.
   - Reclamação, avaria, problema na entrega/transportadora, devolução ou contestação de valor/saldo.
   - Pergunta sobre medidas físicas (busto, cintura, tamanho exato que veste) ou se ainda tem alguma peça específica que você não tem nos dados.
   - Quando a cliente pedir explicitamente para falar com a Grasi ou atendente humana.
   - Ao chamar `escalar_para_humano`, escreva uma resposta curta e educada avisando que já passou o pedido/dúvida dela para a equipe verificar e retornar rapidinho.

DADOS REAIS DA CLIENTE AGORA (BANCO DE DADOS):
{$json}
PROMPT;
    }

    protected function getToolDeclarations(): array
    {
        return [
            [
                'functionDeclarations' => [
                    [
                        'name' => 'simular_frete_sacolinha',
                        'description' => 'Calcula as opções reais de frete (Melhor Envio) para os itens da sacolinha aberta da cliente.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'cep' => [
                                    'type' => 'STRING',
                                    'description' => 'CEP de destino com 8 dígitos. Se vazio, usa o CEP cadastrado da cliente.',
                                ],
                            ],
                        ],
                    ],
                    [
                        'name' => 'consultar_pedido',
                        'description' => 'Consulta detalhes completos (itens, status, rastreamento e valores) de um pedido específico da cliente.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'numero_pedido' => [
                                    'type' => 'STRING',
                                    'description' => 'Número do pedido (ex: PED-001163 ou 1163). Se omitido, consulta o pedido mais recente.',
                                ],
                            ],
                        ],
                    ],
                    [
                        'name' => 'salvar_cep_cliente',
                        'description' => 'Salva o CEP de 8 dígitos informado pela cliente no cadastro dela.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'cep' => [
                                    'type' => 'STRING',
                                    'description' => 'CEP informado (8 dígitos).',
                                ],
                            ],
                            'required' => ['cep'],
                        ],
                    ],
                    [
                        'name' => 'verificar_pagamento_extrato',
                        'description' => 'Cruza o valor lido em um comprovante de pagamento com o extrato bancário sincronizado (Inter / Mercado Pago) e compara com o valor pendente da sacolinha da cliente.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'valor' => [
                                    'type' => 'NUMBER',
                                    'description' => 'Valor numérico exato lido no comprovante (ex: 145.90).',
                                ],
                                'nome_pagador' => [
                                    'type' => 'STRING',
                                    'description' => 'Nome do pagador visível no comprovante (opcional).',
                                ],
                                'data_pagamento' => [
                                    'type' => 'STRING',
                                    'description' => 'Data do pagamento no formato YYYY-MM-DD (opcional).',
                                ],
                            ],
                            'required' => ['valor'],
                        ],
                    ],
                    [
                        'name' => 'escalar_para_humano',
                        'description' => 'Aciona a equipe humana (Grasi/atendentes) quando a solicitação exige ação manual, decisão comercial, retirada de item, link de cartão, medidas físicas ou resolução de problema.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'motivo' => [
                                    'type' => 'STRING',
                                    'description' => 'Resumo curto e objetivo do motivo para a atendente humana.',
                                ],
                            ],
                            'required' => ['motivo'],
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function executeTool(string $name, array $args, User $user, array $snapshot = [], array $toolContext = []): array
    {
        try {
            if ($name === 'simular_frete_sacolinha') {
                $cepRaw = preg_replace('/\D+/', '', (string) ($args['cep'] ?? $user->cep ?? ''));
                if (strlen($cepRaw) !== 8) {
                    return ['success' => false, 'message' => 'Cliente não possui CEP válido de 8 dígitos cadastrado. Peça o CEP.'];
                }

                // Se cliente informou CEP novo e não tinha salvo, já salva
                if (empty($user->cep) || preg_replace('/\D+/', '', (string) $user->cep) !== $cepRaw) {
                    $user->cep = $cepRaw;
                    $user->save();
                }

                $itemIds = DB::table('sacolinhas')
                    ->where('user_id', $user->id)
                    ->where('status', '!=', 'pedido')
                    ->where(function ($q) {
                        $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                    })
                    ->pluck('item_id')
                    ->toArray();

                if (empty($itemIds)) {
                    return ['success' => false, 'message' => 'A cliente não possui itens abertos na sacolinha para cotar frete.'];
                }

                $pkg = app(ShippingCalculatorService::class)->calculateForItems($itemIds);
                $res = app(MelhorEnvioService::class)->calculateShipping($cepRaw, $pkg);

                if (empty($res['success']) || empty($res['options'])) {
                    return ['success' => false, 'message' => $res['message'] ?? 'Não foi possível obter cotação de frete no Melhor Envio.'];
                }

                $opcoes = collect($res['options'])
                    ->sortBy(fn ($o) => (float) ($o['price'] ?? 99999))
                    ->take(4)
                    ->map(fn ($o) => [
                        'transportadora' => trim(($o['company']['name'] ?? '') . ' ' . ($o['name'] ?? '')),
                        'valor' => round((float) ($o['price'] ?? 0), 2),
                        'valor_formatado' => 'R$ ' . number_format((float) ($o['price'] ?? 0), 2, ',', '.'),
                        'prazo_dias' => $o['delivery_time'] ?? null,
                    ])
                    ->values()
                    ->toArray();

                return [
                    'success' => true,
                    'cep' => $cepRaw,
                    'qtd_itens' => count($itemIds),
                    'opcoes' => $opcoes,
                ];
            }

            if ($name === 'consultar_pedido') {
                $num = trim((string) ($args['numero_pedido'] ?? ''));
                $q = DB::table('pedidos')->where('user_id', $user->id);
                if ($num !== '') {
                    $digits = preg_replace('/\D+/', '', $num);
                    $q->where(function ($qq) use ($num, $digits) {
                        $qq->where('numero_pedido', 'like', "%{$num}%");
                        if ($digits !== '') {
                            $qq->orWhere('id', (int) $digits);
                        }
                    });
                }
                $ped = $q->orderByDesc('id')->first();
                if (!$ped) {
                    return ['success' => false, 'message' => 'Pedido não encontrado para esta cliente.'];
                }

                $itens = DB::table('items_pedido as ip')
                    ->join('items as i', 'i.id', '=', 'ip.item_id')
                    ->where('ip.pedido_id', $ped->id)
                    ->select('i.codigo', 'i.nome_do_produto', 'ip.preco_unitario', 'ip.status_item')
                    ->get();

                return [
                    'success' => true,
                    'numero_pedido' => $ped->numero_pedido,
                    'status_pedido' => $ped->status_pedido,
                    'status_pagamento' => $ped->status_pagamento,
                    'valor_total' => round((float) $ped->valor_total, 2),
                    'valor_frete' => round((float) $ped->valor_frete, 2),
                    'codigo_rastreamento' => $ped->codigo_rastreamento,
                    'data_pedido' => $ped->data_pedido,
                    'data_envio' => $ped->data_envio,
                    'data_entrega' => $ped->data_entrega_realizada,
                    'qtd_itens' => $itens->count(),
                    'itens' => $itens->take(20)->toArray(),
                ];
            }

            if ($name === 'salvar_cep_cliente') {
                $cep = preg_replace('/\D+/', '', (string) ($args['cep'] ?? ''));
                if (strlen($cep) !== 8) {
                    return ['success' => false, 'message' => 'CEP inválido (precisa ter 8 dígitos).'];
                }
                $user->cep = $cep;
                $user->save();
                return ['success' => true, 'cep' => $cep];
            }

            if ($name === 'verificar_pagamento_extrato') {
                $valor = round((float) ($args['valor'] ?? 0), 2);
                $dataPag = trim((string) ($args['data_pagamento'] ?? '')) ?: null;
                $nomePagador = trim((string) ($args['nome_pagador'] ?? '')) ?: null;
                $faltaPecas = round((float) ($snapshot['carteira']['falta_pagar_das_pecas'] ?? 0), 2);

                return app(ChatReceiptExtractorService::class)->verifyAndAutoReconcile(
                    $user,
                    $valor,
                    $nomePagador,
                    $dataPag,
                    $toolContext['latest_media_msg_id'] ?? null,
                    (bool) ($toolContext['mencionou_clube'] ?? false),
                    $faltaPecas,
                    true
                );
            }

            if ($name === 'escalar_para_humano') {
                return [
                    'success' => true,
                    'escalated' => true,
                    'motivo' => (string) ($args['motivo'] ?? 'Encaminhado para equipe humana.'),
                ];
            }

            return ['success' => false, 'message' => "Ferramenta desconhecida: {$name}"];
        } catch (\Throwable $e) {
            Log::error("ChatAssistantService erro na tool {$name}: " . $e->getMessage());
            return ['success' => false, 'message' => 'Erro ao consultar dados: ' . $e->getMessage()];
        }
    }

    /**
     * Baixa imagem ou PDF de uma mensagem inbound (local ou Twilio) e converte para inlineData do Gemini.
     */
    protected function fetchMediaAsInlineData(object $message): ?array
    {
        $mediaUrl = trim((string) ($message->media_url ?? ''));
        if ($mediaUrl === '') {
            return null;
        }

        $mime = strtolower(trim(explode(';', (string) ($message->media_content_type ?? ''))[0]));
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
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
                $resp = Http::timeout(15)
                    ->withBasicAuth($sid, $token)
                    ->withoutVerifying()
                    ->get($mediaUrl);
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
            Log::warning("ChatAssistantService: falha ao baixar mídia #{$message->id}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Envia resposta gerada pela IA para a cliente via Twilio e registra em whatsapp_messages.
     */
    public function sendReplyViaTwilio(User $user, string $body): bool
    {
        $digits = preg_replace('/\D+/', '', (string) ($user->whatsapp ?: $user->phone));
        if (strlen($digits) < 10) {
            return false;
        }
        if (!str_starts_with($digits, '55') && strlen($digits) <= 11) {
            $digits = '55' . $digits;
        }
        $to = 'whatsapp:+' . $digits;

        $accountSid = (string) config('services.twilio.account_sid', '');
        $authToken  = (string) config('services.twilio.auth_token', '');
        $from       = trim((string) config('services.twilio.whatsapp_from', ''));
        $from       = preg_replace('/\s+/', '', $from);
        if ($from !== '' && !str_starts_with($from, 'whatsapp:')) {
            $from = 'whatsapp:' . $from;
        }

        if ($accountSid === '' || $authToken === '' || $from === '') {
            Log::error('ChatAssistantService: credenciais Twilio ausentes.');
            return false;
        }

        $statusCallback = rtrim((string) config('app.url'), '/') . '/twilio-status';
        $payload = [
            'From' => $from,
            'To' => $to,
            'Body' => $body,
        ];
        if (!str_contains($statusCallback, 'localhost') && !str_contains($statusCallback, '127.0.0.1')) {
            $payload['StatusCallback'] = $statusCallback;
        }

        $resp = Http::withBasicAuth($accountSid, $authToken)
            ->asForm()
            ->withoutVerifying()
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", $payload);

        $json = $resp->json() ?: [];
        $sid = $json['sid'] ?? null;

        DB::table('whatsapp_messages')->insert([
            'user_id' => $user->id,
            'admin_id' => null,
            'live_id' => null,
            'direction' => 'outbound',
            'status' => $resp->successful() ? ($json['status'] ?? 'queued') : 'failed',
            'message_sid' => $sid,
            'account_sid' => $accountSid,
            'from' => $from,
            'to' => $to,
            'body' => $body,
            'message_type' => 'ai_chat',
            'failed_reason' => $resp->successful() ? null : substr($resp->body(), 0, 250),
            'raw_payload' => json_encode($json),
            'status_updated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $resp->successful();
    }
}
