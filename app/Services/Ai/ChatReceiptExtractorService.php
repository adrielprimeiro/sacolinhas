<?php

namespace App\Services\Ai;

use App\Models\ClassificacaoFinanceira;
use App\Models\Pessoa;
use App\Models\User;
use App\Services\ConciliacaoService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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
                'maxOutputTokens' => 1024,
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

    /**
     * Normaliza texto removendo acentos e pontuação para comparação de nomes de pagador.
     */
    protected function normalizeNameTokens(?string $text): array
    {
        if (empty($text)) {
            return [];
        }
        $ascii = mb_strtolower(Str::ascii($text), 'UTF-8');
        $clean = preg_replace('/[^a-z0-9\s]/', ' ', $ascii) ?? $ascii;
        $stop = ['da', 'de', 'do', 'das', 'dos', 'e', 'ltda', 'me', 'sa', 'pix', 'recebido', 'cp'];
        $parts = array_values(array_filter(
            preg_split('/\s+/', trim($clean)) ?: [],
            fn ($t) => strlen($t) >= 3 && !in_array($t, $stop, true)
        ));
        return array_values(array_unique($parts));
    }

    /**
     * Verifica se o nome do pagador (ou da cliente) tem match forte na descrição do extrato bancário.
     */
    protected function hasStrongNameMatch(?string $nomePagador, string $clienteNome, string $descricaoExtrato): array
    {
        $descTokens = $this->normalizeNameTokens($descricaoExtrato);
        if (empty($descTokens)) {
            return ['matched' => false, 'hits' => 0, 'source' => null];
        }

        foreach (['pagador' => $nomePagador, 'cliente' => $clienteNome] as $source => $cand) {
            $candTokens = $this->normalizeNameTokens($cand);
            if (empty($candTokens)) {
                continue;
            }
            $hits = count(array_intersect($candTokens, $descTokens));
            $required = count($candTokens) >= 2 ? 2 : 1;
            if ($hits >= $required) {
                return ['matched' => true, 'hits' => $hits, 'source' => $source];
            }
        }

        return ['matched' => false, 'hits' => 0, 'source' => null];
    }

    /**
     * Verifica comprovante contra o extrato bancário (com sync relâmpago no Banco Inter se necessário)
     * e, quando o Match Forte der 100% sem risco de Clube pendente, concilia e credita na carteira automaticamente.
     */
    public function verifyAndAutoReconcile(
        User $user,
        float $valor,
        ?string $nomePagador = null,
        ?string $dataPagamento = null,
        ?int $whatsappMessageId = null,
        bool $mencionouClube = false,
        float $faltaPagarPecas = 0.0,
        bool $allowAutoReconcile = true
    ): array {
        $valor = round($valor, 2);
        if ($valor <= 0) {
            return ['success' => false, 'message' => 'Valor do comprovante inválido.'];
        }

        $fromDate = now()->subDays(7)->toDateString();
        $toDate = now()->addDay()->toDateString();
        if (!empty($dataPagamento) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataPagamento)) {
            try {
                $dt = Carbon::parse($dataPagamento);
                $fromDate = $dt->copy()->subDays(2)->toDateString();
                $toDate = $dt->copy()->addDays(2)->toDateString();
            } catch (\Throwable $e) {
                // mantém janela de 7 dias
            }
        }

        $queryMatches = function () use ($fromDate, $toDate, $valor) {
            $minVal = $valor - 0.05;
            $maxVal = $valor + 0.05;

            return DB::table('transacoes_extrato')
                ->where('tipo', 'entrada')
                ->whereIn('status', ['pendente', 'conciliado'])
                ->whereDate('data', '>=', $fromDate)
                ->whereDate('data', '<=', $toDate)
                ->where(function ($q) use ($minVal, $maxVal) {
                    $q->whereBetween('valor', [$minVal, $maxVal])
                      ->orWhereBetween('valor_bruto', [$minVal, $maxVal])
                      ->orWhereBetween('valor_liquido', [$minVal, $maxVal]);
                })
                ->orderByDesc('data')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'data', 'descricao', 'valor', 'valor_bruto', 'origem', 'status', 'movimentacao_id']);
        };

        $matches = $queryMatches();
        $interQuickSynced = false;

        // Se não encontrou no extrato local, faz sync relâmpago dos últimos 2 dias no Banco Inter (cooldown 30s)
        if ($matches->isEmpty() && !Cache::has('chat_ai_inter_quick_sync_lock')) {
            Cache::put('chat_ai_inter_quick_sync_lock', true, 30);
            try {
                $concService = app(ConciliacaoService::class);
                $concService->sincronizarBancoInter(now()->subDays(2)->toDateString(), now()->toDateString());
                $interQuickSynced = true;
                $matches = $queryMatches();
            } catch (\Throwable $e) {
                Log::warning('ChatReceiptExtractorService: sync relâmpago Inter falhou: ' . $e->getMessage());
            }
        }

        // Avalia cada transação candidata quanto a ownership (mesma cliente vs outra) e Match Forte de nome
        $alreadyReconciledForThisUser = null;
        $pendingStrongMatch = null;
        $pendingWeakMatches = [];

        foreach ($matches as $tx) {
            // Verifica se já está vinculada a outro comprovante de OUTRA cliente
            $linkedOtherUser = DB::table('chat_comprovantes')
                ->where('transacao_extrato_id', $tx->id)
                ->where('user_id', '!=', $user->id)
                ->exists();
            if ($linkedOtherUser) {
                continue;
            }

            if ($tx->status === 'conciliado') {
                // Verifica se foi conciliada para ESTA mesma cliente
                $txUserId = null;
                if (!empty($tx->movimentacao_id)) {
                    $txUserId = DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->join('pessoas as p', 'p.id', '=', 'l.pessoa_id')
                        ->where('m.id', $tx->movimentacao_id)
                        ->value('p.user_id');
                }
                $linkedSameUser = ($txUserId && (int) $txUserId === (int) $user->id)
                    || DB::table('chat_comprovantes')->where('transacao_extrato_id', $tx->id)->where('user_id', $user->id)->exists();

                if ($linkedSameUser) {
                    $alreadyReconciledForThisUser = $tx;
                    break;
                }
                // Conciliada para outra pessoa — ignora!
                continue;
            }

            // Transação pendente: checa Match Forte de nome do pagador/cliente na descrição do banco
            $nameCheck = $this->hasStrongNameMatch($nomePagador, (string) $user->name, (string) $tx->descricao);
            if ($nameCheck['matched'] && $pendingStrongMatch === null) {
                $pendingStrongMatch = ['tx' => $tx, 'name_check' => $nameCheck];
            } else {
                $pendingWeakMatches[] = $tx;
            }
        }

        $diffPecas = round($valor - $faltaPagarPecas, 2);
        $comparacao = 'sem_saldo_pendente_de_pecas';
        if ($faltaPagarPecas > 0) {
            if (abs($diffPecas) <= 0.05) {
                $comparacao = 'bate_exato_com_falta_pagar_das_pecas';
            } elseif ($diffPecas > 0.05) {
                $comparacao = 'maior_que_pecas_pode_incluir_frete_ou_credito';
            } else {
                $comparacao = 'menor_que_falta_pagar_das_pecas';
            }
        }

        // Caso 1: Já estava conciliado e creditado para esta mesma cliente
        if ($alreadyReconciledForThisUser) {
            return [
                'success' => true,
                'confirmado_no_banco' => true,
                'auto_conciliado' => false,
                'ja_creditado_na_carteira' => true,
                'inter_sync_tempo_real' => $interQuickSynced,
                'valor_comprovante' => $valor,
                'transacao' => [
                    'id' => $alreadyReconciledForThisUser->id,
                    'data' => Carbon::parse($alreadyReconciledForThisUser->data)->format('d/m/Y'),
                    'valor' => round((float) ($alreadyReconciledForThisUser->valor ?: $alreadyReconciledForThisUser->valor_bruto), 2),
                    'origem' => $alreadyReconciledForThisUser->origem,
                    'descricao' => $alreadyReconciledForThisUser->descricao,
                ],
                'comparacao_sacolinha' => [
                    'falta_pagar_das_pecas' => $faltaPagarPecas,
                    'diferenca_valor_comprovante_menos_pecas' => $diffPecas,
                    'status_comparacao' => $comparacao,
                ],
            ];
        }

        // Caso 2: Match Forte em transação pendente!
        if ($pendingStrongMatch) {
            $tx = $pendingStrongMatch['tx'];

            // Trava Clube Mania: não auto-concilia se a cliente mencionou clube ou tem mensalidade do mês em aberto
            $clubeAtivo = DB::table('clube_assinaturas')
                ->where('user_id', $user->id)
                ->where('status', 'ativa')
                ->exists();
            $clubePagoMes = $clubeAtivo && DB::table('clube_mensalidades')
                ->where('user_id', $user->id)
                ->where('competencia_ano', (int) date('Y'))
                ->where('competencia_mes', (int) date('m'))
                ->where('status_pagamento', 'pago')
                ->exists();
            $possivelClube = $mencionouClube || ($clubeAtivo && !$clubePagoMes);

            $autoConciliado = false;
            $motivoNaoAuto = null;
            $novoSaldo = null;
            $novoFaltaPagar = null;

            if (!$allowAutoReconcile) {
                $motivoNaoAuto = 'modo_simulacao_somente_leitura';
            } elseif ($possivelClube) {
                $motivoNaoAuto = 'possivel_pagamento_clube_pendente_requer_desmembramento';
            } else {
                try {
                    $pessoa = Pessoa::where('user_id', $user->id)->first();
                    if (!$pessoa) {
                        $pessoa = Pessoa::create([
                            'nome' => $user->name,
                            'tipo' => 'cliente',
                            'user_id' => $user->id,
                            'email' => $user->email,
                            'telefone' => $user->whatsapp ?: $user->phone,
                            'cpf_cnpj' => $user->cpf,
                        ]);
                    }

                    $classifRecarga = ClassificacaoFinanceira::where('id', 84)
                        ->orWhere('codigo_contabil', '1.04')
                        ->orWhereRaw('LOWER(nome) = ?', ['recarga de carteira'])
                        ->first();

                    if ($classifRecarga) {
                        $obs = 'Auto-conciliado via IA Chat (Match Forte)'
                            . ($whatsappMessageId ? " | Msg #{$whatsappMessageId}" : '')
                            . ($nomePagador ? " | Pagador: {$nomePagador}" : '');

                        DB::transaction(function () use ($tx, $classifRecarga, $pessoa, $obs, $whatsappMessageId, $user, $valor, $dataPagamento, $nomePagador) {
                            app(ConciliacaoService::class)->vincularNovoLancamento(
                                (int) $tx->id,
                                (int) $classifRecarga->id,
                                (int) $pessoa->id,
                                null,
                                $obs
                            );

                            if ($whatsappMessageId) {
                                DB::table('chat_comprovantes')->updateOrInsert(
                                    ['whatsapp_message_id' => $whatsappMessageId],
                                    [
                                        'user_id' => $user->id,
                                        'is_comprovante' => 1,
                                        'status_pagamento' => 'concluido',
                                        'valor' => $valor,
                                        'data_pagamento' => $dataPagamento ?: Carbon::parse($tx->data)->toDateString(),
                                        'nome_pagador' => $nomePagador ? mb_substr($nomePagador, 0, 180) : null,
                                        'transacao_extrato_id' => (int) $tx->id,
                                        'updated_at' => now(),
                                        'created_at' => now(),
                                    ]
                                );
                            }
                        });

                        $autoConciliado = true;

                        // Recalcula saldo atualizado da carteira após crédito automático
                        $novoSaldo = round((float) (DB::table('conta_corrente')
                            ->where('user_id', $user->id)
                            ->orderByDesc('data_movimentacao')
                            ->orderByDesc('id')
                            ->value('saldo_atual') ?? 0), 2);

                        $totalSacolinha = round((float) (DB::table('sacolinhas')
                            ->where('user_id', $user->id)
                            ->where('status', '!=', 'pedido')
                            ->where(function ($q) {
                                $q->where('brecho_id', 1)->orWhereNull('brecho_id');
                            })
                            ->selectRaw('COALESCE(SUM(COALESCE(quantity, 1) * COALESCE(price, 0)), 0) as tot')
                            ->value('tot') ?? 0), 2);

                        $novoFaltaPagar = round(max(0, $totalSacolinha - $novoSaldo), 2);
                        $novoCreditoLivre = round(max(0, $novoSaldo - $totalSacolinha), 2);
                    }
                } catch (\Throwable $e) {
                    Log::error("ChatReceiptExtractorService auto-conciliação falhou tx #{$tx->id}: " . $e->getMessage());
                    $motivoNaoAuto = 'erro_ao_auto_conciliar';
                }
            }

            return [
                'success' => true,
                'confirmado_no_banco' => true,
                'match_forte' => true,
                'auto_conciliado' => $autoConciliado,
                'ja_creditado_na_carteira' => $autoConciliado,
                'motivo_nao_auto_conciliado' => $motivoNaoAuto,
                'inter_sync_tempo_real' => $interQuickSynced,
                'valor_comprovante' => $valor,
                'transacao' => [
                    'id' => $tx->id,
                    'data' => Carbon::parse($tx->data)->format('d/m/Y'),
                    'valor' => round((float) ($tx->valor ?: $tx->valor_bruto), 2),
                    'origem' => $tx->origem,
                    'descricao' => $tx->descricao,
                ],
                'saldo_atualizado' => $autoConciliado ? [
                    'total_pecas_sacolinha' => $totalSacolinha,
                    'novo_saldo_carteira' => $novoSaldo,
                    'novo_falta_pagar_das_pecas' => $novoFaltaPagar,
                    'novo_credito_sobrando_apos_pecas' => $novoCreditoLivre ?? 0.0,
                ] : null,
                'comparacao_sacolinha' => [
                    'falta_pagar_das_pecas' => $faltaPagarPecas,
                    'diferenca_valor_comprovante_menos_pecas' => $diffPecas,
                    'status_comparacao' => $comparacao,
                ],
            ];
        }

        // Caso 3: Não houve Match Forte (não encontrou no extrato ou nome do pagador não bateu)
        return [
            'success' => true,
            'confirmado_no_banco' => false,
            'match_forte' => false,
            'auto_conciliado' => false,
            'ja_creditado_na_carteira' => false,
            'inter_sync_tempo_real' => $interQuickSynced,
            'valor_comprovante' => $valor,
            'motivo' => !empty($pendingWeakMatches)
                ? 'valor_encontrado_mas_nome_pagador_nao_conferiu_com_extrato'
                : 'pagamento_ainda_nao_apareceu_no_extrato',
            'comparacao_sacolinha' => [
                'falta_pagar_das_pecas' => $faltaPagarPecas,
                'diferenca_valor_comprovante_menos_pecas' => $diffPecas,
                'status_comparacao' => $comparacao,
            ],
        ];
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
