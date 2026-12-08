<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Live;
use App\Models\Sacolinhas;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LiveDashboardController extends Controller
{
    /**
     * Exibe o Dashboard Analítico de Lives com Base Mensal e Isolamento de Conversão
     */
    public function index(Request $request)
    {
        // Regra 6: Exclusivo para Minha Mania (Matriz)
        if (auth()->check() && method_exists(auth()->user(), 'isBrechoParceiro') && auth()->user()->isBrechoParceiro()) {
            abort(403, 'Acesso restrito à matriz Minha Mania.');
        }

        $brechoId = (auth()->check() && !empty(auth()->user()->brecho_id)) ? auth()->user()->brecho_id : 1;

        // 1. Obter todos os meses disponíveis com transmissões
        $availableMonthsRaw = DB::table('lives')
            ->when($brechoId > 1, fn($q) => $q->where('brecho_id', $brechoId))
            ->selectRaw('DATE_FORMAT(COALESCE(data, created_at), "%Y-%m") as mes, COUNT(id) as total_lives')
            ->whereNotNull(DB::raw('COALESCE(data, created_at)'))
            ->groupBy('mes')
            ->orderByDesc('mes')
            ->get();

        if ($availableMonthsRaw->isEmpty()) {
            return view('admin.lives.dashboard', [
                'availableMonths' => collect(),
                'selectedMonth' => now()->format('Y-m'),
                'selectedMonthLabel' => 'Nenhum mês disponível',
                'monthKpis' => null,
                'livesMonthlyList' => collect(),
                'selectedLive' => null,
                'kpis' => null,
                'topBuyers' => collect(),
                'baggedItems' => collect(),
                'channelStats' => null,
                'statusCounts' => [],
                'recurrenceStats' => $this->emptyRecurrenceStats(),
            ]);
        }

        $availableMonths = $availableMonthsRaw->map(function ($m) {
            $dt = Carbon::createFromFormat('Y-m', $m->mes);
            $nomeMes = ucfirst($dt->translatedFormat('F / Y'));
            return (object) [
                'mes' => $m->mes,
                'label' => "{$nomeMes} ({$m->total_lives} " . ($m->total_lives == 1 ? 'live' : 'lives') . ")",
                'short_label' => $nomeMes,
                'total_lives' => (int) $m->total_lives,
            ];
        });

        // 2. Determinar o Mês Selecionado
        $selectedLive = null;
        $requestedLiveId = $request->query('live_id');
        if ($requestedLiveId) {
            $selectedLive = Live::find($requestedLiveId);
        }

        $selectedMonth = $request->query('mes');
        if (!$selectedMonth) {
            if ($selectedLive && ($selectedLive->data || $selectedLive->created_at)) {
                $dtLive = Carbon::parse($selectedLive->data ?: $selectedLive->created_at);
                $selectedMonth = $dtLive->format('Y-m');
            } else {
                // Seleciona o mês mais recente disponível
                $selectedMonth = $availableMonths->first()->mes ?? now()->format('Y-m');
            }
        }

        $dtSelectedMonth = Carbon::createFromFormat('Y-m', $selectedMonth);
        $selectedMonthLabel = ucfirst($dtSelectedMonth->translatedFormat('F \d\e Y'));

        // 3. Buscar todas as lives do mês selecionado
        $monthLives = Live::query()
            ->when($brechoId > 1, fn($q) => $q->where('brecho_id', $brechoId))
            ->whereRaw('DATE_FORMAT(COALESCE(data, created_at), "%Y-%m") = ?', [$selectedMonth])
            ->orderByDesc('id')
            ->get();

        $monthLiveIds = $monthLives->pluck('id')->toArray();

        // 4. Sacolinhas do mês selecionado
        $monthSacolinhas = collect();
        if (!empty($monthLiveIds)) {
            $monthSacolinhas = DB::table('sacolinhas')
                ->whereIn('live_id', $monthLiveIds)
                ->where('status', '!=', 'cancelada')
                ->select('id', 'live_id', 'user_id', 'item_id', 'quantity', 'price', 'status')
                ->get();
        }

        // 5. Itens Bipados (live_items) por Live no mês
        $itemsBipadosByLive = collect();
        if (Schema::hasTable('live_items') && !empty($monthLiveIds)) {
            $itemsBipadosByLive = DB::table('live_items')
                ->whereIn('live_id', $monthLiveIds)
                ->selectRaw('live_id, COUNT(id) as total_bipados')
                ->groupBy('live_id')
                ->pluck('total_bipados', 'live_id');
        }

        // 6. Mensagens de Chat por Live no mês
        $messagesByLive = collect();
        if (Schema::hasTable('live_messages') && !empty($monthLiveIds)) {
            $messagesByLive = DB::table('live_messages')
                ->whereIn('live_id', $monthLiveIds)
                ->selectRaw('
                    live_id,
                    COUNT(id) as total_msgs,
                    SUM(CASE WHEN plataforma = "instagram" THEN 1 ELSE 0 END) as total_insta,
                    SUM(CASE WHEN plataforma = "tiktok" THEN 1 ELSE 0 END) as total_tiktok,
                    COUNT(DISTINCT username) as total_participantes
                ')
                ->groupBy('live_id')
                ->get()
                ->keyBy('live_id');
        }

        // 7. Mapeamento analítico de cada Live do Mês
        $livesMonthlyList = $monthLives->map(function ($l) use ($monthSacolinhas, $itemsBipadosByLive, $messagesByLive) {
            $liveSacs = $monthSacolinhas->where('live_id', $l->id);
            $totalVal = (float) $liveSacs->sum(fn($s) => $s->price * $s->quantity);
            $pecas = (int) $liveSacs->sum('quantity');
            $buyers = $liveSacs->pluck('user_id')->unique()->filter()->count();
            $bipados = (int) ($itemsBipadosByLive->get($l->id) ?? 0);
            $rawConversao = $bipados > 0 ? round(($pecas / $bipados) * 100, 1) : null;

            // REGRA DE NEGÓCIO: Se a conversão for superior a 95% (ou se foram bipados apenas itens vendidos),
            // a live não é considerada "com bipagem" de apresentação para não distorcer as métricas analíticas.
            $hasBipagem = ($bipados > 0 && ($rawConversao === null || $rawConversao <= 95.0));

            // Conversão válida somente se for uma live genuinamente com bipagem de arara/apresentação
            $conversao = $hasBipagem ? $rawConversao : null;

            $msgRow = $messagesByLive->get($l->id);
            $msgs = (int) ($msgRow->total_msgs ?? 0);
            $instaMsgs = (int) ($msgRow->total_insta ?? 0);
            $tiktokMsgs = (int) ($msgRow->total_tiktok ?? 0);
            $participantes = (int) ($msgRow->total_participantes ?? 0);

            // Duração da Live com saneamento de fim de transmissão
            $duracao = 'N/A';
            $duracaoMinutos = 0;
            if ($l->created_at) {
                $fim = $l->encerrada_em;
                if (!$fim) {
                    if ($l->ativo) {
                        $fim = now();
                    } else {
                        $diffH = $l->created_at->diffInHours($l->updated_at);
                        if ($diffH > 14) {
                            $lastSac = DB::table('sacolinhas')->where('live_id', $l->id)->max('created_at');
                            $fim = $lastSac ? Carbon::parse($lastSac) : $l->created_at->copy()->addHours(2);
                        } else {
                            $fim = $l->updated_at;
                        }
                    }
                }
                $duracaoMinutos = (int) round($l->created_at->diffInMinutes($fim));
                $horas = floor($duracaoMinutos / 60);
                $resto = $duracaoMinutos % 60;
                $duracao = $horas > 0 ? sprintf('%dh %02dm', $horas, $resto) : "{$duracaoMinutos}m";
                if ($l->ativo) {
                    $duracao .= ' (ao vivo)';
                }
            }

            // Preço da Hora da Live (Faturamento / Horas de Live)
            $horasFracao = $duracaoMinutos > 0 ? ($duracaoMinutos / 60) : 0;
            $precoHoraLive = $horasFracao > 0 ? ($totalVal / $horasFracao) : 0;

            return (object) [
                'id' => $l->id,
                'data' => $l->data ? $l->data->format('d/m/Y') : ($l->created_at ? $l->created_at->format('d/m/Y') : ''),
                'tipo_raw' => $l->tipo_live,
                'tipo_formatado' => $l->tipo_live_formatado,
                'ativo' => (bool) $l->ativo,
                'duracao' => $duracao,
                'duracao_minutos' => $duracaoMinutos,
                'preco_hora' => $precoHoraLive,
                'faturamento' => $totalVal,
                'pecas_vendidas' => $pecas,
                'compradoras' => $buyers,
                'ticket_medio' => $buyers > 0 ? ($totalVal / $buyers) : 0,
                'has_bipagem' => $hasBipagem,
                'itens_bipados' => $bipados,
                'raw_conversao' => $rawConversao,
                'conversao' => $conversao,
                'mensagens' => $msgs,
                'mensagens_insta' => $instaMsgs,
                'mensagens_tiktok' => $tiktokMsgs,
                'participantes' => $participantes,
            ];
        });

        // 8. Cálculo dos KPIs Consolidados do Mês
        $totalFaturamentoMes = (float) $monthSacolinhas->sum(fn($s) => $s->price * $s->quantity);
        $totalPecasMes = (int) $monthSacolinhas->sum('quantity');
        $compradorasUnicasMes = $monthSacolinhas->pluck('user_id')->unique()->filter()->count();
        $ticketMedioMes = $compradorasUnicasMes > 0 ? ($totalFaturamentoMes / $compradorasUnicasMes) : 0;
        $precoMedioPecaMes = $totalPecasMes > 0 ? ($totalFaturamentoMes / $totalPecasMes) : 0;

        $totalLivesMes = $livesMonthlyList->count();
        $livesComBipagem = $livesMonthlyList->where('has_bipagem', true);
        $livesSemBipagem = $livesMonthlyList->where('has_bipagem', false);

        $totalLivesComBipagemMes = $livesComBipagem->count();
        $totalLivesSemBipagemMes = $livesSemBipagem->count();

        // Conversão Consolidada: ESTRITAMENTE sobre as lives com bipagem
        $totalItensBipadosMes = (int) $livesComBipagem->sum('itens_bipados');
        $totalPecasVendidasBipadasMes = (int) $livesComBipagem->sum('pecas_vendidas');
        $taxaConversaoMesBipadas = $totalItensBipadosMes > 0 
            ? round(($totalPecasVendidasBipadasMes / $totalItensBipadosMes) * 100, 1) 
            : 0.0;

        $totalMsgsMes = (int) $livesMonthlyList->sum('mensagens');
        $totalInstaMsgsMes = (int) $livesMonthlyList->sum('mensagens_insta');
        $totalTiktokMsgsMes = (int) $livesMonthlyList->sum('mensagens_tiktok');

        // Total de Tempo e Preço Médio da Hora do Mês
        $totalMinutosMes = (int) $livesMonthlyList->sum('duracao_minutos');
        $totalHorasMesFracao = $totalMinutosMes > 0 ? ($totalMinutosMes / 60) : 0;
        $precoHoraMes = $totalHorasMesFracao > 0 ? ($totalFaturamentoMes / $totalHorasMesFracao) : 0;
        $horasMesInteiras = floor($totalMinutosMes / 60);
        $restoMinutosMes = $totalMinutosMes % 60;
        $horasTotaisFormatada = $horasMesInteiras > 0 ? sprintf('%dh %02dm', $horasMesInteiras, $restoMinutosMes) : "{$totalMinutosMes}m";

        $monthKpis = [
            'faturamento' => $totalFaturamentoMes,
            'total_pecas' => $totalPecasMes,
            'compradoras_unicas' => $compradorasUnicasMes,
            'ticket_medio' => $ticketMedioMes,
            'preco_medio_peca' => $precoMedioPecaMes,
            'total_lives' => $totalLivesMes,
            'total_lives_com_bipagem' => $totalLivesComBipagemMes,
            'total_lives_sem_bipagem' => $totalLivesSemBipagemMes,
            'total_itens_bipados' => $totalItensBipadosMes,
            'total_pecas_bipadas_vendidas' => $totalPecasVendidasBipadasMes,
            'taxa_conversao_bipadas' => $taxaConversaoMesBipadas,
            'total_minutos' => $totalMinutosMes,
            'total_horas_formatada' => $horasTotaisFormatada,
            'preco_hora_mes' => $precoHoraMes,
            'total_mensagens' => $totalMsgsMes,
            'mensagens_instagram' => $totalInstaMsgsMes,
            'mensagens_tiktok' => $totalTiktokMsgsMes,
        ];

        // 9. Seletor de Live Individual para Análise Detalhada
        if (!$selectedLive) {
            // Prioriza live ativa ou a primeira live da lista deste mês
            $selectedLive = $monthLives->firstWhere('ativo', true) ?: $monthLives->first();
        }

        // Se a live selecionada for de outro mês, busca os dados normalmente
        $liveId = $selectedLive ? $selectedLive->id : null;

        $kpis = [
            'faturamento' => 0.0,
            'total_pecas_sacoladas' => 0,
            'total_compradoras' => 0,
            'ticket_medio' => 0.0,
            'pecas_por_cliente' => 0.0,
            'preco_medio_peca' => 0.0,
            'preco_hora' => 0.0,
            'has_bipagem' => false,
            'total_itens_apresentados' => 0,
            'taxa_conversao_itens' => null,
            'total_mensagens' => 0,
            'mensagens_instagram' => 0,
            'mensagens_tiktok' => 0,
            'total_participantes_chat' => 0,
            'duracao_formatada' => 'Em andamento',
        ];

        $topBuyers = collect();
        $baggedItems = collect();
        $statusCounts = [];
        $recurrenceStats = $this->emptyRecurrenceStats();
        $channelStats = [
            'instagram_messages' => 0,
            'tiktok_messages' => 0,
            'instagram_share' => 50,
            'tiktok_share' => 50,
        ];

        if ($selectedLive) {
            // Duração da Live com saneamento de fim de transmissão
            $duracaoMinutosSelected = 0;
            if ($selectedLive->created_at) {
                $fim = $selectedLive->encerrada_em;
                if (!$fim) {
                    if ($selectedLive->ativo) {
                        $fim = now();
                    } else {
                        $diffH = $selectedLive->created_at->diffInHours($selectedLive->updated_at);
                        if ($diffH > 14) {
                            $lastSac = DB::table('sacolinhas')->where('live_id', $selectedLive->id)->max('created_at');
                            $fim = $lastSac ? Carbon::parse($lastSac) : $selectedLive->created_at->copy()->addHours(2);
                        } else {
                            $fim = $selectedLive->updated_at;
                        }
                    }
                }
                $duracaoMinutosSelected = (int) round($selectedLive->created_at->diffInMinutes($fim));
                $horas = floor($duracaoMinutosSelected / 60);
                $restoMin = $duracaoMinutosSelected % 60;
                $kpis['duracao_formatada'] = $horas > 0 ? sprintf('%dh %02dm', $horas, $restoMin) : "{$duracaoMinutosSelected}m";
                if ($selectedLive->ativo) {
                    $kpis['duracao_formatada'] .= ' (ao vivo)';
                }
            }

            // Totais de Sacolinhas da Live
            $sacolinhasTotals = DB::table('sacolinhas')
                ->where('live_id', $liveId)
                ->where('status', '!=', 'cancelada')
                ->selectRaw('COUNT(id) as total_rows, COALESCE(SUM(quantity), 0) as total_pecas, COALESCE(SUM(price * quantity), 0) as total_valor, COUNT(DISTINCT user_id) as total_compradoras')
                ->first();

            $faturamento = (float)($sacolinhasTotals->total_valor ?? 0);
            $totalPecas = (int)($sacolinhasTotals->total_pecas ?? 0);
            $totalCompradoras = (int)($sacolinhasTotals->total_compradoras ?? 0);

            $kpis['faturamento'] = $faturamento;
            $kpis['total_pecas_sacoladas'] = $totalPecas;
            $kpis['total_compradoras'] = $totalCompradoras;
            $kpis['ticket_medio'] = $totalCompradoras > 0 ? ($faturamento / $totalCompradoras) : 0.0;
            $kpis['pecas_por_cliente'] = $totalCompradoras > 0 ? round($totalPecas / $totalCompradoras, 1) : 0.0;
            $kpis['preco_medio_peca'] = $totalPecas > 0 ? ($faturamento / $totalPecas) : 0.0;
            $horasFracSelected = $duracaoMinutosSelected > 0 ? ($duracaoMinutosSelected / 60) : 0;
            $kpis['preco_hora'] = $horasFracSelected > 0 ? ($faturamento / $horasFracSelected) : 0.0;

            // Total de itens apresentados (bipados) na live via live_items
            $totalApresentados = 0;
            if (Schema::hasTable('live_items')) {
                $totalApresentados = (int) DB::table('live_items')->where('live_id', $liveId)->count();
            }
            $kpis['total_itens_apresentados'] = $totalApresentados;

            $rawConvSelected = ($totalApresentados > 0) ? round(($totalPecas / $totalApresentados) * 100, 1) : null;
            $hasBipagemSelected = ($totalApresentados > 0 && ($rawConvSelected === null || $rawConvSelected <= 95.0));

            $kpis['has_bipagem'] = $hasBipagemSelected;
            $kpis['raw_conversao_itens'] = $rawConvSelected;
            // Se NÃO tem bipagem ou taxa > 95% (apenas vendidos), conversão é NULL (não distorcer as métricas)
            $kpis['taxa_conversao_itens'] = $hasBipagemSelected ? $rawConvSelected : null;

            // Mensagens e Participantes no Chat
            if (Schema::hasTable('live_messages')) {
                $msgStats = DB::table('live_messages')
                    ->where('live_id', $liveId)
                    ->selectRaw('
                        COUNT(id) as total_msgs,
                        SUM(CASE WHEN plataforma = "instagram" THEN 1 ELSE 0 END) as total_insta,
                        SUM(CASE WHEN plataforma = "tiktok" THEN 1 ELSE 0 END) as total_tiktok,
                        COUNT(DISTINCT username) as total_participantes
                    ')
                    ->first();

                $totalMsgs = (int)($msgStats->total_msgs ?? 0);
                $instaMsgs = (int)($msgStats->total_insta ?? 0);
                $tiktokMsgs = (int)($msgStats->total_tiktok ?? 0);
                $participantes = (int)($msgStats->total_participantes ?? 0);

                $kpis['total_mensagens'] = $totalMsgs;
                $kpis['mensagens_instagram'] = $instaMsgs;
                $kpis['mensagens_tiktok'] = $tiktokMsgs;
                $kpis['total_participantes_chat'] = $participantes;

                $channelStats['instagram_messages'] = $instaMsgs;
                $channelStats['tiktok_messages'] = $tiktokMsgs;
                if ($totalMsgs > 0) {
                    $channelStats['instagram_share'] = round(($instaMsgs / $totalMsgs) * 100);
                    $channelStats['tiktok_share'] = round(($tiktokMsgs / $totalMsgs) * 100);
                }
            }

            // Status das Sacolinhas
            $statusCounts = DB::table('sacolinhas')
                ->where('live_id', $liveId)
                ->selectRaw('status, COUNT(id) as count, SUM(price * quantity) as total_val')
                ->groupBy('status')
                ->get()
                ->keyBy('status')
                ->toArray();

            // Top Compradoras da Live
            $topBuyers = DB::table('sacolinhas')
                ->join('users', 'sacolinhas.user_id', '=', 'users.id')
                ->where('sacolinhas.live_id', $liveId)
                ->where('sacolinhas.status', '!=', 'cancelada')
                ->select(
                    'users.id as user_id',
                    'users.name as client_name',
                    'users.instagram',
                    'users.tiktok',
                    'users.youtube',
                    'users.whatsapp',
                    'users.phone',
                    'users.telefone_principal',
                    DB::raw('COUNT(sacolinhas.id) as total_items'),
                    DB::raw('SUM(sacolinhas.price * sacolinhas.quantity) as total_spent'),
                    DB::raw('MAX(sacolinhas.created_at) as last_buy_at')
                )
                ->groupBy('users.id', 'users.name', 'users.instagram', 'users.tiktok', 'users.youtube', 'users.whatsapp', 'users.phone', 'users.telefone_principal')
                ->orderByDesc('total_spent')
                ->limit(15)
                ->get()
                ->map(function ($buyer) {
                    $buyer->contact_phone = $buyer->whatsapp ?: ($buyer->telefone_principal ?: $buyer->phone);
                    $buyer->clean_phone = preg_replace('/\D/', '', $buyer->contact_phone ?? '');
                    return $buyer;
                });

            // Peças Sacoladas na Live
            $baggedItems = DB::table('sacolinhas')
                ->join('items', 'sacolinhas.item_id', '=', 'items.id')
                ->join('users', 'sacolinhas.user_id', '=', 'users.id')
                ->where('sacolinhas.live_id', $liveId)
                ->select(
                    'sacolinhas.id as sacolinha_id',
                    'sacolinhas.status as sacolinha_status',
                    'sacolinhas.quantity',
                    'sacolinhas.price as sacolinha_price',
                    'sacolinhas.created_at as bagged_at',
                    'items.codigo as item_code',
                    'items.nome_do_produto as item_name',
                    'items.marca as item_brand',
                    'items.tamanho as item_size',
                    'users.id as buyer_id',
                    'users.name as buyer_name',
                    'users.instagram as buyer_ig',
                    'users.tiktok as buyer_tt',
                    'users.youtube as buyer_yt'
                )
                ->orderBy('sacolinhas.id', 'desc')
                ->limit(100)
                ->get();

            // Relatório de Recorrência de Peças (1ª Live, 2ª Live, 3ª Live...)
            $recurrenceStats = $this->buildRecurrenceStats((int) $liveId);
        }

        return view('admin.lives.dashboard', [
            'availableMonths' => $availableMonths,
            'selectedMonth' => $selectedMonth,
            'selectedMonthLabel' => $selectedMonthLabel,
            'monthKpis' => $monthKpis,
            'livesMonthlyList' => $livesMonthlyList,
            'monthLives' => $monthLives,
            'selectedLive' => $selectedLive,
            'kpis' => $kpis,
            'topBuyers' => $topBuyers,
            'baggedItems' => $baggedItems,
            'channelStats' => $channelStats,
            'statusCounts' => $statusCounts,
            'recurrenceStats' => $recurrenceStats,
        ]);
    }

    /**
     * Estrutura vazia padrão para estatísticas de recorrência de peças.
     */
    private function emptyRecurrenceStats(): array
    {
        return [
            'total_items' => 0,
            'total_sold' => 0,
            'total_unsold' => 0,
            'total_revenue' => 0.0,
            'overall_conversion' => 0.0,
            'new_count' => 0,
            'new_pct' => 0.0,
            'new_sold' => 0,
            'new_conversion' => 0.0,
            'returning_count' => 0,
            'returning_pct' => 0.0,
            'returning_sold' => 0,
            'returning_conversion' => 0.0,
            'max_appearances' => 0,
            'buckets' => [],
            'items' => [],
        ];
    }

    /**
     * Calcula a recorrência de cada item apresentado na live (1ª Live, 2ª Live, 3ª Live...)
     * considerando o histórico de participações em `live_items` até a live selecionada.
     */
    private function buildRecurrenceStats(int $liveId): array
    {
        $empty = $this->emptyRecurrenceStats();

        if (!Schema::hasTable('live_items')) {
            return $empty;
        }

        $liveItemsRows = DB::table('live_items')
            ->leftJoin('items', 'live_items.item_id', '=', 'items.id')
            ->where('live_items.live_id', $liveId)
            ->select(
                'live_items.id as live_item_id',
                'live_items.item_id',
                'live_items.codigo_live',
                'items.codigo as item_code',
                'items.nome_do_produto as item_name',
                'items.marca as item_brand',
                'items.tamanho as item_size',
                'items.cor as item_color',
                'items.preco as item_price'
            )
            ->orderByRaw('CAST(live_items.codigo_live AS UNSIGNED) ASC')
            ->orderBy('live_items.id', 'asc')
            ->get();

        if ($liveItemsRows->isEmpty()) {
            return $empty;
        }

        $itemIds = $liveItemsRows->pluck('item_id')->filter()->unique()->values()->all();

        $historyRows = collect();
        if (!empty($itemIds)) {
            $historyRows = DB::table('live_items')
                ->whereIn('item_id', $itemIds)
                ->where('live_id', '<=', $liveId)
                ->selectRaw('item_id, COUNT(DISTINCT live_id) as appearances, GROUP_CONCAT(DISTINCT live_id ORDER BY live_id ASC) as live_ids')
                ->groupBy('item_id')
                ->get()
                ->keyBy('item_id');
        }

        // Vendas reais desta live na tabela sacolinhas (mesma regra dos KPIs principais)
        $soldMap = DB::table('sacolinhas')
            ->where('live_id', $liveId)
            ->where('status', '!=', 'cancelada')
            ->selectRaw('item_id, SUM(quantity) as qty, SUM(price * quantity) as total_val')
            ->groupBy('item_id')
            ->get()
            ->keyBy('item_id');

        $palette = [
            1 => [
                'label' => '1ª Live (Inédita)',
                'short_label' => '1ª Live',
                'color' => '#10b981',
                'bg' => '#ecfdf5',
                'text' => '#065f46',
                'border' => '#a7f3d0',
            ],
            2 => [
                'label' => '2ª Live',
                'short_label' => '2ª Live',
                'color' => '#4f46e5',
                'bg' => '#eef2ff',
                'text' => '#3730a3',
                'border' => '#c7d2fe',
            ],
            3 => [
                'label' => '3ª Live',
                'short_label' => '3ª Live',
                'color' => '#f59e0b',
                'bg' => '#fffbeb',
                'text' => '#92400e',
                'border' => '#fde68a',
            ],
            4 => [
                'label' => '4ª Live',
                'short_label' => '4ª Live',
                'color' => '#f97316',
                'bg' => '#fff7ed',
                'text' => '#9a3412',
                'border' => '#fed7aa',
            ],
            5 => [
                'label' => '5ª Live',
                'short_label' => '5ª Live',
                'color' => '#ef4444',
                'bg' => '#fef2f2',
                'text' => '#991b1b',
                'border' => '#fecaca',
            ],
            6 => [
                'label' => '6ª+ Live',
                'short_label' => '6ª+ Live',
                'color' => '#9333ea',
                'bg' => '#faf5ff',
                'text' => '#6b21a8',
                'border' => '#e9d5ff',
            ],
        ];

        $buckets = [];
        $itemsList = [];
        $totalItems = $liveItemsRows->count();
        $totalSold = 0;
        $totalRevenue = 0.0;
        $maxAppearances = 1;

        foreach ($liveItemsRows as $row) {
            $hist = $row->item_id ? $historyRows->get($row->item_id) : null;
            $appearances = max(1, (int) ($hist->appearances ?? 1));
            if ($appearances > $maxAppearances) {
                $maxAppearances = $appearances;
            }

            $bucketKey = $appearances >= 6 ? 6 : $appearances;
            $style = $palette[$bucketKey];

            $allLives = ($hist && !empty($hist->live_ids))
                ? array_map('intval', explode(',', $hist->live_ids))
                : [$liveId];
            $previousLives = array_values(array_filter($allLives, fn ($id) => $id < $liveId));

            $soldRow = $row->item_id ? $soldMap->get($row->item_id) : null;
            $isSold = $soldRow !== null;
            $soldVal = $isSold ? (float) $soldRow->total_val : 0.0;
            $itemPrice = $isSold ? $soldVal : (float) ($row->item_price ?? 0);

            if (!isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'key' => $bucketKey,
                    'label' => $style['label'],
                    'short_label' => $style['short_label'],
                    'color' => $style['color'],
                    'bg' => $style['bg'],
                    'text' => $style['text'],
                    'border' => $style['border'],
                    'total' => 0,
                    'sold' => 0,
                    'unsold' => 0,
                    'revenue' => 0.0,
                    'pct' => 0.0,
                    'sold_share_pct' => 0.0,
                    'conversion_pct' => 0.0,
                ];
            }

            $buckets[$bucketKey]['total']++;
            if ($isSold) {
                $buckets[$bucketKey]['sold']++;
                $buckets[$bucketKey]['revenue'] += $soldVal;
                $totalSold++;
                $totalRevenue += $soldVal;
            } else {
                $buckets[$bucketKey]['unsold']++;
            }

            $itemsList[] = [
                'live_item_id' => (int) $row->live_item_id,
                'item_id' => $row->item_id ? (int) $row->item_id : null,
                'codigo_live' => (string) ($row->codigo_live ?? ''),
                'item_code' => (string) ($row->item_code ?? ''),
                'name' => (string) ($row->item_name ?: ('Item #' . ($row->item_id ?? $row->codigo_live))),
                'brand' => (string) ($row->item_brand ?? ''),
                'size' => (string) ($row->item_size ?? ''),
                'color' => (string) ($row->item_color ?? ''),
                'price' => round($itemPrice, 2),
                'appearances' => $appearances,
                'bucket' => $bucketKey,
                'bucket_label' => $appearances >= 6 ? "{$appearances}ª Live" : $style['short_label'],
                'bucket_color' => $style['color'],
                'bucket_bg' => $style['bg'],
                'bucket_text' => $style['text'],
                'bucket_border' => $style['border'],
                'is_sold' => $isSold,
                'previous_lives' => $previousLives,
            ];
        }

        ksort($buckets);

        foreach ($buckets as &$b) {
            $b['pct'] = $totalItems > 0 ? round(($b['total'] / $totalItems) * 100, 1) : 0.0;
            $b['sold_share_pct'] = $totalSold > 0 ? round(($b['sold'] / $totalSold) * 100, 1) : 0.0;
            $b['conversion_pct'] = $b['total'] > 0 ? round(($b['sold'] / $b['total']) * 100, 1) : 0.0;
            $b['revenue'] = round($b['revenue'], 2);
        }
        unset($b);

        $newBucket = $buckets[1] ?? null;
        $newCount = $newBucket ? $newBucket['total'] : 0;
        $newSold = $newBucket ? $newBucket['sold'] : 0;
        $newPct = $totalItems > 0 ? round(($newCount / $totalItems) * 100, 1) : 0.0;
        $newConversion = $newCount > 0 ? round(($newSold / $newCount) * 100, 1) : 0.0;

        $returningCount = $totalItems - $newCount;
        $returningSold = $totalSold - $newSold;
        $returningPct = $totalItems > 0 ? round(($returningCount / $totalItems) * 100, 1) : 0.0;
        $returningConversion = $returningCount > 0 ? round(($returningSold / $returningCount) * 100, 1) : 0.0;

        return [
            'total_items' => $totalItems,
            'total_sold' => $totalSold,
            'total_unsold' => $totalItems - $totalSold,
            'total_revenue' => round($totalRevenue, 2),
            'overall_conversion' => $totalItems > 0 ? round(($totalSold / $totalItems) * 100, 1) : 0.0,
            'new_count' => $newCount,
            'new_pct' => $newPct,
            'new_sold' => $newSold,
            'new_conversion' => $newConversion,
            'returning_count' => $returningCount,
            'returning_pct' => $returningPct,
            'returning_sold' => $returningSold,
            'returning_conversion' => $returningConversion,
            'max_appearances' => $maxAppearances,
            'buckets' => array_values($buckets),
            'items' => $itemsList,
        ];
    }
}
