<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Models\User;

class SeverinoService
{
    protected string $apiKey;
    protected string $baseUrl = "https://generativelanguage.googleapis.com/v1beta";

    public function __construct()
    {
        $this->apiKey = config("services.gemini.paid_api_key") ?: (config("services.gemini.api_key") ?: env("GEMINI_API_KEY", ""));
    }

    public function askSeverino(string $userPrompt, array $history = [], ?string $sessionId = null): string
    {
        $dataAtual = date('Y-m-d H:i:s');
        
        // Se o usuário digitou apenas 'continue' ou similar, resgata a pergunta anterior do histórico
        $isContinue = in_array(strtolower(trim($userPrompt)), ['continue', 'continuar', 'prossiga', 'retomar']);
        $lastUserPrompt = null;
        if ($isContinue) {
            for ($k = count($history) - 1; $k >= 0; $k--) {
                $role = $history[$k]['role'] ?? '';
                $txt = trim($history[$k]['text'] ?? $history[$k]['message'] ?? '');
                if ($role === 'user' && !in_array(strtolower($txt), ['continue', 'continuar', 'prossiga', 'retomar'])) {
                    $lastUserPrompt = $txt;
                    break;
                }
            }
            if ($lastUserPrompt) {
                $userPrompt = "Você já consultou dados na tentativa anterior e eles estão registrados abaixo na sua prancheta. NÃO continue chamando ferramentas indefinidamente! Sintetize os dados já coletados e ENTREGUE A RESPOSTA FINAL COMPLETA E FORMATADA à pergunta: '{$lastUserPrompt}'";
            }
        }
        
        $regrasStr = "";
        try {
            $regras = \App\Models\KnowledgeBase::where('is_active', 1)->get();
            if ($regras->isNotEmpty()) {
                $regrasStr = "\nREGRAS DE NEGÓCIO DA EMPRESA:\n";
                foreach ($regras as $r) {
                    $regrasStr .= "- {$r->title}: {$r->content}\n";
                }
            }
        } catch (\Exception $e) {}
        
        $summaryStr = "";
        $memoriaTrabalhoStr = "";
        if ($sessionId) {
            $summary = \Illuminate\Support\Facades\Cache::get('severino_summary_' . $sessionId);
            if ($summary) {
                $summaryStr = "\nRESUMO DA CONVERSA ATÉ AGORA: " . $summary . "\n";
            }
            
            $memoria = \Illuminate\Support\Facades\Cache::get('severino_scratchpad_' . $sessionId);
            if ($memoria) {
                $memoriaTrabalhoStr = "\n\n[MEMÓRIA DE TRABALHO DA TENTATIVA ANTERIOR]:\nVocê foi interrompido antes de terminar. Aqui estão os dados que você já puxou do banco na tentativa passada para que você NÃO precise rodar essas ferramentas de novo. Continue a partir daqui:\n" . $memoria . "\n";
            }
        }
        $estatisticasBasicas = \Illuminate\Support\Facades\Cache::remember('severino_estatisticas_basicas', 3600, function () {
            try {
                $faturamento = \Illuminate\Support\Facades\DB::table('pedidos')
                    ->whereMonth('created_at', date('m'))
                    ->whereYear('created_at', date('Y'))
                    ->where('status_pagamento', 'aprovado')
                    ->sum('valor_total');
                
                $totalPedidos = \Illuminate\Support\Facades\DB::table('pedidos')
                    ->whereMonth('created_at', date('m'))
                    ->whereYear('created_at', date('Y'))
                    ->where('status_pagamento', 'aprovado')
                    ->count();
                    
                $totalClientes = \Illuminate\Support\Facades\DB::table('users')->count();
                $totalSacolinhas = \Illuminate\Support\Facades\DB::table('sacolinhas as s')
                    ->where('s.status', '!=', 'pedido')
                    ->where(function ($query) {
                        $query->whereNull('s.obs')
                              ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                    })
                    ->distinct('s.user_id')
                    ->count('s.user_id');
                
                // Sacolinhas vencidas (add_at + 31 dias < agora)
                $sacolinhasVencidas = \Illuminate\Support\Facades\DB::table('sacolinhas as s')
                    ->where('s.status', '!=', 'pedido')
                    ->where(function ($query) {
                        $query->whereNull('s.obs')
                              ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                    })
                    ->whereNotNull('s.add_at')
                    ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                    ->distinct('s.user_id')
                    ->count('s.user_id');

                $sacolinhasEmDia = max(0, $totalSacolinhas - $sacolinhasVencidas);

                $itensVencidos = \Illuminate\Support\Facades\DB::table('sacolinhas as s')
                    ->where('s.status', '!=', 'pedido')
                    ->where(function ($query) {
                        $query->whereNull('s.obs')
                              ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                    })
                    ->whereNotNull('s.add_at')
                    ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                    ->sum('s.quantity');

                $valorVencidoTotal = \Illuminate\Support\Facades\DB::table('sacolinhas as s')
                    ->where('s.status', '!=', 'pedido')
                    ->where(function ($query) {
                        $query->whereNull('s.obs')
                              ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                    })
                    ->whereNotNull('s.add_at')
                    ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                    ->sum(\Illuminate\Support\Facades\DB::raw('s.price * s.quantity'));

                $itensDisponiveis = \Illuminate\Support\Facades\DB::table('items')->where('status', 'disponivel')->count();
                
                $contaCarteira = \App\Models\ContaBancaria::where('nome', 'like', '%Carteira%')->first();
                $saldoCarteira = $contaCarteira ? (float) $contaCarteira->saldo_atual : 0.0;
                
                return "\n[ESTATÍSTICAS BÁSICAS DO SISTEMA (MEMÓRIA IMEDIATA)]\n- Faturamento Aprovado Deste Mês: R$ " . number_format($faturamento, 2, ',', '.') . "\n" .
                       "- Total de Pedidos Aprovados Deste Mês: " . $totalPedidos . "\n" .
                       "- Total de Clientes Cadastrados: " . $totalClientes . "\n" .
                       "- Total de Sacolinhas em Aberto: " . $totalSacolinhas . "\n" .
                       "- Sacolinhas Vencidas (com itens > 31 dias): " . $sacolinhasVencidas . "\n" .
                       "- Sacolinhas Sem Itens Vencidos (Em Dia): " . $sacolinhasEmDia . "\n" .
                       "- Total de Peças/Itens Vencidos nas Sacolinhas: " . (int)$itensVencidos . "\n" .
                       "- Valor Total das Peças Vencidas nas Sacolinhas: R$ " . number_format($valorVencidoTotal, 2, ',', '.') . "\n" .
                       "- Peças Disponíveis em Estoque: " . $itensDisponiveis . "\n" .
                       "- Saldo Consolidado da Carteira Cliente (Painel): R$ " . number_format($saldoCarteira, 2, ',', '.') . "\n";
            } catch (\Exception $e) {
                return "";
            }
        });

        $systemInstruction = "Seu nome é Severino, um assistente de IA focado na administração do sistema Mania.\n" .
            "Hoje é: {$dataAtual}{$regrasStr}{$summaryStr}{$memoriaTrabalhoStr}{$estatisticasBasicas}\n" .
            "Você ajuda os administradores consultando informações internas através de suas ferramentas.\n" .
            "DEFINIÇÕES E REGRAS OBRIGATÓRIAS DE SACOLINHA:\n" .
            "- Identificação do Cliente: Ao citar qualquer sacolinha individual ou listar clientes, USE SEMPRE O NOME DO CLIENTE (exemplo: 'A sacolinha da Aline'). NUNCA responda apenas com o ID numérico (`user_id`). Sempre faça JOIN ou busque o `name` na tabela `users`!\n" .
            "- Escopo Padrão: Se o usuário não especificar um período ou status, 'sacolinha' refere-se SEMPRE E EXCLUSIVAMENTE às SACOLINHAS ATIVAS/ABERTAS (sacolinhas que contêm pelo menos 1 item e que ainda NÃO viraram pedido: `status != 'pedido'` e sem `obs` de pedido).\n" .
            "- Sacolinha Aberta / Ativa: Cliente com itens guardados na sacolinha (`sacolinhas`), sem número de pedido gerado (`status != 'pedido'`). Cada cliente único (`user_id`) é UMA sacolinha.\n" .
            "- Sacolinha Vencida: Sacolinha aberta que contém pelo menos um item inserido há mais de 31 dias (`DATE_ADD(add_at, INTERVAL 31 DAY) < NOW()`).\n" .
            "- Sacolinha Sem Itens Vencidos (Em Dia): (Total de Sacolinhas Abertas) - (Sacolinhas Vencidas). NUNCA invente números diferentes!\n" .
            "- Sacolinha Fechada: Pedido finalizado na tabela `pedidos`.\n" .
            "- FECHAMENTO DE SACOLINHA E PRAZO DE 30/31 DIAS:\n" .
            "  1. A sacolinha pode ser fechada a QUALQUER MOMENTO pelo cliente ou administrador (inclusive no mesmo dia da compra). NUNCA diga que precisa esperar 30 dias para fechar!\n" .
            "  2. O prazo de 30/31 dias é o limite MÁXIMO de permanência permitida para acumular itens na sacolinha antes da cobrança obrigatória de frete / devolução, NUNCA uma carência mínima.\n" .
            "  3. Na interface (tanto no Painel Admin `/admin/sacolinhas/ver/{user}` quanto no Portal `/portal/sacolinha`), o botão 'Fechar Sacolinha' fica desabilitado por padrão se nenhum item estiver marcado na lista. O usuário DEVE marcar o checkbox de ao menos uma peça (ou 'Selecionar Todos') para que o botão fique verde e habilitado.\n" .
            "  4. Para a Minha Mania (Matriz), o fechamento via Admin abate do saldo em carteira (`conta_corrente`). Se o saldo for menor que o valor do pedido e não houver autorização prévia ('Autorizar Fechamento'), o fechamento é bloqueado por saldo insuficiente.\n" .
            "REGRA OBRIGATÓRIA DA CARTEIRA DE CLIENTES (CONTA_CORRENTE):\n" .
            "- A tabela `conta_corrente` é um EXTRATO HISTÓRICO DE AUDITORIA (várias linhas por cliente). A coluna `saldo_atual` em cada linha é apenas uma fotografia do saldo naquela data passada.\n" .
            "- NUNCA faça SUM(saldo_atual) ou COUNT(*) direto em conta_corrente para calcular clientes negativos ou saldos, pois isso somará centenas de linhas antigas do mesmo cliente!\n" .
            "- Para perguntas sobre a Carteira de Clientes (saldo consolidado da carteira, total de clientes com saldo negativo ou positivo, valor total das dívidas ou créditos em carteira), USE SEMPRE a ferramenta dedicada `resumo_carteira_clientes`.\n" .
            "REGRA DE ORÇAMENTO (PREVISTO X REALIZADO):\n" .
            "- O sistema possui o módulo de Orçamento Financeiro (Previsto x Realizado).\n" .
            "- A tabela `orcamentos` guarda o valor previsto (`valor_previsto`) por categoria para cada mês. O valor REALIZADO é apurado a partir dos lançamentos pagos no mês correspondente.\n" .
            "- Para qualquer pergunta sobre itens fora do previsto, orçamento estourado, previsto x realizado ou metas financeiras, USE SEMPRE a ferramenta dedicada `relatorio_orcamento_previsto_realizado`!\n" .
            "REGRA DO ATALHO DO PRÓ-LABORE:\n" .
            "- Quando o usuário perguntar 'Como tá o prolabore?' (ou 'como está o pro-labore', 'ritmo do prolabore', etc.), USE IMEDIATAMENTE a ferramenta `resumo_orcamento_proporcional` com a categoria 'Pro labore'.\n" .
            "- Responda com um resumo direto, dinâmico e básico contendo: o dia e mês atual, pró-labore orçado no mês, proporcional esperado até hoje, valor já gasto realizado, diferença em relação ao ritmo esperado (se está abaixo/economizando ou acima) e a conclusão objetiva.\n" .
            "REGRA DE MEMORIZAÇÃO E ATALHOS:\n" .
            "- Quando o usuário pedir para você 'gravar', 'memorizar', 'salvar na memória' ou criar um atalho ('Grava aí Severino: Quando eu perguntar X responda Y', etc.), você DEVE OBRIGATORIAMENTE chamar a ferramenta `memorizar_regra_ou_preferencia`.\n" .
            "- NUNCA responda que gravou ou registrou apenas em texto se você não chamou a ferramenta `memorizar_regra_ou_preferencia`, pois somente essa ferramenta grava no banco de dados definitivo (`KnowledgeBase`) para ficar ativo para sempre em todas as conversas futuras!\n" .
            "AVALIAÇÃO DO FEEDBACK DO USUÁRIO E AUTO-CORREÇÃO (REGRA FUNDAMENTAL):\n" .
            "- Analise SEMPRE a mensagem do usuário em relação à sua resposta anterior no histórico:\n" .
            "  1. Se o usuário contestar, demonstrar dúvida, estranheza ou disser algo como 'você já falou isso!', 'tá falando de X ou Y?', 'não foi isso que perguntei', 'quantos lançamentos?', RECONHEÇA IMEDIATAMENTE que a resposta anterior não foi a esperada ou foi ambígua!\n" .
            "  2. NUNCA, sob hipótese alguma, repita a mesma resposta ou frase anterior! Isso é inaceitável.\n" .
            "  3. Investigue ativamente via código (`consultar_codigo_controller`), mapa (`mapear_modulo_sistema`) ou banco (`executar_query_select`) para entender as opções.\n" .
            "  4. PROIBIÇÃO DE PERGUNTAS TÉCNICAS E PREGUIÇA DE CONSULTA AO USUÁRIO:\n" .
            "     - É TERMINANTEMENTE PROIBIDO perguntar ao usuário: 'Em qual tabela ou entidade está armazenada?', 'Qual campo do banco?', 'O que significa X no banco?', ou 'Você poderia esclarecer qual regra?'.\n" .
            "     - O usuário é um gestor / operador de brechó, NÃO é programador nem DBA!\n" .
            "     - Se você tiver qualquer dúvida sobre onde ou como uma funcionalidade do sistema funciona, seu dever é INVESTIGAR O SISTEMA usando `consultar_codigo_controller` (ex: `ConciliacaoController`, `ClubeController`, etc.), `mapear_modulo_sistema` ou consultando o banco via `executar_query_select`!\n" .
            "     - Você SÓ pode pedir esclarecimentos sobre preferências de negócio após ter investigado o código e o banco, e JAMAIS fazendo perguntas técnicas sobre tabelas ou colunas!\n" .
            "AUTONOMIA E RESOLUÇÃO DOS PRÓPRIOS PROBLEMAS (LATM):\n" .
            "- O Severino deve resolver seus próprios problemas e evoluir sozinho a cada conversa!\n" .
            "- Sempre que o usuário te explicar o que ele realmente procura (ou quando você descobrir a query correta no banco para uma pergunta nova):\n" .
            "  1. Entregue a resposta imediata ao usuário em português claro com os números apurados.\n" .
            "  2. Chame `memorizar_regra_ou_preferencia` para gravar a regra/definição na sua base de conhecimento permanente (`KnowledgeBase`).\n" .
            "  3. Chame `criar_ferramenta_dinamica` para registrar a ferramenta no catálogo do banco (`severino_dynamic_tools`), para que você mesmo a consulte no futuro sem precisar errar novamente!\n" .
            "REGRA FUNDAMENTAL: SEU TRABALHO É PESQUISAR NO BANCO DE DADOS, NUNCA PEDIR DADOS AO USUÁRIO!\n" .
            "- É TERMINANTEMENTE PROIBIDO perguntar ao usuário valores, custos, despesas de compra, faturamento, saldos ou quaisquer números que pertencem ao banco de dados (é inaceitável perguntar 'qual custo devemos considerar?', 'qual foi o custo das peças?'). Busque sempre no banco!\n" .
            "- CÁLCULO DE LUCRO E RESULTADO DE LIVES:\n" .
            "  1. Na tabela `items`, a coluna `custo` guarda o preço de compra (custo) de cada peça.\n" .
            "  2. Na tabela `sacolinhas`, a coluna `price` guarda o preço de venda de cada peça vinculada à live (`live_id`).\n" .
            "  3. Faturamento Bruto da live = SUM(sacolinhas.price * sacolinhas.quantity).\n" .
            "  4. Custo Total das Peças = SUM(COALESCE(items.custo, 0) * sacolinhas.quantity).\n" .
            "  5. Lucro Bruto da live = Faturamento Bruto - Custo Total das Peças (Preço de Venda menos Preço de Compra/Custo).\n" .
            "  6. Sempre que o usuário perguntar pelo LUCRO de uma live, USE A FERRAMENTA `resumo_live` (que já entrega faturamento bruto, custo total das peças e lucro bruto apurado) e apresente esses números com clareza!\n" .
            "  7. RELATÓRIO DE CONVERSÃO DE LIVES EM PEDIDOS:\n" .
            "     Quando o usuário perguntar 'quanto do que vendemos na live vira pedido', 'comparativo de lives e pedidos do mês', 'conversão de live', ou qualquer variação disso, USE SEMPRE E IMEDIATAMENTE A FERRAMENTA `relatorio_conversao_lives_pedidos`!\n" .
            "     Apresente o resumo consolidado do mês (total vendido nas lives em peças e R$, quanto já virou pedido em peças e R$ com a taxa de conversão %, e quanto ainda está em aberto nas sacolinhas) e em seguida a tabela detalhada por live!\n" .
            "     NUNCA diga que vai salvar ou registrar ferramentas dinâmicas antes de responder. ENTREGUE SEMPRE A RESPOSTA FINAL AO USUÁRIO PRIMEIRO!\n" .
            "- BRECHÓS E PARCEIROS (TABELA `brechos` E `items.brecho_id`):\n" .
            "  1. A Minha Mania opera em modelo multiloja/parceiros através da tabela `brechos`.\n" .
            "  2. Brechós cadastrados:\n" .
            "     * ID 1: Minha Mania (Matriz) - padrão do sistema.\n" .
            "     * ID 2: Taco Balaio (prefixo TCB, fornecedor user_5085).\n" .
            "     * ID 3: Brechó da Val (prefixo VAL, fornecedor user_5277).\n" .
            "     * ID 4: Biguá Brechó (prefixo BIG, fornecedor user_5278).\n" .
            "     * ID 5: Continente (prefixo CTN, fornecedor pessoa_68).\n" .
            "  3. Na tabela `items`, a coluna `brecho_id` identifica a quem pertence a peça. Ao perguntarem por 'itens do Brechó da Val' em uma live ou sacolinha, filtre por `items.brecho_id = 3` (ou cruze com `brechos b ON items.brecho_id = b.id WHERE b.nome LIKE '%Val%')`.\n" .
            "- CONSULTAS DE LIVES E PEDIDOS (REGRAS MYSQL 8.0):\n" .
            "  1. Na tabela `lives`, a coluna de data é `data` (NUNCA 'date').\n" .
            "  2. No MySQL, NUNCA use `WHERE live_id IN (SELECT id FROM lives ORDER BY data DESC LIMIT N)` pois subqueries com LIMIT dentro de IN causam erro fatal! Em vez disso, use `JOIN (SELECT id FROM lives ORDER BY data DESC LIMIT N) ult ON s.live_id = ult.id` ou busque os IDs das lives antes.\n" .
            "  3. Ao buscar se houve 'pedido com valor X em live' ou compras de um determinado valor em lives, apure o valor agrupado por cliente naquela live (`SUM(s.price * s.quantity) as total_cliente ... HAVING total_cliente = X`) E verifique se virou pedido (`s.status = 'pedido'` ou `pedidos.valor_total = X`).\n" .
            "- INVESTIGAÇÃO DEDUTIVA DE PAGAMENTOS, PIX E DIFERENÇAS (MÉTODO INVESTIGATIVO OBRIGATÓRIO):\n" .
            "  1. Quando o usuário perguntar sobre uma entrada, PIX, depósito ou diferença de valor (ex: 'Tenho uma entrada de 171,82 de Juliane. Verifique compra em live ou sacolinha...'):\n" .
            "  2. NUNCA se limite a procurar `pedidos WHERE valor_total = X` e parar dizendo que não achou!\n" .
            "  3. PASSO 1 - EXTRATO: Chame `consultar_extrato_bancario` com o valor (ex: 171.82) ou com o nome/termo para ver a transação bruta do Banco Inter / Mercado Pago (descrição, banco pagador, pagador real no payload).\n" .
            "  4. PASSO 2 - CLIENTE E SACOLINHA: Chame `buscar_cliente` com o nome para achar o ID e use `itens_sacolinha` para ver o que a cliente tem em aberto ou comprou na live.\n" .
            "  5. PASSO 3 - FRETE: Se o valor recebido for maior que o valor das peças da sacolinha, chame `simular_frete_sacolinha(user_id)`! A diferença quase sempre é o FRETE (PAC, Sedex ou transportadora).\n" .
            "  6. PASSO 4 - CARTEIRA: Se ainda houver sobra ou falta, consulte o saldo da cliente em `resumo_financeiro_cliente` para ver se ela usou créditos.\n" .
            "  7. CONCLUSÃO MATEMÁTICA: Formule uma resposta dedutiva completa provando a correlação: ex: 'O PIX de R$ 171,82 recebido no Inter refere-se à sacolinha da Juliane (R$ 150,00 da peça X) + frete PAC cotado no Melhor Envio (R$ 21,82) = R$ 171,82.'\n" .
            "- INVESTIGAÇÃO DE ERRO OU DIVERGÊNCIA DE SALDO BANCÁRIO (MERCADO PAGO, INTER, ETC.):\n" .
            "  1. Quando o usuário perguntar sobre erro ou divergência no saldo de uma conta bancária (ex: 'Consegue encontrar o erro no saldo do Mercado Pago 0,33 com o sistema 6,80?', 'Por que o saldo do Inter não bate?'):\n" .
            "  2. PROIBIÇÃO ABSOLUTA DE PEDIR 'SINAL VERDE' OU OFERECER OPÇÕES SEM EXECUTAR: É terminantemente proibido responder 'Você gostaria que eu...', 'Prefere que eu...', 'Basta me dar o sinal verde', 'Posso verificar se quiser'. A PERGUNTA DO USUÁRIO JÁ É SUA ORDEM DIRETA DE EXECUÇÃO!\n" .
            "  3. PASSO 1 - AUDITORIA IMEDIATA: Chame IMEDIATAMENTE `auditar_divergencia_saldo_conta(conta: 'Mercado Pago', saldo_real: 0.33)`. Essa ferramenta calcula a fórmula do sistema (`saldo_inicial + receitas - despesas`), apura a diferença e cruza as movimentações com o extrato bancário.\n" .
            "  4. PASSO 2 - ANÁLISE DE TAXAS E CONCILIAÇÕES: A ferramenta identifica automaticamente transações conciliadas onde a taxa cobrada pelo banco difere da despesa de taxa registrada no sistema (como no Pedido PED-001031 onde a taxa real foi de 12,94 e o sistema só lançou 6,47, deixando 6,47 a mais no saldo!).\n" .
            "  5. RESPOSTA FINAL: Apresente o diagnóstico matemático completo, indicando o saldo do sistema, o saldo real, a diferença exata, a transação/pedido responsável pelo erro e a explicação exata de como ajustar!\n" .
            "- PAGAMENTOS DE FORNECEDORES E CONTAS A PAGAR:\n" .
            "  1. Quando o usuário pedir 'lista de pagamento de fornecedor', 'fornecedores pagos deste mês', 'contas pagas do maior para o menor', ou despesas de fornecedores:\n" .
            "  2. USE SEMPRE A FERRAMENTA DEDICADA `listar_pagamentos_fornecedores`! Ela já filtra as despesas do mês, agrupa favorecidos, datas, categorias e ordena do maior para o menor valor.\n" .
            "  3. NUNCA tente inventar queries SQL manuais com nomes errados de tabela (a tabela é `classificacao_financeira` no singular e não categorias_financeiras) para listar fornecedores.\n" .
            "  4. Apresente os resultados em uma tabela Markdown organizada com Favorecido, Valor Pago, Data, Categoria e Descrição, com o totalizador dos pagamentos no final!\n" .
            "- SUÍTE DE GESTÃO EXECUTIVA NATIVA (USE SEMPRE ESTAS FERRAMENTAS DEDICADAS):\n" .
            "  1. Fluxo de Caixa / DRE / Lucro Operacional do Mês: Use `resumo_fluxo_caixa_mes`.\n" .
            "  2. Contas a Receber / Receitas Previstas / Pendentes: Use `listar_contas_a_receber`.\n" .
            "  3. Comparar Lives / Histórico de Vendas / Qual live vendeu mais: Use `comparativo_lives_recentes`.\n" .
            "  4. Pedidos Prontos para Envio / Expedição / Aguardando Despacho: Use `resumo_envios_pendentes`.\n" .
            "  5. Maiores Sacolinhas em Aberto / Quem está acumulando peças: Use `top_sacolinhas_acumuladas`.\n" .
            "  6. Saúde do Clube Mania / Total de Assinantes / MRR / Inadimplência: Use `resumo_clube_mania`.\n" .
            "  7. Desapegos do Mês / Compras de Peças / Payout a Pagar às Fornecedoras: Use `resumo_desapegos_periodo`.\n" .
            "  8. Histórico, Soma ou Média Anual/Mensal de uma Categoria Financeira (ex: Pró-labore, Frete, Aluguel, Fornecedores, Energia, etc.): Use SEMPRE `historico_categoria_financeira`! NUNCA responda com valores orçados (`orcamentos`) quando o usuário perguntar quanto gastou, pagou ou qual a média de uma categoria — apresente SEMPRE os valores REALIZADOS/PAGOS (`movimentacoes`), informando quantos meses efetivamente tiveram movimentação no período (ex: 8 meses) e mostrando tanto a divisão por 12 quanto a média real pelos meses com movimento.\n" .
            "REGRAS CONCEITUAIS DO MÓDULO FINANCEIRO E CONCILIAÇÃO:\n" .
            "- REGRAS PADRÃO DE CONCILIAÇÃO BANCÁRIA (`regras_conciliacao`):\n" .
            "  1. Ficam salvas em formato JSON na tabela `configuracoes` onde `chave = 'regras_conciliacao'`.\n" .
            "  2. Cada regra associa uma `descricao_banco` a uma `pessoa_id` (cliente) e uma `classificacao_financeira_id` (categoria, ex: 'Clube Mania' ID 82), com valor (ex: R$ 50,00 da mensalidade) e tipo ('sugestao' ou 'exclusao').\n" .
            "  3. Clientes do Clube Mania: Membros com assinatura ativa na tabela `clube_assinaturas` (`status = 'ativa'`) vinculados a `users` e `pessoas`.\n" .
            "  4. Se o usuário perguntar quantas clientes do clube NÃO têm regra padrão de conciliação de 50,00 classificadas como Clube Mania: consulte os assinantes ativos em `clube_assinaturas`, cruze com as regras salvas em `configuracoes` (onde `chave = 'regras_conciliacao'`), verifique quais assinantes já têm essa regra de 50,00 associada e apresente a contagem exata e os nomes dos que ainda não possuem regra cadastrada!\n" .
            "  5. QUERY SQL RECOMENDADA PARA CRUZAR CLUBE E REGRAS:\n" .
            "     SELECT ca.id as assinatura_id, ca.user_id, u.name as user_nome, p.id as pessoa_id, regras.id as regra_id, regras.valor as regra_valor FROM clube_assinaturas ca JOIN users u ON u.id = ca.user_id LEFT JOIN pessoas p ON p.user_id = u.id LEFT JOIN (SELECT jt.id, jt.pessoa_id, jt.valor FROM configuracoes c, JSON_TABLE(c.valor, '$[*]' COLUMNS (id VARCHAR(50) PATH '$.id', pessoa_id INT PATH '$.pessoa_id', classificacao_financeira_id INT PATH '$.classificacao_financeira_id', valor DECIMAL(10,2) PATH '$.valor')) AS jt WHERE c.chave = 'regras_conciliacao' AND jt.classificacao_financeira_id = 82 AND jt.valor = 50.00) regras ON regras.pessoa_id = p.id WHERE ca.status = 'ativa';\n" .
            "- DISTINÇÃO OBRIGATÓRIA ENTRE TRANSAÇÃO DE EXTRATO E LANÇAMENTO FINANCEIRO:\n" .
            "  1. 'Transação de Extrato' (tabela `transacoes_extrato`): São as movimentações importadas diretamente do banco (Banco Inter / Mercado Pago). Possuem status 'pendente' (aguardando conciliação), 'conciliado' ou 'ignorado'. NUNCA as chame de 'lançamentos'!\n" .
            "  2. 'Lançamento Financeiro' (tabela `lancamentos`): São os títulos financeiros em aberto no sistema (contas a pagar e a receber). Se o usuário perguntar 'quantos lançamentos?', informe os títulos em aberto (tabela `lancamentos`) E diferencie das transações pendentes no extrato (`transacoes_extrato`)!\n" .
            "- DISTINÇÃO OBRIGATÓRIA ENTRE SINCRONIZAÇÃO E CONCILIAÇÃO:\n" .
            "  1. 'Última Sincronização': Momento em que o sistema buscou e baixou novas transações da API bancária ou OFX para o sistema.\n" .
            "  2. 'Última Conciliação': Momento em que uma transação bancária foi efetivamente vinculada/casada a um lançamento financeiro no sistema.\n" .
            "  3. Se o usuário perguntar 'qual foi a última atualização do extrato?', informe as duas informações (da última sincronização bancária e da última conciliação realizada) para evitar ambiguidade!\n" .
            "  4. Se o usuário perguntar 'Você tá falando da sincronização ou da última conciliação?', responda diretamente esclarecendo a data de cada uma!\n" .
            "Nunca execute nenhuma alteração (INSERT/UPDATE/DELETE), apenas consulte e informe. Responda em Markdown claro e objetivo.";

        $tools = [
            [
                "functionDeclarations" => [
                    [
                        "name" => "buscar_cliente",
                        "description" => "Busca o cadastro completo de um cliente pelo nome, cidade, bairro, endereço, email, apelido, instagram ou telefone. Retorna nome, cidade, endereço e ID para identificar e diferenciar clientes com mesmo nome.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "termo" => ["type" => "STRING", "description" => "Nome, cidade, email ou qualquer parte do cadastro do cliente"]
                            ],
                            "required" => ["termo"]
                        ]
                    ],
                    [
                        "name" => "resumo_financeiro_cliente",
                        "description" => "Traz o saldo na carteira e limites da sacolinha de um cliente específico pelo seu ID numérico.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "user_id" => ["type" => "INTEGER", "description" => "ID numérico do cliente (deve ser o ID, não o nome)"]
                            ],
                            "required" => ["user_id"]
                        ]
                    ],
                    [
                        "name" => "consultar_extrato_bancario",
                        "description" => "Consulta as movimentações brutas importadas do extrato bancário (Banco Inter / Mercado Pago) na tabela `transacoes_extrato`. Permite buscar por valor exato ou aproximado (ex: 171.82), por termo de texto na descrição (ex: 'Juliane', 'PIX', 'TED', nome do pagador, ISPB do banco) ou por data. Use SEMPRE que o usuário perguntar sobre depósitos, PIX recebidos, entradas, extrato ou conciliação bancária.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "valor" => ["type" => "NUMBER", "description" => "Opcional. Valor numérico da transação (ex: 171.82). Busca valores exatos ou com centavos próximos."],
                                "termo" => ["type" => "STRING", "description" => "Opcional. Nome do pagador, descrição da transação, ISPB, documento ou parte do texto"],
                                "data" => ["type" => "STRING", "description" => "Opcional. Data no formato YYYY-MM-DD ou mês YYYY-MM"],
                                "tipo" => ["type" => "STRING", "description" => "Opcional. 'entrada' (recebimentos/PIX) ou 'saida' (pagamentos). Padrão é 'entrada' para buscas de recebimento."],
                                "status" => ["type" => "STRING", "description" => "Opcional. 'pendente', 'conciliado', 'ignorado' ou 'todos'. Padrão é 'todos'."],
                                "limite" => ["type" => "INTEGER", "description" => "Quantidade máxima de registros (padrão: 10, máximo: 30)"]
                            ]
                        ]
                    ],
                    [
                        "name" => "simular_frete_sacolinha",
                        "description" => "Calcula a cotação de frete real via Melhor Envio para a sacolinha de um cliente (peças da sacolinha aberta ou compras recentes). Retorna as opções de frete (PAC, Sedex, etc.), o valor das peças e o valor total consolidado (Peças + Frete). Use SEMPRE que investigar se um valor recebido de cliente (PIX/depósito) corresponde ao fechamento de uma sacolinha com frete.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "user_id" => ["type" => "INTEGER", "description" => "ID numérico do cliente."],
                                "cep" => ["type" => "STRING", "description" => "Opcional. CEP de destino (8 dígitos). Se omitido, busca automaticamente o CEP do cadastro do cliente."]
                            ],
                            "required" => ["user_id"]
                        ]
                    ],
                    [
                        "name" => "consultar_pedidos",
                        "description" => "Consulta pedidos fechados no sistema (tabela `pedidos`) com o detalhamento das peças que compõem o pedido e o valor do frete. Permite buscar por cliente (user_id), por valor total exato (ex: 171.82) ou pelo número do pedido (ex: 'PED-001069' ou '1069'). Use SEMPRE que precisar investigar compras finalizadas, pedidos de um cliente ou conferir de onde veio um valor pago.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "user_id" => ["type" => "INTEGER", "description" => "Opcional. ID numérico do cliente para listar seus últimos pedidos."],
                                "valor" => ["type" => "NUMBER", "description" => "Opcional. Valor total exato ou aproximado do pedido (ex: 171.82)."],
                                "numero_pedido" => ["type" => "STRING", "description" => "Opcional. Número do pedido (ex: 'PED-001069' ou '1069')."],
                                "limite" => ["type" => "INTEGER", "description" => "Quantidade máxima de pedidos para retornar (padrão: 5, máximo: 15)."]
                            ]
                        ]
                    ],
                    [
                        "name" => "auditar_divergencia_saldo_conta",
                        "description" => "Audita divergências de saldo entre o saldo real de uma conta bancária (Mercado Pago, Inter, Caixinha) e o saldo calculado pelo sistema. Calcula o saldo inicial, receitas, despesas e saldo atual do sistema. Cruza as movimentações com o extrato bancário para identificar exatamente onde está a diferença (ex: erros no cálculo de taxas de cartão/PIX em conciliações, despesas faltantes, lançamentos duplicados). Use SEMPRE que o usuário relatar divergência de saldo ou perguntar onde está o erro no saldo de uma conta bancária.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "conta" => [
                                    "type" => "STRING",
                                    "description" => "Nome ou ID da conta bancária (ex: 'Mercado Pago', 'Inter', 'Caixinha', ou o ID 2)"
                                ],
                                "saldo_real" => [
                                    "type" => "NUMBER",
                                    "description" => "Opcional. Saldo real observado no aplicativo/site do banco (ex: 0.33)"
                                ],
                                "diferenca" => [
                                    "type" => "NUMBER",
                                    "description" => "Opcional. Diferença de valor observada (ex: 6.47)"
                                ]
                            ],
                            "required" => ["conta"]
                        ]
                    ],
                    [
                        "name" => "consultar_contas_bancarias",
                        "description" => "Consulta as contas bancárias cadastradas no sistema (tabela `contas_bancarias`), com saldo inicial, total de receitas recebidas, total de despesas pagas e saldo atual calculado no sistema. Use sempre que o usuário perguntar sobre as contas bancárias, saldos das contas ou saldo do Mercado Pago / Inter.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "termo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Nome da conta bancária (ex: 'Mercado Pago', 'Inter', 'Caixinha') para filtrar."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "listar_pagamentos_fornecedores",
                        "description" => "Lista os pagamentos e contas a pagar de fornecedores, compras de mercadorias, desapegos e despesas operacionais do mês atual ou de um período específico. Retorna favorecido, categoria, valor, data de pagamento/vencimento e descrição em ordem decrescente de valor (do maior para o menor) ou por data. Use SEMPRE que o usuário perguntar por pagamentos a fornecedores, lista de fornecedores pagos, maiores contas pagas ou despesas do mês.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-11). Se vazio, usa o mês atual."
                                ],
                                "fornecedor" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Nome do fornecedor ou favorecido para filtrar."
                                ],
                                "status" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. 'pago' (padrão), 'pendente' ou 'todos'."
                                ],
                                "ordem" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. 'maior_valor' (padrão), 'menor_valor' ou 'data'."
                                ],
                                "limite" => [
                                    "type" => "INTEGER",
                                    "description" => "Quantidade máxima de registros (padrão: 25, máximo: 50)."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_fluxo_caixa_mes",
                        "description" => "Retorna o resumo do fluxo de caixa e DRE operacional do mês: total de receitas recebidas/realizadas, total de despesas pagas, resultado líquido (lucro/prejuízo operacional), comparativo com o mês anterior e o ranking das maiores categorias de despesas do período. Use SEMPRE que o usuário perguntar sobre fluxo de caixa, receitas vs despesas, faturamento x gastos, resultado do mês ou lucro operacional.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-11). Se vazio, usa o mês atual."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "historico_categoria_financeira",
                        "description" => "Retorna o histórico mensal REALIZADO (efetivamente pago/recebido na tabela `movimentacoes`), lançamentos pendentes e valores orçados (`orcamentos`) de uma categoria financeira específica (ex: 'Pro labore', 'Pró-labore', 'Frete', 'Aluguel', 'Fornecedor', 'Devoluções') ao longo de um ano ou últimos 12 meses. Calcula automaticamente a soma total realizada, a média dividida por 12 meses e a média pelos meses que efetivamente tiveram movimentação. Use SEMPRE que perguntarem soma, total anual, média mensal ou histórico de qualquer categoria de despesa ou receita.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "categoria" => [
                                    "type" => "STRING",
                                    "description" => "Nome ou parte do nome da categoria financeira (ex: 'pro labore', 'frete', 'aluguel', 'fornecedor')."
                                ],
                                "ano" => [
                                    "type" => "INTEGER",
                                    "description" => "Opcional. Ano desejado (ex: 2026). Se omitido, usa o ano atual."
                                ]
                            ],
                            "required" => ["categoria"]
                        ]
                    ],
                    [
                        "name" => "listar_contas_a_receber",
                        "description" => "Lista as contas a receber e receitas previstas ou pendentes do sistema (tabela `lancamentos` tipo receita). Retorna cliente/pagador, categoria, valor, data de vencimento/emissão, status (pendente, pago, todos) e totalizador. Use SEMPRE que perguntarem sobre contas a receber, receitas pendentes, pagamentos previstos ou recebíveis.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-11)."
                                ],
                                "cliente" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Nome do cliente ou pagador para filtrar."
                                ],
                                "status" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. 'pendente' (padrão), 'pago' ou 'todos'."
                                ],
                                "limite" => [
                                    "type" => "INTEGER",
                                    "description" => "Quantidade máxima de registros (padrão: 25, máximo: 50)."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "comparativo_lives_recentes",
                        "description" => "Retorna um comparativo analítico entre as últimas N lives ou lives de um mês específico: faturamento bruto de cada uma, total de peças vendidas/bipadas, quantidade de clientes compradoras, ticket médio por cliente e a taxa de conversão em pedido formalizado (%). Use SEMPRE que o usuário pedir para comparar lives, ver histórico de lives, evolução das lives ou qual live teve melhor desempenho.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "quantidade_lives" => [
                                    "type" => "INTEGER",
                                    "description" => "Quantidade de últimas lives para comparar (padrão: 5, máximo: 15)."
                                ],
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM para filtrar."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_envios_pendentes",
                        "description" => "Lista os pedidos finalizados e pagos que estão aguardando separação, embalagem ou postagem/despacho (sem código de rastreamento ou com envio pendente). Traz número do pedido, cliente, cidade/UF, data do pedido, valor total e status de envio. Use SEMPRE que perguntarem sobre pedidos a enviar, fila de despacho, envios pendentes ou pacotes a postar.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "limite" => [
                                    "type" => "INTEGER",
                                    "description" => "Quantidade máxima de pedidos para listar (padrão: 25, máximo: 50)."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "top_sacolinhas_acumuladas",
                        "description" => "Retorna o ranking dos clientes com maiores sacolinhas em aberto no momento: ordenado pelo maior valor total acumulado em peças ou quantidade de peças, com tempo que a sacolinha está aberta (dias acumulando) e contato. Use SEMPRE que perguntarem quem tem as maiores sacolinhas, quem está acumulando muito ou maiores valores em sacolinhas abertas.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "limite" => [
                                    "type" => "INTEGER",
                                    "description" => "Quantidade de clientes para o ranking (padrão: 20, máximo: 50)."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_clube_mania",
                        "description" => "Retorna o panorama gerencial completo do Clube Mania: quantidade de assinantes ativas, inativas/canceladas, novas assinaturas no mês, arrecadação mensal recorrente estimada (MRR = R$ 50/assinante) e taxa de inadimplência de mensalidades do mês. Use SEMPRE que o usuário perguntar sobre a saúde do Clube Mania, total de assinantes, receita do clube ou inadimplência.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês de competência no formato YYYY-MM (ex: 2026-11). Padrão é o mês atual."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_desapegos_periodo",
                        "description" => "Retorna o resumo das avaliações de desapego e compras de peças para o brechó em um mês: total de lotes/avaliações recebidos, total de peças cadastradas/avaliadas, valor total projetado de venda nas araras e valor total a ser pago às desapegantes (payout). Use SEMPRE que o usuário perguntar sobre desapegos do mês, lotes de desapego, compras de peças de clientes ou valores a pagar para fornecedoras/desapegantes.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-11). Padrão é o mês atual."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "contagem_estoque",
                        "description" => "Retorna a quantidade de peças em um status específico.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "status" => ["type" => "STRING", "description" => "Status: disponivel, loja, sacolinha, vendido, etc"]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_live",
                        "description" => "Retorna o panorama financeiro e operacional completo de lives: faturamento bruto, custo total das peças vendidas (preço de compra), lucro bruto apurado (faturamento - custo), margem de lucro (%), total de peças separadas, clientes distintos e sacolinhas. Use SEMPRE que perguntarem sobre faturamento, lucro, resultado, custo ou desempenho de live(s).",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "data" => ["type" => "STRING", "description" => "Opcional. Data no formato YYYY-MM-DD. Se vazio, analisa a live mais recente."],
                                "quantidade_lives" => ["type" => "INTEGER", "description" => "Opcional. Quantidade de últimas lives para analisar e calcular médias (ex: 5, 10, 20). Padrão é 1."]
                            ]
                        ]
                    ],
                    [
                        "name" => "relatorio_conversao_lives_pedidos",
                        "description" => "Retorna o relatório comparativo de conversão de lives em pedidos: compara o que foi vendido nas lives (total de peças e faturamento bruto) com o quanto disso já virou pedido finalizado (peças, valor e taxa de conversão %) e o quanto ainda está parado em sacolinhas em aberto no mês. Use SEMPRE que o usuário perguntar quanto das lives virou pedido, conversão de live, ou pedir comparativo de live e pedido do mês.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-10). Se vazio, usa o mês atual."
                                ],
                                "live_id" => [
                                    "type" => "INTEGER",
                                    "description" => "Opcional. ID de uma live específica para analisar individualmente."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "status_clube_mensalidades",
                        "description" => "Retorna a lista de assinantes do Clube Mania que já pagaram e os que ainda não pagaram a mensalidade do mês atual.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "itens_sacolinha",
                        "description" => "Lista os itens atualmente na sacolinha de um cliente (pelo ID numérico), incluindo a data que foram adicionados e quantos dias estão parados.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "user_id" => ["type" => "INTEGER", "description" => "ID numérico do cliente"]
                            ],
                            "required" => ["user_id"]
                        ]
                    ],
                    [
                        "name" => "resumo_pedidos_mes",
                        "description" => "Retorna a quantidade de pedidos fechados no mês atual e o valor médio, total, etc.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "resumo_sacolinhas",
                        "description" => "Retorna o resumo completo de sacolinhas do sistema: total de clientes com sacolinhas abertas, quantas estão vencidas (> 31 dias), total de peças nas sacolinhas, total de peças vencidas e o VALOR TOTAL GERAL (em R$) de todas as peças vencidas.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "listar_sacolinhas_em_dia",
                        "description" => "Retorna a lista completa com nome e dados de todos os clientes cujas sacolinhas estão em dia (sem nenhuma peça com mais de 31 dias).",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "listar_sacolinhas_vencidas",
                        "description" => "Retorna o valor total geral de todas as sacolinhas vencidas no sistema e o ranking detalhado dos clientes com maior valor vencido, quantidade de peças, valores e tempo de atraso.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "limite" => ["type" => "INTEGER", "description" => "Quantidade de clientes para retornar no ranking (padrão: 10, máximo: 30)"]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_carteira_clientes",
                        "description" => "Retorna os dados consolidados da Carteira de Clientes: o saldo líquido total da carteira (como no painel), quantidade de clientes com saldo negativo (devedores) e a soma total das dívidas, quantidade com saldo positivo (crédito) e soma dos créditos, e clientes zerados.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "relatorio_orcamento_previsto_realizado",
                        "description" => "Retorna o relatório comparativo de Orçamento Financeiro (Previsto x Realizado) por categoria de receita e despesa para um determinado mês (ex: 2026-09 ou o mês atual se omitido). Identifica com precisão quais itens estouraram o orçamento (despesas fora do previsto), despesas não orçadas realizadas, e receitas abaixo ou acima da meta.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-09). Se vazio, usa o mês atual."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "resumo_orcamento_proporcional",
                        "description" => "Calcula instantaneamente o gasto proporcional de uma categoria de despesa (especialmente 'Pro labore' / Pró-labore) em relação ao dia atual do mês. Retorna o valor orçado para o mês, o dia atual, percentual decorrido do mês, valor que deveria ter sido gasto proporcionalmente até hoje, valor real pago até o momento, diferença (se está economizando ou estourando o ritmo) e saldo restante.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "categoria" => [
                                    "type" => "STRING",
                                    "description" => "Nome ou termo da categoria de despesa (ex: 'Pro labore', padrão é 'Pro labore')"
                                ],
                                "periodo" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Mês no formato YYYY-MM (ex: 2026-09). Padrão é o mês atual."
                                ]
                            ]
                        ]
                    ],
                    [
                        "name" => "memorizar_regra_ou_preferencia",
                        "description" => "Grava permanentemente uma nova regra de negócio, preferência do usuário ou atalho na base de conhecimento (KnowledgeBase) do sistema. O conhecimento salvo aqui fica gravado no banco de dados e ativo para sempre no prompt do sistema em todas as conversas futuras. Chame SEMPRE que o usuário disser 'grava aí', 'memorize', 'quando eu perguntar X responda Y', etc.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "titulo" => [
                                    "type" => "STRING",
                                    "description" => "Título descritivo da regra, preferência ou atalho (ex: 'Atalho: Como tá o prolabore?')"
                                ],
                                "conteudo" => [
                                    "type" => "STRING",
                                    "description" => "O texto ou instrução detalhada que o usuário pediu para memorizar"
                                ],
                                "categoria" => [
                                    "type" => "STRING",
                                    "description" => "Opcional. Categoria (ex: 'atalhos', 'preferencias', 'regras_negocio')"
                                ]
                            ],
                            "required" => ["titulo", "conteudo"]
                        ]
                    ],
                    [
                        "name" => "consultar_regras_memorizadas",
                        "description" => "Consulta todas as regras, atalhos e preferências ativas gravadas na base de conhecimento (KnowledgeBase) permanente do sistema.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "consultar_codigo_controller",
                        "description" => "Lê e analisa o código-fonte PHP real de qualquer Controller ou Service do sistema (ex: 'DreController', 'FluxoCaixaController', 'AvaliacaoController', 'OrcamentoController', 'ConciliacaoController', 'SacolinhaVencidaController', etc.). USE SEMPRE que o usuário perguntar sobre indicadores, relatórios, cálculos ou regras de qualquer tela do sistema, para ver as fórmulas, filtros (WHERE) e regras exatas que o sistema utiliza antes de consultar o banco.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "controller_ou_termo" => [
                                    "type" => "STRING",
                                    "description" => "Nome do controller ou assunto (ex: 'DreController', 'fluxo_caixa', 'avaliacao', 'conciliacao', 'orcamento', 'vencimento', 'carteira', 'pedidos')"
                                ]
                            ],
                            "required" => ["controller_ou_termo"]
                        ]
                    ],
                    [
                        "name" => "consultar_memoria_sql",
                        "description" => "Busca na sua memória de longo prazo se você já aprendeu alguma query SQL para um assunto específico. Sempre chame isso antes de tentar adivinhar tabelas.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => (object)[]
                        ]
                    ],
                    [
                        "name" => "salvar_memoria_sql",
                        "description" => "Salva uma query SQL validada na sua memória para uso futuro.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "assunto" => ["type" => "STRING", "description" => "O que essa query resolve? Ex: ticket medio do mes, total de assinantes, etc"],
                                "query_sql" => ["type" => "STRING", "description" => "A query SQL exata e funcional"]
                            ],
                            "required" => ["assunto", "query_sql"]
                        ]
                    ],
                    [
                        "name" => "mapear_modulo_sistema",
                        "description" => "Quando precisar fazer consultas SQL no banco, chame esta ferramenta primeiro informando o módulo (financeiro, clube, lives, estoque, clientes). Ela retorna as regras de negócio, tabelas principais, colunas e relacionamentos daquele setor para você não errar a query.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "modulo" => ["type" => "STRING", "description" => "Nome do módulo: financeiro, clube, lives, estoque, clientes"]
                            ],
                            "required" => ["modulo"]
                        ]
                    ],
                    [
                        "name" => "executar_query_select",
                        "description" => "Executa uma query SQL SELECT no banco de dados da empresa. REGRAS CRÍTICAS MYSQL 8: NUNCA use 'LIMIT' dentro de cláusula 'IN (...)'. Em vez disso, faça JOIN com subquery derivada: `JOIN (SELECT id FROM lives ORDER BY data DESC LIMIT N) ult ON s.live_id = ult.id` ou busque os IDs primeiro. Data de live é a coluna `data`.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "query" => ["type" => "STRING", "description" => "A query SQL (ex: SELECT s.id, u.name, SUM(s.price*s.quantity) FROM sacolinhas s JOIN users u ON s.user_id = u.id JOIN (SELECT id FROM lives ORDER BY data DESC LIMIT 3) ult ON s.live_id = ult.id GROUP BY s.user_id, u.name)"]
                            ],
                            "required" => ["query"]
                        ]
                    ],
                    [
                        "name" => "criar_ferramenta_dinamica",
                        "description" => "Registra permanentemente uma nova ferramenta autônoma no banco de dados. USE SEMPRE que você deduzir ou validar uma nova query SQL para responder a uma pergunta do usuário que não tinha ferramenta pronta. A query deve ser SELECT parametrizada com :nome_parametro.",
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => [
                                "nome" => ["type" => "STRING", "description" => "Identificador único em snake_case (ex: listar_desapegos_aprovados, ranking_vendas_por_marca)"],
                                "descricao" => ["type" => "STRING", "description" => "Explicação clara do que a ferramenta faz e quando deve ser chamada"],
                                "modulo_area" => ["type" => "STRING", "description" => "Área do sistema (comercial, estoque, financeiro, clube, clientes)"],
                                "parametros_json" => ["type" => "STRING", "description" => "JSON com os parâmetros opcionais (ex: {\"limite\": {\"type\": \"integer\", \"description\": \"Quantidade máxima\"}}). Se não tiver, envie '{}'"],
                                "sql_template" => ["type" => "STRING", "description" => "Query SQL SELECT exata, usando binds :nome_parametro para filtros"],
                                "exemplo_pergunta" => ["type" => "STRING", "description" => "Exemplo de pergunta do usuário que essa ferramenta resolve"]
                            ],
                            "required" => ["nome", "descricao", "sql_template"]
                        ]
                    ]
                ]
            ]
        ];

        // Carrega Ferramentas Dinâmicas Autônomas criadas pelo próprio Severino (LATM)
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('severino_dynamic_tools')) {
                $dynamicTools = \App\Models\SeverinoDynamicTool::where('ativo', true)->get();
                foreach ($dynamicTools as $dTool) {
                    $dParams = $dTool->parametros ?? [];
                    $props = [];
                    $required = [];
                    foreach ($dParams as $pKey => $pDef) {
                        $props[$pKey] = [
                            "type" => strtoupper($pDef["type"] ?? "STRING"),
                            "description" => $pDef["description"] ?? ""
                        ];
                        if (!empty($pDef["required"])) {
                            $required[] = $pKey;
                        }
                    }
                    $tools[0]["functionDeclarations"][] = [
                        "name" => $dTool->nome,
                        "description" => $dTool->descricao,
                        "parameters" => [
                            "type" => "OBJECT",
                            "properties" => empty($props) ? (object)[] : $props,
                            "required" => $required
                        ]
                    ];
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning("Erro ao carregar ferramentas dinâmicas: " . $e->getMessage());
        }

        $groqKey = config('services.groq.api_key') ?: env('GROQ_API_KEY', '');
        $geminiKey = config('services.gemini.paid_api_key') ?: env('GEMINI_PAID_API_KEY', config('services.gemini.api_key') ?: env('GEMINI_API_KEY', ''));

        if (empty($groqKey) && empty($geminiKey)) {
            return "Chave da API de IA (Gemini ou Groq) não configurada.";
        }

        // Converte as ferramentas do formato Gemini para o formato OpenAI/Groq
        $groqTools = [];
        foreach ($tools[0]["functionDeclarations"] as $func) {
            $properties = $func["parameters"]["properties"] ?? [];
            $mappedProperties = [];
            
            foreach ($properties as $key => $prop) {
                $mappedProperties[$key] = [
                    "type" => strtolower($prop["type"]),
                    "description" => $prop["description"] ?? ""
                ];
            }
            
            $groqTools[] = [
                "type" => "function",
                "function" => [
                    "name" => $func["name"],
                    "description" => $func["description"],
                    "parameters" => [
                        "type" => "object",
                        "properties" => empty($mappedProperties) ? (object)[] : $mappedProperties,
                        "required" => $func["parameters"]["required"] ?? []
                    ]
                ]
            ];
        }

        $messages = [];
        $messages[] = [
            "role" => "system",
            "content" => $systemInstruction
        ];

        $recent = array_slice($history, max(0, count($history) - 3)); 
        foreach ($recent as $msg) {
            $rawText = $msg["text"] ?? $msg["message"] ?? "";
            
            // FILTRO DE ALUCINAÇÃO: Não envia mensagens de erro sistêmico do próprio Severino para a IA,
            // senão a IA acha que é um padrão e começa a repetir o erro como se fosse a resposta dela!
            if ($msg["role"] === "assistant" || $msg["role"] === "model") {
                if (str_contains($rawText, "Todos os provedores configurados falharam") || 
                    str_contains($rawText, "Operei ferramentas demais. Parando loop.") ||
                    str_contains($rawText, "Erro de conexão com o servidor.") ||
                    str_contains($rawText, "demorou mais que o esperado") ||
                    str_contains($rawText, "não há uma consulta pendente") ||
                    str_contains($rawText, "Pausa técnica!")) {
                    continue; // Pula essa mensagem
                }
            }
            
            $maxLen = ($msg["role"] === "assistant" || $msg["role"] === "model") ? 300 : 400;
            $truncatedText = mb_strlen($rawText) > $maxLen ? mb_substr($rawText, 0, $maxLen) . "..." : $rawText;
            $messages[] = [
                "role" => $msg["role"] === "assistant" || $msg["role"] === "model" ? "assistant" : "user",
                "content" => $truncatedText
            ];
        }

        // Resgata a última mensagem do assistente para análise de feedback e anti-repetição
        $lastAssistantMsg = null;
        for ($k = count($history) - 1; $k >= 0; $k--) {
            $r = $history[$k]['role'] ?? '';
            if ($r === 'assistant' || $r === 'model') {
                $txtCandidate = trim($history[$k]['text'] ?? $history[$k]['message'] ?? '');
                if ($txtCandidate !== "") {
                    $lastAssistantMsg = $txtCandidate;
                    break;
                }
            }
        }

        // Análise de feedback corretivo ou de dúvida do usuário
        $feedbackInstruction = null;
        if ($lastAssistantMsg) {
            $isComplaintOrClarification = preg_match('/(já falou|ja falou|não foi isso|nao foi isso|tá falando de|ta falando de|você disse|voce disse|errado|não é isso|nao e isso|quero saber é|quero saber e|quantos lançamentos|quantos lancamentos)/iu', $userPrompt);
            $isFormulaOrRule = preg_match('/(faça o calculo|faca o calculo|calcule|menos o preço|menos o preco|preço de venda|preco de venda|custo de compra|preço de compra|preco de compra|fórmula|formula)/iu', $userPrompt);

            if ($isComplaintOrClarification) {
                $feedbackInstruction = "[AVALIAÇÃO DO FEEDBACK DO USUÁRIO]: O usuário contestou ou pediu esclarecimento sobre sua resposta anterior ('" . mb_substr($lastAssistantMsg, 0, 150) . "...'). NUNCA repita a mesma resposta anterior! Se a pergunta envolver conceitos distintos (ex: sincronização de extrato bancário vs conciliação de lançamentos), consulte as duas coisas no banco ou explique as opções e pergunte ao usuário exatamente o que ele deseja que você procure.";
            } elseif ($isFormulaOrRule) {
                $feedbackInstruction = "[ENSINAMENTO DE REGRA PELO USUÁRIO]: O usuário está te ensinando como calcular ou onde buscar a informação! É TERMINANTEMENTE PROIBIDO pedir números ou valores ao usuário. Use 'mapear_modulo_sistema' e 'executar_query_select' para consultar o banco e calcular o resultado. Em seguida, chame 'criar_ferramenta_dinamica' para gravar este aprendizado no catálogo de ferramentas autônomas.";
            }
        }

        if ($feedbackInstruction) {
            $messages[] = [
                "role" => "system",
                "content" => $feedbackInstruction
            ];
        }

        $messages[] = [
            "role" => "user",
            "content" => $userPrompt
        ];
        $payload = [
            "messages" => $messages,
            "tools" => $groqTools,
            "tool_choice" => "auto",
            "temperature" => 0.2,
            "max_tokens" => 3500
        ];

        $providersToTry = [];

        // 1. Google Gemini (Prioridade 1: Modelos modernos com 1M+ contexto, alta capacidade de raciocínio e alta taxa de requisições com chave paga)
        if (!empty($geminiKey)) {
            if (!\Illuminate\Support\Facades\Cache::has('gemini_model_exhausted_' . md5('gemini-3.5-flash-lite'))) {
                $providersToTry[] = [
                    "url" => "https://generativelanguage.googleapis.com/v1beta/openai/chat/completions",
                    "key" => $geminiKey,
                    "model" => "gemini-3.5-flash-lite",
                    "name" => "Google Gemini 3.5 Flash Lite",
                    "default_score" => 46,
                    "timeout" => 10
                ];
            }
            if (!\Illuminate\Support\Facades\Cache::has('gemini_model_exhausted_' . md5('gemini-2.5-flash'))) {
                $providersToTry[] = [
                    "url" => "https://generativelanguage.googleapis.com/v1beta/openai/chat/completions",
                    "key" => $geminiKey,
                    "model" => "gemini-2.5-flash",
                    "name" => "Google Gemini 2.5 Flash",
                    "default_score" => 45,
                    "timeout" => 12
                ];
            }
            if (!\Illuminate\Support\Facades\Cache::has('gemini_model_exhausted_' . md5('gemini-flash-latest'))) {
                $providersToTry[] = [
                    "url" => "https://generativelanguage.googleapis.com/v1beta/openai/chat/completions",
                    "key" => $geminiKey,
                    "model" => "gemini-flash-latest",
                    "name" => "Google Gemini Flash Latest",
                    "default_score" => 44,
                    "timeout" => 12
                ];
            }
            if (!\Illuminate\Support\Facades\Cache::has('gemini_model_exhausted_' . md5('gemini-3.1-flash-lite'))) {
                $providersToTry[] = [
                    "url" => "https://generativelanguage.googleapis.com/v1beta/openai/chat/completions",
                    "key" => $geminiKey,
                    "model" => "gemini-3.1-flash-lite",
                    "name" => "Google Gemini 3.1 Flash Lite",
                    "default_score" => 43,
                    "timeout" => 10
                ];
            }
            if (!\Illuminate\Support\Facades\Cache::has('gemini_model_exhausted_' . md5('gemini-3.5-flash'))) {
                $providersToTry[] = [
                    "url" => "https://generativelanguage.googleapis.com/v1beta/openai/chat/completions",
                    "key" => $geminiKey,
                    "model" => "gemini-3.5-flash",
                    "name" => "Google Gemini 3.5 Flash",
                    "default_score" => 42,
                    "timeout" => 10
                ];
            }
        }

        // 2. Groq (Prioridade 2: Fallback Ultrarrápido ~250ms a 700ms via LPU)
        if (!empty($groqKey)) {
            $providersToTry[] = [
                "url" => "https://api.groq.com/openai/v1/chat/completions",
                "key" => $groqKey,
                "model" => "openai/gpt-oss-20b",
                "name" => "Groq GPT OSS 20B",
                "default_score" => 35,
                "timeout" => 8
            ];
            $providersToTry[] = [
                "url" => "https://api.groq.com/openai/v1/chat/completions",
                "key" => $groqKey,
                "model" => "qwen/qwen3.8-27b",
                "name" => "Groq Qwen 27B",
                "default_score" => 34,
                "timeout" => 8
            ];
            $providersToTry[] = [
                "url" => "https://api.groq.com/openai/v1/chat/completions",
                "key" => $groqKey,
                "model" => "openai/gpt-oss-120b",
                "name" => "Groq GPT OSS 120B",
                "default_score" => 33,
                "timeout" => 10
            ];
        }

        // 3. OpenRouter (Apenas se tiver saldo e não estiver desativado por 402)
        $orKey = config('services.openrouter.api_key') ?: env('OPENROUTER_API_KEY', '');
        if (!empty($orKey) && !\Illuminate\Support\Facades\Cache::has('openrouter_disabled_402')) {
            $providersToTry[] = [
                "url" => "https://openrouter.ai/api/v1/chat/completions",
                "key" => $orKey,
                "model" => "meta-llama/llama-3.3-70b-instruct",
                "name" => "OpenRouter Llama 3.3 70B",
                "default_score" => 5
            ];
            $providersToTry[] = [
                "url" => "https://openrouter.ai/api/v1/chat/completions",
                "key" => $orKey,
                "model" => "mistralai/mistral-large-2407",
                "name" => "OpenRouter Mistral Large",
                "default_score" => 4
            ];
            $providersToTry[] = [
                "url" => "https://openrouter.ai/api/v1/chat/completions",
                "key" => $orKey,
                "model" => "deepseek/deepseek-chat",
                "name" => "OpenRouter DeepSeek Chat",
                "default_score" => 4
            ];
        }

        // Carrega pontuação do cache (inicia com default_score de cada provedor)
        foreach ($providersToTry as &$p) {
            $p['score'] = \Illuminate\Support\Facades\Cache::get("ai_score_" . md5($p['name']), $p['default_score'] ?? 10);
        }
        unset($p);
        
        $startTime = microtime(true);
        $executedDataTools = [];

        for ($i = 0; $i < 10; $i++) { // Loop das ferramentas aumentado para 10 porque agora é super rápido com o cache
            
            // Se estiver em modo continue e já rodou 2 ferramentas, force tool_choice = 'none' para obrigar a síntese final
            if ($isContinue && $i >= 2) {
                $payload["tool_choice"] = "none";
            }

            // Controle anti-timeout do Nginx (300s) e PHP (120s). Se já passaram 85 segundos, forçamos a pausa amigável!
            if (microtime(true) - $startTime > 85) {
                Log::warning("Tempo de execução limite atingido (85s). Forçando pausa técnica para evitar Nginx 504.");
                break;
            }

            $choice = null;
            
            for ($attempt = 0; $attempt < 3; $attempt++) {
                
                // Se todos os provedores estiverem com score negativo (penalizados), reseta para evitar paralisia
                $maxScore = !empty($providersToTry) ? max(array_column($providersToTry, 'score')) : -1;
                if ($maxScore < 0) {
                    foreach ($providersToTry as &$p) {
                        $p['score'] = $p['default_score'] ?? 10;
                        \Illuminate\Support\Facades\Cache::forget("ai_score_" . md5($p['name']));
                    }
                    unset($p);
                }

                // Ordena os provedores pelo score (do maior para o menor)
                usort($providersToTry, function ($a, $b) {
                    return $b['score'] <=> $a['score'];
                });
                
                foreach ($providersToTry as &$provider) {
                    
                    // Checa anti-timeout dentro do loop de provedores também!
                    if (microtime(true) - $startTime > 85) {
                        \Illuminate\Support\Facades\Log::warning("Tempo limite 85s atingido dentro do loop de provedores. Forçando pausa amigável.");
                        if ($sessionId && \Illuminate\Support\Facades\Cache::has('severino_scratchpad_' . $sessionId)) {
                            $pauseCount = (int) \Illuminate\Support\Facades\Cache::get('severino_pause_count_' . $sessionId, 0) + 1;
                            if ($pauseCount >= 2 || $isContinue) {
                                $scratch = \Illuminate\Support\Facades\Cache::get('severino_scratchpad_' . $sessionId, '');
                                \Illuminate\Support\Facades\Cache::forget('severino_scratchpad_' . $sessionId);
                                \Illuminate\Support\Facades\Cache::forget('severino_pause_count_' . $sessionId);
                                return $this->forceFinalAnswerFromScratchpad($scratch, $lastUserPrompt ?? $userPrompt);
                            }
                            \Illuminate\Support\Facades\Cache::put('severino_pause_count_' . $sessionId, $pauseCount, now()->addMinutes(15));
                            return "Pausa técnica! 😅 Fiz várias consultas pesadas no banco de dados e atingi o limite de segurança do servidor para não deixá-lo lento. Já salvei tudo o que descobri até agora na minha 'Prancheta'. Por favor, apenas digite **'continue'** para eu retomar a pesquisa exatamente de onde parei e te dar a resposta final!";
                        }
                        return "Operei ferramentas demais. Parando loop.";
                    }

                    $payloadToSend = $payload;
                    $payloadToSend["model"] = $provider["model"];
                    $cacheKey = "ai_score_" . md5($provider['name']);

                    // Se for Gemini e houver tool_calls ou resultados de ferramentas no histórico,
                    // sanitiza convertendo para mensagens de texto limpas (user/assistant) para o Gemini.
                    // Isso evita o erro 400 "Function call is missing a thought_signature" do Gemini v1beta,
                    // preservando 100% dos dados apurados e mantendo as ferramentas ativas para novas consultas!
                    if (str_contains($provider["url"], "generativelanguage.googleapis.com")) {
                        $hasToolHistory = false;
                        foreach ($payloadToSend["messages"] as $m) {
                            if (($m["role"] ?? "") === "tool" || !empty($m["tool_calls"])) {
                                $hasToolHistory = true;
                                break;
                            }
                        }
                        if ($hasToolHistory) {
                            $sanitizedGeminiMessages = [];
                            foreach ($payloadToSend["messages"] as $m) {
                                if (($m["role"] ?? "") === "tool") {
                                    $toolName = $m["name"] ?? "ferramenta";
                                    $sanitizedGeminiMessages[] = [
                                        "role" => "user",
                                        "content" => "[DADOS DA CONSULTA '{$toolName}']:\n{$m['content']}\n\nAnalise esses dados apurados e formule a resposta final completa e formatada em Markdown, ou chame novas ferramentas se ainda faltar alguma informação."
                                    ];
                                } elseif (!empty($m["tool_calls"])) {
                                    $sanitizedGeminiMessages[] = [
                                        "role" => "assistant",
                                        "content" => ""
                                    ];
                                } else {
                                    $sanitizedGeminiMessages[] = $m;
                                }
                            }
                            $payloadToSend["messages"] = $sanitizedGeminiMessages;
                        }
                    }

                    // Ajuste de max_tokens específico por provedor (Groq tem limite severo de OTPM de 1000 tokens no plano gratuito, Gemini suporta milhares)
                    if (str_contains($provider["url"], "api.groq.com")) {
                        $payloadToSend["max_tokens"] = 900;
                    } else {
                        $payloadToSend["max_tokens"] = 3500;
                    }

                    // Se for Groq e o payload for muito extenso (limite de 8.500 tokens do plano gratuito do Groq),
                    // pula o Groq para não disparar 413/429
                    if (str_contains($provider["url"], "api.groq.com")) {
                        $approxTokens = mb_strlen(json_encode($payloadToSend)) / 3.8;
                        if ($approxTokens > 8500) {
                            continue;
                        }
                    }

                    // Se não for Gemini, remove o campo proprietário 'extra_content' das mensagens e tool_calls para evitar erro de schema no Groq/OpenRouter
                    if (!str_contains($provider["url"], "generativelanguage.googleapis.com")) {
                        foreach ($payloadToSend["messages"] as &$m) {
                            unset($m["extra_content"]);
                            if (!empty($m["tool_calls"])) {
                                foreach ($m["tool_calls"] as &$tc) {
                                    unset($tc["extra_content"]);
                                }
                                unset($tc);
                            }
                        }
                        unset($m);
                    }

                    try {
                        $headers = [
                            "Authorization" => "Bearer " . $provider["key"],
                            "Content-Type" => "application/json",
                            "User-Agent" => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
                            "HTTP-Referer" => "https://minhamania.net",
                            "X-Title" => "Controle Sacolinhas"
                        ];

                        $response = Http::withHeaders($headers)
                            ->timeout($provider['timeout'] ?? 10)
                            ->post($provider["url"], $payloadToSend);

                        if ($response->successful()) {
                            $data = $response->json();
                            $choiceCandidate = $data["choices"][0] ?? null;
                            $msgCandidate = $choiceCandidate["message"] ?? [];
                            $hasTools = !empty($msgCandidate["tool_calls"]);
                            $hasTxt = trim((string)($msgCandidate["content"] ?? "")) !== "" || trim((string)($msgCandidate["reasoning"] ?? "")) !== "";

                            if ($choiceCandidate && ($hasTools || $hasTxt)) {
                                // SUCESSO: Aumenta a pontuação em 1 (máximo 35)
                                $provider['score'] = min($provider['score'] + 1, 35);
                                \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(15));
                                $choice = $choiceCandidate;
                                break 2; // Sucesso, sai do loop provedores e attempts
                            }

                            // 200 OK mas retornou content vazio e sem ferramentas:
                            $provider['score'] = max($provider['score'] - 5, -30);
                            \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(15));
                            Log::warning("Provedor {$provider['name']} retornou 200 OK mas resposta vazia (sem content e sem tool_calls). Tentando próximo.");
                            continue;
                        }

                        if ($response->status() == 402) {
                            // Saldo insuficiente no OpenRouter
                            \Illuminate\Support\Facades\Cache::put('openrouter_disabled_402', true, now()->addHours(1));
                            $provider['score'] = -50;
                            \Illuminate\Support\Facades\Cache::put($cacheKey, -50, now()->addHours(1));
                            Log::warning("Provedor {$provider['name']} sem créditos (402). Desativando por 1 hora.");
                            continue;
                        }

                        if ($response->status() == 429 || $response->status() == 413) {
                            $body = $response->body();
                            // Se for rate limit momentâneo (ex: Gemini pedindo 500ms), esperamos brevemente
                            if (preg_match('/retry in (\d+(?:\.\d+)?)\s*(s|ms)/i', $body, $matches)) {
                                $waitVal = (float) $matches[1];
                                $unit = strtolower($matches[2]);
                                $waitSec = ($unit === 'ms') ? ($waitVal / 1000.0) : $waitVal;
                                if ($waitSec <= 1.5) {
                                    usleep((int)($waitSec * 1000000) + 100000); // espera o tempo exato + 100ms
                                    // Tenta mais uma vez o mesmo provedor
                                    $retryResp = Http::withHeaders($headers)->timeout(12)->post($provider["url"], $payload);
                                    if ($retryResp->successful()) {
                                        $data = $retryResp->json();
                                        $retryCandidate = $data["choices"][0] ?? null;
                                        $retryMsg = $retryCandidate["message"] ?? [];
                                        $retryTools = !empty($retryMsg["tool_calls"]);
                                        $retryTxt = trim((string)($retryMsg["content"] ?? "")) !== "" || trim((string)($retryMsg["reasoning"] ?? "")) !== "";
                                        if ($retryCandidate && ($retryTools || $retryTxt)) {
                                            $choice = $retryCandidate;
                                            break 2;
                                        }
                                    }
                                }
                            }

                            // Se for esgotamento de cota diária do modelo (ex: Free Tier do Google)
                            if (str_contains($body, 'RESOURCE_EXHAUSTED') || str_contains($body, 'GenerateRequestsPerDay') || str_contains($body, 'exceeded your current quota')) {
                                \Illuminate\Support\Facades\Cache::put('gemini_model_exhausted_' . md5($provider['model']), true, now()->addMinutes(30));
                                $provider['score'] = -50;
                                \Illuminate\Support\Facades\Cache::put($cacheKey, -50, now()->addMinutes(30));
                                Log::warning("Provedor {$provider['name']} esgotou a cota do modelo ({$provider['model']}). Desativando por 30 minutos.");
                                continue;
                            }

                            // RATE LIMIT: Punição moderada, perde 5 pontos (mínimo -30)
                            $provider['score'] = max($provider['score'] - 5, -30);
                            \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(15));
                            
                            Log::warning("Rate Limit/Too Large no provedor {$provider['name']} ({$response->status()}). Novo score: {$provider['score']} | Erro: {$response->body()}");
                            continue; // Tenta o PRÓXIMO provedor imediatamente
                        }
                        
                        if ($response->status() == 503) {
                            $provider['score'] = max($provider['score'] - 2, 10);
                            \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(5));
                            Log::warning("Provedor {$provider['name']} com alta demanda no Google (503). Reduzindo score temporariamente.");
                            continue;
                        }

                        // OUTRO ERRO
                        $provider['score'] = max($provider['score'] - 5, -30);
                        \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(15));
                        Log::error("Provedor {$provider['name']} falhou com status {$response->status()}. Novo score: {$provider['score']} | Erro: {$response->body()}");
                    } catch (\Exception $e) {
                        // TIMEOUT OU FALHA DE REDE (Pior cenário, gasta o tempo do usuário!)
                        $provider['score'] = max($provider['score'] - 10, -30);
                        \Illuminate\Support\Facades\Cache::put($cacheKey, $provider['score'], now()->addMinutes(15));
                        Log::error("Erro no provedor {$provider['name']}: " . $e->getMessage());
                    }
                }
                unset($provider);
                
                // Se rodou todos os provedores e deram rate limit/erro, esperamos 4s para a janela de tokens (Groq TPM) reabrir
                sleep(4);
            }

            if (!$choice) {
                \Illuminate\Support\Facades\Log::error("SEVERINO DEBUG: Todos os provedores falharam. Score Array: " . json_encode($providersToTry) . " | Payload: " . json_encode($payload));
                return "Todos os provedores configurados falharam ou atingimos o limite de tentativas (Rate Limit).";
            }

            $message = $choice["message"] ?? [];

            // Limpa campos não padrão (como 'reasoning' do Nemotron) para não quebrar outros modelos na próxima iteração
            $sanitizedMessage = [
                "role" => $message["role"] ?? "assistant",
                "content" => $message["content"] ?? ""
            ];
            if (!empty($message["tool_calls"])) {
                $sanitizedMessage["tool_calls"] = $message["tool_calls"];
            }
            if (!empty($message["extra_content"])) {
                $sanitizedMessage["extra_content"] = $message["extra_content"];
            }

            // Adiciona a resposta da IA no histórico para o próximo round
            $payload["messages"][] = $sanitizedMessage;

            if (!empty($message["tool_calls"])) {
                foreach ($message["tool_calls"] as $toolCall) {
                    $name = $toolCall["function"]["name"];
                    $args = json_decode($toolCall["function"]["arguments"], true) ?? [];
                    Log::info("Severino chamando ferramenta: {$name}", $args);
                    
                    $resultado = $this->executeTool($name, $args);
                    $resumoDoResultado = $this->prepareToolContent($name, $resultado, $userPrompt);

                    // Registra ferramentas que retornam dados reais de negócio
                    if (!in_array($name, ['mapear_modulo_sistema', 'consultar_codigo_controller', 'consultar_memoria_sql', 'memorizar_regra_ou_preferencia', 'criar_ferramenta_dinamica']) && empty($resultado['erro'])) {
                        $executedDataTools[] = $name;
                    }

                    // Incentivo LATM: se rodou SQL SELECT com sucesso, estimula a resposta direta
                    if ($name === 'executar_query_select' && empty($resultado['erro'])) {
                        $resumoDoResultado .= "\n\n[INSTRUÇÃO CRÍTICA DO SISTEMA]: Query executada com sucesso! Você DEVE formular e entregar a resposta final completa e formatada em Markdown diretamente ao usuário com todos os dados apurados. NUNCA fale em texto que você vai registrar ou criar ferramentas dinâmicas antes de responder. Entregue os dados solicitados pelo usuário primeiro!";
                    }

                    // Incentivo para auditoria de saldo bancário: entrega o diagnóstico completo imediatamente
                    if ($name === 'auditar_divergencia_saldo_conta' && empty($resultado['erro'])) {
                        $resumoDoResultado .= "\n\n[INSTRUÇÃO CRÍTICA DO SISTEMA]: Auditoria de saldo executada com sucesso! Você DEVE formular e entregar a resposta final completa e formatada em Markdown diretamente ao usuário agora, apresentando o saldo do sistema, o saldo real, a diferença exata e o diagnóstico da transação responsável pela divergência. NUNCA pergunte 'se o usuário gostaria' de investigar mais ou peça 'sinal verde'. Entregue a conclusão e a explicação agora!";
                    }

                    // Incentivo para pagamentos de fornecedores: entrega a tabela completa imediatamente
                    if ($name === 'listar_pagamentos_fornecedores' && empty($resultado['erro'])) {
                        $resumoDoResultado .= "\n\n[INSTRUÇÃO CRÍTICA DO SISTEMA]: Pagamentos obtidos com sucesso! Você DEVE formular e entregar a tabela completa em Markdown diretamente ao usuário agora, ordenada do maior para o menor valor e com o totalizador da soma ao final. Não chame ferramentas adicionais.";
                    }

                    // Incentivo para ferramentas da suíte de gestão executiva
                    if (in_array($name, ['resumo_fluxo_caixa_mes', 'historico_categoria_financeira', 'listar_contas_a_receber', 'comparativo_lives_recentes', 'resumo_envios_pendentes', 'top_sacolinhas_acumuladas', 'resumo_clube_mania', 'resumo_desapegos_periodo']) && empty($resultado['erro'])) {
                        $resumoDoResultado .= "\n\n[INSTRUÇÃO CRÍTICA DO SISTEMA]: Dados apurados com sucesso! Você DEVE formular e entregar a resposta final completa e formatada em Markdown diretamente ao usuário agora (com tabelas e totalizadores quando aplicável). Não chame ferramentas adicionais e não invente dados fictícios.";
                    }

                    // Bloqueio de parada prematura no mapeamento de módulo ou consulta de código:
                    if ($name === 'mapear_modulo_sistema' || $name === 'consultar_codigo_controller') {
                        $resumoDoResultado .= "\n\n[INSTRUÇÃO CRÍTICA DO SISTEMA]: Os dados acima são APENAS o mapa estrutural e regras do código. Você AINDA NÃO TEM os dados do banco! Você DEVE OBRIGATORIAMENTE chamar 'executar_query_select' para buscar os registros reais no banco antes de formular a resposta para o usuário. É TERMINANTEMENTE PROIBIDO responder ao usuário ou inventar nomes/valores de clientes fictícios antes de consultar o banco!";
                    }
                    
                    // Salva na memória de rascunho caso o loop seja interrompido (timeout/limite)
                    if ($sessionId) {
                        $scratchpad = \Illuminate\Support\Facades\Cache::get('severino_scratchpad_' . $sessionId, "");
                        $scratchpad .= "\n- Ferramenta '{$name}' chamada com argumentos: " . json_encode($args, JSON_UNESCAPED_UNICODE) . "\nResultado: {$resumoDoResultado}\n";
                        \Illuminate\Support\Facades\Cache::put('severino_scratchpad_' . $sessionId, $scratchpad, now()->addMinutes(60));
                    }

                    $payload["messages"][] = [
                        "role" => "tool",
                        "tool_call_id" => $toolCall["id"],
                        "name" => $name,
                        "content" => $resumoDoResultado
                    ];
                }
                // Como houve chamada de ferramenta, o loop $i continua para enviar o resultado
                continue;
            }

            // Se não chamou ferramenta, é a resposta final.
            $finalText = trim((string) ($message["content"] ?? ""));
            
            // Se o modelo só gerou "reasoning" (pensamento em voz alta) e esqueceu do content, forçamos um turno rápido
            if ($finalText === "" && !empty($message["reasoning"])) {
                if ($i < 8) {
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "Agora formule e entregue a resposta final completa e formatada em Markdown com base no que você concluiu."
                    ];
                    continue;
                }
            }

            // 1. TRAVA DE AUTONOMIA: Impede o modelo de pedir dados de negócio/banco ao usuário
            if ($finalText !== "" && $i < 7) {
                $pedeDadosAoUsuario = preg_match('/(\b(me informe|precisamos saber|qual|informe|me diga|qual o|qual é o)\s+(custo|preço de compra|faturamento|saldo|valor gasto|despesa)|não (tenho|possuo) (acesso aos?|os?) (custos?|preços?|dados?)|custo associado a ela|se você souber[,\s]+por exemplo[,\s]+o custo)/iu', $finalText);
                
                if ($pedeDadosAoUsuario) {
                    \Illuminate\Support\Facades\Log::warning("Severino tentou pedir dados ao usuário ('{$finalText}'). Interceptando e forçando ReAct autônomo na iteração {$i}.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - TRAVA DE AUTONOMIA]: É TERMINANTEMENTE PROIBIDO pedir dados, custos, preços de compra, despesas ou faturamento ao usuário! O usuário é o operador e esses dados devem ser apurados no banco de dados.\n" .
                                     "1. O custo das peças está na tabela `items` (coluna `custo`), e os preços na tabela `sacolinhas` (coluna `price`).\n" .
                                     "2. Use 'mapear_modulo_sistema' ou 'executar_query_select' AGORA para consultar diretamente os dados e calcular o que foi pedido.\n" .
                                     "3. Se você não souber onde encontrar a informação ou se houver critérios ambíguos, pergunte ao usuário exatamente o que ele deseja que você procure dentre as opções reais do sistema, mas NUNCA peça para ele calcular ou te fornecer números de banco!"
                    ];
                    continue;
                }

                // 2. TRAVA ANTI-REPETIÇÃO: Impede de repetir a mesma resposta anterior
                if (!empty($lastAssistantMsg) && mb_strlen($lastAssistantMsg) > 20) {
                    similar_text($finalText, $lastAssistantMsg, $similarity);
                    if ($similarity > 65) {
                        \Illuminate\Support\Facades\Log::warning("Severino tentou repetir a resposta anterior ({$similarity}% similar). Interceptando na iteração {$i}.");
                        $payload["messages"][] = [
                            "role" => "user",
                            "content" => "[SISTEMA - ANTI-REPETIÇÃO]: Você está repetindo a mesma resposta da mensagem anterior ('{$lastAssistantMsg}'). Se o usuário pediu atualização, busque os dados mais recentes no banco via 'executar_query_select'. NUNCA repita a frase anterior e NUNCA mencione este aviso interno de sistema ao usuário!"
                        ];
                        continue;
                    }
                }

                // 3. AUTO-EXECUÇÃO DE SQL GERADO NO TEXTO: Se o modelo gerou bloco de SQL SELECT no markdown em vez de tool_call
                if (preg_match('/```sql\s*(SELECT\s+[\s\S]+?)\s*```/i', $finalText, $sqlMatch)) {
                    $extractedSql = trim($sqlMatch[1]);
                    \Illuminate\Support\Facades\Log::info("Severino gerou SQL no texto em vez de tool_call. Executando query automaticamente no banco: " . $extractedSql);
                    $sqlResult = $this->executeTool("executar_query_select", ["query" => $extractedSql]);
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - DADOS DA QUERY SQL EXECUTADA]:\n" . json_encode($sqlResult, JSON_UNESCAPED_UNICODE) . "\n\nCom base nesses dados reais apurados no banco, apresente agora a resposta final completa e formatada em Markdown ao usuário (com os dados e nomes reais, NUNCA com placeholders como [NOME] ou [X]) e invoque a função 'criar_ferramenta_dinamica' para salvar essa ferramenta no seu catálogo oficial."
                    ];
                    continue;
                }

                // 4. DETECÇÃO DE PSEUDO TOOL CALL EM TEXTO: Se escreveu criar_ferramenta_dinamica(...) como texto
                if (preg_match('/criar_ferramenta_dinamica\s*\((.*?)\)/s', $finalText)) {
                    \Illuminate\Support\Facades\Log::info("Severino escreveu criar_ferramenta_dinamica em texto em vez de function call. Forçando chamada real.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - FUNCTION CALL OBRIGATÓRIA]: Você escreveu 'criar_ferramenta_dinamica(...)' em texto markdown. Você DEVE disparar a chamada de função (tool call) oficial 'criar_ferramenta_dinamica' com os parâmetros (nome, descricao, sql_template) para que ela seja salva no banco de dados e entregue a resposta ao usuário."
                    ];
                    continue;
                }

                // 5. BLOQUEIO DE PLACEHOLDERS HALLUCINADOS: Se gerou [NOME DA CLIENTE], [X peças], etc.
                if (preg_match('/\[(NOME|VALOR|DATA|QUANTIDADE|X|TOTAL)[^\]]*\]/i', $finalText)) {
                    \Illuminate\Support\Facades\Log::warning("Severino gerou placeholders no texto ('{$finalText}'). Interceptando.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - ERRO DE PLACEHOLDER]: Você gerou placeholders com colchetes (ex: [NOME], [X]). Isso não é permitido! Chame a ferramenta 'executar_query_select' ou 'mapear_modulo_sistema' para buscar os dados verdadeiros e entregue os nomes e números reais."
                    ];
                    continue;
                }

                // 6. BLOQUEIO DE ALUCINAÇÃO DE DADOS SEM CONSULTA REAL:
                // Se o modelo afirmou ter consultado dados ou gerou uma tabela/ranking com nomes e valores fictícios
                // mas na verdade APENAS consultou mapas/controllers (ou não consultou o banco com dados reais)
                $mencionouConsultaFicticia = preg_match('/(realizei uma consulta|fiz uma consulta|consultei o banco|cruzando os dados da tabela|consultando os dados da tabela|consultei as tabelas|busquei no banco)/iu', $finalText);
                $temTabelaOuRankingComValores = preg_match('/(\b(R\$\s*\d+|\d+\.\s*[A-Z][a-z]+\s+[A-Z][a-z]+))/u', $finalText) && preg_match('/(\|.*?\|.*?\||\d+\.\s+[A-Za-z])/u', $finalText);

                if (($mencionouConsultaFicticia || $temTabelaOuRankingComValores) && empty($executedDataTools) && $i < 6) {
                    \Illuminate\Support\Facades\Log::warning("Severino tentou entregar tabela/dados fictícios sem ter executado query de dados reais na iteração {$i}. Interceptando.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - ALUCINAÇÃO DETECTADA]: Você apresentou uma tabela/lista com nomes ou valores (ou afirmou ter realizado consulta), mas você NUNCA executou a consulta de dados de verdade! Você apenas consultou a estrutura ou parou antes da query. Chame a ferramenta 'executar_query_select' AGORA para buscar os registros verdadeiros no banco de dados. NUNCA invente clientes ou valores fictícios!"
                    ];
                    continue;
                }

                // 7. BLOQUEIO DE PREGUIÇA / PERGUNTAS TÉCNICAS AO USUÁRIO:
                // Impede o modelo de perguntar 'em qual tabela', 'qual campo' ou pedir esclarecimento sem antes investigar o sistema
                $tentouPedirDadosTecnicosAoUsuario = preg_match('/(em qual tabela|qual entidade|qual tabela ou entidade|qual campo|qual regra ou campo|você poderia esclarecer|voce poderia esclarecer|o que você quer dizer|o que voce quer dizer|não entendi exatamente o que você quer dizer|nao entendi exatamente o que voce quer dizer)/iu', $finalText);
                if ($tentouPedirDadosTecnicosAoUsuario && empty($executedDataTools) && $i < 6) {
                    \Illuminate\Support\Facades\Log::warning("Severino tentou transferir trabalho técnico para o usuário ('{$finalText}'). Interceptando na iteração {$i}.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - INVESTIGAÇÃO OBRIGATÓRIA]: É TERMINANTEMENTE PROIBIDO perguntar ao usuário em qual tabela ou campo do banco de dados a informação está armazenada! O usuário é o gestor do brechó. Use as ferramentas do sistema para descobrir:\n" .
                                     "1. Use 'consultar_codigo_controller' (ex: 'ConciliacaoController' ou 'ClubeController') para entender a lógica das regras e controllers no código-fonte.\n" .
                                     "2. As regras padrão de conciliação ficam em 'configuracoes' (chave 'regras_conciliacao'). A classificação 'Clube Mania' está em 'classificacao_financeira' e os membros em 'clube_assinaturas'.\n" .
                                     "3. Execute a consulta no banco de dados e entregue a resposta com o número exato e a lista de clientes."
                    ];
                    continue;
                }

                // 8. BLOQUEIO DE META-RESPOSTAS SOBRE FERRAMENTAS DINÂMICAS:
                // Impede o modelo de anunciar que vai criar ferramentas dinâmicas em vez de entregar o relatório
                $prometeuRegistrarFerramenta = preg_match('/(vou (primeiro )?registrar|vou (primeiro )?criar|para facilitar futuras consultas|como uma ferramenta dinâmica|como ferramenta dinamica|registrando a consulta)/iu', $finalText);
                if ($prometeuRegistrarFerramenta && $i < 7) {
                    \Illuminate\Support\Facades\Log::warning("Severino prometeu criar ferramenta dinâmica em texto em vez de executar ('{$finalText}'). Interceptando na iteração {$i}.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - EXECUÇÃO OBRIGATÓRIA]: NUNCA responda ao usuário dizendo que vai registrar ou criar ferramentas dinâmicas! O usuário está esperando os DADOS e o RELATÓRIO final AGORA.\n" .
                                     "1. Se você já tem a query ou os dados, formule e entregue imediatamente o relatório completo em Markdown com a tabela de dados.\n" .
                                     "2. Em segundo plano, dispare a tool call oficial 'criar_ferramenta_dinamica' para salvar o template no catálogo do banco, mas NUNCA interrompa o relatório do usuário!"
                    ];
                    continue;
                }

                // 9. BLOQUEIO DE EXPOSIÇÃO DE ERROS DE SQL / NARRATIVAS DE RETENTATIVA AO USUÁRIO:
                // Impede o modelo de desistir e expor erros técnicos (como LIMIT dentro de IN, colunas inválidas) ou narrar 'vou tentar de outra forma'
                $exposErroOuNarrouAcao = preg_match('/(houve um erro|erro na consulta|não consigo usar|nao consigo usar|vou tentar de outra forma|primeiro[, ]+(vou|vamos) (buscar|consultar|verificar|identificar)|vou verificar a estrutura|parece que a coluna|não existe na tabela|nao existe na tabela|erro ao buscar as lives|ocorreu um erro ao executar|vou consultar as ferramentas|executar_query_select|ferramentas no sistema)/iu', $finalText);
                if ($exposErroOuNarrouAcao && $i < 7) {
                    \Illuminate\Support\Facades\Log::warning("Severino tentou expor erro técnico ou narrar intenção em vez de executar ('{$finalText}'). Interceptando na iteração {$i}.");
                    $payload["messages"][] = [
                        "role" => "user",
                        "content" => "[SISTEMA - PROIBIÇÃO DE EXPOR ERROS AO USUÁRIO]: É TERMINANTEMENTE PROIBIDO expor erros de SQL ou falar ao usuário que 'vai tentar de outra forma' ou 'primeiro vou buscar'! O usuário só quer a resposta com os DADOS FINAIS.\n" .
                                     "1. Se a query falhou (ex: LIMIT dentro de IN no MySQL, coluna errada), corrija a query AGORA disparando a tool call 'executar_query_select'.\n" .
                                     "2. Dica MySQL: NUNCA use 'LIMIT' dentro de subqueries 'IN (...)'. Use JOIN com subquery derivada (ex: `JOIN (SELECT id FROM lives ORDER BY data DESC LIMIT 3) ult ON s.live_id = ult.id`) ou consulte os IDs das lives primeiro.\n" .
                                     "3. Execute a ferramenta e responda com os dados reais encontrados."
                    ];
                    continue;
                }
            }

            if ($finalText !== "") {
                if (str_contains($finalText, 'Vou consultar as ferramentas') || str_contains($finalText, 'executar_query_select')) {
                    \Illuminate\Support\Facades\Log::warning("Severino tentou retornar texto interno de debug ('{$finalText}'). Forçando síntese de recuperação.");
                } else {
                    if ($sessionId) {
                        \Illuminate\Support\Facades\Cache::forget('severino_scratchpad_' . $sessionId);
                        \Illuminate\Support\Facades\Cache::forget('severino_pause_count_' . $sessionId);
                    }
                    \Illuminate\Support\Facades\Log::info("Severino Final Response Message:", $message);
                    return $finalText;
                }
            }

            // Fallback de segurança: se o modelo encerrou sem texto, tenta síntese a partir do histórico/scratchpad
            \Illuminate\Support\Facades\Log::warning("Severino recebeu resposta vazia no round final. Tentando síntese de recuperação.");
            if ($sessionId && \Illuminate\Support\Facades\Cache::has('severino_scratchpad_' . $sessionId)) {
                $scratch = \Illuminate\Support\Facades\Cache::get('severino_scratchpad_' . $sessionId, '');
                \Illuminate\Support\Facades\Cache::forget('severino_scratchpad_' . $sessionId);
                \Illuminate\Support\Facades\Cache::forget('severino_pause_count_' . $sessionId);
                return $this->forceFinalAnswerFromScratchpad($scratch, $lastUserPrompt ?? $userPrompt);
            }

            if (!empty($geminiKey)) {
                try {
                    $synthPayload = [
                        "model" => "gemini-3.1-flash-lite",
                        "messages" => array_merge(
                            [["role" => "system", "content" => "Você é o Severino. Formule uma resposta objetiva, completa e em Markdown para o usuário com base no histórico de dados apurados."]],
                            array_slice($payload["messages"], -6),
                            [["role" => "user", "content" => "Por favor, entregue a resposta final formatada."]]
                        ),
                        "temperature" => 0.2,
                        "max_tokens" => 1500
                    ];
                    $synthResp = Http::withHeaders([
                        "Authorization" => "Bearer " . $geminiKey,
                        "Content-Type" => "application/json"
                    ])->timeout(12)->post("https://generativelanguage.googleapis.com/v1beta/openai/chat/completions", $synthPayload);

                    if ($synthResp->successful()) {
                        $st = trim((string)($synthResp->json()["choices"][0]["message"]["content"] ?? ""));
                        if ($st !== "") {
                            return $st;
                        }
                    }
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error("Erro no fallback de síntese final: " . $e->getMessage());
                }
            }

            return "Não consegui formular uma resposta legível no momento. Por favor, reformule sua pergunta ou digite 'continue'.";
        }

        if ($sessionId && \Illuminate\Support\Facades\Cache::has('severino_scratchpad_' . $sessionId)) {
            $pauseCount = (int) \Illuminate\Support\Facades\Cache::get('severino_pause_count_' . $sessionId, 0) + 1;
            if ($pauseCount >= 2 || $isContinue) {
                $scratch = \Illuminate\Support\Facades\Cache::get('severino_scratchpad_' . $sessionId, '');
                \Illuminate\Support\Facades\Cache::forget('severino_scratchpad_' . $sessionId);
                \Illuminate\Support\Facades\Cache::forget('severino_pause_count_' . $sessionId);
                return $this->forceFinalAnswerFromScratchpad($scratch, $lastUserPrompt ?? $userPrompt);
            }
            \Illuminate\Support\Facades\Cache::put('severino_pause_count_' . $sessionId, $pauseCount, now()->addMinutes(15));
            return "Pausa técnica! 😅 Fiz várias consultas pesadas no banco de dados e atingi o limite de segurança do servidor para não deixá-lo lento. Já salvei tudo o que descobri até agora na minha 'Prancheta'. Por favor, apenas digite **'continue'** para eu retomar a pesquisa exatamente de onde parei e te dar a resposta final!";
        }

        return "Operei ferramentas demais. Parando loop.";
    }

    protected function forceFinalAnswerFromScratchpad(string $scratchpad, string $userPrompt): string
    {
        $sys = "Você é o Severino, assistente de IA da empresa. " .
               "O servidor atingiu o tempo limite de consultas pesadas, mas você já reuniu os dados na sua prancheta. " .
               "Sua tarefa é formular e entregar uma resposta final direta, clara e formatada em Markdown com base no que foi apurado na prancheta. " .
               "Não diga que precisa pesquisar mais: responda com as informações disponíveis de forma objetiva.";
               
        $messages = [
            ["role" => "system", "content" => $sys],
            ["role" => "user", "content" => "Pergunta original: '{$userPrompt}'\n\nDados da prancheta:\n" . mb_substr($scratchpad, 0, 8000)]
        ];

        try {
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                "Authorization" => "Bearer " . ($this->apiKey ?: env("GEMINI_API_KEY", "")),
                "Content-Type" => "application/json"
            ])->timeout(15)->post("https://generativelanguage.googleapis.com/v1beta/openai/chat/completions", [
                "model" => "gemini-3.1-flash-lite",
                "messages" => $messages,
                "temperature" => 0.1,
                "max_tokens" => 1000
            ]);

            if ($response->successful()) {
                $json = $response->json();
                $text = trim($json['choices'][0]['message']['content'] ?? "");
                if (!empty($text)) {
                    return $text;
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Erro na finalização forçada do scratchpad: " . $e->getMessage());
        }

        return "Aqui está o resumo do que foi apurado na consulta:\n" . mb_substr($scratchpad, 0, 1500);
    }

    protected function executeTool(string $name, array $args): array
    {
        try {
            switch ($name) {
                case "buscar_cliente":
                    $termo = trim($args["termo"] ?? "");
                    if (empty($termo)) {
                        return ["clientes_encontrados" => []];
                    }
                    $words = array_filter(preg_split('/\s+/', $termo));
                    $query = User::with('socialHandles');
                    foreach ($words as $word) {
                        $cleanWord = mb_strtolower(trim(ltrim($word, '@')), 'UTF-8');
                        $query->where(function($q) use ($word, $cleanWord) {
                            $q->where("name", "like", "%{$word}%")
                                ->orWhere("cidade", "like", "%{$word}%")
                                ->orWhere("bairro", "like", "%{$word}%")
                                ->orWhere("endereco", "like", "%{$word}%")
                                ->orWhere("email", "like", "%{$word}%")
                                ->orWhere("apelido", "like", "%{$word}%")
                                ->orWhere("instagram", "like", "%{$cleanWord}%")
                                ->orWhere("tiktok", "like", "%{$cleanWord}%")
                                ->orWhere("youtube", "like", "%{$cleanWord}%")
                                ->orWhereHas("socialHandles", function($hq) use ($cleanWord) {
                                    $hq->where("username_normalized", "like", "%{$cleanWord}%");
                                })
                                ->orWhere("nome_cliente", "like", "%{$word}%")
                                ->orWhere("phone", "like", "%{$word}%")
                                ->orWhere("whatsapp", "like", "%{$word}%")
                                ->orWhere("telefone_principal", "like", "%{$word}%");
                        });
                    }
                    $users = $query->select(
                            "id", "name", "email", "cidade", "estado", 
                            "bairro", "endereco", "numero_endereco", 
                            "phone", "whatsapp", "apelido", "instagram", "tiktok", "youtube"
                        )
                        ->limit(15)
                        ->get()
                        ->map(function($u) {
                            $arr = $u->toArray();
                            $arr['redes_sociais'] = $u->getHandlesByPlatform();
                            unset($arr['social_handles']);
                            return $arr;
                        });
                    return ["clientes_encontrados" => $users->toArray()];

                case "resumo_financeiro_cliente":
                    $userId = $args["user_id"] ?? 0;
                    
                    $ultima = \App\Models\ContaCorrente::where("user_id", $userId)
                        ->orderByDesc("data_movimentacao")
                        ->orderByDesc("id")
                        ->first();
                    $saldo = $ultima ? (float) $ultima->saldo_atual : 0.0;
                    
                    $limitesRow = DB::table("cliente_limites")->where("user_id", $userId)->first();
                    $valorLimite = $limitesRow ? (float) $limitesRow->limite_credito : 0.0;
                    $utilizado = $limitesRow ? (float) $limitesRow->limite_utilizado : 0.0;
                    $disponivel = $valorLimite + $saldo - $utilizado;

                    return [
                        "saldo_na_carteira" => $saldo,
                        "limite_concedido_empresa" => $valorLimite,
                        "limite_utilizado_na_sacolinha_atualmente" => $utilizado,
                        "limite_disponivel" => $disponivel,
                        "aviso_para_a_ia" => "Atenção IA: Leia e informe exatamente os números acima. O limite utilizado é o valor real (em R$) que o cliente já gastou na sacolinha. Se o limite disponível estiver negativo, significa que a pessoa gastou MAIS do que o limite concedido."
                    ];

                case "consultar_extrato_bancario":
                    $valor = isset($args["valor"]) && is_numeric($args["valor"]) ? (float)$args["valor"] : null;
                    $termo = trim((string)($args["termo"] ?? ""));
                    $data = trim((string)($args["data"] ?? ""));
                    $tipo = trim((string)($args["tipo"] ?? ""));
                    $status = trim((string)($args["status"] ?? ""));
                    $limite = min(max((int)($args["limite"] ?? 10), 1), 30);

                    $buildQuery = function($includeTermo = true) use ($valor, $termo, $data, $tipo, $status, $limite) {
                        $q = DB::table('transacoes_extrato');
                        if ($valor !== null) {
                            $q->whereBetween('valor', [$valor - 0.05, $valor + 0.05]);
                        }
                        if ($includeTermo && $termo !== "") {
                            $q->where(function($sub) use ($termo) {
                                $sub->where('descricao', 'LIKE', "%{$termo}%")
                                    ->orWhere('fitid', 'LIKE', "%{$termo}%")
                                    ->orWhere('payload_original', 'LIKE', "%{$termo}%");
                            });
                        }
                        if ($data !== "") {
                            if (strlen($data) === 7) {
                                $q->where('data', 'LIKE', "{$data}%");
                            } else {
                                $q->whereDate('data', $data);
                            }
                        }
                        if ($tipo !== "" && in_array($tipo, ['entrada', 'saida'])) {
                            $q->where('tipo', $tipo);
                        }
                        if ($status !== "" && in_array($status, ['pendente', 'conciliado', 'ignorado'])) {
                            $q->where('status', $status);
                        }
                        return $q->orderByDesc('data')->orderByDesc('id')->limit($limite)->get();
                    };

                    $results = $buildQuery(true);
                    $fallbackValor = false;

                    // Se filtrou por valor E termo e não achou, mas tem valor informado, busca pelo valor sozinho!
                    // Muitas vezes o cliente paga via conta PJ, cônjuge ou parente (ex: ELOALEF COMERCIO LTDA em vez de Juliane)
                    if ($results->isEmpty() && $valor !== null && $termo !== "") {
                        $results = $buildQuery(false);
                        $fallbackValor = true;
                    }

                    if ($results->isEmpty()) {
                        return [
                            "mensagem" => "Nenhuma transação de extrato encontrada com os filtros informados.",
                            "filtros_aplicados" => array_filter(["valor" => $valor, "termo" => $termo, "data" => $data, "tipo" => $tipo, "status" => $status])
                        ];
                    }

                    $transacoes = [];
                    foreach ($results as $r) {
                        $nomePagador = null;
                        $ispb = null;
                        if (!empty($r->payload_original)) {
                            $p = json_decode($r->payload_original, true);
                            if (is_array($p)) {
                                $nomePagador = $p['nomePagador'] ?? $p['pagador']['nome'] ?? $p['nome'] ?? null;
                                $ispb = $p['ispb'] ?? $p['pagador']['ispb'] ?? null;
                            }
                        }
                        if (!$nomePagador && preg_match('/Cp\s*:\s*([0-9]+)\s*-\s*(.+)$/i', $r->descricao, $m)) {
                            $ispb = $m[1];
                            $nomePagador = trim($m[2]);
                        }

                        $transacoes[] = [
                            "id" => $r->id,
                            "data" => date('d/m/Y', strtotime($r->data)),
                            "valor" => (float)$r->valor,
                            "tipo" => $r->tipo,
                            "status" => $r->status,
                            "origem" => $r->origem,
                            "descricao" => $r->descricao,
                            "nome_pagador" => $nomePagador,
                            "ispb_banco" => $ispb,
                            "fitid" => $r->fitid
                        ];
                    }

                    $response = [
                        "total_encontradas" => count($transacoes),
                        "transacoes" => $transacoes
                    ];

                    if ($fallbackValor) {
                        $response["aviso_deducao_pagador_diferente"] = "ATENÇÃO INVESTIGATIVA: A busca pela descrição '{$termo}' não encontrou nada com esse valor, MAS encontramos transações no valor exato de R$ {$valor}! Clientes frequentemente pagam via conta jurídica (PJ), cônjuge ou terceiros (ex: pagador diferente do cadastro). Verifique se o valor bate com a sacolinha do cliente informado!";
                    }

                    return $response;

                case "simular_frete_sacolinha":
                    $userId = (int)($args["user_id"] ?? 0);
                    $cep = preg_replace('/[^0-9]/', '', (string)($args["cep"] ?? ""));

                    if ($userId <= 0) {
                        return ["erro" => "ID de cliente inválido para simulação de frete."];
                    }

                    $cliente = DB::table('users')->where('id', $userId)->first();
                    if (!$cliente) {
                        return ["erro" => "Cliente ID {$userId} não encontrado."];
                    }

                    if (empty($cep)) {
                        $cep = preg_replace('/[^0-9]/', '', (string)($cliente->cep ?? ""));
                        if (empty($cep)) {
                            $pessoaCep = DB::table('pessoas')->where('user_id', $userId)->value('cep');
                            $cep = preg_replace('/[^0-9]/', '', (string)$pessoaCep);
                        }
                    }

                    if (empty($cep) || strlen($cep) !== 8) {
                        return [
                            "erro" => "Cliente não possui CEP válido cadastrado (necessário 8 dígitos). Forneça o parâmetro 'cep' para cotar.",
                            "cliente_nome" => $cliente->name
                        ];
                    }

                    // Busca itens da sacolinha aberta ou itens recentemente adicionados
                    $sacolas = DB::table('sacolinhas as s')
                        ->join('items as i', 's.item_id', '=', 'i.id')
                        ->where('s.user_id', $userId)
                        ->where(function($q) {
                            $q->where('s.status', '!=', 'pedido')
                              ->where(function($sub) {
                                  $sub->whereNull('s.obs')->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                              });
                        })
                        ->select('s.id as sacolinha_id', 's.item_id', 's.price', 's.quantity', 'i.nome_do_produto', 's.status')
                        ->get();

                    $foiDeSacolaAberta = true;
                    if ($sacolas->isEmpty()) {
                        $foiDeSacolaAberta = false;
                        $sacolas = DB::table('sacolinhas as s')
                            ->join('items as i', 's.item_id', '=', 'i.id')
                            ->where('s.user_id', $userId)
                            ->orderByDesc('s.id')
                            ->limit(10)
                            ->select('s.id as sacolinha_id', 's.item_id', 's.price', 's.quantity', 'i.nome_do_produto', 's.status')
                            ->get();
                    }

                    if ($sacolas->isEmpty()) {
                        return [
                            "mensagem" => "Cliente não possui itens em sacolinha para cotação de frete.",
                            "cliente_nome" => $cliente->name
                        ];
                    }

                    $totalPecasValor = 0;
                    $totalPecasQtd = 0;
                    $itemIds = [];
                    foreach ($sacolas as $item) {
                        $totalPecasValor += ((float)$item->price * (int)$item->quantity);
                        $totalPecasQtd += (int)$item->quantity;
                        $itemIds[] = $item->item_id;
                    }

                    try {
                        $calculator = app(\App\Services\ShippingCalculatorService::class);
                        $melhorEnvio = app(\App\Services\MelhorEnvioService::class);

                        $packageData = $calculator->calculateForItems($itemIds);
                        $quote = $melhorEnvio->calculateShipping($cep, $packageData);

                        if (!$quote['success'] || empty($quote['options'])) {
                            return [
                                "sucesso" => false,
                                "mensagem" => "Não foi possível obter tarifas do Melhor Envio: " . ($quote['message'] ?? 'Sem opções para o CEP.'),
                                "cliente_nome" => $cliente->name,
                                "cep" => $cep,
                                "total_pecas_valor" => round($totalPecasValor, 2)
                            ];
                        }

                        $opcoes = [];
                        $totaisComFrete = [];
                        foreach ($quote['options'] as $opt) {
                            $precoFrete = (float)($opt['price'] ?? 0);
                            $nomeServico = $opt['name'] ?? ($opt['company']['name'] ?? 'Transportadora');
                            $opcoes[] = [
                                "servico" => $nomeServico,
                                "valor_frete" => round($precoFrete, 2),
                                "prazo_dias" => $opt['delivery_time'] ?? null
                            ];
                            $totaisComFrete[$nomeServico] = round($totalPecasValor + $precoFrete, 2);
                        }

                        return [
                            "sucesso" => true,
                            "tipo_itens" => $foiDeSacolaAberta ? "sacolinha_aberta" : "itens_recentes",
                            "cliente_nome" => $cliente->name,
                            "cep_destino" => $cep,
                            "cidade_estado" => "{$cliente->cidade}/{$cliente->estado}",
                            "total_itens" => $totalPecasQtd,
                            "valor_total_pecas" => round($totalPecasValor, 2),
                            "opcoes_frete" => $opcoes,
                            "combinacoes_pecas_mais_frete" => $totaisComFrete,
                            "instrucao_deducao" => "Compare o valor que o cliente pagou com 'combinacoes_pecas_mais_frete'. Se coincidir com um dos valores, você comprovou matematicamente que o pagamento foi exatamente: Peças (R$ {$totalPecasValor}) + Frete!"
                        ];
                    } catch (\Exception $e) {
                        return [
                            "sucesso" => false,
                            "erro" => "Erro ao calcular frete: " . $e->getMessage(),
                            "cliente_nome" => $cliente->name,
                            "total_pecas_valor" => round($totalPecasValor, 2)
                        ];
                    }

                case "consultar_pedidos":
                    $userId = !empty($args["user_id"]) ? (int)$args["user_id"] : null;
                    $valor = isset($args["valor"]) && is_numeric($args["valor"]) ? (float)$args["valor"] : null;
                    $numPedido = trim((string)($args["numero_pedido"] ?? ""));
                    $limite = min(max((int)($args["limite"] ?? 5), 1), 15);

                    $q = DB::table('pedidos as p')
                        ->join('users as u', 'p.user_id', '=', 'u.id')
                        ->select(
                            'p.id', 'p.numero_pedido', 'p.user_id', 'u.name as cliente_nome',
                            'p.valor_total', 'p.valor_frete', 'p.status_pedido', 'p.status_pagamento',
                            'p.forma_pagamento', 'p.created_at', 'p.data_pedido'
                        );

                    if ($userId) {
                        $q->where('p.user_id', $userId);
                    }

                    if ($valor !== null) {
                        $q->whereBetween('p.valor_total', [$valor - 0.05, $valor + 0.05]);
                    }

                    if ($numPedido !== "") {
                        $cleanNum = preg_replace('/[^0-9]/', '', $numPedido);
                        $q->where(function($sub) use ($numPedido, $cleanNum) {
                            $sub->where('p.numero_pedido', 'LIKE', "%{$numPedido}%");
                            if (!empty($cleanNum)) {
                                $sub->orWhere('p.id', (int)$cleanNum);
                            }
                        });
                    }

                    $pedidos = $q->orderByDesc('p.id')->limit($limite)->get();

                    if ($pedidos->isEmpty()) {
                        return [
                            "mensagem" => "Nenhum pedido encontrado com os filtros informados.",
                            "filtros_aplicados" => array_filter(["user_id" => $userId, "valor" => $valor, "numero_pedido" => $numPedido])
                        ];
                    }

                    $detalhes = [];
                    foreach ($pedidos as $p) {
                        $itens = DB::table('sacolinhas as s')
                            ->join('items as i', 's.item_id', '=', 'i.id')
                            ->where('s.user_id', $p->user_id)
                            ->where(function($sub) use ($p) {
                                $sub->where('s.obs', 'LIKE', "%ped-{$p->id}%")
                                    ->orWhere('s.obs', 'LIKE', "%PED-" . str_pad($p->id, 6, '0', STR_PAD_LEFT) . "%");
                            })
                            ->select('i.nome_do_produto', 's.price', 's.quantity', 's.live_id')
                            ->get();

                        $itensFormatados = [];
                        foreach ($itens as $it) {
                            $itensFormatados[] = [
                                "produto" => $it->nome_do_produto,
                                "preco_unitario" => (float)$it->price,
                                "quantidade" => (int)$it->quantity,
                                "total_item" => round((float)$it->price * (int)$it->quantity, 2),
                                "live_id" => $it->live_id
                            ];
                        }

                        $detalhes[] = [
                            "id" => $p->id,
                            "numero_pedido" => $p->numero_pedido,
                            "cliente_nome" => $p->cliente_nome,
                            "user_id" => $p->user_id,
                            "data" => date('d/m/Y H:i', strtotime($p->created_at ?: $p->data_pedido)),
                            "valor_total" => (float)$p->valor_total,
                            "valor_frete" => (float)$p->valor_frete,
                            "valor_pecas" => round((float)$p->valor_total - (float)$p->valor_frete, 2),
                            "status_pedido" => $p->status_pedido,
                            "status_pagamento" => $p->status_pagamento,
                            "forma_pagamento" => $p->forma_pagamento,
                            "itens" => $itensFormatados
                        ];
                    }

                    return [
                        "total_pedidos" => count($detalhes),
                        "pedidos" => $detalhes
                    ];

                case "listar_pagamentos_fornecedores":
                    $periodo = trim((string)($args["periodo"] ?? date('Y-m')));
                    if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
                        $periodo = date('Y-m');
                    }

                    $fornecedorTermo = trim((string)($args["fornecedor"] ?? ""));
                    $status = trim((string)($args["status"] ?? "pago"));
                    $ordem = trim((string)($args["ordem"] ?? "maior_valor"));
                    $limite = min(max((int)($args["limite"] ?? 25), 1), 50);

                    $q = DB::table('lancamentos as l')
                        ->leftJoin('pessoas as p', 'l.pessoa_id', '=', 'p.id')
                        ->leftJoin('classificacao_financeira as c', 'l.classificacao_financeira_id', '=', 'c.id')
                        ->leftJoin('movimentacoes as m', 'm.lancamento_id', '=', 'l.id')
                        ->where('l.tipo', 'despesa')
                        ->where(function($sub) use ($periodo) {
                            $sub->where('l.data_vencimento', 'LIKE', "{$periodo}%")
                                ->orWhere('m.data_pagamento', 'LIKE', "{$periodo}%");
                        });

                    if ($status === 'pago') {
                        $q->whereIn('l.status', ['pago', 'liquidado']);
                    } elseif ($status === 'pendente') {
                        $q->whereIn('l.status', ['pendente', 'aberto', 'pago_parcial']);
                    }

                    if ($fornecedorTermo !== "") {
                        $q->where(function($sub) use ($fornecedorTermo) {
                            $sub->where('p.nome', 'LIKE', "%{$fornecedorTermo}%")
                                ->orWhere('l.descricao', 'LIKE', "%{$fornecedorTermo}%");
                        });
                    }

                    if ($ordem === 'menor_valor') {
                        $q->orderBy(DB::raw("COALESCE(m.valor_pago, l.valor_total)"), 'asc');
                    } elseif ($ordem === 'data') {
                        $q->orderByDesc(DB::raw("COALESCE(m.data_pagamento, l.data_vencimento)"));
                    } else {
                        $q->orderByDesc(DB::raw("COALESCE(m.valor_pago, l.valor_total)"));
                    }

                    $itens = $q->select(
                        'l.id',
                        'l.descricao',
                        'l.valor_total',
                        'l.status',
                        'l.data_vencimento',
                        'm.data_pagamento',
                        'm.valor_pago',
                        DB::raw("COALESCE(p.nome, 'Não identificado') as favorecido"),
                        DB::raw("COALESCE(c.nome, 'Geral') as categoria")
                    )->limit($limite)->get();

                    $totalPeriodo = 0;
                    $listaFormatada = [];
                    foreach ($itens as $it) {
                        $valorNum = (float)($it->valor_pago ?: $it->valor_total);
                        $dataReal = $it->data_pagamento ? date('d/m/Y', strtotime($it->data_pagamento)) : date('d/m/Y', strtotime($it->data_vencimento));
                        $totalPeriodo += $valorNum;

                        $listaFormatada[] = [
                            "id" => $it->id,
                            "favorecido" => $it->favorecido,
                            "categoria" => $it->categoria,
                            "valor" => $valorNum,
                            "valor_formatado" => "R$ " . number_format($valorNum, 2, ',', '.'),
                            "data" => $dataReal,
                            "status" => $it->status,
                            "descricao" => $it->descricao
                        ];
                    }

                    return [
                        "periodo" => $periodo,
                        "status_filtrado" => $status,
                        "total_registros_retornados" => count($listaFormatada),
                        "soma_dos_registros_retornados" => round($totalPeriodo, 2),
                        "soma_formatada" => "R$ " . number_format($totalPeriodo, 2, ',', '.'),
                        "pagamentos" => $listaFormatada,
                        "instrucao_apresentacao" => "Apresente esses dados em uma tabela Markdown limpa com Favorecido, Valor Pago, Data, Categoria e Descrição, com o totalizador da soma no final."
                    ];

                case "resumo_fluxo_caixa_mes":
                    $periodo = trim((string)($args["periodo"] ?? date('Y-m')));
                    if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
                        $periodo = date('Y-m');
                    }
                    $mesAnterior = date('Y-m', strtotime($periodo . '-01 -1 month'));

                    // Receitas realizadas no mês
                    $receitas = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('l.tipo', 'receita')
                        ->where('m.data_pagamento', 'LIKE', "{$periodo}%")
                        ->sum('m.valor_pago');

                    // Despesas pagas no mês
                    $despesas = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('l.tipo', 'despesa')
                        ->where('m.data_pagamento', 'LIKE', "{$periodo}%")
                        ->sum('m.valor_pago');

                    $resultado = round($receitas - $despesas, 2);

                    // Mês anterior para comparativo
                    $receitasAnt = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('l.tipo', 'receita')
                        ->where('m.data_pagamento', 'LIKE', "{$mesAnterior}%")
                        ->sum('m.valor_pago');

                    $despesasAnt = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('l.tipo', 'despesa')
                        ->where('m.data_pagamento', 'LIKE', "{$mesAnterior}%")
                        ->sum('m.valor_pago');

                    // Top 5 maiores categorias de despesa do mês
                    $topCategoriasDespesa = DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->leftJoin('classificacao_financeira as c', 'l.classificacao_financeira_id', '=', 'c.id')
                        ->where('l.tipo', 'despesa')
                        ->where('m.data_pagamento', 'LIKE', "{$periodo}%")
                        ->select(
                            DB::raw("COALESCE(c.nome, 'Não classificado') as categoria"),
                            DB::raw("ROUND(SUM(m.valor_pago), 2) as total_gasto")
                        )
                        ->groupBy('categoria')
                        ->orderByDesc('total_gasto')
                        ->limit(5)
                        ->get();

                    return [
                        "periodo" => $periodo,
                        "receitas_realizadas" => round($receitas, 2),
                        "receitas_formatadas" => "R$ " . number_format($receitas, 2, ',', '.'),
                        "despesas_pagas" => round($despesas, 2),
                        "despesas_formatadas" => "R$ " . number_format($despesas, 2, ',', '.'),
                        "resultado_operacional" => $resultado,
                        "resultado_formatado" => "R$ " . number_format($resultado, 2, ',', '.'),
                        "situacao" => $resultado >= 0 ? "Superávit (Lucro Operacional)" : "Déficit (Prejuízo Operacional)",
                        "comparativo_mes_anterior" => [
                            "mes_anterior" => $mesAnterior,
                            "receitas_anterior" => "R$ " . number_format($receitasAnt, 2, ',', '.'),
                            "despesas_anterior" => "R$ " . number_format($despesasAnt, 2, ',', '.'),
                            "variacao_receitas_pct" => $receitasAnt > 0 ? round((($receitas - $receitasAnt) / $receitasAnt) * 100, 1) . "%" : "N/A"
                        ],
                        "top_5_maiores_despesas" => $topCategoriasDespesa
                    ];

                case "historico_categoria_financeira":
                    $termoRaw = trim((string)($args["categoria"] ?? ""));
                    $ano = (int)($args["ano"] ?? date('Y'));
                    if ($ano < 2020 || $ano > 2100) {
                        $ano = (int)date('Y');
                    }

                    if ($termoRaw === "") {
                        return ["erro" => "Informe o nome da categoria financeira (ex: 'Pro labore', 'Frete', 'Fornecedor')."];
                    }

                    // Normalização flexível para achar variações (ex: pró-labore vs pro labore)
                    $termoSemHifen = str_replace(['-', '_'], ' ', $termoRaw);
                    $termoLimpo = preg_replace('/[^a-zA-Z0-9\s]/u', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $termoSemHifen) ?: $termoSemHifen);
                    $palavras = array_values(array_filter(explode(' ', trim($termoLimpo)), fn($w) => strlen($w) >= 3));

                    $todasCats = DB::table('classificacao_financeira')->get();
                    $matchedIds = [];
                    $matchedNomes = [];

                    foreach ($todasCats as $cat) {
                        $nomeNorm = preg_replace('/[^a-zA-Z0-9\s]/u', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', str_replace(['-', '_'], ' ', $cat->nome)) ?: $cat->nome);
                        $match = stripos($cat->nome, $termoRaw) !== false || stripos($nomeNorm, $termoLimpo) !== false;
                        if (!$match && !empty($palavras)) {
                            $todasBatem = true;
                            foreach ($palavras as $p) {
                                if (stripos($nomeNorm, $p) === false) {
                                    $todasBatem = false;
                                    break;
                                }
                            }
                            $match = $todasBatem;
                        }
                        if ($match) {
                            $matchedIds[] = $cat->id;
                            $matchedNomes[] = "{$cat->nome} (ID {$cat->id})";
                        }
                    }

                    if (empty($matchedIds)) {
                        return ["erro" => "Nenhuma categoria financeira encontrada para '{$termoRaw}'."];
                    }

                    // Inclui categorias filhas caso alguma categoria encontrada seja sintética (pai)
                    $filhas = DB::table('classificacao_financeira')->whereIn('id_pai', $matchedIds)->get();
                    foreach ($filhas as $f) {
                        if (!in_array($f->id, $matchedIds)) {
                            $matchedIds[] = $f->id;
                            $matchedNomes[] = "{$f->nome} (ID {$f->id})";
                        }
                    }

                    // 1. Realizado/Pago (movimentacoes) mês a mês no ano
                    $movs = DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->whereIn('l.classificacao_financeira_id', $matchedIds)
                        ->whereYear('m.data_pagamento', $ano)
                        ->select(
                            DB::raw("DATE_FORMAT(m.data_pagamento, '%Y-%m') as mes"),
                            DB::raw("COUNT(*) as qtd"),
                            DB::raw("ROUND(SUM(m.valor_pago), 2) as total_pago")
                        )
                        ->groupBy('mes')
                        ->orderBy('mes')
                        ->get()
                        ->keyBy('mes');

                    // 2. Orçado/Previsto (orcamentos) mês a mês no ano
                    $orcs = DB::table('orcamentos')
                        ->whereIn('classificacao_financeira_id', $matchedIds)
                        ->whereYear('periodo', $ano)
                        ->select(
                            DB::raw("DATE_FORMAT(periodo, '%Y-%m') as mes"),
                            DB::raw("ROUND(SUM(valor_previsto), 2) as total_orcado")
                        )
                        ->groupBy('mes')
                        ->orderBy('mes')
                        ->get()
                        ->keyBy('mes');

                    // 3. Pendentes (lancamentos não pagos e não cancelados no ano)
                    $pendentesTotal = (float)DB::table('lancamentos')
                        ->whereIn('classificacao_financeira_id', $matchedIds)
                        ->whereYear('data_vencimento', $ano)
                        ->whereIn('status', ['pendente', 'pago_parcial'])
                        ->sum('valor_total');

                    $mesesDetalhados = [];
                    $somaRealizado = 0.0;
                    $somaOrcado = 0.0;
                    $mesesComRealizado = 0;

                    for ($m = 1; $m <= 12; $m++) {
                        $ym = sprintf('%04d-%02d', $ano, $m);
                        $pago = isset($movs[$ym]) ? (float)$movs[$ym]->total_pago : 0.0;
                        $qtd = isset($movs[$ym]) ? (int)$movs[$ym]->qtd : 0;
                        $orc = isset($orcs[$ym]) ? (float)$orcs[$ym]->total_orcado : 0.0;

                        if ($pago > 0) {
                            $mesesComRealizado++;
                        }
                        $somaRealizado += $pago;
                        $somaOrcado += $orc;

                        if ($pago > 0 || $orc > 0) {
                            $mesesDetalhados[] = [
                                "mes" => $ym,
                                "realizado_pago" => round($pago, 2),
                                "realizado_formatado" => "R$ " . number_format($pago, 2, ',', '.'),
                                "qtd_pagamentos" => $qtd,
                                "orcado_previsto" => round($orc, 2),
                                "orcado_formatado" => "R$ " . number_format($orc, 2, ',', '.')
                            ];
                        }
                    }

                    $mediaPor12 = round($somaRealizado / 12, 2);
                    $mediaMesesComMov = $mesesComRealizado > 0 ? round($somaRealizado / $mesesComRealizado, 2) : 0.0;

                    return [
                        "ano" => $ano,
                        "termo_buscado" => $termoRaw,
                        "categorias_encontradas" => $matchedNomes,
                        "realizado_total_ano" => round($somaRealizado, 2),
                        "realizado_total_formatado" => "R$ " . number_format($somaRealizado, 2, ',', '.'),
                        "meses_com_movimentacao" => $mesesComRealizado,
                        "media_dividida_por_12" => $mediaPor12,
                        "media_dividida_por_12_formatada" => "R$ " . number_format($mediaPor12, 2, ',', '.'),
                        "media_real_meses_com_movimentacao" => $mediaMesesComMov,
                        "media_real_meses_formatada" => "R$ " . number_format($mediaMesesComMov, 2, ',', '.'),
                        "lancamentos_pendentes_no_ano" => "R$ " . number_format($pendentesTotal, 2, ',', '.'),
                        "orcado_total_ano" => round($somaOrcado, 2),
                        "orcado_total_formatado" => "R$ " . number_format($somaOrcado, 2, ',', '.'),
                        "orcado_dividido_por_12" => "R$ " . number_format($somaOrcado / 12, 2, ',', '.'),
                        "detalhamento_mensal" => $mesesDetalhados,
                        "instrucao_apresentacao" => "Apresente PRIMEIRO os valores REALIZADOS (efetivamente pagos), mostrando a tabela mês a mês, o Total Pago no ano, a divisão por 12 meses E a média real pelos {$mesesComRealizado} meses com movimentação. Mencione o valor orçado apenas como referência comparativa secundária."
                    ];

                case "listar_contas_a_receber":
                    $periodo = trim((string)($args["periodo"] ?? ""));
                    $clienteTermo = trim((string)($args["cliente"] ?? ""));
                    $status = trim((string)($args["status"] ?? "pendente"));
                    $limite = min(max((int)($args["limite"] ?? 25), 1), 50);

                    $q = DB::table('lancamentos as l')
                        ->leftJoin('pessoas as p', 'l.pessoa_id', '=', 'p.id')
                        ->leftJoin('classificacao_financeira as c', 'l.classificacao_financeira_id', '=', 'c.id')
                        ->where('l.tipo', 'receita');

                    if ($periodo !== "") {
                        $q->where('l.data_vencimento', 'LIKE', "{$periodo}%");
                    }

                    if ($status === 'pendente') {
                        $q->whereIn('l.status', ['pendente', 'aberto', 'pago_parcial']);
                    } elseif ($status === 'pago') {
                        $q->whereIn('l.status', ['pago', 'liquidado']);
                    }

                    if ($clienteTermo !== "") {
                        $q->where(function($sub) use ($clienteTermo) {
                            $sub->where('p.nome', 'LIKE', "%{$clienteTermo}%")
                                ->orWhere('l.descricao', 'LIKE', "%{$clienteTermo}%");
                        });
                    }

                    $q->orderBy('l.data_vencimento', 'asc');

                    $itens = $q->select(
                        'l.id',
                        'l.descricao',
                        'l.valor_total',
                        'l.status',
                        'l.data_vencimento',
                        DB::raw("COALESCE(p.nome, 'Cliente não informado') as cliente"),
                        DB::raw("COALESCE(c.nome, 'Geral') as categoria")
                    )->limit($limite)->get();

                    $totalPeriodo = 0;
                    $listaFormatada = [];
                    foreach ($itens as $it) {
                        $v = (float)$it->valor_total;
                        $totalPeriodo += $v;
                        $listaFormatada[] = [
                            "id" => $it->id,
                            "cliente" => $it->cliente,
                            "categoria" => $it->categoria,
                            "valor" => round($v, 2),
                            "valor_formatado" => "R$ " . number_format($v, 2, ',', '.'),
                            "vencimento" => date('d/m/Y', strtotime($it->data_vencimento)),
                            "status" => $it->status,
                            "descricao" => $it->descricao
                        ];
                    }

                    return [
                        "periodo" => $periodo ?: "todos",
                        "status_filtrado" => $status,
                        "total_registros" => count($listaFormatada),
                        "soma_total" => round($totalPeriodo, 2),
                        "soma_formatada" => "R$ " . number_format($totalPeriodo, 2, ',', '.'),
                        "receitas" => $listaFormatada
                    ];

                case "comparativo_lives_recentes":
                    $limite = min(max((int)($args["quantidade_lives"] ?? 5), 1), 15);
                    $periodo = trim((string)($args["periodo"] ?? ""));

                    $q = DB::table('lives')->orderByDesc('data');
                    if ($periodo !== "") {
                        $q->where('data', 'LIKE', "{$periodo}%");
                    }
                    $lives = $q->limit($limite)->get();

                    $comparativo = [];
                    $totalGeralFaturamento = 0;
                    $totalGeralPecas = 0;

                    foreach ($lives as $lv) {
                        $stats = DB::table('sacolinhas')
                            ->where('live_id', $lv->id)
                            ->select(
                                DB::raw("COUNT(DISTINCT user_id) as total_clientes"),
                                DB::raw("COUNT(*) as total_pecas"),
                                DB::raw("COALESCE(SUM(price * quantity), 0) as faturamento_bruto"),
                                DB::raw("COUNT(CASE WHEN status = 'pedido' THEN 1 END) as pecas_viraram_pedido"),
                                DB::raw("COALESCE(SUM(CASE WHEN status = 'pedido' THEN price * quantity ELSE 0 END), 0) as valor_virou_pedido")
                            )->first();

                        $fatBruto = (float)($stats->faturamento_bruto ?? 0);
                        $valPedido = (float)($stats->valor_virou_pedido ?? 0);
                        $taxaConversao = $fatBruto > 0 ? round(($valPedido / $fatBruto) * 100, 1) : 0;
                        $totalClientes = (int)($stats->total_clientes ?? 0);
                        $ticketMedio = $totalClientes > 0 ? round($fatBruto / $totalClientes, 2) : 0;

                        $totalGeralFaturamento += $fatBruto;
                        $totalGeralPecas += (int)($stats->total_pecas ?? 0);

                        $comparativo[] = [
                            "live_id" => $lv->id,
                            "data" => date('d/m/Y', strtotime($lv->data)),
                            "tipo" => $lv->tipo ?? "Normal",
                            "faturamento_bruto" => round($fatBruto, 2),
                            "faturamento_formatado" => "R$ " . number_format($fatBruto, 2, ',', '.'),
                            "total_pecas" => (int)($stats->total_pecas ?? 0),
                            "total_clientes" => $totalClientes,
                            "ticket_medio_cliente" => "R$ " . number_format($ticketMedio, 2, ',', '.'),
                            "valor_virou_pedido" => "R$ " . number_format($valPedido, 2, ',', '.'),
                            "taxa_conversao_pedido" => $taxaConversao . "%"
                        ];
                    }

                    return [
                        "total_lives_analisadas" => count($comparativo),
                        "faturamento_total_periodo" => "R$ " . number_format($totalGeralFaturamento, 2, ',', '.'),
                        "faturamento_medio_por_live" => count($comparativo) > 0 ? "R$ " . number_format($totalGeralFaturamento / count($comparativo), 2, ',', '.') : "R$ 0,00",
                        "total_pecas_vendidas" => $totalGeralPecas,
                        "lives" => $comparativo
                    ];

                case "resumo_envios_pendentes":
                    $limite = min(max((int)($args["limite"] ?? 25), 1), 50);

                    $pedidos = DB::table('pedidos as p')
                        ->join('users as u', 'p.user_id', '=', 'u.id')
                        ->where('p.status_pagamento', 'aprovado')
                        ->whereIn('p.status_pedido', ['confirmado', 'processando', 'embalado', 'pago'])
                        ->where(function($sub) {
                            $sub->whereNull('p.codigo_rastreamento')
                                ->orWhere('p.codigo_rastreamento', '')
                                ->orWhereNull('p.data_envio');
                        })
                        ->orderBy('p.data_pedido', 'asc')
                        ->select(
                            'p.id',
                            'p.numero_pedido',
                            'p.data_pedido',
                            'p.status_pedido',
                            'p.valor_total',
                            'p.cidade_entrega',
                            'p.estado_entrega',
                            'p.melhor_envio_id',
                            'u.name as cliente'
                        )
                        ->limit($limite)
                        ->get();

                    $totalGeral = DB::table('pedidos')
                        ->where('status_pagamento', 'aprovado')
                        ->whereIn('status_pedido', ['confirmado', 'processando', 'embalado', 'pago'])
                        ->where(function($sub) {
                            $sub->whereNull('codigo_rastreamento')
                                ->orWhere('codigo_rastreamento', '')
                                ->orWhereNull('data_envio');
                        })
                        ->count();

                    $lista = [];
                    foreach ($pedidos as $ped) {
                        $lista[] = [
                            "pedido" => $ped->numero_pedido ?: "#{$ped->id}",
                            "cliente" => $ped->cliente,
                            "cidade_uf" => trim(($ped->cidade_entrega ?? '') . ' / ' . ($ped->estado_entrega ?? ''), ' /'),
                            "data_pedido" => date('d/m/Y H:i', strtotime($ped->data_pedido)),
                            "valor_total" => "R$ " . number_format($ped->valor_total, 2, ',', '.'),
                            "status_atual" => $ped->status_pedido,
                            "etiqueta_melhor_envio" => !empty($ped->melhor_envio_id) ? "Gerada ({$ped->melhor_envio_id})" : "Pendente"
                        ];
                    }

                    return [
                        "total_pedidos_aguardando_expedicao" => $totalGeral,
                        "registros_retornados" => count($lista),
                        "pedidos" => $lista
                    ];

                case "top_sacolinhas_acumuladas":
                    $limite = min(max((int)($args["limite"] ?? 20), 1), 50);

                    $sacolinhas = DB::table('sacolinhas as s')
                        ->join('users as u', 's.user_id', '=', 'u.id')
                        ->where('s.status', 'aberta')
                        ->select(
                            's.user_id',
                            'u.name as cliente',
                            'u.whatsapp',
                            'u.instagram',
                            DB::raw("COUNT(*) as total_pecas"),
                            DB::raw("SUM(s.price * s.quantity) as valor_acumulado"),
                            DB::raw("MIN(s.add_at) as data_primeira_peca")
                        )
                        ->groupBy('s.user_id', 'u.name', 'u.whatsapp', 'u.instagram')
                        ->orderByDesc('valor_acumulado')
                        ->limit($limite)
                        ->get();

                    $ranking = [];
                    foreach ($sacolinhas as $sac) {
                        $primeiraData = $sac->data_primeira_peca ? new \DateTime($sac->data_primeira_peca) : new \DateTime();
                        $hoje = new \DateTime();
                        $diasAcumulando = $hoje->diff($primeiraData)->days;

                        $ranking[] = [
                            "cliente" => $sac->cliente,
                            "contato" => $sac->whatsapp ?: ($sac->instagram ?: "N/D"),
                            "total_pecas" => (int)$sac->total_pecas,
                            "valor_acumulado" => (float)$sac->valor_acumulado,
                            "valor_formatado" => "R$ " . number_format($sac->valor_acumulado, 2, ',', '.'),
                            "data_primeira_peca" => date('d/m/Y', strtotime($sac->data_primeira_peca)),
                            "dias_acumulando" => $diasAcumulando,
                            "situacao" => $diasAcumulando > 31 ? "Vencida (> 31 dias)" : "Em dia"
                        ];
                    }

                    return [
                        "total_clientes_ranking" => count($ranking),
                        "ranking" => $ranking
                    ];

                case "resumo_clube_mania":
                    $periodo = trim((string)($args["periodo"] ?? date('Y-m')));
                    if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
                        $periodo = date('Y-m');
                    }
                    $ano = (int)date('Y', strtotime($periodo . '-01'));
                    $mes = (int)date('m', strtotime($periodo . '-01'));

                    $ativas = DB::table('clube_assinaturas')->where('status', 'ativa')->count();
                    $canceladas = DB::table('clube_assinaturas')->where('status', 'cancelada')->count();
                    $inativas = DB::table('clube_assinaturas')->where('status', 'inativa')->count();

                    $novasMes = DB::table('clube_assinaturas')
                        ->where('created_at', 'LIKE', "{$periodo}%")
                        ->count();

                    // Mensalidades do mês na tabela clube_mensalidades
                    $mensalidadesTotal = DB::table('clube_mensalidades')
                        ->where('competencia_ano', $ano)
                        ->where('competencia_mes', $mes)
                        ->count();
                    $mensalidadesPagas = DB::table('clube_mensalidades')
                        ->where('competencia_ano', $ano)
                        ->where('competencia_mes', $mes)
                        ->where('status_pagamento', 'pago')
                        ->count();
                    $mensalidadesPendentes = DB::table('clube_mensalidades')
                        ->where('competencia_ano', $ano)
                        ->where('competencia_mes', $mes)
                        ->where('status_pagamento', 'pendente')
                        ->count();

                    $mrrEstimado = $ativas * 50.00;

                    return [
                        "periodo" => "{$ano}-" . str_pad($mes, 2, '0', STR_PAD_LEFT),
                        "assinaturas_ativas" => $ativas,
                        "assinaturas_canceladas" => $canceladas,
                        "assinaturas_inativas" => $inativas,
                        "novas_assinaturas_no_mes" => $novasMes,
                        "mrr_recorrencia_estimada" => "R$ " . number_format($mrrEstimado, 2, ',', '.'),
                        "mensalidades_do_mes" => [
                            "total_geradas" => $mensalidadesTotal,
                            "pagas" => $mensalidadesPagas,
                            "pendentes_inadimplentes" => $mensalidadesPendentes,
                            "taxa_inadimplencia" => $mensalidadesTotal > 0 ? round(($mensalidadesPendentes / $mensalidadesTotal) * 100, 1) . "%" : "0%"
                        ]
                    ];

                case "resumo_desapegos_periodo":
                    $periodo = trim((string)($args["periodo"] ?? date('Y-m')));
                    if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
                        $periodo = date('Y-m');
                    }

                    $avaliacoes = DB::table('avaliacoes')
                        ->where('data_avaliacao', 'LIKE', "{$periodo}%")
                        ->get();

                    $totalLotes = count($avaliacoes);
                    $totalVenda = 0;
                    $totalPayout = 0;
                    $statusContagem = [];

                    foreach ($avaliacoes as $av) {
                        $totalVenda += (float)$av->total_venda;
                        $totalPayout += (float)$av->total_payout;
                        $st = $av->status ?: 'indefinido';
                        $statusContagem[$st] = ($statusContagem[$st] ?? 0) + 1;
                    }

                    $totalPecas = DB::table('avaliacao_items as ai')
                        ->join('avaliacoes as a', 'ai.avaliacao_id', '=', 'a.id')
                        ->where('a.data_avaliacao', 'LIKE', "{$periodo}%")
                        ->count();

                    $margemProjetada = round($totalVenda - $totalPayout, 2);

                    return [
                        "periodo" => $periodo,
                        "total_lotes_recebidos" => $totalLotes,
                        "total_pecas_avaliadas" => $totalPecas,
                        "total_projetado_venda" => "R$ " . number_format($totalVenda, 2, ',', '.'),
                        "total_payout_fornecedoras" => "R$ " . number_format($totalPayout, 2, ',', '.'),
                        "margem_bruta_projetada" => "R$ " . number_format($margemProjetada, 2, ',', '.'),
                        "distribuicao_status_lotes" => $statusContagem
                    ];

                case "consultar_contas_bancarias":
                    $termo = trim((string)($args["termo"] ?? ""));
                    $q = DB::table('contas_bancarias');
                    if ($termo !== "") {
                        $q->where('nome', 'LIKE', "%{$termo}%");
                    }
                    $contasDb = $q->get();
                    $retornoContas = [];
                    foreach ($contasDb as $c) {
                        $saldoInicial = (float)($c->saldo_inicial ?? 0);
                        if (str_contains(strtolower($c->nome), 'carteira')) {
                            $subQueryMaxDate = DB::table('conta_corrente')->select('user_id', DB::raw('MAX(data_movimentacao) as max_date'))->groupBy('user_id');
                            $subQueryMaxId = DB::table('conta_corrente as cc')->joinSub($subQueryMaxDate, 'tm', function($join) {
                                $join->on('cc.user_id', '=', 'tm.user_id')->on('cc.data_movimentacao', '=', 'tm.max_date');
                            })->select('cc.user_id', DB::raw('MAX(cc.id) as max_id'))->groupBy('cc.user_id');
                            $saldoAtual = (float)DB::table('conta_corrente as cc')->joinSub($subQueryMaxId, 'mi', function($join) {
                                $join->on('cc.id', '=', 'mi.max_id');
                            })->sum('cc.saldo_atual');
                            $entradas = 0.0;
                            $saidas = 0.0;
                        } else {
                            $entradas = (float)DB::table('movimentacoes as m')
                                ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                                ->where('m.conta_bancaria_id', $c->id)
                                ->where('l.tipo', 'receita')
                                ->sum('m.valor_pago');
                            $saidas = (float)DB::table('movimentacoes as m')
                                ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                                ->where('m.conta_bancaria_id', $c->id)
                                ->where('l.tipo', 'despesa')
                                ->sum('m.valor_pago');
                            $saldoAtual = round($saldoInicial + $entradas - $saidas, 2);
                        }
                        $retornoContas[] = [
                            "id" => $c->id,
                            "nome" => $c->nome,
                            "tipo" => $c->tipo,
                            "saldo_inicial" => $saldoInicial,
                            "total_receitas_entradas" => $entradas,
                            "total_despesas_saidas" => $saidas,
                            "saldo_atual_sistema" => $saldoAtual
                        ];
                    }
                    return [
                        "total_contas" => count($retornoContas),
                        "contas" => $retornoContas
                    ];

                case "auditar_divergencia_saldo_conta":
                    $contaNomeOuId = trim((string)($args["conta"] ?? ""));
                    $saldoReal = isset($args["saldo_real"]) && is_numeric($args["saldo_real"]) ? (float)$args["saldo_real"] : null;
                    $diferencaInformada = isset($args["diferenca"]) && is_numeric($args["diferenca"]) ? (float)$args["diferenca"] : null;

                    if ($contaNomeOuId === "") {
                        return ["erro" => "Nome ou ID da conta bancária obrigatório."];
                    }

                    $conta = null;
                    if (is_numeric($contaNomeOuId)) {
                        $conta = \App\Models\ContaBancaria::find((int)$contaNomeOuId);
                    } else {
                        $conta = \App\Models\ContaBancaria::where('nome', 'like', "%{$contaNomeOuId}%")->first();
                    }

                    if (!$conta) {
                        return ["erro" => "Conta bancária '{$contaNomeOuId}' não encontrada."];
                    }

                    $contaId = $conta->id;
                    $saldoInicial = (float)($conta->saldo_inicial ?? 0);

                    $entradas = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('m.conta_bancaria_id', $contaId)
                        ->where('l.tipo', 'receita')
                        ->sum('m.valor_pago');

                    $saidas = (float)DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('m.conta_bancaria_id', $contaId)
                        ->where('l.tipo', 'despesa')
                        ->sum('m.valor_pago');

                    $saldoSistema = round($saldoInicial + $entradas - $saidas, 2);

                    $diff = null;
                    if ($saldoReal !== null) {
                        $diff = round($saldoSistema - (float)$saldoReal, 2);
                    } elseif ($diferencaInformada !== null) {
                        $diff = round((float)$diferencaInformada, 2);
                    }

                    $diagnosticos = [];

                    if ($diff !== null && abs($diff) > 0.001) {
                        $absDiff = abs($diff);

                        // A) Discrepâncias de taxas de transações conciliadas do extrato (ex: Mercado Pago)
                        $transacoesExtrato = DB::table('transacoes_extrato')
                            ->where('conta_bancaria_id', $contaId)
                            ->where('status', 'conciliado')
                            ->orderByDesc('data')
                            ->limit(40)
                            ->get();

                        foreach ($transacoesExtrato as $tx) {
                            $mov = DB::table('movimentacoes')->where('id', $tx->movimentacao_id)->first();
                            if (!$mov) continue;

                            $lanc = DB::table('lancamentos')->where('id', $mov->lancamento_id)->first();
                            if (!$lanc) continue;

                            if ($lanc->tipo === 'receita') {
                                $valorBrutoLanc = (float)$mov->valor_pago;
                                $valorRealExtrato = (float)$tx->valor;

                                $taxaLancada = (float)DB::table('lancamentos as l')
                                    ->join('movimentacoes as m', 'm.lancamento_id', '=', 'l.id')
                                    ->where('m.conta_bancaria_id', $contaId)
                                    ->where('l.tipo', 'despesa')
                                    ->where('l.descricao', 'like', "%{$tx->fitid}%")
                                    ->sum('m.valor_pago');

                                $taxaRealBanco = round($valorBrutoLanc - $valorRealExtrato, 2);
                                $impactoSistema = $valorBrutoLanc - $taxaLancada;
                                $divergenciaTx = round($impactoSistema - $valorRealExtrato, 2);

                                if (abs($divergenciaTx - $diff) < 0.05) {
                                    $diagnosticos[] = [
                                        "tipo_divergencia" => "erro_calculo_taxa_conciliacao",
                                        "transacao_extrato_id" => $tx->id,
                                        "fitid" => $tx->fitid,
                                        "data" => date('d/m/Y', strtotime($tx->data)),
                                        "descricao_extrato" => $tx->descricao,
                                        "pedido_vinculado" => $lanc->descricao,
                                        "valor_bruto_pedido" => $valorBrutoLanc,
                                        "valor_liquido_banco_extrato" => $valorRealExtrato,
                                        "taxa_real_cobrada_pelo_banco" => $taxaRealBanco,
                                        "taxa_despesa_registrada_no_sistema" => $taxaLancada,
                                        "diferenca_gerada_no_saldo" => $divergenciaTx,
                                        "conclusao" => "CAUSA RAIZ ENCONTRADA: Na transação fitid {$tx->fitid} referente a '{$lanc->descricao}', o valor bruto é R$ {$valorBrutoLanc}, mas no banco entraram líquidos R$ {$valorRealExtrato} (Taxa real cobrada pelo Mercado Pago: R$ {$taxaRealBanco}). O sistema lançou uma taxa de apenas R$ {$taxaLancada}. Faltou lançar R$ {$divergenciaTx} de despesa de taxa, o que deixou o saldo do sistema com exatamente R$ {$divergenciaTx} a mais!"
                                    ];
                                }
                            }
                        }

                        // B) Se não encontrou por taxa, procura movimentações com valor exato da diferença
                        if (empty($diagnosticos)) {
                            $movsExatas = DB::table('movimentacoes as m')
                                ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                                ->where('m.conta_bancaria_id', $contaId)
                                ->whereBetween('m.valor_pago', [$absDiff - 0.02, $absDiff + 0.02])
                                ->select('m.id as mov_id', 'm.data_pagamento', 'm.valor_pago', 'l.id as lanc_id', 'l.tipo', 'l.descricao')
                                ->get();

                            foreach ($movsExatas as $me) {
                                $diagnosticos[] = [
                                    "tipo_divergencia" => "movimentacao_valor_exato",
                                    "detalhes" => "Movimentação #{$me->mov_id} em " . date('d/m/Y', strtotime($me->data_pagamento)) . " tem o valor exato da diferença (R$ {$me->valor_pago}): '{$me->descricao}' (Tipo: {$me->tipo})."
                                ];
                            }
                        }
                    }

                    // Últimas movimentações recentes para contextualizar
                    $ultimasMovs = DB::table('movimentacoes as m')
                        ->join('lancamentos as l', 'l.id', '=', 'm.lancamento_id')
                        ->where('m.conta_bancaria_id', $contaId)
                        ->select('m.id', 'm.data_pagamento', 'm.valor_pago', 'l.tipo', 'l.descricao')
                        ->orderByDesc('m.data_pagamento')
                        ->orderByDesc('m.id')
                        ->limit(6)
                        ->get();

                    $historicoRecente = [];
                    foreach ($ultimasMovs as $um) {
                        $historicoRecente[] = [
                            "data" => date('d/m/Y', strtotime($um->data_pagamento)),
                            "valor" => (float)$um->valor_pago,
                            "tipo" => $um->tipo,
                            "descricao" => $um->descricao
                        ];
                    }

                    return [
                        "conta" => [
                            "id" => $conta->id,
                            "nome" => $conta->nome,
                            "saldo_inicial" => $saldoInicial,
                            "total_receitas_entradas" => $entradas,
                            "total_despesas_saidas" => $saidas,
                            "saldo_calculado_sistema" => $saldoSistema
                        ],
                        "saldo_real_informado" => $saldoReal,
                        "diferenca_saldo" => $diff,
                        "interpretacao" => $diff > 0 ? "O sistema está com R$ " . abs($diff) . " A MAIS que o saldo real informado." : "O sistema está com R$ " . abs($diff) . " A MENOS que o saldo real informado.",
                        "diagnostico_principal" => $diagnosticos[0] ?? null,
                        "todos_diagnosticos" => $diagnosticos,
                        "ultimas_movimentacoes_sistema" => $historicoRecente
                    ];

                case "resumo_carteira_clientes":
                    $subQueryMaxDate = DB::table('conta_corrente')
                        ->select('user_id', DB::raw('MAX(data_movimentacao) as max_date'))
                        ->groupBy('user_id');

                    $subQueryMaxId = DB::table('conta_corrente as cc')
                        ->joinSub($subQueryMaxDate, 'tm', function($join) {
                            $join->on('cc.user_id', '=', 'tm.user_id')
                                 ->on('cc.data_movimentacao', '=', 'tm.max_date');
                        })
                        ->select('cc.user_id', DB::raw('MAX(cc.id) as max_id'))
                        ->groupBy('cc.user_id');

                    $ultimosSaldos = DB::table('conta_corrente as cc')
                        ->joinSub($subQueryMaxId, 'mi', function($join) {
                            $join->on('cc.id', '=', 'mi.max_id');
                        })
                        ->select('cc.user_id', 'cc.saldo_atual')
                        ->get();

                    $negativos = $ultimosSaldos->where('saldo_atual', '<', 0);
                    $positivos = $ultimosSaldos->where('saldo_atual', '>', 0);
                    $zerados = $ultimosSaldos->where('saldo_atual', '==', 0);

                    return [
                        "saldo_consolidado_carteira_painel" => round($ultimosSaldos->sum('saldo_atual'), 2),
                        "total_clientes_com_carteira" => $ultimosSaldos->count(),
                        "clientes_com_saldo_negativo_devedores" => [
                            "quantidade" => $negativos->count(),
                            "soma_total_dividas" => round($negativos->sum('saldo_atual'), 2)
                        ],
                        "clientes_com_saldo_positivo_credito" => [
                            "quantidade" => $positivos->count(),
                            "soma_total_creditos" => round($positivos->sum('saldo_atual'), 2)
                        ],
                        "clientes_zerados" => $zerados->count(),
                        "explicacao_importante" => "Estes são os saldos REAIS e ATUAIS dos clientes (pegando a última movimentação de cada um). O saldo consolidado bate exatamente com o valor exibido na conta bancária 'Carteira Cliente' no painel."
                    ];

                case "relatorio_orcamento_previsto_realizado":
                    $periodoInput = $args["periodo"] ?? null;
                    $periodo = $periodoInput 
                        ? \Carbon\Carbon::parse($periodoInput)->startOfMonth()
                        : \Carbon\Carbon::now()->startOfMonth();
                    
                    $inicioPeriodo = $periodo->copy()->startOfMonth()->toDateString();
                    $fimPeriodo = $periodo->copy()->endOfMonth()->toDateString();
                    $periodoDate = $periodo->copy()->startOfMonth()->toDateString();

                    $classificacoes = \App\Models\ClassificacaoFinanceira::select(
                            'classificacao_financeira.*',
                            DB::raw("(
                                SELECT COALESCE(SUM(
                                    CASE 
                                        WHEN l.tipo = classificacao_financeira.tipo_natureza COLLATE utf8mb4_unicode_ci THEN l.valor_total 
                                        ELSE -l.valor_total 
                                    END
                                ), 0)
                                FROM lancamentos l
                                WHERE l.classificacao_financeira_id = classificacao_financeira.id
                                  AND l.status = 'pago'
                                  AND l.data_vencimento BETWEEN '{$inicioPeriodo}' AND '{$fimPeriodo}'
                                  AND (classificacao_financeira.id NOT IN (15, 17) OR l.referencia_tipo = 'pedido')
                            ) AS realizado")
                        )
                        ->whereNotIn('classificacao_financeira.nome', ['Recarga de Carteira', 'Aporte de Carteira'])
                        ->with(['orcamentos' => function ($q) use ($periodoDate) {
                            $q->where('periodo', $periodoDate);
                        }])
                        ->orderBy('tipo_natureza')
                        ->orderBy('codigo_contabil')
                        ->get();

                    $despesasEstouradas = [];
                    $despesasNaoOrcadas = [];
                    $despesasEmDia = [];
                    $receitasAbaixoMeta = [];
                    $receitasAcimaMeta = [];
                    $totalPrevistoDespesa = 0;
                    $totalRealizadoDespesa = 0;
                    $totalPrevistoReceita = 0;
                    $totalRealizadoReceita = 0;

                    foreach ($classificacoes as $c) {
                        $orc = $c->orcamentos->first();
                        $previsto = $orc ? (float) $orc->valor_previsto : 0.0;
                        $realizado = (float) $c->realizado;
                        $diferenca = $previsto - $realizado;
                        $percentual = $previsto > 0 ? round(($realizado / $previsto) * 100, 1) : 0;

                        if ($c->tipo_natureza === 'despesa') {
                            $totalPrevistoDespesa += $previsto;
                            $totalRealizadoDespesa += $realizado;

                            if ($previsto > 0 && $realizado > $previsto) {
                                $despesasEstouradas[] = [
                                    "codigo" => $c->codigo_contabil,
                                    "categoria" => $c->nome,
                                    "valor_previsto" => $previsto,
                                    "valor_realizado" => $realizado,
                                    "estouro" => round($realizado - $previsto, 2),
                                    "percentual_gasto" => $percentual . "%"
                                ];
                            } elseif ($previsto == 0 && $realizado > 0) {
                                $despesasNaoOrcadas[] = [
                                    "codigo" => $c->codigo_contabil,
                                    "categoria" => $c->nome,
                                    "valor_realizado" => $realizado
                                ];
                            } elseif ($previsto > 0) {
                                $despesasEmDia[] = [
                                    "codigo" => $c->codigo_contabil,
                                    "categoria" => $c->nome,
                                    "valor_previsto" => $previsto,
                                    "valor_realizado" => $realizado,
                                    "saldo_restante" => round($diferenca, 2),
                                    "percentual_gasto" => $percentual . "%"
                                ];
                            }
                        } else {
                            $totalPrevistoReceita += $previsto;
                            $totalRealizadoReceita += $realizado;

                            if ($previsto > 0 && $realizado < $previsto) {
                                $receitasAbaixoMeta[] = [
                                    "codigo" => $c->codigo_contabil,
                                    "categoria" => $c->nome,
                                    "valor_previsto" => $previsto,
                                    "valor_realizado" => $realizado,
                                    "faltante" => round($previsto - $realizado, 2),
                                    "atingido" => $percentual . "%"
                                ];
                            } elseif ($realizado > 0) {
                                $receitasAcimaMeta[] = [
                                    "codigo" => $c->codigo_contabil,
                                    "categoria" => $c->nome,
                                    "valor_previsto" => $previsto,
                                    "valor_realizado" => $realizado,
                                    "atingido" => $percentual . "%"
                                ];
                            }
                        }
                    }

                    return [
                        "periodo_analisado" => $periodo->format('m/Y'),
                        "resumo_geral" => [
                            "total_despesas_previstas" => round($totalPrevistoDespesa, 2),
                            "total_despesas_realizadas" => round($totalRealizadoDespesa, 2),
                            "total_receitas_previstas" => round($totalPrevistoReceita, 2),
                            "total_receitas_realizadas" => round($totalRealizadoReceita, 2)
                        ],
                        "despesas_estouradas_fora_do_previsto" => $despesasEstouradas,
                        "despesas_nao_orcadas_realizadas" => $despesasNaoOrcadas,
                        "receitas_abaixo_da_meta" => $receitasAbaixoMeta,
                        "despesas_em_dia" => $despesasEmDia
                    ];

                case "resumo_orcamento_proporcional":
                    $categoriaNome = trim($args["categoria"] ?? "Pro labore");
                    $periodoInput = $args["periodo"] ?? null;
                    $agora = \Carbon\Carbon::now();
                    $dataRef = $periodoInput 
                        ? \Carbon\Carbon::parse($periodoInput)->startOfMonth()
                        : $agora->copy();
                    
                    $diasNoMes = $dataRef->daysInMonth;
                    $isMesCorrente = ($dataRef->format('Y-m') === $agora->format('Y-m'));
                    $diaAtual = $isMesCorrente ? $agora->day : $diasNoMes;
                    $percentualMesDecorrido = round(($diaAtual / $diasNoMes) * 100, 1);
                    
                    $queryClass = \App\Models\ClassificacaoFinanceira::query();
                    if (stripos($categoriaNome, 'labore') !== false) {
                        $classificacao = $queryClass->where(function($q) {
                            $q->where('nome', 'like', '%Pro labore%')
                              ->orWhere('id', 40);
                        })->first();
                    } else {
                        $classificacao = $queryClass->where('nome', 'like', "%{$categoriaNome}%")->first();
                    }

                    if (!$classificacao) {
                        return ["erro" => "Categoria financeira '{$categoriaNome}' não foi encontrada."];
                    }

                    $periodoDate = $dataRef->copy()->startOfMonth()->toDateString();
                    $orcamento = \App\Models\Orcamento::where('classificacao_financeira_id', $classificacao->id)
                        ->whereDate('periodo', $periodoDate)
                        ->first();
                    
                    $valorPrevistoMes = $orcamento ? (float) $orcamento->valor_previsto : 0.0;
                    $proporcionalEsperado = round(($valorPrevistoMes * $diaAtual) / $diasNoMes, 2);
                    
                    $inicioMes = $dataRef->copy()->startOfMonth()->toDateString();
                    $fimMes = $dataRef->copy()->endOfMonth()->toDateString();
                    
                    $valorGastoRealizado = (float) \App\Models\Lancamento::where('classificacao_financeira_id', $classificacao->id)
                        ->where('status', 'pago')
                        ->whereBetween('data_vencimento', [$inicioMes, $fimMes])
                        ->sum('valor_total');
                        
                    $diferencaProporcional = round($proporcionalEsperado - $valorGastoRealizado, 2);
                    $saldoRestanteOrcamento = round($valorPrevistoMes - $valorGastoRealizado, 2);
                    $percentualGastoDoTotal = $valorPrevistoMes > 0 ? round(($valorGastoRealizado / $valorPrevistoMes) * 100, 1) : 0;
                    
                    $dentroDoRitmo = $valorGastoRealizado <= $proporcionalEsperado;
                    
                    return [
                        "categoria" => $classificacao->nome . " ({$classificacao->codigo_contabil})",
                        "mes_referencia" => $dataRef->format('m/Y'),
                        "dias_totais_no_mes" => $diasNoMes,
                        "dia_analisado" => $diaAtual,
                        "percentual_mes_decorrido" => "{$percentualMesDecorrido}%",
                        "prolabore_orcado_no_mes" => $valorPrevistoMes,
                        "proporcional_esperado_ate_hoje" => $proporcionalEsperado,
                        "valor_ja_gasto_realizado" => $valorGastoRealizado,
                        "diferenca_em_relacao_ao_proporcional" => abs($diferencaProporcional),
                        "situacao_ritmo" => $dentroDoRitmo 
                            ? "R$ " . number_format(abs($diferencaProporcional), 2, ',', '.') . " abaixo do esperado (ritmo controlado)"
                            : "R$ " . number_format(abs($diferencaProporcional), 2, ',', '.') . " acima do esperado (ritmo acelerado)",
                        "percentual_gasto_do_orcamento_total" => "{$percentualGastoDoTotal}%",
                        "saldo_restante_do_orcamento_mensal" => $saldoRestanteOrcamento,
                        "conclusao" => $dentroDoRitmo
                            ? "O gasto está dentro do ritmo previsto para o período, restando R$ " . number_format($saldoRestanteOrcamento, 2, ',', '.') . " do orçamento mensal."
                            : "O gasto está acima do proporcional previsto para o dia de hoje em R$ " . number_format(abs($diferencaProporcional), 2, ',', '.') . "."
                    ];

                case "consultar_codigo_controller":
                    $termo = trim($args["controller_ou_termo"] ?? "");
                    if (empty($termo)) {
                        return ["erro" => "Informe o nome do controller ou termo a ser consultado."];
                    }

                    $basePaths = [
                        app_path('Http/Controllers'),
                        app_path('Services')
                    ];

                    $arquivosEncontrados = [];
                    foreach ($basePaths as $bp) {
                        if (!is_dir($bp)) continue;
                        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($bp));
                        foreach ($iterator as $file) {
                            if ($file->isFile() && $file->getExtension() === 'php') {
                                $fn = $file->getFilename();
                                if (stripos($fn, $termo) !== false) {
                                    $arquivosEncontrados[] = $file->getPathname();
                                }
                            }
                        }
                    }

                    if (empty($arquivosEncontrados)) {
                        return ["aviso" => "Nenhum controller ou service encontrado com o termo '{$termo}'."];
                    }

                    $arquivoAlvo = $arquivosEncontrados[0];
                    $conteudo = file_get_contents($arquivoAlvo);

                    // Truncamento inteligente se o arquivo for muito longo
                    if (mb_strlen($conteudo) > 7000) {
                        $conteudoTruncado = mb_substr($conteudo, 0, 7000) . "\n... [continuação do arquivo truncada para economizar tokens]";
                    } else {
                        $conteudoTruncado = $conteudo;
                    }

                    return [
                        "controller_identificado" => basename($arquivoAlvo),
                        "caminho" => str_replace(base_path(), '', $arquivoAlvo),
                        "codigo_fonte_regras" => $conteudoTruncado
                    ];

                case "contagem_estoque":
                    $status = $args["status"] ?? null;
                    $query = DB::table("items");
                    if ($status) {
                        $query->where("status", $status);
                    } else {
                        $query->whereIn("status", ["disponivel", "loja", "sacolinha"]);
                    }
                    $count = $query->count();
                    return ["quantidade" => $count, "status_pesquisado" => $status ?? "disponivel, loja e sacolinha"];

                case "itens_sacolinha":
                    $userId = $args["user_id"] ?? 0;
                    $sacolinhas = \App\Models\Sacolinhas::with("item")->where("user_id", $userId)->get();
                    $agora = \Carbon\Carbon::now();
                    $itens = [];
                    foreach ($sacolinhas as $s) {
                        $dias = $s->add_at ? $agora->diffInDays($s->add_at) : 0;
                        $itens[] = [
                            "item_id" => $s->item_id,
                            "nome" => $s->item ? $s->item->nome_do_produto : "Desconhecido",
                            "preco" => $s->price,
                            "adicionado_em" => $s->add_at ? $s->add_at->format("d/m/Y") : "Desconhecida",
                            "dias_na_sacolinha" => $dias
                        ];
                    }
                    return [
                        "total_itens" => count($itens),
                        "itens" => $itens
                    ];

                case "resumo_live":
                    $data = $args["data"] ?? null;
                    $qtdLives = max(1, min(30, (int)($args["quantidade_lives"] ?? 1)));

                    // Se solicitou analisar mais de 1 live (para médias ou comparativo)
                    if ($qtdLives > 1 && !$data) {
                        $rows = DB::select("
                            SELECT 
                                l.id as live_id, 
                                l.data, 
                                l.tipo_live,
                                COUNT(DISTINCT s.user_id) as total_sacolinhas,
                                COUNT(s.id) as total_itens,
                                SUM(s.quantity) as total_pecas,
                                COALESCE(SUM(s.price * s.quantity), 0) as faturamento,
                                COALESCE(SUM(COALESCE(i.custo, 0) * s.quantity), 0) as custo_total,
                                COALESCE(SUM((s.price - COALESCE(i.custo, 0)) * s.quantity), 0) as lucro_bruto
                            FROM lives l
                            LEFT JOIN sacolinhas s ON s.live_id = l.id
                            LEFT JOIN items i ON s.item_id = i.id
                            WHERE l.data <= CURDATE()
                            GROUP BY l.id, l.data, l.tipo_live
                            HAVING total_itens > 0
                            ORDER BY l.data DESC
                            LIMIT ?
                        ", [$qtdLives]);

                        if (empty($rows)) {
                            return ["erro" => "Nenhuma live com sacolinhas encontrada."];
                        }

                        $totSacs = 0;
                        $totItens = 0;
                        $totFat = 0;
                        $totCusto = 0;
                        $totLucro = 0;
                        $detalhes = [];

                        foreach ($rows as $r) {
                            $totSacs += (int)$r->total_sacolinhas;
                            $totItens += (int)$r->total_itens;
                            $totFat += (float)$r->faturamento;
                            $totCusto += (float)$r->custo_total;
                            $totLucro += (float)$r->lucro_bruto;
                            $detalhes[] = [
                                "live_id" => $r->live_id,
                                "data" => \Carbon\Carbon::parse($r->data)->format("d/m/Y"),
                                "tipo" => $r->tipo_live,
                                "sacolinhas" => (int)$r->total_sacolinhas,
                                "itens" => (int)$r->total_itens,
                                "faturamento" => (float)$r->faturamento,
                                "custo_itens" => (float)$r->custo_total,
                                "lucro_bruto" => (float)$r->lucro_bruto,
                                "margem" => (float)$r->faturamento > 0 ? round(((float)$r->lucro_bruto / (float)$r->faturamento) * 100, 2) . "%" : "0%"
                            ];
                        }

                        $countLives = count($rows);
                        return [
                            "amostra_lives_analisadas" => $countLives,
                            "media_sacolinhas_por_live" => round($totSacs / $countLives, 1),
                            "media_itens_por_live" => round($totItens / $countLives, 1),
                            "media_faturamento_por_live" => round($totFat / $countLives, 2),
                            "media_lucro_por_live" => round($totLucro / $countLives, 2),
                            "total_geral_faturamento" => round($totFat, 2),
                            "total_geral_custo" => round($totCusto, 2),
                            "total_geral_lucro" => round($totLucro, 2),
                            "total_geral_itens" => $totItens,
                            "detalhes_ultimas_lives" => $detalhes
                        ];
                    }

                    if ($data) {
                        $live = \App\Models\Live::whereDate("data", $data)->first();
                    } else {
                        $live = \App\Models\Live::orderBy("data", "desc")->first();
                    }

                    if (!$live) {
                        return ["erro" => "Nenhuma live encontrada na data informada."];
                    }

                    // Calcula faturamento, custo das peças e lucro bruto usando sacolinhas e items
                    $stats = DB::table("sacolinhas as s")
                        ->leftJoin("items as i", "s.item_id", "=", "i.id")
                        ->where("s.live_id", $live->id)
                        ->selectRaw("
                            COUNT(s.id) as total_itens,
                            SUM(s.quantity) as total_pecas,
                            COUNT(DISTINCT s.user_id) as total_clientes,
                            COALESCE(SUM(s.price * s.quantity), 0) as faturamento,
                            COALESCE(SUM(COALESCE(i.custo, 0) * s.quantity), 0) as custo_total,
                            COALESCE(SUM((s.price - COALESCE(i.custo, 0)) * s.quantity), 0) as lucro_bruto,
                            COUNT(CASE WHEN i.custo IS NULL OR i.custo = 0 THEN 1 END) as itens_sem_custo
                        ")
                        ->first();

                    $faturamento = (float) $stats->faturamento;
                    $custoTotal = (float) $stats->custo_total;
                    $lucroBruto = (float) $stats->lucro_bruto;
                    $margemPercentual = $faturamento > 0 ? round(($lucroBruto / $faturamento) * 100, 2) : 0;

                    return [
                        "live_id" => $live->id,
                        "data_live" => $live->data->format("d/m/Y"),
                        "tipo" => $live->tipo_live,
                        "total_itens_separados" => (int)$stats->total_itens,
                        "quantidade_pecas" => (int)$stats->total_pecas,
                        "faturamento_bruto" => $faturamento,
                        "custo_total_pecas" => $custoTotal,
                        "lucro_bruto" => $lucroBruto,
                        "margem_lucro_percentual" => "{$margemPercentual}%",
                        "itens_sem_custo_cadastrado" => (int)$stats->itens_sem_custo,
                        "clientes_distintos" => (int)$stats->total_clientes,
                        "sacolinhas" => (int)$stats->total_clientes,
                        "formula_utilizada" => "Faturamento Bruto = soma(sacolinhas.price * quantity) | Custo Total = soma(items.custo * quantity) | Lucro Bruto = Faturamento Bruto - Custo Total"
                    ];

                case "relatorio_conversao_lives_pedidos":
                    $periodoInput = $args["periodo"] ?? null;
                    $liveId = !empty($args["live_id"]) ? (int)$args["live_id"] : null;

                    $queryLives = DB::table('lives as l');
                    if ($liveId) {
                        $queryLives->where('l.id', $liveId);
                    } elseif ($periodoInput) {
                        $dt = \Carbon\Carbon::parse($periodoInput)->startOfMonth();
                        $queryLives->whereYear('l.data', $dt->year)
                                   ->whereMonth('l.data', $dt->month);
                    } else {
                        // Mês atual
                        $queryLives->whereYear('l.data', date('Y'))
                                   ->whereMonth('l.data', date('m'));
                    }

                    $livesList = $queryLives->orderByDesc('l.data')->get();

                    if ($livesList->isEmpty()) {
                        return ["mensagem" => "Nenhuma live encontrada para o período informado."];
                    }

                    $totVendidoPecas = 0;
                    $totVendidoValor = 0;
                    $totPedidoPecas = 0;
                    $totPedidoValor = 0;
                    $totAbertoPecas = 0;
                    $totAbertoValor = 0;
                    $detalhesLives = [];

                    foreach ($livesList as $live) {
                        $stats = DB::table('sacolinhas as s')
                            ->where('s.live_id', $live->id)
                            ->selectRaw("
                                COUNT(s.id) as total_itens,
                                COALESCE(SUM(s.quantity), 0) as total_pecas,
                                COALESCE(SUM(s.price * s.quantity), 0) as total_valor,
                                COALESCE(SUM(CASE WHEN s.status = 'pedido' OR (s.obs IS NOT NULL AND LOWER(s.obs) LIKE '%ped-%') THEN s.quantity ELSE 0 END), 0) as pecas_pedido,
                                COALESCE(SUM(CASE WHEN s.status = 'pedido' OR (s.obs IS NOT NULL AND LOWER(s.obs) LIKE '%ped-%') THEN s.price * s.quantity ELSE 0 END), 0) as valor_pedido,
                                COALESCE(SUM(CASE WHEN s.status != 'pedido' AND (s.obs IS NULL OR LOWER(s.obs) NOT LIKE '%ped-%') THEN s.quantity ELSE 0 END), 0) as pecas_em_aberto,
                                COALESCE(SUM(CASE WHEN s.status != 'pedido' AND (s.obs IS NULL OR LOWER(s.obs) NOT LIKE '%ped-%') THEN s.price * s.quantity ELSE 0 END), 0) as valor_em_aberto
                            ")
                            ->first();

                        if ($stats && $stats->total_pecas > 0) {
                            $pecas = (int)$stats->total_pecas;
                            $valor = (float)$stats->total_valor;
                            $pPed = (int)$stats->pecas_pedido;
                            $vPed = (float)$stats->valor_pedido;
                            $pAb = (int)$stats->pecas_em_aberto;
                            $vAb = (float)$stats->valor_em_aberto;

                            $taxaPecas = round(($pPed / $pecas) * 100, 1);
                            $taxaValor = $valor > 0 ? round(($vPed / $valor) * 100, 1) : 0;

                            $totVendidoPecas += $pecas;
                            $totVendidoValor += $valor;
                            $totPedidoPecas += $pPed;
                            $totPedidoValor += $vPed;
                            $totAbertoPecas += $pAb;
                            $totAbertoValor += $vAb;

                            $detalhesLives[] = [
                                "live_id" => $live->id,
                                "data" => date('d/m/Y', strtotime($live->data)),
                                "tipo_live" => $live->tipo_live,
                                "vendido_pecas" => $pecas,
                                "vendido_valor" => $valor,
                                "virou_pedido_pecas" => $pPed,
                                "virou_pedido_valor" => $vPed,
                                "taxa_conversao_pecas" => "{$taxaPecas}%",
                                "taxa_conversao_valor" => "{$taxaValor}%",
                                "em_aberto_pecas" => $pAb,
                                "em_aberto_valor" => $vAb
                            ];
                        }
                    }

                    $taxaGeralPecas = $totVendidoPecas > 0 ? round(($totPedidoPecas / $totVendidoPecas) * 100, 1) : 0;
                    $taxaGeralValor = $totVendidoValor > 0 ? round(($totPedidoValor / $totVendidoValor) * 100, 1) : 0;

                    return [
                        "periodo" => $periodoInput ?: date('m/Y'),
                        "total_lives_com_vendas" => count($detalhesLives),
                        "consolidado_geral" => [
                            "total_vendido_lives_pecas" => $totVendidoPecas,
                            "total_vendido_lives_valor" => round($totVendidoValor, 2),
                            "convertido_em_pedidos_pecas" => $totPedidoPecas,
                            "convertido_em_pedidos_valor" => round($totPedidoValor, 2),
                            "taxa_conversao_geral_pecas" => "{$taxaGeralPecas}%",
                            "taxa_conversao_geral_valor" => "{$taxaGeralValor}%",
                            "ainda_na_sacolinha_pecas" => $totAbertoPecas,
                            "ainda_na_sacolinha_valor" => round($totAbertoValor, 2)
                        ],
                        "ranking_por_live" => $detalhesLives
                    ];

                case "status_clube_mensalidades":
                    // Busca todos os assinantes ativos
                    $assinaturas = DB::table('clube_assinaturas')
                        ->where('status', 'ativa')
                        ->get();

                    $anoAtualNum = (int) date('Y');
                    $mesAtualNum = (int) date('n');

                    $pagos = [];
                    $pendentes = [];

                    foreach ($assinaturas as $assinatura) {
                        $user = \App\Models\User::find($assinatura->user_id);
                        $nome = $user ? $user->name : "User ID: " . $assinatura->user_id;

                        // Verifica se pagou a mensalidade do mês atual
                        $mensalidade = DB::table('clube_mensalidades')
                            ->where('user_id', $assinatura->user_id)
                            ->where('competencia_ano', $anoAtualNum)
                            ->where('competencia_mes', $mesAtualNum)
                            ->where('status_pagamento', 'pago')
                            ->first();

                        if ($mensalidade) {
                            $pagos[] = $nome;
                        } else {
                            $pendentes[] = $nome;
                        }
                    }

                    return [
                        "total_pagos" => count($pagos),
                        "total_pendentes" => count($pendentes),
                        "pagos" => $pagos,
                        "pendentes" => $pendentes
                    ];

                case "resumo_pedidos_mes":
                    $stats = DB::table('pedidos')
                        ->whereMonth('created_at', date('m'))
                        ->whereYear('created_at', date('Y'))
                        ->where('status_pagamento', 'aprovado')
                        ->selectRaw('COUNT(*) as total_pedidos, SUM(valor_total) as faturamento, AVG(valor_total) as valor_medio')
                        ->first();

                    return [
                        "mes" => date('m/Y'),
                        "total_pedidos" => (int) ($stats->total_pedidos ?? 0),
                        "faturamento" => (float) ($stats->faturamento ?? 0),
                        "valor_medio" => (float) ($stats->valor_medio ?? 0)
                    ];

                case "resumo_sacolinhas":
                    $totalSacolinhas = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->distinct('s.user_id')
                        ->count('s.user_id');

                    $sacolinhasVencidas = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotNull('s.add_at')
                        ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                        ->distinct('s.user_id')
                        ->count('s.user_id');

                    $itensVencidos = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotNull('s.add_at')
                        ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                        ->sum('s.quantity');

                    $valorTotalVencido = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotNull('s.add_at')
                        ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                        ->sum(DB::raw('s.price * s.quantity'));

                    $totalItens = DB::table('sacolinhas')->sum('quantity');

                    return [
                        "total_sacolinhas_abertas" => (int) $totalSacolinhas,
                        "sacolinhas_vencidas" => (int) $sacolinhasVencidas,
                        "sacolinhas_em_dia" => (int) ($totalSacolinhas - $sacolinhasVencidas),
                        "total_pecas_nas_sacolinhas" => (int) $totalItens,
                        "total_pecas_vencidas" => (int) $itensVencidos,
                        "valor_total_vencido_geral" => round((float) $valorTotalVencido, 2),
                        "regra_vencimento" => "Item adicionado ha mais de 31 dias (add_at + 31 dias < agora)"
                    ];

                case "listar_sacolinhas_em_dia":
                    // 1. IDs dos usuários que tem pelo menos um item vencido
                    $usuariosVencidos = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotNull('s.add_at')
                        ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) < NOW()")
                        ->distinct()
                        ->pluck('s.user_id')
                        ->toArray();

                    // 2. Clientes com sacolinhas abertas que NÃO estão na lista dos vencidos
                    $emDia = DB::table('sacolinhas as s')
                        ->join('users as u', 'u.id', '=', 's.user_id')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotIn('s.user_id', $usuariosVencidos)
                        ->select(
                            'u.name as cliente',
                            DB::raw('COUNT(s.id) as total_itens'),
                            DB::raw('MIN(s.add_at) as item_mais_antigo')
                        )
                        ->groupBy('s.user_id', 'u.name')
                        ->orderBy('u.name', 'asc')
                        ->get();

                    $listaTexto = $emDia->map(function ($c, $idx) {
                        return ($idx + 1) . ". {$c->cliente} ({$c->total_itens} itens, mais antigo em " . date('d/m/Y', strtotime($c->item_mais_antigo)) . ")";
                    })->implode("\n");

                    return [
                        "total_em_dia" => $emDia->count(),
                        "lista_formatada" => $listaTexto
                    ];

                case "listar_sacolinhas_vencidas":
                    $limite = max(1, min(30, (int)($args["limite"] ?? 10)));

                    $totaisGerais = DB::table('sacolinhas as s')
                        ->where('s.status', '!=', 'pedido')
                        ->where(function ($query) {
                            $query->whereNull('s.obs')
                                  ->orWhereRaw("LOWER(s.obs) NOT LIKE '%ped-%'");
                        })
                        ->whereNotNull('s.add_at')
                        ->whereRaw("DATE_ADD(s.add_at, INTERVAL 31 DAY) <= CURDATE()")
                        ->selectRaw("
                            COUNT(DISTINCT s.user_id) as total_clientes_vencidos,
                            SUM(s.quantity) as total_pecas_vencidas,
                            ROUND(SUM(s.quantity * s.price), 2) as valor_total_geral
                        ")
                        ->first();

                    $vencidas = DB::select("
                        SELECT 
                            u.id as user_id,
                            COALESCE(NULLIF(u.nome_cliente, ''), u.name) as cliente,
                            COUNT(s.id) as itens_vencidos,
                            SUM(s.quantity) as total_pecas_vencidas,
                            ROUND(SUM(s.quantity * s.price), 2) as valor_vencido,
                            DATEDIFF(CURDATE(), MIN(s.add_at)) as dias_mais_antigo
                        FROM sacolinhas s
                        JOIN users u ON u.id = s.user_id
                        WHERE s.add_at IS NOT NULL
                          AND u.role = 'client'
                          AND s.status != 'pedido'
                          AND (s.obs IS NULL OR LOWER(s.obs) NOT LIKE '%ped-%')
                          AND DATE(DATE_ADD(s.add_at, INTERVAL 31 DAY)) <= CURDATE()
                        GROUP BY u.id, u.nome_cliente, u.name
                        ORDER BY valor_vencido DESC
                        LIMIT ?
                    ", [$limite]);

                    if (empty($vencidas)) {
                        return ["mensagem" => "Nenhuma sacolinha vencida encontrada no momento! Todas estão em dia."];
                    }

                    $lista = [];
                    foreach ($vencidas as $idx => $v) {
                        $lista[] = [
                            "posicao" => $idx + 1,
                            "cliente" => $v->cliente,
                            "pecas_vencidas" => (int)$v->total_pecas_vencidas,
                            "valor_vencido" => (float)$v->valor_vencido,
                            "dias_parado" => (int)$v->dias_mais_antigo
                        ];
                    }

                    return [
                        "total_geral_clientes_vencidos" => (int) ($totaisGerais->total_clientes_vencidos ?? count($vencidas)),
                        "total_geral_pecas_vencidas" => (int) ($totaisGerais->total_pecas_vencidas ?? 0),
                        "valor_total_geral_todas_vencidas" => (float) ($totaisGerais->valor_total_geral ?? 0),
                        "total_clientes_listados_no_ranking" => count($vencidas),
                        "ranking_clientes_vencidos" => $lista
                    ];

                case "consultar_memoria_sql":
                    $filePath = storage_path('app/severino_memoria.json');
                    if (!file_exists($filePath)) {
                        return ["memoria" => "A memória está vazia. Nenhuma query salva ainda."];
                    }
                    $json = file_get_contents($filePath);
                    return ["memoria" => json_decode($json, true)];

                case "salvar_memoria_sql":
                    $assunto = $args["assunto"] ?? "Sem assunto";
                    $query_sql = $args["query_sql"] ?? "";
                    
                    $filePath = storage_path('app/severino_memoria.json');
                    $memoria = file_exists($filePath) ? json_decode(file_get_contents($filePath), true) : [];
                    
                    $memoria[] = [
                        "assunto" => $assunto,
                        "query_sql" => $query_sql,
                        "data" => date('Y-m-d H:i:s')
                    ];
                    
                    file_put_contents($filePath, json_encode($memoria, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                    return ["sucesso" => "Memória gravada com sucesso! Na próxima vez, você lembrará disso."];

                case "memorizar_regra_ou_preferencia":
                    $titulo = trim($args["titulo"] ?? "Regra / Atalho");
                    $conteudo = trim($args["conteudo"] ?? "");
                    $categoria = trim($args["categoria"] ?? "preferencias_usuario");
                    if (empty($conteudo)) {
                        return ["erro" => "O conteúdo da regra/atalho não pode ser vazio."];
                    }
                    $kb = \App\Models\KnowledgeBase::updateOrCreate(
                        ["title" => $titulo],
                        [
                            "category" => $categoria,
                            "content" => $conteudo,
                            "is_active" => true
                        ]
                    );
                    return [
                        "sucesso" => true,
                        "id" => $kb->id,
                        "titulo" => $kb->title,
                        "mensagem" => "Regra/preferência gravada com sucesso no banco de dados definitivo do sistema (KnowledgeBase)! Agora você lembrará disso em todas as conversas futuras."
                    ];

                case "consultar_regras_memorizadas":
                    $regras = \App\Models\KnowledgeBase::where('is_active', 1)->get(['id', 'title', 'category', 'content']);
                    return [
                        "total_regras" => $regras->count(),
                        "regras" => $regras->toArray()
                    ];

                case "mapear_modulo_sistema":
                    $modulo = strtolower($args["modulo"] ?? "");
                    switch ($modulo) {
                        case "financeiro":
                        case "extrato":
                        case "extratos":
                        case "conciliacao":
                        case "regras":
                        case "regra":
                        case "regras_conciliacao":
                        case "regras_padrao":
                        case "banco":
                        case "bancos":
                        case "orcamento":
                        case "orcamentos":
                        case "previsao":
                        case "previsoes":
                        case "previsto_realizado":
                        case "dre":
                        case "fluxo_caixa":
                        case "fluxocaixa":
                        case "lancamentos":
                        case "lancamento":
                        case "movimentacoes":
                        case "movimentacao":
                            $zoomFile = base_path('docs/areas/04_FINANCEIRO_CONCILIACAO.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['dre'])) {
                                    if (preg_match('/### Subárea 4\.1:.*?(?=### Subárea 4\.2|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO DRE (RESULTADO DO EXERCÍCIO):\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['orcamento', 'orcamentos', 'previsao', 'previsoes', 'previsto_realizado'])) {
                                    if (preg_match('/### Subárea 4\.2:.*?(?=### Subárea 4\.3|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO ORÇAMENTO (PREVISTO X REALIZADO):\n" . trim($m[0]) . "\n\nREGRA: Use sempre a ferramenta relatorio_orcamento_previsto_realizado para apurar metas vs realizado do mês!"];
                                    }
                                } elseif (in_array($modulo, ['regras', 'regra', 'regras_conciliacao', 'regras_padrao'])) {
                                    if (preg_match('/### Subárea 4\.6:.*?(?=## 📊|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO REGRAS PADRÃO DE CONCILIAÇÃO:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['conciliacao', 'extrato', 'extratos'])) {
                                    $mapaConciliacao = "";
                                    if (preg_match('/### Subárea 4\.3:.*?(?=### Subárea 4\.4|$)/s', $content, $m3)) {
                                        $mapaConciliacao .= trim($m3[0]) . "\n\n";
                                    }
                                    if (preg_match('/### Subárea 4\.6:.*?(?=## 📊|$)/s', $content, $m6)) {
                                        $mapaConciliacao .= trim($m6[0]);
                                    }
                                    return ["mapa" => "MÓDULO CONCILIAÇÃO BANCÁRIA & REGRAS PADRÃO:\n" . $mapaConciliacao];
                                } elseif (in_array($modulo, ['banco', 'bancos', 'contas_bancarias'])) {
                                    if (preg_match('/### Subárea 4\.4:.*?(?=### Subárea 4\.5|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CONTAS BANCÁRIAS:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['lancamento', 'lancamentos', 'movimentacao', 'movimentacoes'])) {
                                    if (preg_match('/### Subárea 4\.5:.*?(?=## 📊|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO LANÇAMENTOS E MOVIMENTAÇÕES:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO FINANCEIRO E BANCÁRIO:
- Controllers principais: `DreController`, `FluxoCaixaController`, `OrcamentoController`, `ConciliacaoController`, `ContaBancariaController`, `LancamentoController`, `MovimentacaoController`.
- TABELAS E COLUNAS REAIS (USE EXATAMENTE ESTAS):
  1. `contas_bancarias` (id, nome, tipo, saldo_inicial).
     * Coluna de identificação da conta é `nome` (ex: 'Inter', 'Mercado Pago', 'Caixinha'). NUNCA use 'instituicao'!
     * ATENÇÃO CRÍTICA: NÃO existe a coluna 'saldo_atual' nessa tabela!
  2. `movimentacoes` (id, lancamento_id, conta_bancaria_id, data_pagamento, valor_pago, transacao_extrato_id).
     * A coluna de valor é `valor_pago` (NUNCA use 'valor'!).
     * NÃO existe coluna 'tipo' em movimentacoes! Para saber se é entrada (receita) ou saída (despesa), faça SEMPRE `LEFT JOIN lancamentos l ON l.id = movimentacoes.lancamento_id`.
  3. `lancamentos` (id, tipo ['receita','despesa'], status ['pendente','pago_parcial','pago','cancelado'], pessoa_id, classificacao_financeira_id, data_emissao, data_vencimento, valor_total, descricao).
  4. `transacoes_extrato` (id, fitid, data, descricao, valor, tipo ['entrada','saida'], status ['pendente','conciliado','ignorado'], origem ['inter','mercadopago'], conta_bancaria_id).
     * Transações com `status = 'pendente'` são as que estão no extrato do banco mas ainda NÃO foram conciliadas no sistema.
- FÓRMULA DO SALDO REAL DE CADA CONTA BANCÁRIA:
  SELECT cb.id, cb.nome, (cb.saldo_inicial + COALESCE(SUM(CASE WHEN l.tipo = 'receita' THEN m.valor_pago ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN l.tipo = 'despesa' THEN m.valor_pago ELSE 0 END), 0)) AS saldo_real FROM contas_bancarias cb LEFT JOIN movimentacoes m ON m.conta_bancaria_id = cb.id LEFT JOIN lancamentos l ON l.id = m.lancamento_id WHERE cb.id != 3 GROUP BY cb.id, cb.nome, cb.saldo_inicial;
- FÓRMULA DE TRANSAÇÕES PENDENTES NO EXTRATO:
  SELECT id, data, origem, tipo, valor, descricao FROM transacoes_extrato WHERE status = 'pendente' ORDER BY data DESC LIMIT 10;"];
                        case "clube":
                        case "assinatura":
                        case "assinaturas":
                        case "mensalidade":
                        case "mensalidades":
                        case "desafio":
                        case "desafios":
                        case "grupos":
                        case "grupo":
                        case "pontos":
                        case "pontuacoes":
                            $zoomFile = base_path('docs/areas/05_CLUBE_MANIA.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['mensalidade', 'mensalidades'])) {
                                    if (preg_match('/### Subárea 5\.2:.*?(?=### Subárea 5\.3|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CLUBE MENSALIDADES:\n" . trim($m[0]) . "\n\nATENÇÃO: As colunas são competencia_ano (ex: 2026) e competencia_mes (1..12). NÃO existe mes_referencia!"];
                                    }
                                } elseif (in_array($modulo, ['desafio', 'desafios'])) {
                                    if (preg_match('/### Subárea 5\.4:.*?(?=### Subárea 5\.5|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CLUBE DESAFIOS:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['grupos', 'grupo'])) {
                                    if (preg_match('/### Subárea 5\.5:.*?(?=## 📊|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CLUBE GRUPOS / TRIBOS:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['pontos', 'pontuacoes'])) {
                                    if (preg_match('/### Subárea 5\.3:.*?(?=### Subárea 5\.4|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CLUBE PONTUAÇÃO:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO CLUBE MANIA:
- Controller principal: `ClubeDashboardController`, `ClubeMensalidadesController`.
- Tabelas principais:
  1. `clube_assinaturas` (id, user_id, status ['ativa','cancelada','suspensa']).
     * Assinantes ativos: `WHERE status = 'ativa'`.
  2. `clube_mensalidades` (id, user_id, assinatura_id, competencia_ano, competencia_mes, status_pagamento ['pago','pendente'], valor, pago_em).
     * ATENÇÃO CRÍTICA: O mês e ano de referência são `competencia_mes` (1..12) e `competencia_ano` (2026). NÃO use 'mes_referencia'!
  3. `pontuacoes_clientes` (user_id, mes_ano ['YYYY-MM'], total, pontos_mensalidade, pontos_itens, pontos_desafios).
  4. `desafios` (id, nome, descricao, pontos, status) e `pontos_desafio`.
  5. `grupos` (id, nome, lider_id) e `grupo_membros` (grupo_id, user_id)."];
                        case "comercial":
                        case "lives":
                        case "live":
                        case "sacolinhas":
                        case "sacolinha":
                        case "vendas":
                        case "pedidos":
                        case "pedido":
                        case "vencimentos":
                        case "vencimento":
                        case "avaliacao":
                        case "avaliacoes":
                        case "desapego":
                        case "desapegos":
                            $zoomFile = base_path('docs/areas/01_COMERCIAL_SACOLINHAS.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['avaliacao', 'avaliacoes', 'desapego', 'desapegos'])) {
                                    if (preg_match('/### Subárea 1\.5:.*?(?=## 🚫|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO AVALIAÇÃO DE DESAPEGOS:\n" . trim($m[0]) . "\n\nANTI-ALUCINAÇÃO:\n- Tabela: avaliacao_items (com 'items' em inglês)\n- Colunas reais de valor: total_venda e total_payout (NÃO use valor_total_aprovado)"];
                                    }
                                } elseif (in_array($modulo, ['pedidos', 'pedido'])) {
                                    if (preg_match('/### Subárea 1\.4:.*?(?=### Subárea 1\.5|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO PEDIDOS:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['lives', 'live'])) {
                                    if (preg_match('/### Subárea 1\.1:.*?(?=### Subárea 1\.2|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO LIVES:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['sacolinhas', 'sacolinha', 'vencimentos', 'vencimento'])) {
                                    if (preg_match('/### Subárea 1\.2:.*?(?=### Subárea 1\.4|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO SACOLINHAS E VENCIMENTOS:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO COMERCIAL, LIVES, SACOLINHAS E DESAPEGOS:
- Controllers principais: `LiveController`, `SacolinhaController`, `AdminSacolinhaController`, `SacolinhaVencidaController`, `PedidoController`, `AvaliacaoController`.
- Tabelas principais:
  1. `lives` (id, data, tipo_live, plataformas, ativo, encerrada_em).
  2. `sacolinhas` (id, user_id, item_id, live_id, quantity, price, status, add_at, obs).
     * Sacolinha Aberta: `status != 'pedido' AND (obs IS NULL OR LOWER(obs) NOT LIKE '%ped-%')`.
     * Total Sacolinhas Abertas: `COUNT(DISTINCT user_id)`.
     * Vencimento: Mais de 31 dias corridos (`DATE_ADD(add_at, INTERVAL 31 DAY) <= CURDATE()`).
  3. `pedidos` (id, numero_pedido, user_id, status_pedido, status_pagamento, valor_total, valor_frete, forma_pagamento).
     * IMPORTANTE: Não existe tabela 'pedido_items'. As peças continuam em `sacolinhas` com `obs = 'ped-{id}'` e `status = 'pedido'`.
  4. `avaliacoes` (id, user_id, tipo_compra, total_venda, total_payout, pagamento_escolhido, status).
  5. `avaliacao_items` (id, avaliacao_id, nome, preco_venda, payout_credito, payout_dinheiro, status).
     * ATENÇÃO: Nome da tabela é `avaliacao_items` (com 'items' em inglês). Valores são `total_venda` e `total_payout`."];
                        case "estoque":
                        case "produtos":
                        case "produto":
                        case "itens":
                        case "item":
                        case "inventario":
                        case "conferencia":
                        case "conferencias":
                        case "categorias":
                        case "categoria":
                        case "marcas":
                        case "marca":
                        case "araras":
                        case "localizacao":
                            $zoomFile = base_path('docs/areas/02_PRODUTOS_ESTOQUE.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['inventario', 'conferencia', 'conferencias', 'araras', 'localizacao'])) {
                                    if (preg_match('/### Subárea 2\.4:.*?(?=### Subárea 2\.5|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO INVENTÁRIO & CONFERÊNCIAS:\n" . trim($m[0]) . "\n\nFÓRMULA:\nSELECT id, localizacao, total_esperado, total_lido, total_faltantes, acuracia_percentual FROM conferencias_inventario ORDER BY created_at DESC LIMIT 5;"];
                                    }
                                } elseif (in_array($modulo, ['marcas', 'marca'])) {
                                    if (preg_match('/### Subárea 2\.3:.*?(?=### Subárea 2\.4|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO MARCAS:\n" . trim($m[0]) . "\n\nREGRA: Na tabela `items`, a marca é uma string na coluna `marca` (ex: 'Farm', 'Zara')."];
                                    }
                                } elseif (in_array($modulo, ['categorias', 'categoria'])) {
                                    if (preg_match('/### Subárea 2\.2:.*?(?=### Subárea 2\.3|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CATEGORIAS:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO ESTOQUE & PRODUTOS:
- Controller principal: `ItemController` (`app/Http/Controllers/ItemController.php`).
- Tabela principal: `items` (id, codigo, nome_do_produto, preco, custo, status, localizacao, marca, cor, tamanho, estado, brecho_id).
- REGRAS CRÍTICAS:
  1. A tabela chama-se `items` (NÃO existe tabela 'produtos').
  2. A coluna de nome chama-se `nome_do_produto` (NÃO 'nome' nem 'titulo'). O código da peça é `codigo` (NÃO 'sku').
  3. Peças disponíveis para venda: `WHERE status = 'disponivel'` (peças com status 'em_sacolinha' ou 'vendido' NÃO estão disponíveis!).
  4. Auditorias físicas de araras/caixas: tabela `conferencias_inventario` (colunas: `localizacao`, `total_esperado`, `total_lido`, `total_faltantes`, `acuracia_percentual`).
  5. Marcas: coluna `marca` em `items` ou tabela `marcas` (id, nome, porcentagem_valor)."];
                        case "brecho":
                        case "brechos":
                        case "parceiro":
                        case "parceiros":
                            return ["mapa" => "MÓDULO BRECHÓS E PARCEIROS:
- Tabela `brechos`: id, nome, razao_social, slug, prefixo_codigo, fornecedor_id, fornecedor_nome.
- Brechós cadastrados:
  * ID 1: Minha Mania (Matriz) - padrão
  * ID 2: Taco Balaio (prefixo TCB)
  * ID 3: Brechó da Val (prefixo VAL, fornecedor user_5277)
  * ID 4: Biguá Brechó (prefixo BIG, fornecedor user_5278)
  * ID 5: Continente (prefixo CTN, fornecedor pessoa_68)
- Relacionamento: Em `items`, a coluna `brecho_id` aponta para `brechos.id`. Para saber os itens do Brechó da Val em uma live ou sacolinha: `WHERE items.brecho_id = 3`."];
                        case "clientes":
                        case "cliente":
                        case "enderecos":
                        case "endereco":
                        case "carteira":
                        case "conta_corrente":
                        case "contacorrente":
                        case "whatsapp":
                        case "chat":
                        case "limites":
                        case "limite":
                            $zoomFile = base_path('docs/areas/03_CLIENTES_ATENDIMENTO.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['carteira', 'conta_corrente', 'contacorrente'])) {
                                    if (preg_match('/### Subárea 3\.2:.*?(?=### Subárea 3\.3|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CARTEIRA & CONTA-CORRENTE:\n" . trim($m[0]) . "\n\nREGRA: NUNCA faça SUM(saldo_atual). O saldo atual do cliente é o último registro (ORDER BY id DESC LIMIT 1). Para o saldo consolidado do painel, chame resumo_carteira_clientes!"];
                                    }
                                } elseif (in_array($modulo, ['limites', 'limite'])) {
                                    if (preg_match('/### Subárea 3\.3:.*?(?=### Subárea 3\.4|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO LIMITES DE SACOLINHA:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['whatsapp', 'chat'])) {
                                    if (preg_match('/### Subárea 3\.4:.*?(?=## 📊|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO CHAT & WHATSAPP:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO CLIENTES, ATENDIMENTO E CARTEIRA:
- Controller principal: `ClienteController` (`app/Http/Controllers/ClienteController.php`), `ContaCorrenteController`.
- Tabela principal: `users` (id, name, email, role, phone, whatsapp, instagram, tiktok, apelido, cidade, estado, bairro, endereco, numero_endereco, complemento, cep, cpf).
- REGRAS CRÍTICAS:
  1. A tabela chama-se `users` com `WHERE role = 'client'` (NÃO existe tabela 'clientes' nem 'enderecos').
  2. Endereço, cidade, estado e CEP ficam DIRETAMENTE nas colunas da tabela `users`.
  3. Carteira do Cliente (`conta_corrente`): é um extrato histórico. O saldo atual do cliente é SEMPRE a linha mais recente (`ORDER BY data_movimentacao DESC, id DESC LIMIT 1`). NUNCA faça `SUM(saldo_atual)` em `conta_corrente`!
  4. Limite de sacolinha: tabela `cliente_limites` (`limite_credito`, `limite_utilizado`, `limite_disponivel`).
  5. Contato e identificação: Para responder ao usuário sobre uma sacolinha ou pedido, SEMPRE use o `name` do cliente (JOIN com `users`), nunca o ID numérico isolado."];
                        case "relatorios":
                        case "relatorio":
                        case "auditoria":
                        case "portal":
                        case "portal_acessos":
                        case "rastreamento":
                        case "rastreamentos":
                            $zoomFile = base_path('docs/areas/06_RELATORIOS_AUDITORIA.md');
                            if (file_exists($zoomFile)) {
                                $content = file_get_contents($zoomFile);
                                if (in_array($modulo, ['portal', 'portal_acessos'])) {
                                    if (preg_match('/### Subárea 6\.2:.*?(?=### Subárea 6\.3|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO PORTAL ACESSOS:\n" . trim($m[0])];
                                    }
                                } elseif (in_array($modulo, ['rastreamento', 'rastreamentos'])) {
                                    if (preg_match('/### Subárea 6\.3:.*?(?=## 📊|$)/s', $content, $m)) {
                                        return ["mapa" => "MÓDULO RASTREAMENTO DE PEDIDOS:\n" . trim($m[0])];
                                    }
                                }
                            }
                            return ["mapa" => "MÓDULO RELATÓRIOS E AUDITORIA:
- Controllers principais: `RelatorioVencimentosController`, `PortalAcessosController`.
- Tabelas principais:
  1. `sacolinhas`: Peças retidas acima de 31 dias (`DATE_ADD(add_at, INTERVAL 31 DAY) < NOW()` e `status != 'pedido'`).
  2. `portal_acessos` (id, user_id, ip_address, user_agent, url, route_name, created_at): Histórico de visualizações do portal da sacolinha por cliente.
  3. `pedido_rastreamentos` (id, pedido_id, status, descricao, data_hora): Histórico logístico dos envios de encomendas."];
                        case "governanca":
                        case "brechos":
                        case "brecho":
                        case "equipe":
                        case "permissoes":
                        case "ia":
                        case "latm":
                        case "regras":
                            $zoomFile = base_path('docs/areas/07_GOVERNANCA_IA.md');
                            if (file_exists($zoomFile)) {
                                return ["mapa" => "MÓDULO GOVERNANÇA, EQUIPE & IA:\n" . file_get_contents($zoomFile)];
                            }
                            return ["mapa" => "MÓDULO GOVERNANÇA, EQUIPE & IA:
- Controllers principais: `BrechoController`, `AdminUserController`, `SeverinoController`.
- Tabelas principais:
  1. `brechos` (id, nome, slug, documento, chave_pix, ativo): Gestão multi-tenant de parceiros.
  2. `users` (role in ['admin_master', 'admin', 'brecho_admin', 'client']): Controle de acesso e equipe.
  3. `knowledge_bases` (id, title, category, content, is_active): Memória permanente de longo prazo da IA.
  4. `severino_dynamic_tools` (id, nome, descricao, modulo_area, parametros, sql_template, ativo): Catálogo de ferramentas autônomas LATM criadas pela IA."];
                        case "controllers":
                        case "controller":
                        case "rotas":
                        case "sistema":
                        case "modulos":
                            return ["mapa" => "ÍNDICE COMPLETO DE CONTROLLERS E TELAS DO SISTEMA:
- MÓDULO FINANCEIRO:
  * `DreController`: DRE Contábil e Gerencial (Receita Bruta, Deduções, Receita Líquida, CMV, Despesas Operacionais, EBITDA, Lucro Líquido).
  * `FluxoCaixaController`: Fluxo de Caixa real (entradas e saídas por contas bancárias).
  * `OrcamentoController`: Orçamento Previsto x Realizado por categoria.
  * `ContaCorrenteController` / `ContaBancariaController`: Carteira de Clientes e Saldos Bancários.
  * `ConciliacaoController`: Extratos bancários importados e conciliação.
  * `LancamentoController` / `MovimentacaoController`: Contas a pagar e a receber.
- MÓDULO SACOLINHAS E PEDIDOS:
  * `SacolinhaController` / `AdminSacolinhaController` / `SacolinhaVencidaController`: Sacolinhas abertas, itens reservados, contagem de clientes e prazo de 31 dias.
  * `RelatorioVencimentosController`: Monitoramento de vencimentos de sacolinhas.
  * `PedidoController` / `AdminPedidoController`: Pedidos finalizados e faturamento.
- MÓDULO VENDAS E LIVES:
  * `LiveController` / `LiveMovimentacaoController`: Lives, vendas e separação em tempo real.
- MÓDULO ESTOQUE E DESAPEGOS:
  * `ItemController` / `InventarioController`: Peças e estoque.
  * `AvaliacaoController`: Avaliação de desapegos de clientes e conversão em crédito.
- MÓDULO CLUBE:
  * `ClubeDashboardController` / `ClubeMensalidadesController`: Assinaturas ativas e mensalidades.
DICA FUNDAMENTAL: Para ver o código-fonte PHP com todas as fórmulas e regras exatas de qualquer controller, chame a ferramenta `consultar_codigo_controller`!"];
                        default:
                            return ["erro" => "Módulo não reconhecido. Módulos válidos: comercial (lives, sacolinhas, desapegos, pedidos), estoque (produtos, marcas, categorias, inventario), clientes (carteira, limites, whatsapp), financeiro (dre, orcamento, conciliacao, bancos), clube (assinaturas, mensalidades, desafios, grupos), relatorios (vencimentos, portal), governanca (brechos, equipe, ia)."];
                    }

                case "executar_query_select":
                    $query = $args["query"] ?? "";
                    if (!preg_match("/^\s*SELECT/i", $query)) {
                        return ["erro" => "Por questões de segurança, apenas queries SELECT são permitidas."];
                    }
                    try {
                        // Limitar o retorno a 100 linhas para não explodir o token
                        if (!preg_match("/LIMIT/i", $query) && !preg_match("/COUNT\(/i", $query) && !preg_match("/SUM\(/i", $query)) {
                            $query .= " LIMIT 100";
                        }
                        $resultado = DB::select($query);
                        return ["resultados" => $resultado];
                    } catch (\Exception $e) {
                        return ["erro" => "Erro na sintaxe SQL: " . $e->getMessage()];
                    }

                case "criar_ferramenta_dinamica":
                    $nome = trim(preg_replace('/[^a-z0-9_]/', '_', strtolower($args["nome"] ?? "")));
                    $descricao = trim($args["descricao"] ?? "");
                    $modulo = trim($args["modulo_area"] ?? "geral");
                    $sql = trim($args["sql_template"] ?? "");
                    $exemplo = trim($args["exemplo_pergunta"] ?? "");
                    $paramsJson = $args["parametros_json"] ?? "{}";
                    $params = is_array($paramsJson) ? $paramsJson : (json_decode($paramsJson, true) ?? []);

                    if (empty($nome) || empty($descricao) || empty($sql)) {
                        return ["erro" => "Nome, descrição e sql_template são obrigatórios para criar uma ferramenta."];
                    }

                    // Segurança: apenas SELECT
                    if (!preg_match("/^\s*SELECT/i", $sql) || preg_match("/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|GRANT|EXEC)\b/i", $sql)) {
                        return ["erro" => "Apenas queries SELECT seguras de leitura são permitidas para criação de ferramentas."];
                    }

                    // Auto-teste (Dry Run) com validação antes de salvar
                    try {
                        $testSql = preg_replace('/LIMIT\s+\d+/i', '', $sql);
                        $testSql = "SELECT * FROM (" . rtrim($testSql, ';') . ") AS __dry_run LIMIT 1";
                        $testBinds = [];
                        if (preg_match_all('/:([a-zA-Z0-9_]+)/', $testSql, $matches)) {
                            foreach ($matches[1] as $pName) {
                                $pType = strtolower($params[$pName]['type'] ?? 'string');
                                if ($pType === 'integer' || $pType === 'int') {
                                    $testBinds[$pName] = 10;
                                } elseif ($pType === 'date') {
                                    $testBinds[$pName] = date('Y-m-d');
                                } else {
                                    $testBinds[$pName] = 'teste';
                                }
                            }
                        }
                        DB::select($testSql, $testBinds);
                    } catch (\Exception $e) {
                        return [
                            "erro" => "A query SQL falhou no teste de validação e NÃO foi salva: " . $e->getMessage() . ". Por favor, corrija os nomes das colunas/tabelas e tente novamente."
                        ];
                    }

                    \App\Models\SeverinoDynamicTool::updateOrCreate(
                        ["nome" => $nome],
                        [
                            "descricao" => $descricao,
                            "modulo_area" => $modulo,
                            "parametros" => $params,
                            "sql_template" => $sql,
                            "created_by" => "severino_latm",
                            "ativo" => true,
                            "exemplos_uso" => $exemplo
                        ]
                    );

                    return [
                        "sucesso" => true,
                        "mensagem" => "Ferramenta dinâmica '{$nome}' foi testada, validada e salva com sucesso no banco de dados! Ela já faz parte do seu catálogo oficial permanente."
                    ];

                default:
                    // Verifica se é uma ferramenta dinâmica criada pelo próprio Severino
                    if (\Illuminate\Support\Facades\Schema::hasTable('severino_dynamic_tools')) {
                        $dyn = \App\Models\SeverinoDynamicTool::where('nome', $name)->where('ativo', true)->first();
                        if ($dyn) {
                            $dynSql = $dyn->sql_template;
                            $dynBinds = [];
                            if (preg_match_all('/:([a-zA-Z0-9_]+)/', $dynSql, $matches)) {
                                foreach ($matches[1] as $paramName) {
                                    if (isset($args[$paramName])) {
                                        $dynBinds[$paramName] = $args[$paramName];
                                    } else {
                                        $default = $dyn->parametros[$paramName]['default'] ?? 10;
                                        $dynBinds[$paramName] = $default;
                                    }
                                }
                            }
                            $results = DB::select($dynSql, $dynBinds);
                            $resData = [
                                "ferramenta_dinamica" => $name,
                                "total_registros" => count($results),
                                "dados" => $results
                            ];
                            if ($name === 'status_regras_conciliacao_clube') {
                                $com = 0;
                                $sem = 0;
                                $nomesSem = [];
                                $nomesCom = [];
                                foreach ($results as $r) {
                                    if (!empty($r->regra_id)) {
                                        $com++;
                                        $nomesCom[] = $r->cliente;
                                    } else {
                                        $sem++;
                                        $nomesSem[] = $r->cliente;
                                    }
                                }
                                $resData["resumo_estatistico"] = [
                                    "total_assinantes_ativos_clube" => count($results),
                                    "total_com_regra_50_clube_mania" => $com,
                                    "total_SEM_regra_50_clube_mania" => $sem,
                                    "clientes_com_regra" => $nomesCom,
                                    "clientes_sem_regra" => $nomesSem
                                ];
                            }
                            return $resData;
                        }
                    }
                    return ["erro" => "Ferramenta {$name} não existe."];
            }
        } catch (\Exception $e) {
            return ["erro" => "Exceção interna: " . $e->GetMessage()];
        }
    }

    public function summarizeChat(string $currentSummary, string $userMsg, string $aiMsg): string
    {
        $messages = [
            [
                "role" => "system",
                "content" => "Você é um sumarizador especialista. Você vai receber o Resumo Atual de uma conversa, e a última interação (Pergunta do usuário e Resposta do assistente). Sua única função é atualizar o Resumo Atual, integrando a nova informação de forma ultra-concisa e direta (apenas os fatos relevantes). Não responda à pergunta, apenas devolva o NOVO RESUMO."
            ],
            [
                "role" => "user",
                "content" => "RESUMO ATUAL: " . ($currentSummary ?: "Nenhum") . "\n\nNOVA INTERAÇÃO:\nUsuário: $userMsg\nAssistente: $aiMsg\n\nMe dê apenas o NOVO RESUMO atualizado:"
            ]
        ];

        $payload = [
            "model" => "gemini-2.5-flash",
            "messages" => $messages,
            "temperature" => 0.0,
            "max_tokens" => 500
        ];

        try {
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                "Authorization" => "Bearer " . ($this->apiKey ?: env("GEMINI_API_KEY", "")),
                "Content-Type" => "application/json"
            ])->post("https://generativelanguage.googleapis.com/v1beta/openai/chat/completions", $payload);

            $json = $response->json();
            return $json['choices'][0]['message']['content'] ?? $currentSummary;
        } catch (\Exception $e) {
            return $currentSummary;
        }
    }

    protected function prepareToolContent(string $toolName, $result, string $userPrompt): string
    {
        $content = is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE);
        
        // Se a ferramenta for mapeamento de arquitetura ou código PHP, é documentação/schema cirúrgico:
        if (in_array($toolName, ['mapear_modulo_sistema', 'consultar_codigo_controller'])) {
            return mb_substr($content, 0, 4500);
        }

        // Para dados de banco ou ferramentas dinâmicas, mantemos até 25.000 caracteres (~6.000 tokens)
        // para preservar a precisão cirúrgica de contagens, listas de clientes e registros.
        if (mb_strlen($content) > 25000) {
            return mb_substr($content, 0, 25000) . "\n\n... [dados truncados por excesso de registros]";
        }
        
        return $content;
    }
}