@extends('layouts.app')

@section('title', 'Divulgação & Grupos')
@section('brand_route', 'admin.divulgacao.index')
@section('brand_icon', 'fas fa-bullhorn')

@section('content')
<div class="max-w-7xl mx-auto px-2 sm:px-4 pb-12" x-data="divulgacaoGenerator(@js($generatorConfig))">

    {{-- Cabeçalho --}}
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
        <div>
            <div class="flex items-center gap-2 flex-wrap">
                <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-bullhorn text-pink-600"></i>
                    Divulgação &amp; Grupos
                </h1>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold {{ $upsellEnabled ? 'bg-emerald-100 text-emerald-900 border border-emerald-300' : 'bg-gray-200 text-gray-800' }}">
                    <span class="w-2 h-2 rounded-full {{ $upsellEnabled ? 'bg-emerald-600' : 'bg-gray-500' }}"></span>
                    Motor 1-a-1 Pré-PIX: {{ $upsellEnabled ? 'ATIVO' : 'PAUSADO' }}
                </span>
                <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-semibold bg-indigo-100 text-indigo-900 border border-indigo-200">
                    <i class="fas fa-shopping-bag"></i>
                    {{ $openBagsCount }} sacolinhas abertas hoje
                </span>
            </div>
            <p class="text-sm text-gray-600 mt-1">
                Gere em 1 clique as mensagens prontas com links rastreados para o <strong>Grupo Clube Mania</strong>, <strong>Grupo Geral</strong> e <strong>Instagram</strong>, e acompanhe as vendas extras por canal.
            </p>
        </div>

        <div class="flex items-center gap-1.5 bg-white border border-gray-200 rounded-lg p-1 shadow-xs self-start">
            @foreach([7 => '7 dias', 30 => '30 dias', 90 => '90 dias'] as $d => $label)
                <a href="{{ route('admin.divulgacao.index', ['days' => $d]) }}"
                   style="{{ $days === $d ? 'background-color:#4f46e5;color:#ffffff;' : '' }}"
                   class="px-3 py-1.5 rounded-md text-xs font-bold transition {{ $days === $d ? 'shadow-xs' : 'text-gray-700 hover:bg-gray-100' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
    </div>

    {{-- Alertas de feedback --}}
    @if(session('success'))
        <div class="mb-5 p-4 rounded-xl bg-emerald-50 border border-emerald-300 text-emerald-900 text-sm font-medium flex items-center gap-2">
            <i class="fas fa-check-circle text-emerald-700"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif
    @if(session('error'))
        <div class="mb-5 p-4 rounded-xl bg-red-50 border border-red-300 text-red-900 text-sm font-medium flex items-center gap-2">
            <i class="fas fa-exclamation-triangle text-red-700"></i>
            <span>{{ session('error') }}</span>
        </div>
    @endif

    {{-- SEÇÃO 1: GERADOR DE MENSAGENS PARA OS 2 GRUPOS + INSTAGRAM --}}
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-5 sm:p-6 mb-8">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-4 border-b border-gray-200">
            <div>
                <h2 class="text-lg font-bold text-gray-900 flex items-center gap-2">
                    <i class="fab fa-whatsapp text-emerald-600 text-xl"></i>
                    Gerador de Divulgação (1 clique para Copiar)
                </h2>
                <p class="text-xs text-gray-600 mt-0.5">
                    Escolha o tema ou tamanho abaixo. Os textos e links rastreados são montados automaticamente com o estoque real disponível agora.
                </p>
            </div>
            <label class="inline-flex items-center gap-2 px-3 py-2 rounded-lg bg-gray-100 border border-gray-200 cursor-pointer select-none">
                <input type="checkbox" x-model="onlyVideos" @change="rebuildAll()" class="rounded border-gray-400 text-indigo-600 focus:ring-indigo-500">
                <span class="text-xs font-bold text-gray-800">Priorizar peças com vídeo</span>
            </label>
        </div>

        {{-- Passo 1: Seleção do Tema / Tamanho / Marca --}}
        <div class="mt-4 space-y-4">
            {{-- Temas Principais --}}
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block mb-2">1. Campanhas prontas</span>
                <div class="flex flex-wrap gap-2">
                    <template x-if="cfg.latestLive">
                        <button type="button"
                                @click="selectPreset('live')"
                                :style="mode === 'live' ? 'background-color:#db2777;color:#ffffff;border-color:#db2777;' : ''"
                                class="px-3.5 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
                                :class="mode === 'live' ? 'shadow-sm' : 'bg-gray-50 text-gray-800 border-gray-300 hover:bg-gray-100'">
                            <i class="fas fa-film mr-1"></i>
                            Sobras da Live #<span x-text="cfg.latestLive.id"></span>
                            (<span x-text="onlyVideos && cfg.latestLive.video_count >= 3 ? cfg.latestLive.video_count : cfg.latestLive.total"></span> peças)
                        </button>
                    </template>

                    <button type="button"
                            @click="selectPreset('under39')"
                            :style="mode === 'under39' ? 'background-color:#db2777;color:#ffffff;border-color:#db2777;' : ''"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="mode === 'under39' ? 'shadow-sm' : 'bg-gray-50 text-gray-800 border-gray-300 hover:bg-gray-100'">
                        <i class="fas fa-tag mr-1"></i>
                        Garimpo até R$ 39 (<span x-text="onlyVideos && cfg.totals.under39_vid >= 3 ? cfg.totals.under39_vid : cfg.totals.under39"></span>)
                    </button>

                    <button type="button"
                            @click="selectPreset('under59')"
                            :style="mode === 'under59' ? 'background-color:#db2777;color:#ffffff;border-color:#db2777;' : ''"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="mode === 'under59' ? 'shadow-sm' : 'bg-gray-50 text-gray-800 border-gray-300 hover:bg-gray-100'">
                        <i class="fas fa-tags mr-1"></i>
                        Achados até R$ 59 (<span x-text="onlyVideos && cfg.totals.under59_vid >= 3 ? cfg.totals.under59_vid : cfg.totals.under59"></span>)
                    </button>

                    <button type="button"
                            @click="selectPreset('videos')"
                            :style="mode === 'videos' ? 'background-color:#db2777;color:#ffffff;border-color:#db2777;' : ''"
                            class="px-3.5 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
                            :class="mode === 'videos' ? 'shadow-sm' : 'bg-gray-50 text-gray-800 border-gray-300 hover:bg-gray-100'">
                        <i class="fas fa-video mr-1"></i>
                        Vitrine em Vídeo (<span x-text="cfg.totals.videos"></span>)
                    </button>
                </div>
            </div>

            {{-- Tamanhos --}}
            <div x-show="cfg.sizes.length > 0">
                <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block mb-2">2. Especial por Tamanho (alta conversão!)</span>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="sz in cfg.sizes" :key="sz.label">
                        <button type="button"
                                @click="selectSize(sz)"
                                :style="(mode === 'size' && selectedSize && selectedSize.label === sz.label) ? 'background-color:#4f46e5;color:#ffffff;border-color:#4f46e5;' : ''"
                                class="px-3 py-1.5 rounded-lg text-xs font-bold border transition cursor-pointer"
                                :class="(mode === 'size' && selectedSize && selectedSize.label === sz.label) ? 'shadow-sm' : 'bg-white text-gray-800 border-gray-300 hover:bg-indigo-50 hover:border-indigo-300'">
                            Tam <span x-text="sz.label"></span>
                            <span class="opacity-75 font-semibold" x-text="'(' + (onlyVideos && sz.video_count >= 3 ? sz.video_count : sz.total) + ')'"></span>
                        </button>
                    </template>
                </div>
            </div>

            {{-- Marcas --}}
            <div x-show="cfg.brands.length > 0">
                <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block mb-2">3. Especial por Marca</span>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="br in cfg.brands" :key="br.label">
                        <button type="button"
                                @click="selectBrand(br)"
                                :style="(mode === 'brand' && selectedBrand && selectedBrand.label === br.label) ? 'background-color:#0f766e;color:#ffffff;border-color:#0f766e;' : ''"
                                class="px-3 py-1.5 rounded-lg text-xs font-bold border transition cursor-pointer"
                                :class="(mode === 'brand' && selectedBrand && selectedBrand.label === br.label) ? 'shadow-sm' : 'bg-white text-gray-800 border-gray-300 hover:bg-teal-50 hover:border-teal-300'">
                            <span x-text="br.label"></span>
                            <span class="opacity-75 font-semibold" x-text="'(' + (onlyVideos && br.video_count >= 3 ? br.video_count : br.total) + ')'"></span>
                        </button>
                    </template>
                </div>
            </div>
        </div>

        {{-- Passo 2: Os 3 Blocos Prontos para Copiar --}}
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 mt-6 pt-6 border-t border-gray-200">

            {{-- CARD 1: GRUPO CLUBE MANIA --}}
            <div class="rounded-2xl border-2 border-amber-300 bg-amber-50/60 p-4 flex flex-col">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <div>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-amber-200 text-amber-950">
                            <i class="fas fa-crown"></i> Postar 1º (Acesso Antecipado)
                        </span>
                        <h3 class="text-base font-bold text-gray-900 mt-1">Grupo Clube Mania</h3>
                    </div>
                </div>
                <textarea x-model="msgClube" rows="9"
                          class="w-full rounded-xl border border-amber-300 bg-white p-3 text-xs sm:text-sm text-gray-900 font-sans leading-relaxed focus:ring-2 focus:ring-amber-500 focus:border-amber-500 flex-1"></textarea>
                <div class="mt-3 flex items-center gap-2">
                    <button type="button" @click="copyText(msgClube, 'clube')"
                            style="background-color:#b45309;color:#ffffff;"
                            class="flex-1 py-2.5 px-3 rounded-xl text-xs font-bold shadow-sm hover:opacity-95 transition inline-flex items-center justify-center gap-1.5 cursor-pointer">
                        <i class="fas" :class="copiedKey === 'clube' ? 'fa-check' : 'fa-copy'"></i>
                        <span x-text="copiedKey === 'clube' ? 'Copiado! Cole no Grupo Clube' : 'Copiar pro Grupo Clube'"></span>
                    </button>
                    <a :href="urlClube" target="_blank" rel="noopener noreferrer"
                       class="py-2.5 px-3 rounded-xl text-xs font-bold bg-white border border-gray-300 text-gray-800 hover:bg-gray-100 transition"
                       title="Abrir link para conferir">
                        <i class="fas fa-external-link-alt"></i>
                    </a>
                </div>
            </div>

            {{-- CARD 2: GRUPO GERAL WHATSAPP --}}
            <div class="rounded-2xl border-2 border-emerald-300 bg-emerald-50/60 p-4 flex flex-col">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <div>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-emerald-200 text-emerald-950">
                            <i class="fab fa-whatsapp"></i> Postar 1h–2h depois
                        </span>
                        <h3 class="text-base font-bold text-gray-900 mt-1">Grupo Geral WhatsApp</h3>
                    </div>
                </div>
                <textarea x-model="msgGeral" rows="9"
                          class="w-full rounded-xl border border-emerald-300 bg-white p-3 text-xs sm:text-sm text-gray-900 font-sans leading-relaxed focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 flex-1"></textarea>
                <div class="mt-3 flex items-center gap-2">
                    <button type="button" @click="copyText(msgGeral, 'geral')"
                            style="background-color:#15803d;color:#ffffff;"
                            class="flex-1 py-2.5 px-3 rounded-xl text-xs font-bold shadow-sm hover:opacity-95 transition inline-flex items-center justify-center gap-1.5 cursor-pointer">
                        <i class="fas" :class="copiedKey === 'geral' ? 'fa-check' : 'fa-copy'"></i>
                        <span x-text="copiedKey === 'geral' ? 'Copiado! Cole no Grupo Geral' : 'Copiar pro Grupo Geral'"></span>
                    </button>
                    <a :href="urlGeral" target="_blank" rel="noopener noreferrer"
                       class="py-2.5 px-3 rounded-xl text-xs font-bold bg-white border border-gray-300 text-gray-800 hover:bg-gray-100 transition"
                       title="Abrir link para conferir">
                        <i class="fas fa-external-link-alt"></i>
                    </a>
                </div>
            </div>

            {{-- CARD 3: INSTAGRAM STORIES & BIO --}}
            <div class="rounded-2xl border-2 border-pink-300 bg-pink-50/60 p-4 flex flex-col">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <div>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase bg-pink-200 text-pink-950">
                            <i class="fab fa-instagram"></i> Adesivo de Link + Bio
                        </span>
                        <h3 class="text-base font-bold text-gray-900 mt-1">Instagram Stories &amp; Bio</h3>
                    </div>
                </div>
                <textarea x-model="msgStories" rows="5"
                          class="w-full rounded-xl border border-pink-300 bg-white p-3 text-xs sm:text-sm text-gray-900 font-sans leading-relaxed focus:ring-2 focus:ring-pink-500 focus:border-pink-500"></textarea>

                <div class="mt-3 p-2.5 rounded-xl bg-white border border-pink-200">
                    <span class="text-[10px] font-bold uppercase text-gray-500 block">Link para o Adesivo dos Stories:</span>
                    <div class="text-[11px] font-mono text-gray-800 break-all mt-0.5" x-text="urlStories"></div>
                </div>

                <div class="mt-3 flex flex-col gap-2">
                    <button type="button" @click="copyText(urlStories, 'ig_stories')"
                            style="background-color:#be185d;color:#ffffff;"
                            class="w-full py-2 px-3 rounded-xl text-xs font-bold shadow-sm hover:opacity-95 transition inline-flex items-center justify-center gap-1.5 cursor-pointer">
                        <i class="fas" :class="copiedKey === 'ig_stories' ? 'fa-check' : 'fa-link'"></i>
                        <span x-text="copiedKey === 'ig_stories' ? 'Link dos Stories copiado!' : 'Copiar Link do Adesivo (Stories)'"></span>
                    </button>
                    <button type="button" @click="copyText(urlBio, 'ig_bio')"
                            class="w-full py-2 px-3 rounded-xl text-xs font-bold bg-white border border-pink-300 text-pink-900 hover:bg-pink-100 transition inline-flex items-center justify-center gap-1.5 cursor-pointer">
                        <i class="fas" :class="copiedKey === 'ig_bio' ? 'fa-check' : 'fa-copy'"></i>
                        <span x-text="copiedKey === 'ig_bio' ? 'Link da Bio copiado!' : 'Copiar Link Rastreado da Bio'"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- SEÇÃO 2: RESULTADOS POR CANAL --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <span class="text-xs font-bold uppercase text-gray-500">Visitas Rastreadas ({{ $days }}d)</span>
            <p class="text-2xl font-extrabold text-gray-900 mt-1">{{ number_format($stats['totals']['visits'], 0, ',', '.') }}</p>
            <p class="text-[11px] text-gray-500 mt-0.5">Cliques humanos (bots de preview filtrados)</p>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <span class="text-xs font-bold uppercase text-gray-500">Convites 1-a-1 Pré-PIX</span>
            <p class="text-2xl font-extrabold text-indigo-700 mt-1">{{ number_format($stats['totals']['upsell_sent'], 0, ',', '.') }}</p>
            <p class="text-[11px] text-gray-600 mt-0.5">
                Cliques sem senha: <strong>{{ number_format($stats['totals']['upsell_link_clicks'], 0, ',', '.') }}</strong>
            </p>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <span class="text-xs font-bold uppercase text-gray-500">Peças Extras na Sacolinha</span>
            <p class="text-2xl font-extrabold text-pink-700 mt-1">{{ number_format($stats['totals']['bag_items'], 0, ',', '.') }}</p>
            <p class="text-[11px] text-gray-500 mt-0.5">Adicionadas na loja via links rastreados</p>
        </div>

        <div class="bg-white rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 shadow-xs">
            <span class="text-xs font-bold uppercase text-emerald-800">Valor Extra Gerado ({{ $days }}d)</span>
            <p class="text-2xl font-extrabold text-emerald-900 mt-1">R$ {{ number_format($stats['totals']['bag_value'], 2, ',', '.') }}</p>
            <p class="text-[11px] text-emerald-800 mt-0.5">Custo de tráfego: R$ 0,00</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
        {{-- Tabela comparativa por canal --}}
        <div class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-200 p-5">
            <h2 class="text-base font-bold text-gray-900 mb-3 flex items-center gap-2">
                <i class="fas fa-chart-bar text-indigo-600"></i>
                Desempenho por Canal (últimos {{ $days }} dias)
            </h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-gray-200 text-[11px] uppercase text-gray-500">
                            <th class="py-2 pr-3 font-bold">Canal</th>
                            <th class="py-2 px-3 font-bold text-right">Visitas</th>
                            <th class="py-2 px-3 font-bold text-right">Peças na Sacola</th>
                            <th class="py-2 px-3 font-bold text-right">Clientes</th>
                            <th class="py-2 pl-3 font-bold text-right">Valor Extra</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-sm">
                        @foreach($stats['channels'] as $ch)
                            <tr class="hover:bg-gray-50">
                                <td class="py-2.5 pr-3 font-semibold text-gray-900">
                                    {{ $ch['label'] }}
                                    <span class="block text-[10px] font-mono text-gray-400">utm_source={{ $ch['source'] }}</span>
                                </td>
                                <td class="py-2.5 px-3 text-right font-semibold text-gray-800">{{ number_format($ch['visits'], 0, ',', '.') }}</td>
                                <td class="py-2.5 px-3 text-right font-bold text-pink-700">{{ number_format($ch['bag_items'], 0, ',', '.') }}</td>
                                <td class="py-2.5 px-3 text-right text-gray-700">{{ number_format($ch['bag_buyers'], 0, ',', '.') }}</td>
                                <td class="py-2.5 pl-3 text-right font-extrabold text-emerald-800">R$ {{ number_format($ch['bag_value'], 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- SEÇÃO 3: MOTOR 1-A-1 PRÉ-PIX + TESTE --}}
        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-5 flex flex-col justify-between">
            <div>
                <h2 class="text-base font-bold text-gray-900 mb-2 flex items-center gap-2">
                    <i class="fas fa-magic text-purple-600"></i>
                    Motor 1-a-1 Pré-PIX (Automático)
                </h2>
                <ul class="text-xs text-gray-700 space-y-2 mb-4">
                    <li class="flex items-start gap-2">
                        <i class="fas fa-check text-emerald-600 mt-0.5"></i>
                        <span>Dispara automaticamente na <strong>janela gratuita de 24h (R$ 0)</strong> logo após a cliente clicar em <strong>Guardar/Abrir/Manter Sacolinha</strong> ou <strong>Adicionar na Sacola (Clube)</strong>.</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <i class="fas fa-check text-emerald-600 mt-0.5"></i>
                        <span>Descobre o <strong>tamanho mais comprado</strong> da cliente e manda botão com <strong>login automático sem senha</strong> já filtrado no tamanho dela.</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <i class="fas fa-check text-emerald-600 mt-0.5"></i>
                        <span>No máximo <strong>1 convite por live</strong> por cliente (sem spam).</span>
                    </li>
                </ul>
            </div>

            <form action="{{ route('admin.divulgacao.test_upsell') }}" method="POST" class="border-t border-gray-200 pt-4 space-y-2.5">
                @csrf
                <span class="text-xs font-bold text-gray-800 block">Testar balão no seu WhatsApp:</span>
                <div>
                    <input type="text" name="phone" value="{{ old('phone', '48984136870') }}" placeholder="Ex: 48984136870"
                           class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900 focus:ring-2 focus:ring-indigo-500">
                </div>
                <div>
                    <select name="trigger_action" class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs text-gray-900">
                        <option value="guardar_sacolinha">Modelo Pré-PIX (Perfis 1, 2 e 3)</option>
                        <option value="confirmar_clube">Modelo Clube Mania (Perfil 4)</option>
                    </select>
                </div>
                <button type="submit"
                        style="background-color:#4f46e5;color:#ffffff;"
                        class="w-full py-2 px-3 rounded-lg text-xs font-bold shadow-sm hover:opacity-95 transition cursor-pointer">
                    <i class="fab fa-whatsapp mr-1"></i> Enviar Teste Agora
                </button>
                <p class="text-[10px] text-gray-500">Requer janela de 24h aberta no +55 48 8869-6081 (basta mandar um "oi" antes).</p>
            </form>
        </div>
    </div>

    {{-- Últimas peças extras colocadas na sacolinha via links rastreados --}}
    @if(!empty($stats['recent_conversions']))
        <div class="bg-white rounded-2xl shadow-sm border border-gray-200 p-5">
            <h2 class="text-base font-bold text-gray-900 mb-3 flex items-center gap-2">
                <i class="fas fa-shopping-bag text-pink-600"></i>
                Últimas Peças Extras Adicionadas via Divulgação
            </h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs sm:text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-[11px] uppercase text-gray-500">
                            <th class="py-2 pr-3 font-bold">Data</th>
                            <th class="py-2 px-3 font-bold">Cliente</th>
                            <th class="py-2 px-3 font-bold">Peça</th>
                            <th class="py-2 px-3 font-bold">Canal</th>
                            <th class="py-2 pl-3 font-bold text-right">Valor</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($stats['recent_conversions'] as $conv)
                            <tr class="hover:bg-gray-50">
                                <td class="py-2 pr-3 text-gray-600 whitespace-nowrap">{{ \Carbon\Carbon::parse($conv->created_at)->tz('America/Sao_Paulo')->format('d/m H:i') }}</td>
                                <td class="py-2 px-3 font-semibold text-gray-900">{{ $conv->user_name ?: 'Cliente' }}</td>
                                <td class="py-2 px-3 text-gray-800">
                                    {{ $conv->item_name ?: 'Peça' }}
                                    @if(!empty($conv->item_size))
                                        <span class="ml-1 px-1.5 py-0.5 rounded bg-gray-100 text-gray-700 text-[10px] font-bold">{{ $conv->item_size }}</span>
                                    @endif
                                </td>
                                <td class="py-2 px-3">
                                    <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-800">
                                        {{ $conv->channel_label }}
                                    </span>
                                </td>
                                <td class="py-2 pl-3 text-right font-bold text-emerald-800">R$ {{ number_format((float) $conv->valor, 2, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

<script>
function divulgacaoGenerator(cfg) {
    return {
        cfg,
        mode: cfg.latestLive ? 'live' : 'videos',
        onlyVideos: true,
        selectedSize: null,
        selectedBrand: null,
        msgClube: '',
        msgGeral: '',
        msgStories: '',
        urlClube: '',
        urlGeral: '',
        urlStories: '',
        urlBio: cfg.baseUrl + '/?utm_source=ig_bio&utm_medium=bio&utm_campaign=perfil_principal',
        copiedKey: '',

        init() {
            this.rebuildAll();
        },

        selectPreset(m) {
            this.mode = m;
            this.selectedSize = null;
            this.selectedBrand = null;
            this.rebuildAll();
        },

        selectSize(sz) {
            this.mode = 'size';
            this.selectedSize = sz;
            this.selectedBrand = null;
            this.rebuildAll();
        },

        selectBrand(br) {
            this.mode = 'brand';
            this.selectedBrand = br;
            this.selectedSize = null;
            this.rebuildAll();
        },

        buildUrl(source, medium, campaign, extraParams) {
            const params = new URLSearchParams(extraParams || {});
            params.set('utm_source', source);
            params.set('utm_medium', medium);
            params.set('utm_campaign', campaign);
            return this.cfg.baseUrl + '/?' + params.toString();
        },

        slugify(str) {
            return String(str || '')
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
        },

        formatMoney(val) {
            return Number(val || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },

        rebuildAll() {
            let params = {};
            let campaign = 'vitrine';
            let headline = '';
            let count = 0;
            let vidFlag = false;
            let extraDetail = '';

            if (this.mode === 'live' && this.cfg.latestLive) {
                const lv = this.cfg.latestLive;
                vidFlag = this.onlyVideos && lv.video_count >= 3;
                count = vidFlag ? lv.video_count : lv.total;
                params = { live_id: lv.id };
                if (vidFlag) params.com_video = 1;
                campaign = 'sobras_live_' + lv.id;
                headline = `as ${count} peças${vidFlag ? ' em vídeo' : ''} que sobraram da Live #${lv.id}`;
                const parts = [];
                if (lv.min_price > 0) parts.push(`a partir de R$ ${this.formatMoney(lv.min_price)}`);
                if (lv.top_brands && lv.top_brands.length) parts.push(`marcas como ${lv.top_brands.slice(0, 3).join(', ')}`);
                if (parts.length) extraDetail = `\n✨ Destaques: ${parts.join(' • ')}`;
            } else if (this.mode === 'under39') {
                vidFlag = this.onlyVideos && this.cfg.totals.under39_vid >= 3;
                count = vidFlag ? this.cfg.totals.under39_vid : this.cfg.totals.under39;
                params = { preco_max: 39, ordem: 'menor_preco' };
                if (vidFlag) params.com_video = 1;
                campaign = 'garimpo_ate_39';
                headline = `${count} achadinhos${vidFlag ? ' em vídeo' : ''} de até R$ 39,00`;
            } else if (this.mode === 'under59') {
                vidFlag = this.onlyVideos && this.cfg.totals.under59_vid >= 3;
                count = vidFlag ? this.cfg.totals.under59_vid : this.cfg.totals.under59;
                params = { preco_max: 59, ordem: 'menor_preco' };
                if (vidFlag) params.com_video = 1;
                campaign = 'achados_ate_59';
                headline = `${count} peças lindas${vidFlag ? ' em vídeo' : ''} de até R$ 59,00`;
            } else if (this.mode === 'size' && this.selectedSize) {
                const sz = this.selectedSize;
                vidFlag = this.onlyVideos && sz.video_count >= 3;
                count = vidFlag ? sz.video_count : sz.total;
                params = { tamanho: sz.label, tamanho_exato: 1 };
                if (vidFlag) params.com_video = 1;
                campaign = 'especial_tam_' + this.slugify(sz.label);
                headline = `${count} peças *Tam ${sz.label}*${vidFlag ? ' em vídeo' : ''} disponíveis agora`;
            } else if (this.mode === 'brand' && this.selectedBrand) {
                const br = this.selectedBrand;
                vidFlag = this.onlyVideos && br.video_count >= 3;
                count = vidFlag ? br.video_count : br.total;
                params = { marca: br.label };
                if (vidFlag) params.com_video = 1;
                campaign = 'especial_marca_' + this.slugify(br.label);
                headline = `${count} peças *${br.label}*${vidFlag ? ' em vídeo' : ''} garimpadas no site`;
            } else {
                count = this.cfg.totals.videos;
                params = { com_video: 1 };
                campaign = 'vitrine_videos';
                headline = `${count} peças em vídeo para você ver o caimento real`;
            }

            this.urlClube = this.buildUrl('wa_grupo_clube', 'grupo', campaign, params);
            this.urlGeral = this.buildUrl('wa_grupo_geral', 'grupo', campaign, params);
            this.urlStories = this.buildUrl('ig_stories', 'stories', campaign, params);

            this.msgClube =
`👑 *ACESSO ANTECIPADO • CLUBE MANIA*

Meninas do Clube, liberamos *primeiro para vocês* (antes do grupo geral) ${headline}!${extraDetail}

🛍️ Quem já está com sacolinha aberta coloca no *mesmo frete* (e tem os benefícios exclusivos do Clube!).

👇 Garimpe primeiro aqui (peça única!):
${this.urlClube}`;

            this.msgGeral =
`💖 *GARIMPO LIBERADO NA MINHA MANIA!*

Já estão no ar ${headline}!${extraDetail}

🛍️ *Dica:* quem está com sacolinha aberta pode incluir peças extras no *mesmo frete* (você junta por até 30 dias!).

👇 Toque para ver e reservar antes que acabe (peça única!):
${this.urlGeral}`;

            const cleanHeadline = headline.replace(/\*/g, '');
            this.msgStories =
`Liberamos ${cleanHeadline}! 💖
Peça única — quem tá com sacolinha aberta aproveita o mesmo frete!
👆 Toque no link acima para ver os vídeos e reservar`;
        },

        async copyText(text, key) {
            try {
                await navigator.clipboard.writeText(text);
                this.copiedKey = key;
                setTimeout(() => { if (this.copiedKey === key) this.copiedKey = ''; }, 2500);
            } catch (e) {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                this.copiedKey = key;
                setTimeout(() => { if (this.copiedKey === key) this.copiedKey = ''; }, 2500);
            }
        }
    };
}
</script>
@endsection
