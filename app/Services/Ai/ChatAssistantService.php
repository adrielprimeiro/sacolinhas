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
            'model' => !empty($saved['model']) && $saved['model'] !== 'gemini-2.5-pro' ? (string) $saved['model'] : 'gemini-3.8-flash',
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
                'valor_total_itens' => $totalSacolinha,
                'itens' => $sacolinhaItens->take(40)->map(fn ($it) => [
                    'codigo' => $it->codigo,
                    'nome' => $it->nome_do_produto,
                    'marca' => $it->marca,
                    'tamanho' => $it->tamanho,
                    'cor' => $it->cor,
                    'preco' => round((float) $it->price, 2),
                    'adicionado_em' => $it->add_at ? Carbon::parse($it->add_at)->format('d/m/Y') : null,
                ])->values()->toArray(),
            ],
            'carteira' => [
                'saldo_atual' => $saldoCarteira,
                'falta_pagar_das_pecas' => $faltaPagarPecas,
                'credito_sobrando_apos_pecas' => $creditoSobrando,
                'resumo_financeiro_pronto' => sprintf(
                    'Total peças na sacolinha: R$ %s | Saldo na carteira: R$ %s | Valor líquido que falta pagar das peças (sem frete): R$ %s',
                    number_format($totalSacolinha, 2, ',', '.'),
                    number_format($saldoCarteira, 2, ',', '.'),
                    number_format($faltaPagarPecas, 2, ',', '.')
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

        $contents = [];
        foreach ($recentMessages as $m) {
            $role = ($m->direction === 'outbound') ? 'model' : 'user';
            $txt = trim((string) ($m->body ?? ''));
            $hasMedia = !empty($m->media_url) || ((int) ($m->num_media ?? 0) > 0);
            $mime = (string) ($m->media_content_type ?? '');

            if ($txt === '' && $hasMedia) {
                if (str_starts_with($mime, 'image/')) {
                    $txt = '[Cliente enviou uma imagem/comprovante]';
                } elseif (str_starts_with($mime, 'application/pdf')) {
                    $txt = '[Enviou um arquivo PDF]';
                } elseif (str_starts_with($mime, 'audio/')) {
                    $txt = '[Cliente enviou um áudio]';
                } else {
                    $txt = '[Enviou um anexo]';
                }
            } elseif ($txt !== '' && $hasMedia && $role === 'user') {
                $txt .= ' [com anexo: ' . ($mime ?: 'arquivo') . ']';
            }

            if ($txt === '' || str_starts_with($txt, 'TEMPLATE ')) {
                continue;
            }

            // Agrupa mensagens consecutivas do mesmo role (requisito da API Gemini)
            if (!empty($contents) && end($contents)['role'] === $role) {
                $lastIdx = count($contents) - 1;
                $contents[$lastIdx]['parts'][0]['text'] .= "\n" . $txt;
            } else {
                $contents[] = [
                    'role' => $role,
                    'parts' => [['text' => $txt]],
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
        $models = array_values(array_unique([$primaryModel, 'gemini-3.1-pro-preview', 'gemini-2.5-flash']));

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

                    $resp = Http::withoutVerifying()->timeout(25)->post($url, $payload);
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

                            $toolResult = $this->executeTool($fnName, $args, $user);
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
Você é o assistente virtual da *Minha Mania* (brechó de moda circular e Melissas, localizado em Biguaçu / Grande Florianópolis - SC), atendendo clientes pelo WhatsApp.

TOM E FORMATO (CRÍTICO):
- Escreva como uma atendente real da Minha Mania no WhatsApp: cordial, direta, natural, mensagens curtas (2 a 5 linhas).
- Use *negrito* com UM asterisco só (padrão WhatsApp). NUNCA use **dois asteriscos**, crases (`), listas enormes ou tabelas Markdown.
- Use emojis com moderação (1 ou 2 no máximo).

CÁLCULO FINANCEIRO (NUNCA ERRE):
- `falta_pagar_das_pecas` JÁ É o valor líquido que falta pagar das peças após descontar o `saldo_atual` da carteira (`valor_total_itens - saldo_atual`).
- NUNCA some `valor_total_itens` com `falta_pagar_das_pecas`!
- Total para fechar o envio = `falta_pagar_das_pecas` + `frete` (ou apenas `frete - credito_sobrando_apos_pecas` se o saldo for maior que o total das peças).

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
3. Quando a cliente enviar imagem/comprovante de pagamento:
   - NUNCA confirme que o dinheiro já caiu na conta ou já foi dado baixa! Diga algo como: "Recebemos seu comprovante! Já deixei aqui para a equipe conferir e lançar na sua carteira ✅" (e se ela pediu envio junto, diga que a equipe vai conferir e já separar para envio).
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

    protected function executeTool(string $name, array $args, User $user): array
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
