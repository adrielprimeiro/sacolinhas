@extends('layouts.app')

@section('title', 'Painel Operacional — Site & Envios')

@section('content')
<div class="max-w-7xl mx-auto px-4 py-6 space-y-6">
    {{-- Cabeçalho --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-extrabold text-gray-900 flex items-center gap-2">
                <i class="fas fa-dolly text-indigo-600"></i>
                Painel Operacional — Site &amp; Envios
            </h1>
            <p class="text-sm text-gray-600 mt-0.5">
                Controle rápido de peças escolhidas no site para separar nas sacolinhas e pedidos finalizados prontos para envio.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('admin.operacional.index', ['tab' => $tab, 'status_sep' => $statusSep, 'status_env' => $statusEnv, 'q' => $q]) }}"
               style="background-color:#f3f4f6; color:#111827; border:1px solid #d1d5db;"
               class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90">
                <i class="fas fa-sync-alt"></i> Atualizar
            </a>
            <a href="{{ route('admin.sacolinha.gestao') }}"
               style="background-color:#4f46e5; color:#ffffff;"
               class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90">
                <i class="fas fa-shopping-bag"></i> Sacolas por Cliente
            </a>
        </div>
    </div>

    {{-- KPIs --}}
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <a href="{{ route('admin.operacional.index', ['tab' => 'separar', 'status_sep' => 'pendentes']) }}"
           class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm hover:border-pink-400 transition block">
            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Peças do Site a Separar</p>
            <p class="text-3xl font-extrabold mt-1" style="color: {{ $kpiSitePendentes > 0 ? '#be185d' : '#059669' }};">
                {{ $kpiSitePendentes }}
            </p>
            <p class="text-xs text-gray-600 mt-0.5">{{ $kpiSiteClientes }} cliente(s) aguardando</p>
        </a>

        <a href="{{ route('admin.operacional.index', ['tab' => 'separar', 'status_sep' => 'separados']) }}"
           class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm hover:border-emerald-400 transition block">
            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Clientes c/ Itens do Site</p>
            <p class="text-3xl font-extrabold text-gray-900 mt-1">{{ $kpiSiteClientes }}</p>
            <p class="text-xs text-gray-600 mt-0.5">Com peças pendentes de separação</p>
        </a>

        <a href="{{ route('admin.operacional.index', ['tab' => 'enviar', 'status_env' => 'pendentes']) }}"
           class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm hover:border-blue-400 transition block">
            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Pedidos para Enviar</p>
            <p class="text-3xl font-extrabold mt-1" style="color: {{ $kpiPedidosEnviar > 0 ? '#1d4ed8' : '#059669' }};">
                {{ $kpiPedidosEnviar }}
            </p>
            <p class="text-xs text-gray-600 mt-0.5">Finalizados ainda não postados</p>
        </a>

        <a href="{{ route('admin.operacional.index', ['tab' => 'enviar', 'status_env' => 'todos']) }}"
           class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm hover:border-amber-400 transition block">
            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Aguardando Etiqueta</p>
            <p class="text-3xl font-extrabold mt-1" style="color: {{ $kpiSemEtiqueta > 0 ? '#b45309' : '#059669' }};">
                {{ $kpiSemEtiqueta }}
            </p>
            <p class="text-xs text-gray-600 mt-0.5">Pedidos sem código de rastreio</p>
        </a>
    </div>

    {{-- Abas principais + Busca --}}
    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="p-4 border-b border-gray-200 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 bg-gray-50">
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.operacional.index', ['tab' => 'separar', 'status_sep' => $statusSep]) }}"
                   style="{{ $tab === 'separar' ? 'background-color:#db2777; color:#ffffff;' : 'background-color:#ffffff; color:#1f2937; border:1px solid #d1d5db;' }}"
                   class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-bold transition">
                    <i class="fas fa-shopping-bag"></i>
                    Separar p/ Sacolinha (Site)
                    <span class="px-2 py-0.5 rounded-full text-xs font-extrabold"
                          style="{{ $tab === 'separar' ? 'background-color:#9d174d; color:#ffffff;' : 'background-color:#fce7f3; color:#9d174d;' }}">
                        {{ $kpiSitePendentes }}
                    </span>
                </a>

                <a href="{{ route('admin.operacional.index', ['tab' => 'enviar', 'status_env' => $statusEnv]) }}"
                   style="{{ $tab === 'enviar' ? 'background-color:#1d4ed8; color:#ffffff;' : 'background-color:#ffffff; color:#1f2937; border:1px solid #d1d5db;' }}"
                   class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-bold transition">
                    <i class="fas fa-truck"></i>
                    Enviar (Pedidos Finalizados)
                    <span class="px-2 py-0.5 rounded-full text-xs font-extrabold"
                          style="{{ $tab === 'enviar' ? 'background-color:#1e3a8a; color:#ffffff;' : 'background-color:#dbeafe; color:#1e40af;' }}">
                        {{ $kpiPedidosEnviar }}
                    </span>
                </a>
            </div>

            <form method="GET" action="{{ route('admin.operacional.index') }}" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="tab" value="{{ $tab }}">
                @if($tab === 'separar')
                    <select name="status_sep" onchange="this.form.submit()"
                            class="text-xs font-semibold text-gray-800 bg-white border border-gray-300 rounded-lg px-2.5 py-2">
                        <option value="pendentes" {{ $statusSep === 'pendentes' ? 'selected' : '' }}>Somente A Separar</option>
                        <option value="separados" {{ $statusSep === 'separados' ? 'selected' : '' }}>Já Separados</option>
                        <option value="todos" {{ $statusSep === 'todos' ? 'selected' : '' }}>Todos</option>
                    </select>
                @else
                    <select name="status_env" onchange="this.form.submit()"
                            class="text-xs font-semibold text-gray-800 bg-white border border-gray-300 rounded-lg px-2.5 py-2">
                        <option value="pendentes" {{ $statusEnv === 'pendentes' ? 'selected' : '' }}>A Embalar</option>
                        <option value="embalados" {{ $statusEnv === 'embalados' ? 'selected' : '' }}>Embalados (Prontos)</option>
                        <option value="todos" {{ $statusEnv === 'todos' ? 'selected' : '' }}>Todos Não Postados</option>
                    </select>
                @endif

                <input type="text" name="q" value="{{ $q }}"
                       placeholder="{{ $tab === 'separar' ? 'Buscar cliente, código, local...' : 'Buscar pedido, cliente, rastreio...' }}"
                       class="text-xs text-gray-900 bg-white border border-gray-300 rounded-lg px-3 py-2 w-56">
                <button type="submit"
                        style="background-color:#1f2937; color:#ffffff;"
                        class="px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90">
                    <i class="fas fa-search"></i>
                </button>
            </form>
        </div>

        {{-- CONTEÚDO ABA 1: SEPARAR PARA SACOLINHA (SITE) --}}
        @if($tab === 'separar')
            @if($siteItens->isEmpty())
                <div class="p-10 text-center text-gray-600">
                    <i class="fas fa-check-circle text-4xl mb-2" style="color:#059669;"></i>
                    <p class="font-bold text-gray-800">Nenhuma peça do site encontrada neste filtro!</p>
                    <p class="text-xs text-gray-500 mt-1">Tudo separado e em dia por aqui.</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 bg-gray-50 text-[11px] uppercase text-gray-600">
                                <th class="py-3 px-4 font-bold">Peça / Código</th>
                                <th class="py-3 px-3 font-bold">Localização</th>
                                <th class="py-3 px-3 font-bold">Cliente / Sacolinha</th>
                                <th class="py-3 px-3 font-bold">Situação Pagamento</th>
                                <th class="py-3 px-3 font-bold">Adicionado</th>
                                <th class="py-3 px-4 font-bold text-right">Separação</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($siteItens as $it)
                                @php
                                    $fin = $financeMap[$it->user_id] ?? null;
                                    $isSep = !empty($it->separado_em);
                                    $imgUrl = $it->image ? asset('storage/' . ltrim($it->image, '/')) : null;
                                @endphp
                                <tr id="row-sac-{{ $it->sacolinha_id }}" class="{{ $isSep ? 'bg-emerald-50/40' : 'hover:bg-gray-50' }}">
                                    <td class="py-3 px-4">
                                        <div class="flex items-center gap-3">
                                            @if($imgUrl)
                                                <button type="button"
                                                        onclick="openImageLightbox({{ \Illuminate\Support\Js::from($imgUrl) }}, {{ \Illuminate\Support\Js::from(($it->codigo ?: '#' . $it->item_id) . ' — ' . $it->nome_do_produto) }}, {{ \Illuminate\Support\Js::from(trim(($it->tamanho ? 'Tam ' . $it->tamanho : '') . ($it->marca ? ' • ' . $it->marca : '') . ($it->localizacao ? ' • Local: ' . $it->localizacao : '') . ' • ' . $it->cliente_nome, ' •')) }})"
                                                        class="relative group flex-shrink-0 rounded-lg overflow-hidden border border-gray-200 focus:outline-none cursor-zoom-in"
                                                        title="Clique para ampliar e conferir">
                                                    <img src="{{ $imgUrl }}" alt="{{ $it->nome_do_produto }}" class="w-12 h-12 object-cover group-hover:scale-105 transition">
                                                    <span class="absolute bottom-0 right-0 px-1 text-[9px] rounded-tl" style="background-color:rgba(17,24,39,0.75); color:#ffffff;">
                                                        <i class="fas fa-search-plus"></i>
                                                    </span>
                                                </button>
                                            @else
                                                <div class="w-12 h-12 rounded-lg bg-gray-100 border border-gray-200 flex items-center justify-center text-gray-400 flex-shrink-0">
                                                    <i class="fas fa-tshirt"></i>
                                                </div>
                                            @endif
                                            <div>
                                                <div class="flex items-center gap-1.5 flex-wrap">
                                                    <span class="px-2 py-0.5 rounded bg-gray-100 border border-gray-300 text-gray-900 font-mono text-[11px] font-extrabold">
                                                        {{ $it->codigo ?: ('#' . $it->item_id) }}
                                                    </span>
                                                    @if(!empty($it->tamanho))
                                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold" style="background-color:#ede9fe; color:#5b21b6;">
                                                            Tam {{ $it->tamanho }}
                                                        </span>
                                                    @endif
                                                </div>
                                                <p class="font-bold text-gray-900 mt-0.5">{{ $it->nome_do_produto }}</p>
                                                <p class="text-[11px] text-gray-500">
                                                    {{ $it->marca ? $it->marca . ' • ' : '' }}R$ {{ number_format((float) $it->price, 2, ',', '.') }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="py-3 px-3 whitespace-nowrap">
                                        @if(!empty($it->localizacao))
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-extrabold"
                                                  style="background-color:#fef3c7; color:#92400e; border:1px solid #fcd34d;">
                                                <i class="fas fa-map-marker-alt"></i> {{ $it->localizacao }}
                                            </span>
                                        @else
                                            <span class="text-xs text-gray-400">Sem local</span>
                                        @endif
                                    </td>

                                    <td class="py-3 px-3">
                                        <a href="{{ route('admin.sacolinha.show', $it->user_id) }}" target="_blank"
                                           class="font-bold text-indigo-700 hover:underline block">
                                            {{ $it->cliente_nome }}
                                        </a>
                                        @if($fin)
                                            <span class="text-[11px] text-gray-600">
                                                {{ $fin['qtd_sacola'] }} peça(s) na sacola • Total R$ {{ number_format($fin['total'], 2, ',', '.') }}
                                            </span>
                                        @endif
                                    </td>

                                    <td class="py-3 px-3 whitespace-nowrap">
                                        @if($fin && $fin['quitada'])
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold"
                                                  style="background-color:#d1fae5; color:#065f46;">
                                                <i class="fas fa-check-circle"></i> Quitada
                                            </span>
                                        @elseif($fin && $fin['clube'])
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold"
                                                  style="background-color:#fef3c7; color:#92400e;">
                                                <i class="fas fa-crown"></i> Clube Mania
                                            </span>
                                        @elseif($fin)
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-bold"
                                                  style="background-color:#fee2e2; color:#991b1b;">
                                                <i class="fas fa-clock"></i> Falta R$ {{ number_format($fin['falta'], 2, ',', '.') }}
                                            </span>
                                        @endif
                                    </td>

                                    <td class="py-3 px-3 text-gray-600 whitespace-nowrap text-xs">
                                        {{ $it->add_at ? \Carbon\Carbon::parse($it->add_at)->tz('America/Sao_Paulo')->format('d/m H:i') : '—' }}
                                    </td>

                                    <td class="py-3 px-4 text-right whitespace-nowrap">
                                        <button type="button"
                                                onclick="toggleSeparado({{ (int) $it->sacolinha_id }}, this)"
                                                style="{{ $isSep ? 'background-color:#059669; color:#ffffff;' : 'background-color:#1f2937; color:#ffffff;' }}"
                                                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold hover:opacity-90 transition shadow-sm">
                                            <i class="fas {{ $isSep ? 'fa-check-double' : 'fa-box-open' }}"></i>
                                            <span>{{ $isSep ? 'Separado' : 'Marcar Separado' }}</span>
                                        </button>
                                        <div id="sep-meta-{{ $it->sacolinha_id }}" class="text-[10px] text-gray-600 mt-1">
                                            @if($isSep)
                                                {{ \Carbon\Carbon::parse($it->separado_em)->tz('America/Sao_Paulo')->format('d/m H:i') }}
                                                @if($it->separado_por_nome) • {{ explode(' ', $it->separado_por_nome)[0] }} @endif
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @else
            {{-- CONTEÚDO ABA 2: PEDIDOS FINALIZADOS PARA ENVIAR --}}
            @if($pedidos->isEmpty())
                <div class="p-10 text-center text-gray-600">
                    <i class="fas fa-truck text-4xl mb-2" style="color:#059669;"></i>
                    <p class="font-bold text-gray-800">Nenhum pedido pendente de envio neste filtro!</p>
                </div>
            @else
                <div class="divide-y divide-gray-200">
                    @foreach($pedidos as $ped)
                        @php
                            $itensPed = $itensPorPedido[$ped->id] ?? [];
                            $isEmb = !empty($ped->embalado_em);
                            $pago = in_array(strtolower((string) $ped->status_pagamento), ['pago', 'aprovado'], true);
                            $cidade = $ped->cidade_entrega ?: $ped->user_cidade;
                            $uf = $ped->estado_entrega ?: $ped->user_estado;
                            $cep = $ped->cep_entrega ?: $ped->user_cep;
                        @endphp
                        <div id="card-ped-{{ $ped->id }}" class="p-4 sm:p-5 {{ $isEmb ? 'bg-emerald-50/40' : 'bg-white' }}">
                            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                                <div class="space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <a href="{{ route('admin.pedido.show', $ped->id) }}" target="_blank"
                                           class="text-base font-extrabold text-indigo-700 hover:underline">
                                            {{ $ped->numero_pedido ?: ('PED-' . $ped->id) }}
                                        </a>
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold"
                                              style="{{ $pago ? 'background-color:#d1fae5; color:#065f46;' : 'background-color:#fee2e2; color:#991b1b;' }}">
                                            {{ $pago ? 'Pago' : ucfirst($ped->status_pagamento ?: 'Pendente') }}
                                        </span>
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold"
                                              style="background-color:#e0e7ff; color:#3730a3;">
                                            {{ ucfirst($ped->status_pedido ?: 'Em andamento') }}
                                        </span>
                                        @if(!empty($ped->codigo_rastreamento))
                                            <a href="https://melhorrastreio.com.br/app/{{ urlencode($ped->codigo_rastreamento) }}" target="_blank"
                                               class="px-2 py-0.5 rounded-full text-[11px] font-bold font-mono hover:underline"
                                               style="background-color:#dbeafe; color:#1e40af;">
                                                <i class="fas fa-barcode"></i> {{ $ped->codigo_rastreamento }}
                                            </a>
                                        @else
                                            <span class="px-2 py-0.5 rounded-full text-[11px] font-bold"
                                                  style="background-color:#fef3c7; color:#92400e;">
                                                <i class="fas fa-tag"></i> Sem etiqueta
                                            </span>
                                        @endif
                                    </div>

                                    <p class="text-sm font-bold text-gray-900">
                                        {{ $ped->cliente_nome }}
                                        <span class="font-normal text-gray-600 text-xs">
                                            • {{ count($itensPed) }} peça(s) • Total R$ {{ number_format((float) $ped->valor_total, 2, ',', '.') }}
                                            @if($cidade || $uf) • {{ $cidade }}{{ $uf ? '/' . $uf : '' }} @endif
                                            @if($cep) ({{ $cep }}) @endif
                                        </span>
                                    </p>
                                    <p class="text-[11px] text-gray-500">
                                        Criado em {{ \Carbon\Carbon::parse($ped->data_pedido ?: $ped->created_at)->tz('America/Sao_Paulo')->format('d/m/Y H:i') }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="button"
                                            onclick="toggleEmbalado({{ (int) $ped->id }}, this)"
                                            style="{{ $isEmb ? 'background-color:#059669; color:#ffffff;' : 'background-color:#1f2937; color:#ffffff;' }}"
                                            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90 transition shadow-sm">
                                        <i class="fas {{ $isEmb ? 'fa-check-double' : 'fa-box' }}"></i>
                                        <span>{{ $isEmb ? 'Embalado' : 'Marcar Embalado' }}</span>
                                    </button>

                                    <a href="{{ route('admin.pedido.show', $ped->id) }}" target="_blank"
                                       style="background-color:#2563eb; color:#ffffff;"
                                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90 shadow-sm">
                                        <i class="fas fa-tag"></i> Abrir / Etiqueta
                                    </a>

                                    <a href="{{ route('admin.pedido.pdf', $ped->id) }}" target="_blank"
                                       style="background-color:#7c3aed; color:#ffffff;"
                                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold hover:opacity-90 shadow-sm">
                                        <i class="fas fa-file-pdf"></i> PDF
                                    </a>
                                </div>
                            </div>

                            <div id="emb-meta-{{ $ped->id }}" class="text-[11px] text-emerald-800 font-semibold mt-1">
                                @if($isEmb)
                                    ✓ Embalado em {{ \Carbon\Carbon::parse($ped->embalado_em)->tz('America/Sao_Paulo')->format('d/m H:i') }}
                                    @if($ped->embalado_por_nome) por {{ explode(' ', $ped->embalado_por_nome)[0] }} @endif
                                @endif
                            </div>

                            {{-- Lista de itens do pedido para conferência física --}}
                            @if(!empty($itensPed))
                                <div class="mt-3 bg-gray-50 border border-gray-200 rounded-xl p-3">
                                    <p class="text-[10px] font-extrabold uppercase tracking-wider text-gray-500 mb-2">
                                        Itens para conferir e colocar na caixa ({{ count($itensPed) }})
                                    </p>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        @foreach($itensPed as $ip)
                                            @php
                                                $ipImg = !empty($ip->image) ? asset('storage/' . ltrim($ip->image, '/')) : null;
                                            @endphp
                                            <div class="bg-white border border-gray-200 rounded-lg px-2.5 py-2 flex items-center justify-between gap-2 text-xs">
                                                <div class="flex items-center gap-2 min-w-0">
                                                    @if($ipImg)
                                                        <button type="button"
                                                                onclick="openImageLightbox({{ \Illuminate\Support\Js::from($ipImg) }}, {{ \Illuminate\Support\Js::from(($ip->codigo ?: 'Peça') . ' — ' . $ip->nome_do_produto) }}, {{ \Illuminate\Support\Js::from(trim(($ip->tamanho ? 'Tam ' . $ip->tamanho : '') . ($ip->localizacao ? ' • Local: ' . $ip->localizacao : '') . ' • ' . ($ped->numero_pedido ?: 'PED-' . $ped->id) . ' (' . $ped->cliente_nome . ')', ' •')) }})"
                                                                class="flex-shrink-0 rounded overflow-hidden border border-gray-200 cursor-zoom-in"
                                                                title="Clique para ampliar e conferir">
                                                            <img src="{{ $ipImg }}" alt="" class="w-9 h-9 object-cover hover:scale-105 transition">
                                                        </button>
                                                    @endif
                                                    <div class="min-w-0">
                                                        <span class="font-mono font-extrabold text-gray-900">{{ $ip->codigo ?: '—' }}</span>
                                                        @if(!empty($ip->tamanho))
                                                            <span class="ml-1 px-1 py-0.5 rounded text-[10px] font-bold" style="background-color:#ede9fe; color:#5b21b6;">{{ $ip->tamanho }}</span>
                                                        @endif
                                                        <p class="text-gray-700 truncate">{{ $ip->nome_do_produto }}</p>
                                                    </div>
                                                </div>
                                                @if(!empty($ip->localizacao))
                                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-bold whitespace-nowrap"
                                                          style="background-color:#fef3c7; color:#92400e;">
                                                        {{ $ip->localizacao }}
                                                    </span>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @endif
    </div>
</div>

{{-- Modal Lightbox para conferência da foto da peça --}}
<div id="imgLightboxModal"
     onclick="if (event.target === this) closeImageLightbox()"
     style="display:none; position:fixed; inset:0; z-index:9999; background-color:rgba(17,24,39,0.85); padding:16px; align-items:center; justify-content:center;">
    <div style="background-color:#ffffff; border-radius:16px; max-width:640px; width:100%; overflow:hidden; box-shadow:0 20px 50px rgba(0,0,0,0.45);">
        <div style="padding:12px 16px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between; gap:12px;">
            <div style="min-width:0;">
                <p id="imgLightboxTitle" style="font-weight:800; font-size:0.95rem; color:#111827; margin:0;"></p>
                <p id="imgLightboxSub" style="font-size:0.78rem; color:#4b5563; margin:2px 0 0 0;"></p>
            </div>
            <button type="button" onclick="closeImageLightbox()"
                    style="background-color:#f3f4f6; color:#111827; border:1px solid #d1d5db; width:34px; height:34px; border-radius:8px; font-weight:800; cursor:pointer; flex-shrink:0;"
                    title="Fechar (ESC)">
                ✕
            </button>
        </div>
        <div style="background-color:#f9fafb; display:flex; align-items:center; justify-content:center; padding:12px; max-height:76vh; overflow:auto;">
            <img id="imgLightboxPic" src="" alt="Conferência da peça" style="max-width:100%; max-height:72vh; object-fit:contain; border-radius:8px;">
        </div>
    </div>
</div>

<script>
function openImageLightbox(url, title, subtitle) {
    const modal = document.getElementById('imgLightboxModal');
    document.getElementById('imgLightboxPic').src = url;
    document.getElementById('imgLightboxTitle').textContent = title || 'Conferência da peça';
    document.getElementById('imgLightboxSub').textContent = subtitle || '';
    modal.style.display = 'flex';
}

function closeImageLightbox() {
    const modal = document.getElementById('imgLightboxModal');
    modal.style.display = 'none';
    document.getElementById('imgLightboxPic').src = '';
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeImageLightbox();
});

async function toggleSeparado(sacolinhaId, btn) {
    btn.disabled = true;
    try {
        const res = await fetch(`/admin/operacional/sacolinha/${sacolinhaId}/toggle-separado`, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            alert(data.message || 'Erro ao atualizar separação.');
            return;
        }
        const row = document.getElementById('row-sac-' + sacolinhaId);
        const meta = document.getElementById('sep-meta-' + sacolinhaId);
        if (data.separado) {
            btn.style.backgroundColor = '#059669';
            btn.innerHTML = '<i class="fas fa-check-double"></i> <span>Separado</span>';
            if (row) row.className = 'bg-emerald-50/40';
            if (meta) meta.textContent = `${data.separado_em} • ${(data.separado_por || '').split(' ')[0]}`;
        } else {
            btn.style.backgroundColor = '#1f2937';
            btn.innerHTML = '<i class="fas fa-box-open"></i> <span>Marcar Separado</span>';
            if (row) row.className = 'hover:bg-gray-50';
            if (meta) meta.textContent = '';
        }
    } catch (e) {
        console.error(e);
        alert('Erro de rede ao atualizar separação.');
    } finally {
        btn.disabled = false;
    }
}

async function toggleEmbalado(pedidoId, btn) {
    btn.disabled = true;
    try {
        const res = await fetch(`/admin/operacional/pedido/${pedidoId}/toggle-embalado`, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            alert(data.message || 'Erro ao atualizar embalagem.');
            return;
        }
        const card = document.getElementById('card-ped-' + pedidoId);
        const meta = document.getElementById('emb-meta-' + pedidoId);
        if (data.embalado) {
            btn.style.backgroundColor = '#059669';
            btn.innerHTML = '<i class="fas fa-check-double"></i> <span>Embalado</span>';
            if (card) card.className = 'p-4 sm:p-5 bg-emerald-50/40';
            if (meta) meta.textContent = `✓ Embalado em ${data.embalado_em} por ${(data.embalado_por || '').split(' ')[0]}`;
        } else {
            btn.style.backgroundColor = '#1f2937';
            btn.innerHTML = '<i class="fas fa-box"></i> <span>Marcar Embalado</span>';
            if (card) card.className = 'p-4 sm:p-5 bg-white';
            if (meta) meta.textContent = '';
        }
    } catch (e) {
        console.error(e);
        alert('Erro de rede ao atualizar embalagem.');
    } finally {
        btn.disabled = false;
    }
}
</script>
@endsection
