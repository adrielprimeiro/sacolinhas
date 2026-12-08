@extends('layouts.app')

@section('title', 'Dashboard das Lives - Minha Mania')

@section('content')
<div class="container mx-auto px-3 sm:px-6 py-4 space-y-6 max-w-7xl">

    <!-- ===================================================================== -->
    <!-- CABEÇALHO PRINCIPAL COM SELETORES (MÊS & LIVE)                        -->
    <!-- ===================================================================== -->
    <div style="background-color: #0f172a !important; color: #ffffff !important; border: 1px solid #1e293b;" class="p-4 sm:p-5 rounded-3xl shadow-xl flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div class="flex items-center gap-3.5">
            <div style="background: linear-gradient(135deg, #059669, #0d9488); color: #ffffff;" class="w-12 h-12 rounded-2xl flex items-center justify-center text-xl shadow-lg shrink-0">
                <i class="fas fa-chart-line" style="color: #ffffff !important;"></i>
            </div>
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 style="color: #ffffff !important;" class="text-lg sm:text-xl font-black tracking-tight">Dashboard de Performance de Lives</h1>
                    <span style="background-color: #065f46; color: #a7f3d0; border: 1px solid #059669;" class="text-[10px] font-black px-2.5 py-0.5 rounded-full uppercase tracking-wider">
                        Base Mensal &bull; {{ $selectedMonthLabel }}
                    </span>
                    @if($selectedLive && $selectedLive->ativo)
                        <span style="background-color: #dc2626 !important; color: #ffffff !important;" class="text-[10px] font-black px-2.5 py-0.5 rounded-full flex items-center gap-1 shadow animate-pulse">
                            <span class="w-1.5 h-1.5 rounded-full bg-white animate-ping"></span> AO VIVO
                        </span>
                    @endif
                </div>
                <p style="color: #cbd5e1 !important;" class="text-xs mt-0.5">
                    Análise consolidada por mês com isolamento de conversão para transmissões com e sem bipagem.
                </p>
            </div>
        </div>

        <!-- Seletores de Mês, Live e Ações -->
        <div class="flex flex-wrap items-center gap-2">
            @if($selectedLive)
                <a href="{{ route('admin.live-chat.feed', ['live_id' => $selectedLive->id]) }}" style="background-color: #4f46e5 !important; color: #ffffff !important;" class="hover:opacity-90 font-extrabold text-xs px-3 py-2 rounded-xl transition shadow flex items-center gap-1.5 active:scale-95 cursor-pointer">
                    <i class="fas fa-comments" style="color: #c7d2fe !important;"></i> Ver Chat
                </a>
                <a href="{{ route('admin.lives.cortes', ['liveId' => $selectedLive->id]) }}" style="background-color: #1e293b !important; color: #f472b6 !important; border: 1px solid #374151;" class="hover:bg-gray-800 font-extrabold text-xs px-3 py-2 rounded-xl transition flex items-center gap-1.5 cursor-pointer shadow-sm">
                    <i class="fas fa-film" style="color: #f472b6 !important;"></i> Cortes
                </a>
            @endif

            <!-- Filtro de Mês -->
            <form action="{{ route('admin.lives.dashboard') }}" method="GET" class="m-0 flex items-center gap-2">
                <select name="mes" onchange="this.form.submit()" style="background-color: #1e293b !important; color: #ffffff !important; border: 2px solid #059669 !important;" class="text-xs font-bold rounded-xl p-2 px-3 cursor-pointer shadow-inner" title="Selecione o mês desejado">
                    @foreach($availableMonths as $am)
                        <option value="{{ $am->mes }}" {{ $selectedMonth === $am->mes ? 'selected' : '' }} style="background-color: #1e293b; color: #ffffff;">
                            📅 {{ $am->label }}
                        </option>
                    @endforeach
                </select>
                @if($selectedLive)
                    <input type="hidden" name="live_id" value="{{ $selectedLive->id }}">
                @endif
            </form>
        </div>
    </div>

    @if(!$monthKpis || $livesMonthlyList->isEmpty())
        <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="rounded-3xl p-12 text-center shadow-sm">
            <i class="fas fa-calendar-times text-4xl text-gray-300 mb-3"></i>
            <h3 style="color: #0f172a;" class="text-base font-black">Nenhuma Live encontrada para {{ $selectedMonthLabel }}</h3>
            <p style="color: #64748b;" class="text-xs mt-1">Selecione outro mês no seletor acima para visualizar as métricas analíticas.</p>
        </div>
    @else

        <!-- ===================================================================== -->
        <!-- SEÇÃO 1: CONSOLIDADO MENSAL (BASE MENSAL)                             -->
        <!-- ===================================================================== -->
        <div class="space-y-3">
            <div class="flex items-center justify-between flex-wrap gap-2 px-1">
                <div>
                    <h2 style="color: #0f172a !important;" class="text-base sm:text-lg font-black tracking-tight flex items-center gap-2">
                        <i class="fas fa-calendar-alt text-emerald-600"></i> Desempenho Mensal Consolidado &bull; {{ $selectedMonthLabel }}
                    </h2>
                    <p style="color: #64748b;" class="text-xs">
                        Métricas consolidadas de todas as {{ $monthKpis['total_lives'] }} transmissões realizadas neste período.
                    </p>
                </div>
                <div class="flex items-center gap-2 flex-wrap text-xs">
                    <span style="background-color: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0;" class="font-extrabold px-2.5 py-1 rounded-xl flex items-center gap-1.5 shadow-2xs">
                        <i class="fas fa-barcode text-emerald-600"></i> {{ $monthKpis['total_lives_com_bipagem'] }} com Bipagem
                    </span>
                    <span style="background-color: #f8fafc; color: #475569; border: 1px solid #cbd5e1;" class="font-extrabold px-2.5 py-1 rounded-xl flex items-center gap-1.5 shadow-2xs">
                        <i class="fas fa-shopping-bag text-gray-500"></i> {{ $monthKpis['total_lives_sem_bipagem'] }} sem Bipagem (Venda Direta)
                    </span>
                </div>
            </div>

            <!-- 6 CARDS KPIS DO MÊS -->
            <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4">
                <!-- 1. Faturamento do Mês -->
                <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                    <div class="flex items-center justify-between">
                        <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Faturamento Mês</span>
                        <div style="background-color: #d1fae5; color: #047857;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-dollar-sign"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                            R$ {{ number_format($monthKpis['faturamento'], 2, ',', '.') }}
                        </strong>
                        <span style="color: #047857 !important;" class="text-[11px] font-bold mt-0.5 block">
                            R$ {{ number_format($monthKpis['preco_medio_peca'], 2, ',', '.') }} / peça
                        </span>
                    </div>
                </div>

                <!-- 2. Peças Vendidas no Mês -->
                <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                    <div class="flex items-center justify-between">
                        <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Peças no Mês</span>
                        <div style="background-color: #e0e7ff; color: #4338ca;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-shopping-bag"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                            {{ number_format($monthKpis['total_pecas'], 0, '', '.') }} <span style="color: #64748b;" class="text-xs font-semibold">unid.</span>
                        </strong>
                        <span style="color: #4338ca !important;" class="text-[11px] font-bold mt-0.5 block">
                            {{ $monthKpis['total_lives'] > 0 ? round($monthKpis['total_pecas'] / $monthKpis['total_lives'], 1) : 0 }} peças / live
                        </span>
                    </div>
                </div>

                <!-- 3. Compradoras Únicas no Mês -->
                <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                    <div class="flex items-center justify-between">
                        <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Clientes Mês</span>
                        <div style="background-color: #ede9fe; color: #6d28d9;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-users"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                            {{ number_format($monthKpis['compradoras_unicas'], 0, '', '.') }} <span style="color: #64748b;" class="text-xs font-semibold">únicas</span>
                        </strong>
                        <span style="color: #6d28d9 !important;" class="text-[11px] font-bold mt-0.5 block">
                            {{ $monthKpis['compradoras_unicas'] > 0 ? round($monthKpis['total_pecas'] / $monthKpis['compradoras_unicas'], 1) : 0 }} peças / cliente
                        </span>
                    </div>
                </div>

                <!-- 4. Ticket Médio do Mês -->
                <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                    <div class="flex items-center justify-between">
                        <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Ticket Médio</span>
                        <div style="background-color: #fef3c7; color: #b45309;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-receipt"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                            R$ {{ number_format($monthKpis['ticket_medio'], 2, ',', '.') }}
                        </strong>
                        <span style="color: #b45309 !important;" class="text-[11px] font-bold mt-0.5 block">
                            Por cliente no mês
                        </span>
                    </div>
                </div>

                <!-- 5. Conversão Média das Lives Bipadas (SEM CONTAMINAÇÃO) -->
                <div style="background-color: #ffffff !important; border: 2px solid #0d9488;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition relative overflow-hidden">
                    <div class="flex items-center justify-between">
                        <span style="color: #0f766e !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Conversão (Bipadas)</span>
                        <div style="background-color: #ccfbf1; color: #0f766e;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-barcode"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        @if($monthKpis['total_lives_com_bipagem'] > 0 && $monthKpis['total_itens_bipados'] > 0)
                            <strong style="color: #0f766e !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                {{ $monthKpis['taxa_conversao_bipadas'] }}%
                            </strong>
                            <span style="color: #0d9488 !important; font-size: 10.5px; font-weight: 800; display: block; margin-top: 2px;">
                                {{ $monthKpis['total_pecas_bipadas_vendidas'] }} de {{ $monthKpis['total_itens_bipados'] }} bipadas
                            </span>
                            <span style="background-color: #f0fdfa; color: #115e59; font-size: 9px; font-weight: 800; padding: 2px 4px; border-radius: 4px; display: inline-block; margin-top: 3px;" title="Cálculo purificado: {{ $monthKpis['total_lives_sem_bipagem'] }} lives sem bipagem foram excluídas desta métrica para não distorcer os dados">
                                🛡️ Sem contaminação ({{ $monthKpis['total_lives_com_bipagem'] }} lives)
                            </span>
                        @else
                            <strong style="color: #64748b !important;" class="text-base font-black block">
                                N/A
                            </strong>
                            <span style="color: #94a3b8; font-size: 10.5px; font-weight: 600; display: block; margin-top: 2px;">
                                Nenhuma live com bipagem
                            </span>
                        @endif
                    </div>
                </div>

                <!-- 6. Total de Lives & Preço da Hora do Mês -->
                <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                    <div class="flex items-center justify-between">
                        <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em;">Transmissões</span>
                        <div style="background-color: #fce7f3; color: #be185d;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                            <i class="fas fa-video"></i>
                        </div>
                    </div>
                    <div class="mt-3">
                        <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                            {{ $monthKpis['total_lives'] }} <span style="color: #64748b;" class="text-xs font-semibold">lives</span>
                        </strong>
                        <span style="color: #047857 !important;" class="text-[11px] font-black mt-0.5 block" title="Faturamento total dividido pelo tempo total transmitido no mês">
                            R$ {{ number_format($monthKpis['preco_hora_mes'], 2, ',', '.') }} / hora
                        </span>
                        <span style="color: #64748b !important;" class="text-[10px] font-bold mt-0.5 block">
                            {{ $monthKpis['total_horas_formatada'] }} no ar &bull; {{ number_format($monthKpis['total_mensagens'], 0, '', '.') }} msgs
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===================================================================== -->
        <!-- SEÇÃO 2: TABELA DE LIVES DO MÊS COM FILTRO DE SEGREGAMENTO            -->
        <!-- ===================================================================== -->
        <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="rounded-3xl shadow-sm overflow-hidden">
            <!-- Cabeçalho da Tabela com Filtros de Isolamento -->
            <div style="border-bottom: 1px solid #e2e8f0; background-color: #f8fafc;" class="p-4 sm:p-5 flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div>
                    <h3 style="color: #0f172a !important;" class="text-sm sm:text-base font-black flex items-center gap-2">
                        <i class="fas fa-list-ol text-indigo-600"></i> Transmissões do Mês &bull; {{ $selectedMonthLabel }}
                    </h3>
                    <p style="color: #64748b;" class="text-xs mt-0.5">
                        Identificação da duração da live e segregação de bipagem (taxas &gt; 95% desconsideradas por representarem apenas peças vendidas).
                    </p>
                </div>

                <!-- Botões de Filtragem Rápida na Tabela -->
                <div class="flex items-center gap-1.5 flex-wrap">
                    <button type="button" onclick="filterLiveTable('all')" id="tab-filter-all" 
                        style="background-color: #0f172a; color: #ffffff; border: 1px solid #0f172a;" 
                        class="px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer shadow-sm">
                        Todas as Lives ({{ $livesMonthlyList->count() }})
                    </button>
                    <button type="button" onclick="filterLiveTable('bipadas')" id="tab-filter-bipadas" 
                        style="background-color: #ffffff; color: #047857; border: 1.5px solid #a7f3d0;" 
                        class="px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer hover:bg-emerald-50 shadow-sm flex items-center gap-1">
                        <i class="fas fa-barcode text-emerald-600"></i> Com Bipagem ({{ $monthKpis['total_lives_com_bipagem'] }})
                    </button>
                    <button type="button" onclick="filterLiveTable('sem_bipagem')" id="tab-filter-sem-bipagem" 
                        style="background-color: #ffffff; color: #475569; border: 1.5px solid #cbd5e1;" 
                        class="px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer hover:bg-gray-100 shadow-sm flex items-center gap-1">
                        <i class="fas fa-slash text-gray-500"></i> Não Bipados ({{ $monthKpis['total_lives_sem_bipagem'] }})
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs" id="table-monthly-lives">
                    <thead>
                        <tr style="background-color: #ffffff; border-bottom: 2px solid #e2e8f0; color: #475569;" class="font-black uppercase text-[10px] tracking-wider">
                            <th class="p-3 pl-4">Live</th>
                            <th class="p-3">Data</th>
                            <th class="p-3">Tipo</th>
                            <th class="p-3">Duração & Preço/h</th>
                            <th class="p-3 text-right">Faturamento</th>
                            <th class="p-3 text-center">Peças</th>
                            <th class="p-3 text-center">Clientes</th>
                            <th class="p-3 text-right">Ticket Médio</th>
                            <th class="p-3 text-center">Itens Bipados</th>
                            <th class="p-3 text-center">Taxa Conversão</th>
                            <th class="p-3 text-center">Msgs Chat</th>
                            <th class="p-3 pr-4 text-center">Ação</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 font-medium" style="color: #0f172a;">
                        @foreach($livesMonthlyList as $rl)
                            <tr class="hover:bg-gray-50 transition live-row {{ $rl->has_bipagem ? 'row-bipada' : 'row-sem-bipagem' }} {{ ($selectedLive && $selectedLive->id === $rl->id) ? 'bg-indigo-50/70 border-l-4 border-indigo-600' : '' }}" data-has-bipagem="{{ $rl->has_bipagem ? '1' : '0' }}">
                                <td class="p-3 pl-4 font-black" style="color: #0f172a !important;">
                                    <span class="flex items-center gap-1.5">
                                        #{{ $rl->id }}
                                        @if($rl->ativo)
                                             <span class="w-2 h-2 rounded-full bg-red-500 animate-pulse" title="Ao Vivo"></span>
                                        @endif
                                    </span>
                                </td>
                                <td class="p-3 font-semibold whitespace-nowrap" style="color: #475569;">{{ $rl->data }}</td>
                                <td class="p-3">
                                    <span style="background-color: #f1f5f9; color: #1e293b; border: 1px solid #cbd5e1;" class="px-2 py-0.5 rounded-lg text-[10px] font-bold whitespace-nowrap">
                                        {{ $rl->tipo_formatado }}
                                    </span>
                                </td>
                                <td class="p-3 whitespace-nowrap">
                                    <div class="font-black text-slate-800 flex items-center gap-1.5 text-xs">
                                        <i class="far fa-clock text-indigo-500"></i>
                                        <span>{{ $rl->duracao }}</span>
                                    </div>
                                    <div class="mt-0.5">
                                        <span style="background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;" class="px-1.5 py-0.5 rounded-md text-[10px] font-black inline-flex items-center gap-1 shadow-2xs" title="Preço da hora da transmissão (faturamento dividido pelo tempo em horas)">
                                            <i class="fas fa-coins text-emerald-600 text-[8px]"></i> R$ {{ number_format($rl->preco_hora, 2, ',', '.') }} / h
                                        </span>
                                    </div>
                                </td>
                                <td class="p-3 text-right font-black whitespace-nowrap" style="color: #047857 !important;">
                                    R$ {{ number_format($rl->faturamento, 2, ',', '.') }}
                                </td>
                                <td class="p-3 text-center font-bold" style="color: #0f172a !important;">{{ $rl->pecas_vendidas }}</td>
                                <td class="p-3 text-center font-bold" style="color: #4338ca !important;">{{ $rl->compradoras }}</td>
                                <td class="p-3 text-right font-semibold whitespace-nowrap" style="color: #334155;">
                                    R$ {{ number_format($rl->ticket_medio, 2, ',', '.') }}
                                </td>
                                <td class="p-3 text-center">
                                    @if($rl->has_bipagem)
                                        <strong style="color: #065f46;">{{ $rl->itens_bipados }}</strong>
                                    @elseif($rl->itens_bipados > 0)
                                        <span style="color: #b45309; font-weight: 700;" title="{{ $rl->itens_bipados }} itens registrados, mas apenas de peças vendidas (taxa de {{ $rl->raw_conversao }}% > 95%)">
                                            {{ $rl->itens_bipados }} <i class="fas fa-info-circle text-[9px] text-amber-500"></i>
                                        </span>
                                    @else
                                        <span style="color: #94a3b8;" title="Sem contaminação: Itens não foram bipados via sistema">—</span>
                                    @endif
                                </td>
                                <td class="p-3 text-center whitespace-nowrap">
                                    @if($rl->has_bipagem && $rl->conversao !== null)
                                        <span style="background-color: #ccfbf1; color: #0f766e; border: 1px solid #99f6e4;" class="font-extrabold px-2 py-0.5 rounded-lg text-[10px] shadow-2xs">
                                            {{ $rl->conversao }}%
                                        </span>
                                    @else
                                        <span style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;" class="font-bold px-2 py-0.5 rounded-lg text-[10px] inline-block" title="Live não utilizou leitura de arara ou bipou apenas itens vendidos">
                                            Não Bipados
                                        </span>
                                    @endif
                                </td>
                                <td class="p-3 text-center font-semibold" style="color: #475569;">{{ number_format($rl->mensagens, 0, '', '.') }}</td>
                                <td class="p-3 pr-4 text-center whitespace-nowrap">
                                    <a href="{{ route('admin.lives.dashboard', ['mes' => $selectedMonth, 'live_id' => $rl->id]) }}#detalhe-live" 
                                        style="background-color: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe;" 
                                        class="hover:bg-indigo-600 hover:text-white font-bold text-[11px] px-2.5 py-1 rounded-lg transition inline-flex items-center gap-1 cursor-pointer">
                                        <span>Analisar</span> <i class="fas fa-chevron-right text-[9px]"></i>
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ===================================================================== -->
        <!-- SEÇÃO 3: ANÁLISE DETALHADA DA LIVE SELECIONADA                        -->
        <!-- ===================================================================== -->
        @if($selectedLive)
            <div id="detalhe-live" class="space-y-4 pt-3">
                <!-- Header da Live Selecionada -->
                <div style="background-color: #ffffff; border: 1.5px solid #cbd5e1;" class="p-4 sm:p-5 rounded-3xl shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <h2 style="color: #0f172a !important;" class="text-base sm:text-lg font-black tracking-tight flex items-center gap-2">
                                <i class="fas fa-search-plus text-indigo-600"></i> Análise Detalhada &bull; Live #{{ $selectedLive->id }}
                            </h2>
                            <span style="background-color: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe;" class="text-xs font-black px-2.5 py-0.5 rounded-lg">
                                {{ $selectedLive->tipo_live_formatado }}
                            </span>
                            @if($kpis['has_bipagem'])
                                <span style="background-color: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0;" class="text-xs font-black px-2.5 py-0.5 rounded-lg flex items-center gap-1">
                                    <i class="fas fa-barcode"></i> Modo Bipagem Ativo ({{ $kpis['total_itens_apresentados'] }} peças na arara)
                                </span>
                            @elseif(($kpis['raw_conversao_itens'] ?? 0) > 95.0)
                                <span style="background-color: #fffbeb; color: #92400e; border: 1px solid #fde68a;" class="text-xs font-black px-2.5 py-0.5 rounded-lg flex items-center gap-1" title="A taxa de conversão acima de 95% indica que foram bipadas apenas as peças vendidas, e não toda a arara apresentada na live">
                                    <i class="fas fa-exclamation-triangle text-amber-600"></i> Não Bipados (Apenas Vendidos &gt;95%)
                                </span>
                            @else
                                <span style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;" class="text-xs font-bold px-2.5 py-0.5 rounded-lg flex items-center gap-1">
                                    <i class="fas fa-slash text-gray-400"></i> Não Bipados (Venda Direta)
                                </span>
                            @endif
                        </div>
                        <p style="color: #64748b;" class="text-xs mt-1">
                            Data: <strong>{{ $selectedLive->data ? $selectedLive->data->format('d/m/Y') : ($selectedLive->created_at ? $selectedLive->created_at->format('d/m/Y') : '') }}</strong> 
                            &bull; Duração: <strong>{{ $kpis['duracao_formatada'] }}</strong>
                            &bull; Preço da Hora: <strong style="color: #047857;">R$ {{ number_format($kpis['preco_hora'], 2, ',', '.') }} / h</strong>
                            &bull; Brechó: <strong>Minha Mania (Matriz)</strong>
                        </p>
                    </div>

                    <div class="flex items-center gap-2 flex-wrap">
                        @if(($recurrenceStats['total_items'] ?? 0) > 0)
                            <a href="#recorrencia-live" style="background-color: #ecfdf5 !important; color: #065f46 !important; border: 1.5px solid #6ee7b7;" class="hover:opacity-90 font-extrabold text-xs px-3.5 py-2 rounded-xl transition shadow-sm flex items-center gap-1.5 cursor-pointer">
                                <i class="fas fa-chart-pie" style="color: #059669 !important;"></i> Recorrência (1ª, 2ª, 3ª...)
                            </a>
                        @endif
                        <a href="{{ route('admin.live-chat.feed', ['live_id' => $selectedLive->id]) }}" style="background-color: #4f46e5; color: #ffffff;" class="hover:bg-indigo-700 font-extrabold text-xs px-3.5 py-2 rounded-xl transition shadow flex items-center gap-1.5 cursor-pointer">
                            <i class="fas fa-play text-xs text-indigo-200"></i> Ir para Chat da Live
                        </a>
                    </div>
                </div>

                <!-- 6 CARDS KPIS DA LIVE SELECIONADA -->
                <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4">
                    <!-- 1. Faturamento -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Faturamento Live</span>
                            <div style="background-color: #d1fae5; color: #047857;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-dollar-sign"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                R$ {{ number_format($kpis['faturamento'], 2, ',', '.') }}
                            </strong>
                            <span style="color: #047857 !important;" class="text-[11px] font-bold mt-0.5 block">
                                R$ {{ number_format($kpis['preco_medio_peca'], 2, ',', '.') }} / peça
                            </span>
                        </div>
                    </div>

                    <!-- 2. Peças Vendidas -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Peças Vendidas</span>
                            <div style="background-color: #e0e7ff; color: #4338ca;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-shopping-bag"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                {{ $kpis['total_pecas_sacoladas'] }} <span style="color: #64748b;" class="text-xs font-semibold">unid.</span>
                            </strong>
                            <span style="color: #4338ca !important;" class="text-[11px] font-bold mt-0.5 block">
                                {{ $kpis['pecas_por_cliente'] }} peças / cliente
                            </span>
                        </div>
                    </div>

                    <!-- 3. Compradoras -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Compradoras</span>
                            <div style="background-color: #ede9fe; color: #6d28d9;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                {{ $kpis['total_compradoras'] }} <span style="color: #64748b;" class="text-xs font-semibold">clientes</span>
                            </strong>
                            <span style="color: #6d28d9 !important;" class="text-[11px] font-bold mt-0.5 block">
                                {{ $kpis['total_participantes_chat'] > 0 ? round(($kpis['total_compradoras'] / $kpis['total_participantes_chat']) * 100, 1) : 0 }}% do chat comprou
                            </span>
                        </div>
                    </div>

                    <!-- 4. Ticket Médio -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Ticket Médio</span>
                            <div style="background-color: #fef3c7; color: #b45309;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-receipt"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                R$ {{ number_format($kpis['ticket_medio'], 2, ',', '.') }}
                            </strong>
                            <span style="color: #475569 !important;" class="text-[11px] font-bold mt-0.5 block">
                                Por cliente compradora
                            </span>
                        </div>
                    </div>

                    <!-- 5. Peças Bipadas vs Vendidas (Conversão Isolada) -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Conversão Peças</span>
                            <div style="background-color: #ccfbf1; color: #0f766e;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-barcode"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            @if($kpis['has_bipagem'] && $kpis['taxa_conversao_itens'] !== null)
                                <strong style="color: #0f766e !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                    {{ $kpis['taxa_conversao_itens'] }}%
                                </strong>
                                <span style="color: #0d9488 !important;" class="text-[11px] font-bold mt-0.5 block">
                                    {{ $kpis['total_pecas_sacoladas'] }} de {{ $kpis['total_itens_apresentados'] }} bipadas
                                </span>
                            @else
                                <strong style="color: #475569 !important;" class="text-base font-black block tracking-tight" title="Esta live não utilizou leitura de arara ou bipou apenas itens vendidos">
                                    Não Bipados
                                </strong>
                                <span style="color: #64748b !important;" class="text-[10px] font-bold mt-0.5 block">
                                    Venda direta / Sem arara
                                </span>
                            @endif
                        </div>
                    </div>

                    <!-- 6. Engajamento no Chat -->
                    <div style="background-color: #ffffff !important; border: 1px solid #e2e8f0;" class="p-4 rounded-3xl shadow-sm flex flex-col justify-between hover:shadow-md transition">
                        <div class="flex items-center justify-between">
                            <span style="color: #64748b !important; font-size: 10px; font-weight: 900; text-transform: uppercase;">Mensagens Chat</span>
                            <div style="background-color: #fce7f3; color: #be185d;" class="w-8 h-8 rounded-xl flex items-center justify-center text-sm font-black">
                                <i class="fas fa-comments"></i>
                            </div>
                        </div>
                        <div class="mt-3">
                            <strong style="color: #0f172a !important;" class="text-lg sm:text-xl font-black block tracking-tight">
                                {{ number_format($kpis['total_mensagens'], 0, '', '.') }} <span style="color: #64748b;" class="text-xs font-semibold">msgs</span>
                            </strong>
                            <span style="color: #be185d !important;" class="text-[11px] font-bold mt-0.5 block">
                                {{ $kpis['total_participantes_chat'] }} participantes
                            </span>
                        </div>
                    </div>
                </div>

                <!-- ===================================================================== -->
                <!-- RELATÓRIO VISUAL DE RECORRÊNCIA DE PEÇAS (1ª, 2ª, 3ª, 4ª+ LIVE)       -->
                <!-- ===================================================================== -->
                <div id="recorrencia-live" style="background-color: #ffffff !important; border: 1.5px solid #cbd5e1;" class="rounded-3xl shadow-sm overflow-hidden">
                    <div style="background-color: #f8fafc; border-bottom: 1px solid #e2e8f0;" class="p-4 sm:p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                        <div>
                            <div class="flex items-center gap-2 flex-wrap">
                                <h3 style="color: #0f172a !important;" class="text-sm sm:text-base font-black flex items-center gap-2">
                                    <i class="fas fa-chart-pie" style="color: #059669;"></i>
                                    Relatório de Recorrência das Peças &bull; Live #{{ $selectedLive->id }}
                                </h3>
                                @if(($recurrenceStats['total_items'] ?? 0) > 0)
                                    <span style="background-color: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; font-size: 11px; font-weight: 800;" class="px-2.5 py-0.5 rounded-full">
                                        {{ $recurrenceStats['total_items'] }} peças analisadas
                                    </span>
                                @endif
                            </div>
                            <p style="color: #475569 !important;" class="text-xs mt-1">
                                Quantas peças entraram pela <strong>1ª vez (inéditas)</strong> vs. <strong>2ª, 3ª, 4ª+ live</strong>, com taxa de conversão por rodada.
                            </p>
                        </div>

                        @if(($recurrenceStats['total_items'] ?? 0) > 0)
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <button type="button" onclick="setRecurrenceChartMode('total')" id="rec-mode-total"
                                    style="background-color: #0f172a; color: #ffffff; border: 1.5px solid #0f172a; font-size: 11px; font-weight: 800;"
                                    class="px-3 py-1.5 rounded-xl transition cursor-pointer shadow-sm">
                                    <i class="fas fa-chart-pie mr-1"></i> Total na Live
                                </button>
                                <button type="button" onclick="setRecurrenceChartMode('sold')" id="rec-mode-sold"
                                    style="background-color: #ffffff; color: #334155; border: 1.5px solid #cbd5e1; font-size: 11px; font-weight: 800;"
                                    class="px-3 py-1.5 rounded-xl transition cursor-pointer hover:bg-gray-50">
                                    <i class="fas fa-shopping-bag mr-1"></i> Vendidas
                                </button>
                                <button type="button" onclick="setRecurrenceChartMode('conversion')" id="rec-mode-conversion"
                                    style="background-color: #ffffff; color: #334155; border: 1.5px solid #cbd5e1; font-size: 11px; font-weight: 800;"
                                    class="px-3 py-1.5 rounded-xl transition cursor-pointer hover:bg-gray-50">
                                    <i class="fas fa-percentage mr-1"></i> Conversão (%)
                                </button>
                            </div>
                        @endif
                    </div>

                    @if(($recurrenceStats['total_items'] ?? 0) === 0)
                        <div class="p-8 text-center">
                            <i class="fas fa-chart-pie text-3xl mb-2" style="color: #cbd5e1;"></i>
                            <p style="color: #475569 !important;" class="text-xs font-bold">
                                Esta live não possui itens bipados registrados para cálculo de recorrência (1ª, 2ª, 3ª live).
                            </p>
                            <p style="color: #64748b !important;" class="text-xs mt-1">
                                Selecione uma live com bipagem de arara (como a Live #400) na tabela acima para ver o gráfico completo.
                            </p>
                        </div>
                    @else
                        <div class="p-4 sm:p-5 space-y-5">
                            <!-- 3 Cards Resumo: Inéditas vs Repetidas vs Geral -->
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div style="background-color: #ecfdf5; border: 1.5px solid #a7f3d0;" class="p-3.5 rounded-2xl flex items-center justify-between gap-3">
                                    <div>
                                        <span style="color: #065f46 !important; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;" class="block">
                                            Inéditas (1ª Live)
                                        </span>
                                        <div class="mt-1 flex items-baseline gap-2">
                                            <strong style="color: #064e3b !important; font-size: 22px; font-weight: 900;">
                                                {{ $recurrenceStats['new_count'] }}
                                            </strong>
                                            <span style="color: #047857 !important; font-size: 12px; font-weight: 800;">
                                                ({{ number_format($recurrenceStats['new_pct'], 1, ',', '.') }}% da live)
                                            </span>
                                        </div>
                                        <span style="color: #065f46 !important; font-size: 11px; font-weight: 700;" class="block mt-0.5">
                                            {{ $recurrenceStats['new_sold'] }} vendidas &bull; <strong>{{ number_format($recurrenceStats['new_conversion'], 1, ',', '.') }}%</strong> conversão
                                        </span>
                                    </div>
                                    <div style="background-color: #10b981; color: #ffffff; width: 40px; height: 40px;" class="rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm">
                                        <i class="fas fa-star"></i>
                                    </div>
                                </div>

                                <div style="background-color: #eef2ff; border: 1.5px solid #c7d2fe;" class="p-3.5 rounded-2xl flex items-center justify-between gap-3">
                                    <div>
                                        <span style="color: #3730a3 !important; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;" class="block">
                                            Repetidas (2ª+ Live)
                                        </span>
                                        <div class="mt-1 flex items-baseline gap-2">
                                            <strong style="color: #1e1b4b !important; font-size: 22px; font-weight: 900;">
                                                {{ $recurrenceStats['returning_count'] }}
                                            </strong>
                                            <span style="color: #4338ca !important; font-size: 12px; font-weight: 800;">
                                                ({{ number_format($recurrenceStats['returning_pct'], 1, ',', '.') }}% da live)
                                            </span>
                                        </div>
                                        <span style="color: #3730a3 !important; font-size: 11px; font-weight: 700;" class="block mt-0.5">
                                            {{ $recurrenceStats['returning_sold'] }} vendidas &bull; <strong>{{ number_format($recurrenceStats['returning_conversion'], 1, ',', '.') }}%</strong> conversão
                                        </span>
                                    </div>
                                    <div style="background-color: #4f46e5; color: #ffffff; width: 40px; height: 40px;" class="rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm">
                                        <i class="fas fa-redo-alt"></i>
                                    </div>
                                </div>

                                <div style="background-color: #f8fafc; border: 1.5px solid #cbd5e1;" class="p-3.5 rounded-2xl flex items-center justify-between gap-3">
                                    <div>
                                        <span style="color: #334155 !important; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.04em;" class="block">
                                            Aproveitamento Geral
                                        </span>
                                        <div class="mt-1 flex items-baseline gap-2">
                                            <strong style="color: #0f172a !important; font-size: 22px; font-weight: 900;">
                                                {{ number_format($recurrenceStats['overall_conversion'], 1, ',', '.') }}%
                                            </strong>
                                            <span style="color: #475569 !important; font-size: 12px; font-weight: 800;">
                                                ({{ $recurrenceStats['total_sold'] }}/{{ $recurrenceStats['total_items'] }})
                                            </span>
                                        </div>
                                        <span style="color: #047857 !important; font-size: 11px; font-weight: 800;" class="block mt-0.5">
                                            R$ {{ number_format($recurrenceStats['total_revenue'], 2, ',', '.') }} vendidos na arara
                                        </span>
                                    </div>
                                    <div style="background-color: #0f172a; color: #ffffff; width: 40px; height: 40px;" class="rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm">
                                        <i class="fas fa-bullseye"></i>
                                    </div>
                                </div>
                            </div>

                            <!-- Gráfico de Pizza + Tabela Detalhada por Rodada -->
                            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-center">
                                <!-- Coluna Esquerda: Gráfico de Pizza Interativo -->
                                <div class="lg:col-span-5 flex flex-col items-center">
                                    <div style="position: relative; width: 100%; max-width: 320px; height: 280px;">
                                        <canvas id="liveRecurrenceChart"></canvas>
                                    </div>

                                    <!-- Legenda Clicável -->
                                    <div class="mt-3 flex flex-wrap justify-center gap-2">
                                        @foreach($recurrenceStats['buckets'] as $b)
                                            <button type="button"
                                                onclick="openRecurrenceBucket({{ $b['key'] }})"
                                                style="background-color: {{ $b['bg'] }}; color: {{ $b['text'] }}; border: 1px solid {{ $b['border'] }}; font-size: 11px; font-weight: 800;"
                                                class="px-2.5 py-1 rounded-full flex items-center gap-1.5 cursor-pointer hover:opacity-80 transition"
                                                title="Clique para ver as {{ $b['total'] }} peças de {{ $b['label'] }}">
                                                <span style="background-color: {{ $b['color'] }}; width: 9px; height: 9px; border-radius: 9999px; display: inline-block;"></span>
                                                <span>{{ $b['short_label'] }}: {{ $b['total'] }} ({{ number_format($b['pct'], 1, ',', '.') }}%)</span>
                                            </button>
                                        @endforeach
                                    </div>
                                    <p style="color: #64748b !important; font-size: 11px;" class="mt-2 text-center">
                                        Clique em uma fatia ou legenda para listar as peças daquela rodada.
                                    </p>
                                </div>

                                <!-- Coluna Direita: Tabela Analítica por Rodada -->
                                <div class="lg:col-span-7 space-y-3">
                                    <div style="border: 1px solid #e2e8f0;" class="rounded-2xl overflow-hidden">
                                        <div class="overflow-x-auto">
                                            <table class="w-full text-left border-collapse text-xs">
                                                <thead>
                                                    <tr style="background-color: #f8fafc; border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 10px; font-weight: 900; text-transform: uppercase;">
                                                        <th class="p-3">Rodada</th>
                                                        <th class="p-3 text-center">Peças</th>
                                                        <th class="p-3" style="min-width: 110px;">% da Live</th>
                                                        <th class="p-3 text-center">Vendidas</th>
                                                        <th class="p-3 text-center">Sobraram</th>
                                                        <th class="p-3 text-center">Conversão</th>
                                                        <th class="p-3 text-right">Faturamento</th>
                                                        <th class="p-3 text-center">Lista</th>
                                                    </tr>
                                                </thead>
                                                <tbody style="color: #0f172a;">
                                                    @foreach($recurrenceStats['buckets'] as $b)
                                                        @php
                                                            if ($b['conversion_pct'] >= 35) {
                                                                $convBg = '#d1fae5'; $convTxt = '#065f46'; $convBorder = '#6ee7b7';
                                                            } elseif ($b['conversion_pct'] >= 20) {
                                                                $convBg = '#e0e7ff'; $convTxt = '#3730a3'; $convBorder = '#a5b4fc';
                                                            } elseif ($b['conversion_pct'] > 0) {
                                                                $convBg = '#fef3c7'; $convTxt = '#92400e'; $convBorder = '#fcd34d';
                                                            } else {
                                                                $convBg = '#fee2e2'; $convTxt = '#991b1b'; $convBorder = '#fca5a5';
                                                            }
                                                        @endphp
                                                        <tr style="border-bottom: 1px solid #f1f5f9;" class="hover:bg-gray-50 transition cursor-pointer" onclick="openRecurrenceBucket({{ $b['key'] }})">
                                                            <td class="p-3 whitespace-nowrap">
                                                                <div class="flex items-center gap-2">
                                                                    <span style="background-color: {{ $b['color'] }}; width: 11px; height: 11px; border-radius: 9999px; display: inline-block; flex-shrink: 0;"></span>
                                                                    <strong style="color: #0f172a !important; font-weight: 800;">{{ $b['label'] }}</strong>
                                                                </div>
                                                            </td>
                                                            <td class="p-3 text-center font-black" style="color: #0f172a !important;">
                                                                {{ $b['total'] }}
                                                            </td>
                                                            <td class="p-3">
                                                                <div class="flex items-center gap-2">
                                                                    <div style="background-color: #f1f5f9; height: 7px; border-radius: 9999px; overflow: hidden; flex: 1; min-width: 50px;">
                                                                        <div style="background-color: {{ $b['color'] }}; width: {{ min(100, $b['pct']) }}%; height: 100%; border-radius: 9999px;"></div>
                                                                    </div>
                                                                    <span style="color: #334155 !important; font-weight: 800; font-size: 11px; min-width: 38px; text-align: right;">
                                                                        {{ number_format($b['pct'], 1, ',', '.') }}%
                                                                    </span>
                                                                </div>
                                                            </td>
                                                            <td class="p-3 text-center font-black" style="color: #047857 !important;">
                                                                {{ $b['sold'] }}
                                                            </td>
                                                            <td class="p-3 text-center font-bold" style="color: #64748b !important;">
                                                                {{ $b['unsold'] }}
                                                            </td>
                                                            <td class="p-3 text-center whitespace-nowrap">
                                                                <span style="background-color: {{ $convBg }}; color: {{ $convTxt }}; border: 1px solid {{ $convBorder }}; font-size: 11px; font-weight: 900;" class="px-2 py-0.5 rounded-lg inline-block">
                                                                    {{ number_format($b['conversion_pct'], 1, ',', '.') }}%
                                                                </span>
                                                            </td>
                                                            <td class="p-3 text-right font-black whitespace-nowrap" style="color: #047857 !important;">
                                                                R$ {{ number_format($b['revenue'], 2, ',', '.') }}
                                                            </td>
                                                            <td class="p-3 text-center">
                                                                <button type="button"
                                                                    onclick="event.stopPropagation(); openRecurrenceBucket({{ $b['key'] }})"
                                                                    style="background-color: {{ $b['bg'] }}; color: {{ $b['text'] }}; border: 1px solid {{ $b['border'] }}; font-size: 11px; font-weight: 800;"
                                                                    class="px-2.5 py-1 rounded-lg hover:opacity-80 transition cursor-pointer">
                                                                    Ver
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                                <tfoot>
                                                    <tr style="background-color: #f8fafc; border-top: 2px solid #cbd5e1; color: #0f172a;">
                                                        <td class="p-3 font-black">Total da Live</td>
                                                        <td class="p-3 text-center font-black">{{ $recurrenceStats['total_items'] }}</td>
                                                        <td class="p-3 font-black" style="color: #334155;">100,0%</td>
                                                        <td class="p-3 text-center font-black" style="color: #047857;">{{ $recurrenceStats['total_sold'] }}</td>
                                                        <td class="p-3 text-center font-bold" style="color: #64748b;">{{ $recurrenceStats['total_unsold'] }}</td>
                                                        <td class="p-3 text-center">
                                                            <span style="background-color: #0f172a; color: #ffffff; font-size: 11px; font-weight: 900;" class="px-2 py-0.5 rounded-lg inline-block">
                                                                {{ number_format($recurrenceStats['overall_conversion'], 1, ',', '.') }}%
                                                            </span>
                                                        </td>
                                                        <td class="p-3 text-right font-black" style="color: #047857;">
                                                            R$ {{ number_format($recurrenceStats['total_revenue'], 2, ',', '.') }}
                                                        </td>
                                                        <td class="p-3 text-center">
                                                            <button type="button"
                                                                onclick="openRecurrenceBucket('all')"
                                                                style="background-color: #e2e8f0; color: #0f172a; font-size: 11px; font-weight: 800;"
                                                                class="px-2.5 py-1 rounded-lg hover:opacity-80 transition cursor-pointer">
                                                                Todas
                                                            </button>
                                                        </td>
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </div>
                                    </div>

                                    @if($recurrenceStats['new_count'] > 0 && $recurrenceStats['returning_count'] > 0)
                                        @php
                                            $diffConv = round($recurrenceStats['new_conversion'] - $recurrenceStats['returning_conversion'], 1);
                                        @endphp
                                        <div style="background-color: #f0fdfa; border: 1px solid #99f6e4; color: #115e59;" class="p-3 rounded-2xl text-xs flex items-start gap-2.5">
                                            <i class="fas fa-lightbulb mt-0.5" style="color: #0d9488;"></i>
                                            <div>
                                                <strong style="color: #134e4a;">Leitura Rápida:</strong>
                                                Peças <strong>inéditas (1ª Live)</strong> tiveram conversão de <strong>{{ number_format($recurrenceStats['new_conversion'], 1, ',', '.') }}%</strong>,
                                                enquanto peças <strong>repetidas (2ª+ Live)</strong> converteram <strong>{{ number_format($recurrenceStats['returning_conversion'], 1, ',', '.') }}%</strong>
                                                @if($diffConv > 0)
                                                    (<strong>+{{ number_format($diffConv, 1, ',', '.') }} p.p.</strong> a favor das novidades).
                                                @elseif($diffConv < 0)
                                                    (<strong>+{{ number_format(abs($diffConv), 1, ',', '.') }} p.p.</strong> a favor das peças repetidas).
                                                @else
                                                    (mesmo desempenho nos dois grupos).
                                                @endif
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Explorador Interativo de Peças por Recorrência -->
                            <div style="border: 1px solid #e2e8f0; background-color: #f8fafc;" class="rounded-2xl overflow-hidden">
                                <button type="button" onclick="toggleRecurrenceItemsPanel()"
                                    style="background-color: #f8fafc; color: #0f172a; width: 100%;"
                                    class="p-3.5 px-4 flex items-center justify-between text-left hover:bg-gray-100 transition cursor-pointer">
                                    <span class="text-xs sm:text-sm font-black flex items-center gap-2" style="color: #0f172a !important;">
                                        <i class="fas fa-list-ul" style="color: #4f46e5;"></i>
                                        Explorar Lista Completa das {{ $recurrenceStats['total_items'] }} Peças por Recorrência
                                        <span id="rec-active-filter-badge" style="background-color: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; font-size: 10px; font-weight: 800; display: none;" class="px-2 py-0.5 rounded-full"></span>
                                    </span>
                                    <i id="rec-panel-chevron" class="fas fa-chevron-down text-xs" style="color: #475569;"></i>
                                </button>

                                <div id="recurrence-items-panel" style="display: none; background-color: #ffffff; border-top: 1px solid #e2e8f0;" class="p-4 space-y-3">
                                    <!-- Filtros de Rodada, Status e Busca -->
                                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
                                        <div class="flex items-center gap-1.5 flex-wrap" id="rec-bucket-filters">
                                            <button type="button" data-bucket="all" onclick="filterRecurrenceItems('all')"
                                                style="background-color: #0f172a; color: #ffffff; border: 1px solid #0f172a; font-size: 11px; font-weight: 800;"
                                                class="rec-bucket-btn px-2.5 py-1 rounded-xl cursor-pointer transition">
                                                Todas ({{ $recurrenceStats['total_items'] }})
                                            </button>
                                            @foreach($recurrenceStats['buckets'] as $b)
                                                <button type="button" data-bucket="{{ $b['key'] }}" onclick="filterRecurrenceItems({{ $b['key'] }})"
                                                    data-bg="{{ $b['bg'] }}" data-text="{{ $b['text'] }}" data-border="{{ $b['border'] }}" data-color="{{ $b['color'] }}"
                                                    style="background-color: {{ $b['bg'] }}; color: {{ $b['text'] }}; border: 1px solid {{ $b['border'] }}; font-size: 11px; font-weight: 800;"
                                                    class="rec-bucket-btn px-2.5 py-1 rounded-xl cursor-pointer transition">
                                                    {{ $b['short_label'] }} ({{ $b['total'] }})
                                                </button>
                                            @endforeach
                                        </div>

                                        <div class="flex items-center gap-2 flex-wrap">
                                            <select id="rec-status-filter" onchange="renderRecurrenceItemsTable()"
                                                style="background-color: #ffffff; color: #0f172a; border: 1px solid #cbd5e1; font-size: 11px; font-weight: 700;"
                                                class="rounded-xl px-2.5 py-1.5">
                                                <option value="all">Status: Todos</option>
                                                <option value="sold">Apenas Vendidas</option>
                                                <option value="unsold">Apenas Sobraram</option>
                                            </select>
                                            <input type="text" id="rec-search-input" oninput="renderRecurrenceItemsTable()"
                                                placeholder="Buscar #cód, peça, marca..."
                                                style="background-color: #ffffff; color: #0f172a; border: 1px solid #cbd5e1; font-size: 11px; width: 200px;"
                                                class="rounded-xl px-3 py-1.5" />
                                        </div>
                                    </div>

                                    <div style="color: #64748b; font-size: 11px; font-weight: 700;" id="rec-items-counter"></div>

                                    <div style="max-height: 420px; overflow-y: auto; border: 1px solid #e2e8f0;" class="rounded-xl">
                                        <table class="w-full text-left border-collapse text-xs">
                                            <thead style="position: sticky; top: 0; z-index: 5; background-color: #f8fafc; border-bottom: 1.5px solid #e2e8f0; color: #475569; font-size: 10px; font-weight: 900; text-transform: uppercase;">
                                                <tr>
                                                    <th class="p-2.5 pl-3">Cód. Live</th>
                                                    <th class="p-2.5">Produto</th>
                                                    <th class="p-2.5 text-center">Rodada</th>
                                                    <th class="p-2.5">Lives Anteriores</th>
                                                    <th class="p-2.5 text-right">Valor</th>
                                                    <th class="p-2.5 pr-3 text-center">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody id="rec-items-tbody" style="color: #0f172a;"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>

                <!-- DIVISÃO POR CANAIS & STATUS DAS SACOLAS DA LIVE -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <!-- Canal / Plataforma Chat -->
                    <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="p-5 rounded-3xl shadow-sm">
                        <h3 style="color: #0f172a !important;" class="text-sm font-black flex items-center gap-2">
                            <i class="fas fa-share-alt text-indigo-500"></i> Divisão de Mensagens por Plataforma
                        </h3>
                        <p style="color: #64748b;" class="text-xs mt-0.5">Engajamento comparativo entre as transmissões do Instagram e TikTok</p>

                        <div class="mt-4 space-y-3">
                            <!-- Barra Visual Proporcional -->
                            <div style="background-color: #f1f5f9; border: 1px solid #e2e8f0;" class="w-full rounded-full h-3.5 flex overflow-hidden">
                                <div style="background: linear-gradient(to right, #7c3aed, #db2777); width: {{ $channelStats['instagram_share'] }}%;" class="h-full transition-all duration-500" title="Instagram: {{ $channelStats['instagram_messages'] }} msgs"></div>
                                <div style="background-color: #0f172a; width: {{ $channelStats['tiktok_share'] }}%;" class="h-full transition-all duration-500" title="TikTok: {{ $channelStats['tiktok_messages'] }} msgs"></div>
                            </div>

                            <div class="grid grid-cols-2 gap-3 pt-2">
                                <!-- Card Instagram -->
                                <div style="background: linear-gradient(to bottom right, #fdf2f8, #f5f3ff); border: 1px solid #fbcfe8;" class="p-3.5 rounded-2xl">
                                    <div class="flex items-center justify-between">
                                        <span style="color: #9d174d !important;" class="text-xs font-black flex items-center gap-1.5">
                                            <i class="fab fa-instagram text-pink-600 text-sm"></i> Instagram
                                        </span>
                                        <span style="color: #831843 !important;" class="text-xs font-black">{{ $channelStats['instagram_share'] }}%</span>
                                    </div>
                                    <strong style="color: #0f172a !important;" class="text-lg font-black mt-1.5 block">
                                        {{ $channelStats['instagram_messages'] }} <span style="color: #64748b;" class="text-xs font-semibold">mensagens</span>
                                    </strong>
                                </div>

                                <!-- Card TikTok -->
                                <div style="background-color: #f8fafc; border: 1px solid #e2e8f0;" class="p-3.5 rounded-2xl">
                                    <div class="flex items-center justify-between">
                                        <span style="color: #0f172a !important;" class="text-xs font-black flex items-center gap-1.5">
                                            <i class="fab fa-tiktok text-gray-900 text-sm"></i> TikTok
                                        </span>
                                        <span style="color: #0f172a !important;" class="text-xs font-black">{{ $channelStats['tiktok_share'] }}%</span>
                                    </div>
                                    <strong style="color: #0f172a !important;" class="text-lg font-black mt-1.5 block">
                                        {{ $channelStats['tiktok_messages'] }} <span style="color: #64748b;" class="text-xs font-semibold">mensagens</span>
                                    </strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Status do Processamento das Sacolinhas -->
                    <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="p-5 rounded-3xl shadow-sm flex flex-col justify-between">
                        <div>
                            <h3 style="color: #0f172a !important;" class="text-sm font-black flex items-center gap-2">
                                <i class="fas fa-tasks text-green-600"></i> Status das Sacolinhas da Live
                            </h3>
                            <p style="color: #64748b;" class="text-xs mt-0.5">Situação dos pedidos gerados nesta transmissão</p>

                            <div class="grid grid-cols-3 gap-2.5 mt-4">
                                <div style="background-color: #eef2ff; border: 1px solid #c7d2fe;" class="p-3 rounded-2xl text-center">
                                    <span style="color: #3730a3 !important; font-size: 10px; font-weight: 900; text-transform: uppercase;" class="block">Abertas</span>
                                    <strong style="color: #1e1b4b !important;" class="text-base font-black mt-0.5 block">
                                        {{ $statusCounts['aberta']->count ?? 0 }}
                                    </strong>
                                    <small style="color: #4338ca !important; font-weight: 800; font-size: 10px;">R$ {{ number_format($statusCounts['aberta']->total_val ?? 0, 2, ',', '.') }}</small>
                                </div>

                                <div style="background-color: #ecfdf5; border: 1px solid #a7f3d0;" class="p-3 rounded-2xl text-center">
                                    <span style="color: #065f46 !important; font-size: 10px; font-weight: 900; text-transform: uppercase;" class="block">Pagas / Fechadas</span>
                                    <strong style="color: #064e3b !important;" class="text-base font-black mt-0.5 block">
                                        {{ ($statusCounts['fechada']->count ?? 0) + ($statusCounts['paga']->count ?? 0) }}
                                    </strong>
                                    <small style="color: #047857 !important; font-weight: 800; font-size: 10px;">R$ {{ number_format(($statusCounts['fechada']->total_val ?? 0) + ($statusCounts['paga']->total_val ?? 0), 2, ',', '.') }}</small>
                                </div>

                                <div style="background-color: #f1f5f9; border: 1px solid #cbd5e1;" class="p-3 rounded-2xl text-center">
                                    <span style="color: #334155 !important; font-size: 10px; font-weight: 900; text-transform: uppercase;" class="block">Enviadas</span>
                                    <strong style="color: #0f172a !important;" class="text-base font-black mt-0.5 block">
                                        {{ $statusCounts['enviada']->count ?? 0 }}
                                    </strong>
                                    <small style="color: #475569 !important; font-weight: 800; font-size: 10px;">R$ {{ number_format($statusCounts['enviada']->total_val ?? 0, 2, ',', '.') }}</small>
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 pt-3 border-t border-gray-100 flex items-center justify-between text-xs" style="color: #64748b;">
                            <span>Taxa de conclusão da live:</span>
                            <strong style="color: #0f172a;">
                                @php
                                    $totGeral = $kpis['faturamento'] ?? 0;
                                    $totPago = (($statusCounts['fechada']->total_val ?? 0) + ($statusCounts['paga']->total_val ?? 0));
                                    $pctPago = $totGeral > 0 ? round(($totPago / $totGeral) * 100, 1) : 0;
                                @endphp
                                {{ $pctPago }}% faturado
                            </strong>
                        </div>
                    </div>
                </div>

                <!-- TOP COMPRADORAS & PEÇAS SACOLADAS -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <!-- Top Compradoras -->
                    <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="rounded-3xl shadow-sm overflow-hidden flex flex-col justify-between">
                        <div>
                            <div style="border-bottom: 1px solid #e2e8f0;" class="p-4 sm:p-5 flex items-center justify-between">
                                <div>
                                    <h3 style="color: #0f172a !important;" class="text-sm sm:text-base font-black flex items-center gap-2">
                                        <i class="fas fa-crown text-yellow-500"></i> Top Compradoras da Live
                                    </h3>
                                    <p style="color: #64748b;" class="text-xs mt-0.5">Ranking das clientes que mais investiram nesta live</p>
                                </div>
                                <span style="background-color: #ede9fe; color: #6d28d9; border: 1px solid #ddd6fe;" class="text-xs font-black px-2.5 py-1 rounded-xl">
                                    {{ $topBuyers->count() }} clientes
                                </span>
                            </div>

                            <div class="divide-y divide-gray-100 max-h-[460px] overflow-y-auto">
                                @forelse($topBuyers as $idx => $buyer)
                                    <div class="p-3.5 sm:p-4 hover:bg-gray-50 transition flex items-center justify-between gap-3">
                                        <div class="flex items-center gap-3 min-w-0">
                                            <div style="background-color: #f1f5f9; color: #334155;" class="w-7 h-7 rounded-xl flex items-center justify-center font-black text-xs shrink-0">
                                                {{ $idx + 1 }}º
                                            </div>
                                            <div class="min-w-0">
                                                <strong style="color: #0f172a !important;" class="text-xs sm:text-sm font-bold block truncate">
                                                    {{ $buyer->client_name ?: 'Cliente Avulsa' }}
                                                </strong>
                                                <div style="color: #64748b;" class="text-[11px] mt-0.5 flex items-center gap-2 truncate">
                                                    @if($buyer->instagram)
                                                        <span class="flex items-center gap-1"><i class="fab fa-instagram text-pink-600"></i> {{ $buyer->instagram }}</span>
                                                    @endif
                                                    @if($buyer->tiktok)
                                                        <span class="flex items-center gap-1"><i class="fab fa-tiktok text-gray-800"></i> {{ $buyer->tiktok }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>

                                        <div class="text-right shrink-0 flex items-center gap-3">
                                            <div>
                                                <strong style="color: #0f172a !important;" class="text-xs sm:text-sm font-black block">
                                                    R$ {{ number_format($buyer->total_spent, 2, ',', '.') }}
                                                </strong>
                                                <span style="color: #475569;" class="text-[11px] font-semibold">
                                                    {{ $buyer->total_items }} {{ $buyer->total_items == 1 ? 'peça' : 'peças' }}
                                                </span>
                                            </div>
                                            @if($buyer->clean_phone)
                                                <a href="https://wa.me/55{{ $buyer->clean_phone }}" target="_blank" style="background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;" class="w-8 h-8 rounded-xl flex items-center justify-center hover:bg-emerald-600 hover:text-white transition shadow-sm" title="Abrir WhatsApp">
                                                    <i class="fab fa-whatsapp text-sm"></i>
                                                </a>
                                            @endif
                                        </div>
                                    </div>
                                @empty
                                    <div class="py-12 text-center text-gray-400">
                                        <i class="fas fa-users-slash text-3xl mb-2 text-gray-300"></i>
                                        <p style="color: #64748b;" class="text-xs font-bold">Nenhuma compradora registrada nesta transmissão ainda.</p>
                                    </div>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    <!-- Peças Sacoladas na Live -->
                    <div style="background-color: #ffffff; border: 1px solid #e2e8f0;" class="rounded-3xl shadow-sm overflow-hidden flex flex-col justify-between">
                        <div>
                            <div style="border-bottom: 1px solid #e2e8f0;" class="p-4 sm:p-5 flex items-center justify-between">
                                <div>
                                    <h3 style="color: #0f172a !important;" class="text-sm sm:text-base font-black flex items-center gap-2">
                                        <i class="fas fa-tags text-indigo-500"></i> Peças Sacoladas na Live
                                    </h3>
                                    <p style="color: #64748b;" class="text-xs mt-0.5">Últimos itens bipados e adicionados às sacolinhas</p>
                                </div>
                                <span style="background-color: #d1fae5; color: #047857; border: 1px solid #a7f3d0;" class="text-xs font-black px-2.5 py-1 rounded-xl">
                                    {{ $baggedItems->count() }} itens
                                </span>
                            </div>

                            <div class="divide-y divide-gray-100 max-h-[460px] overflow-y-auto">
                                @forelse($baggedItems as $item)
                                    <div class="p-3.5 sm:p-4 hover:bg-gray-50 transition flex items-center justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2 flex-wrap">
                                                <span style="background-color: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe;" class="text-[11px] font-black font-mono px-2 py-0.5 rounded-lg">
                                                    #{{ $item->item_code }}
                                                </span>
                                                <strong style="color: #0f172a !important;" class="text-xs font-bold truncate">
                                                    {{ $item->item_name }}
                                                </strong>
                                            </div>
                                            <div style="color: #64748b;" class="text-[11px] mt-1 flex items-center gap-2 flex-wrap">
                                                @if($item->item_size)
                                                    <span style="background-color: #f1f5f9; color: #1e293b;" class="px-1.5 py-0.5 rounded font-bold text-[10px]">Tam: {{ $item->item_size }}</span>
                                                @endif
                                                @if($item->item_brand)
                                                    <span style="color: #475569;" class="font-semibold">{{ $item->item_brand }}</span>
                                                @endif
                                                <span class="text-gray-300">&bull;</span>
                                                <span style="color: #1e293b;" class="font-semibold">Cliente: <strong style="color: #0f172a;">{{ $item->buyer_name }}</strong></span>
                                            </div>
                                        </div>

                                        <div class="text-right shrink-0">
                                            <strong style="color: #0f172a !important;" class="text-xs sm:text-sm font-black block">
                                                R$ {{ number_format($item->sacolinha_price, 2, ',', '.') }}
                                            </strong>
                                            <span class="text-[10px] font-bold px-2 py-0.5 rounded-md inline-block mt-0.5 {{ $item->sacolinha_status === 'fechada' || $item->sacolinha_status === 'paga' ? 'bg-green-100 text-green-800' : 'bg-yellow-100 text-yellow-800' }}">
                                                {{ ucfirst($item->sacolinha_status) }}
                                            </span>
                                        </div>
                                    </div>
                                @empty
                                    <div class="py-12 text-center text-gray-400">
                                        <i class="fas fa-barcode text-3xl mb-2 text-gray-300"></i>
                                        <p style="color: #64748b;" class="text-xs font-bold">Nenhum item sacolado nesta live ainda.</p>
                                    </div>
                                @endforelse
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

    @endif

</div>

<!-- Script de Filtragem Rápida na Tabela de Lives do Mês -->
<script>
    function filterLiveTable(mode) {
        const rows = document.querySelectorAll('.live-row');
        const btnAll = document.getElementById('tab-filter-all');
        const btnBipadas = document.getElementById('tab-filter-bipadas');
        const btnSemBipagem = document.getElementById('tab-filter-sem-bipagem');

        // Resetar estilos dos botões
        if (btnAll) {
            btnAll.style.backgroundColor = '#ffffff';
            btnAll.style.color = '#0f172a';
            btnAll.style.borderColor = '#cbd5e1';
        }
        if (btnBipadas) {
            btnBipadas.style.backgroundColor = '#ffffff';
            btnBipadas.style.color = '#047857';
            btnBipadas.style.borderColor = '#a7f3d0';
        }
        if (btnSemBipagem) {
            btnSemBipagem.style.backgroundColor = '#ffffff';
            btnSemBipagem.style.color = '#475569';
            btnSemBipagem.style.borderColor = '#cbd5e1';
        }

        // Ativar botão selecionado
        if (mode === 'all') {
            if (btnAll) {
                btnAll.style.backgroundColor = '#0f172a';
                btnAll.style.color = '#ffffff';
                btnAll.style.borderColor = '#0f172a';
            }
        } else if (mode === 'bipadas') {
            if (btnBipadas) {
                btnBipadas.style.backgroundColor = '#047857';
                btnBipadas.style.color = '#ffffff';
                btnBipadas.style.borderColor = '#047857';
            }
        } else if (mode === 'sem_bipagem') {
            if (btnSemBipagem) {
                btnSemBipagem.style.backgroundColor = '#475569';
                btnSemBipagem.style.color = '#ffffff';
                btnSemBipagem.style.borderColor = '#475569';
            }
        }

        // Filtrar as linhas
        rows.forEach(row => {
            const hasBipagem = row.getAttribute('data-has-bipagem') === '1';
            if (mode === 'all') {
                row.style.display = '';
            } else if (mode === 'bipadas') {
                row.style.display = hasBipagem ? '' : 'none';
            } else if (mode === 'sem_bipagem') {
                row.style.display = !hasBipagem ? '' : 'none';
            }
        });
    }
</script>

@if($selectedLive && ($recurrenceStats['total_items'] ?? 0) > 0)
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
    (function () {
        const RECURRENCE_DATA = @json($recurrenceStats);
        const DASHBOARD_BASE_URL = @json(route('admin.lives.dashboard'));
        let recurrenceChart = null;
        let currentChartMode = 'total';
        let currentBucketFilter = 'all';

        function escapeHtml(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function formatBRL(val) {
            return Number(val || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        }

        // Plugin nativo do Chart.js para desenhar o total no centro do gráfico de rosca e % nas fatias >= 5%
        const recurrenceLabelsPlugin = {
            id: 'recurrenceLabelsPlugin',
            afterDatasetsDraw(chart) {
                const { ctx } = chart;
                const type = chart.config.type;

                if (type === 'doughnut') {
                    const meta = chart.getDatasetMeta(0);
                    if (!meta || !meta.data || !meta.data.length) return;

                    const dataArr = chart.data.datasets[0].data || [];
                    const sum = dataArr.reduce((a, b) => a + Number(b || 0), 0);

                    // Texto central dentro da rosca
                    const firstArc = meta.data[0];
                    const cx = firstArc.x;
                    const cy = firstArc.y;

                    ctx.save();
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';

                    ctx.fillStyle = '#0f172a';
                    ctx.font = '900 28px system-ui, -apple-system, sans-serif';
                    ctx.fillText(String(sum), cx, cy - 8);

                    ctx.fillStyle = '#64748b';
                    ctx.font = '800 10px system-ui, -apple-system, sans-serif';
                    ctx.fillText(currentChartMode === 'sold' ? 'PEÇAS VENDIDAS' : 'PEÇAS NA LIVE', cx, cy + 16);

                    // Rótulos de % sobre fatias >= 5%
                    if (sum > 0) {
                        meta.data.forEach((arc, i) => {
                            const val = Number(dataArr[i] || 0);
                            const pct = (val / sum) * 100;
                            if (pct < 5) return;

                            const angle = (arc.startAngle + arc.endAngle) / 2;
                            const r = (arc.innerRadius + arc.outerRadius) / 2;
                            const x = cx + Math.cos(angle) * r;
                            const y = cy + Math.sin(angle) * r;

                            ctx.fillStyle = '#ffffff';
                            ctx.font = '900 12px system-ui, -apple-system, sans-serif';
                            ctx.shadowColor = 'rgba(15, 23, 42, 0.45)';
                            ctx.shadowBlur = 4;
                            ctx.fillText(Math.round(pct) + '%', x, y);
                            ctx.shadowBlur = 0;
                        });
                    }
                    ctx.restore();
                } else if (type === 'bar') {
                    const meta = chart.getDatasetMeta(0);
                    if (!meta || !meta.data) return;
                    const dataArr = chart.data.datasets[0].data || [];

                    ctx.save();
                    ctx.font = '800 11px system-ui, -apple-system, sans-serif';
                    ctx.fillStyle = '#0f172a';
                    ctx.textBaseline = 'middle';
                    ctx.textAlign = 'left';

                    meta.data.forEach((bar, i) => {
                        const val = Number(dataArr[i] || 0);
                        ctx.fillText(val.toFixed(1).replace('.', ',') + '%', bar.x + 6, bar.y);
                    });
                    ctx.restore();
                }
            }
        };

        function updateModeButtons(mode) {
            const modes = ['total', 'sold', 'conversion'];
            modes.forEach(m => {
                const btn = document.getElementById('rec-mode-' + m);
                if (!btn) return;
                if (m === mode) {
                    btn.style.backgroundColor = '#0f172a';
                    btn.style.color = '#ffffff';
                    btn.style.borderColor = '#0f172a';
                } else {
                    btn.style.backgroundColor = '#ffffff';
                    btn.style.color = '#334155';
                    btn.style.borderColor = '#cbd5e1';
                }
            });
        }

        function renderRecurrenceChart(mode) {
            currentChartMode = mode || 'total';
            updateModeButtons(currentChartMode);

            const canvas = document.getElementById('liveRecurrenceChart');
            if (!canvas || typeof window.Chart === 'undefined') return;

            if (recurrenceChart) {
                recurrenceChart.destroy();
                recurrenceChart = null;
            }

            const buckets = RECURRENCE_DATA.buckets || [];
            const labels = buckets.map(b => b.label);
            const colors = buckets.map(b => b.color);

            if (currentChartMode === 'conversion') {
                const values = buckets.map(b => Number(b.conversion_pct || 0));
                const maxVal = Math.max(50, Math.ceil((Math.max(...values, 10) + 12) / 10) * 10);

                recurrenceChart = new window.Chart(canvas.getContext('2d'), {
                    type: 'bar',
                    data: {
                        labels: buckets.map(b => b.short_label),
                        datasets: [{
                            label: 'Taxa de Conversão (%)',
                            data: values,
                            backgroundColor: colors,
                            borderRadius: 8,
                            barThickness: 26,
                        }]
                    },
                    options: {
                        indexAxis: 'y',
                        responsive: true,
                        maintainAspectRatio: false,
                        layout: {
                            padding: { right: 46 }
                        },
                        onClick: function (evt, elements) {
                            if (elements && elements.length > 0) {
                                const b = buckets[elements[0].index];
                                if (b) window.openRecurrenceBucket(b.key);
                            }
                        },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function (ctx) {
                                        const b = buckets[ctx.dataIndex];
                                        return ` Conversão: ${Number(b.conversion_pct).toFixed(1).replace('.', ',')}% (${b.sold} de ${b.total} peças)`;
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                beginAtZero: true,
                                max: Math.min(100, maxVal),
                                grid: { color: '#f1f5f9' },
                                ticks: {
                                    color: '#475569',
                                    font: { size: 11, weight: 'bold' },
                                    callback: v => v + '%'
                                }
                            },
                            y: {
                                grid: { display: false },
                                ticks: {
                                    color: '#0f172a',
                                    font: { size: 11, weight: 'bold' }
                                }
                            }
                        }
                    },
                    plugins: [recurrenceLabelsPlugin]
                });
                return;
            }

            const isSoldMode = currentChartMode === 'sold';
            const values = buckets.map(b => isSoldMode ? Number(b.sold || 0) : Number(b.total || 0));

            recurrenceChart = new window.Chart(canvas.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: values,
                        backgroundColor: colors,
                        borderColor: '#ffffff',
                        borderWidth: 3,
                        hoverOffset: 8,
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '56%',
                    onClick: function (evt, elements) {
                        if (elements && elements.length > 0) {
                            const b = buckets[elements[0].index];
                            if (b) window.openRecurrenceBucket(b.key);
                        }
                    },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function (ctx) {
                                    const b = buckets[ctx.dataIndex];
                                    if (!b) return '';
                                    if (isSoldMode) {
                                        return ` ${b.sold} vendidas (${Number(b.sold_share_pct).toFixed(1).replace('.', ',')}% das vendas) • Conv: ${Number(b.conversion_pct).toFixed(1).replace('.', ',')}%`;
                                    }
                                    return ` ${b.total} peças (${Number(b.pct).toFixed(1).replace('.', ',')}%) • ${b.sold} vendidas (${Number(b.conversion_pct).toFixed(1).replace('.', ',')}% conv.)`;
                                }
                            }
                        }
                    }
                },
                plugins: [recurrenceLabelsPlugin]
            });
        }

        function updateBucketFilterButtons() {
            const buttons = document.querySelectorAll('.rec-bucket-btn');
            buttons.forEach(btn => {
                const key = btn.getAttribute('data-bucket');
                const isActive = String(currentBucketFilter) === String(key);

                if (key === 'all') {
                    btn.style.backgroundColor = isActive ? '#0f172a' : '#ffffff';
                    btn.style.color = isActive ? '#ffffff' : '#334155';
                    btn.style.borderColor = isActive ? '#0f172a' : '#cbd5e1';
                } else {
                    const bg = btn.getAttribute('data-bg');
                    const text = btn.getAttribute('data-text');
                    const border = btn.getAttribute('data-border');
                    const color = btn.getAttribute('data-color');

                    btn.style.backgroundColor = isActive ? color : bg;
                    btn.style.color = isActive ? '#ffffff' : text;
                    btn.style.borderColor = isActive ? color : border;
                }
            });

            const badge = document.getElementById('rec-active-filter-badge');
            if (badge) {
                if (currentBucketFilter === 'all') {
                    badge.style.display = 'none';
                } else {
                    const b = (RECURRENCE_DATA.buckets || []).find(x => String(x.key) === String(currentBucketFilter));
                    badge.textContent = b ? ('Filtro: ' + b.short_label) : '';
                    badge.style.display = b ? 'inline-block' : 'none';
                }
            }
        }

        window.renderRecurrenceItemsTable = function () {
            const tbody = document.getElementById('rec-items-tbody');
            const counter = document.getElementById('rec-items-counter');
            if (!tbody) return;

            const statusFilter = (document.getElementById('rec-status-filter')?.value) || 'all';
            const search = ((document.getElementById('rec-search-input')?.value) || '').trim().toLowerCase();

            const filtered = (RECURRENCE_DATA.items || []).filter(item => {
                if (currentBucketFilter !== 'all' && String(item.bucket) !== String(currentBucketFilter)) {
                    return false;
                }
                if (statusFilter === 'sold' && !item.is_sold) return false;
                if (statusFilter === 'unsold' && item.is_sold) return false;
                if (search) {
                    const hay = (
                        '#' + item.codigo_live + ' ' +
                        item.item_code + ' ' +
                        item.name + ' ' +
                        item.brand + ' ' +
                        item.size
                    ).toLowerCase();
                    if (!hay.includes(search)) return false;
                }
                return true;
            });

            if (counter) {
                counter.textContent = `Exibindo ${filtered.length} de ${RECURRENCE_DATA.total_items} peças`;
            }

            if (filtered.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="p-6 text-center" style="color: #64748b; font-weight: 700;">Nenhuma peça encontrada com os filtros atuais.</td></tr>';
                return;
            }

            tbody.innerHTML = filtered.map(item => {
                const prevLivesHtml = (item.previous_lives && item.previous_lives.length > 0)
                    ? item.previous_lives.map(lid =>
                        `<a href="${DASHBOARD_BASE_URL}?live_id=${lid}#recorrencia-live" style="background-color: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; font-size: 10px; font-weight: 800; text-decoration: none;" class="px-1.5 py-0.5 rounded inline-block mr-1 mb-0.5 hover:bg-indigo-50">#${lid}</a>`
                    ).join('')
                    : '<span style="color: #059669; font-size: 11px; font-weight: 700;">Estreia nesta live</span>';

                const metaParts = [];
                if (item.brand) metaParts.push(escapeHtml(item.brand));
                if (item.size) metaParts.push('Tam: ' + escapeHtml(item.size));
                if (item.item_code) metaParts.push('SKU: ' + escapeHtml(item.item_code));

                const statusBadge = item.is_sold
                    ? '<span style="background-color: #d1fae5; color: #065f46; border: 1px solid #6ee7b7; font-size: 10px; font-weight: 900;" class="px-2 py-0.5 rounded-md inline-block">Vendida</span>'
                    : '<span style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; font-size: 10px; font-weight: 800;" class="px-2 py-0.5 rounded-md inline-block">Sobrou</span>';

                return `
                    <tr style="border-bottom: 1px solid #f1f5f9;" class="hover:bg-gray-50">
                        <td class="p-2.5 pl-3 whitespace-nowrap">
                            <span style="background-color: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; font-size: 11px; font-weight: 900;" class="font-mono px-2 py-0.5 rounded-lg inline-block">
                                #${escapeHtml(item.codigo_live || '-')}
                            </span>
                        </td>
                        <td class="p-2.5">
                            <div style="color: #0f172a; font-weight: 800;">${escapeHtml(item.name)}</div>
                            ${metaParts.length ? `<div style="color: #64748b; font-size: 10px; font-weight: 600;">${metaParts.join(' &bull; ')}</div>` : ''}
                        </td>
                        <td class="p-2.5 text-center whitespace-nowrap">
                            <span style="background-color: ${item.bucket_bg}; color: ${item.bucket_text}; border: 1px solid ${item.bucket_border}; font-size: 10px; font-weight: 900;" class="px-2 py-0.5 rounded-full inline-block">
                                ${escapeHtml(item.bucket_label)}
                            </span>
                        </td>
                        <td class="p-2.5">${prevLivesHtml}</td>
                        <td class="p-2.5 text-right whitespace-nowrap" style="color: #0f172a; font-weight: 800;">
                            ${formatBRL(item.price)}
                        </td>
                        <td class="p-2.5 pr-3 text-center whitespace-nowrap">${statusBadge}</td>
                    </tr>
                `;
            }).join('');
        };

        window.setRecurrenceChartMode = function (mode) {
            renderRecurrenceChart(mode);
        };

        window.filterRecurrenceItems = function (bucketKey) {
            currentBucketFilter = bucketKey;
            updateBucketFilterButtons();
            window.renderRecurrenceItemsTable();
        };

        window.toggleRecurrenceItemsPanel = function (forceOpen) {
            const panel = document.getElementById('recurrence-items-panel');
            const chevron = document.getElementById('rec-panel-chevron');
            if (!panel) return;

            const shouldOpen = typeof forceOpen === 'boolean' ? forceOpen : (panel.style.display === 'none');
            panel.style.display = shouldOpen ? 'block' : 'none';
            if (chevron) {
                chevron.className = shouldOpen ? 'fas fa-chevron-up text-xs' : 'fas fa-chevron-down text-xs';
            }
            if (shouldOpen) {
                updateBucketFilterButtons();
                window.renderRecurrenceItemsTable();
            }
        };

        window.openRecurrenceBucket = function (bucketKey) {
            currentBucketFilter = bucketKey;
            window.toggleRecurrenceItemsPanel(true);
            const panel = document.getElementById('recurrence-items-panel');
            if (panel) {
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => renderRecurrenceChart('total'));
        } else {
            renderRecurrenceChart('total');
        }
    })();
</script>
@endif
@endsection
