@extends('layouts.app')

@section('title', 'Conferência: ' . $batch->titulo)

@section('content')
@php
    $itemsPayload = $batch->items->map(function ($it) use ($sizeCols) {
        $rawGrade = [];
        foreach (($it->grade_json ?? []) as $k => $v) {
            $rawGrade[trim((string) $k)] = (int) $v;
        }
        $grade = [];
        foreach ($sizeCols as $sz) {
            $szKey = (string) $sz;
            $grade[$szKey] = (int) ($rawGrade[$szKey] ?? 0);
        }
        return [
            'id'                    => $it->id,
            'ordem'                 => $it->ordem,
            'original_filename'     => $it->original_filename,
            'print_url'             => $it->print_url,
            'crop_url'              => $it->crop_url,
            'catalog_item_id'       => $it->catalog_item_id,
            'modelo'                => $it->modelo ?? '',
            'codigo_ref'            => $it->codigo_ref ?? '',
            'cor'                   => $it->cor ?? '',
            'preco_site'            => $it->preco_site ?? 0,
            'product_url'           => $it->product_url ?? '',
            'matched_image_url'     => $it->matched_image_url ?? '',
            'match_source'          => $it->match_source,
            'match_confidence'      => (float) $it->match_confidence,
            'candidates'            => $it->candidates_json ?? [],
            'grade'                 => $grade,
            'grade_total_lido'      => (int) $it->grade_total_lido,
            'grade_total_calculado' => (int) $it->grade_total_calculado,
            'grade_divergencia'     => (bool) $it->grade_divergencia,
            'confirmado'            => (bool) $it->confirmado,
            'memorizado'            => (bool) $it->memorizado,
            'saving'                => false,
            'saved_flash'           => false,
            'lens_loading'          => false,
        ];
    })->values();
@endphp

<div class="max-w-[1600px] mx-auto px-4 py-5" x-data="melissaReview(@js($itemsPayload), @js($sizeCols), @js($defaultSheetUrl))">

    {{-- Topo / Ações --}}
    <div class="flex flex-wrap items-start justify-between gap-4 mb-5">
        <div>
            <div class="flex items-center gap-2 text-xs text-gray-600 mb-1">
                <a href="{{ route('admin.melissa-grade.index') }}" class="text-indigo-700 hover:underline font-semibold">
                    <i class="fas fa-arrow-left mr-1"></i> Voltar aos Lotes
                </a>
                <span>·</span>
                <span>{{ $batch->parceiro }}</span>
                <span>·</span>
                <span>{{ $batch->log_resumo }}</span>
            </div>
            <h1 class="text-2xl font-bold text-gray-900">{{ $batch->titulo }}</h1>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="memorizeAll()" :disabled="memorizing"
                    style="background-color:#4f46e5;color:#ffffff;"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-bold bg-indigo-600 hover:bg-indigo-700 text-white shadow-xs transition disabled:opacity-60">
                <i class="fas" :class="memorizing ? 'fa-spinner fa-spin' : 'fa-brain'"></i>
                <span x-text="memorizing ? 'Memorizando...' : 'Confirmar & Memorizar na Base'"></span>
            </button>

            <a href="{{ route('admin.melissa-grade.export.xlsx', $batch) }}"
               style="background-color:#059669;color:#ffffff;"
               class="inline-flex items-center gap-2 px-3.5 py-2 rounded-lg text-sm font-semibold bg-green-600 hover:bg-green-700 text-white shadow-xs">
                <i class="fas fa-file-excel"></i> Excel (.xlsx)
            </a>

            <a href="{{ route('admin.melissa-grade.export.csv', $batch) }}"
               style="background-color:#1f2937;color:#ffffff;"
               class="inline-flex items-center gap-2 px-3.5 py-2 rounded-lg text-sm font-semibold bg-gray-800 hover:bg-gray-900 text-white shadow-xs">
                <i class="fas fa-file-csv"></i> CSV
            </a>

            <button type="button" @click="showSheetsModal = true"
                    style="background-color:#15803d;color:#ffffff;"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-bold bg-green-700 hover:bg-green-800 text-white shadow-xs">
                <i class="fas fa-table"></i> Enviar p/ Google Sheets
            </button>
        </div>
    </div>

    {{-- Feedback / Toast --}}
    @if(session('success'))
        <div class="mb-4 p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm font-medium">
            <i class="fas fa-check-circle text-emerald-600 mr-1.5"></i>{{ session('success') }}
        </div>
    @endif

    <div x-show="toastMsg" x-cloak class="mb-4 p-3 rounded-lg border text-sm font-medium flex items-center justify-between"
         :class="toastError ? 'bg-red-50 border-red-200 text-red-900' : 'bg-emerald-50 border-emerald-200 text-emerald-900'">
        <span x-text="toastMsg"></span>
        <button type="button" @click="toastMsg = ''" class="text-gray-600 hover:text-gray-900"><i class="fas fa-times"></i></button>
    </div>

    {{-- Barra de Resumo Dinâmico + Filtros --}}
    <div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-4">
        <div class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="text-xs text-gray-500 font-semibold uppercase">Variações / Prints</div>
            <div class="text-xl font-bold text-gray-900" x-text="items.length"></div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="text-xs text-gray-500 font-semibold uppercase">Total de Pares</div>
            <div class="text-xl font-bold text-indigo-700" x-text="grandTotalPares()"></div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="text-xs text-gray-500 font-semibold uppercase">Valor Ref. Site</div>
            <div class="text-xl font-bold text-gray-900" x-text="formatBRL(grandTotalValor())"></div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="text-xs text-gray-500 font-semibold uppercase">Confirmados</div>
            <div class="text-xl font-bold text-emerald-700">
                <span x-text="items.filter(i => i.confirmado).length"></span> / <span x-text="items.length"></span>
            </div>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-3">
            <div class="text-xs text-gray-500 font-semibold uppercase">Filtro Rápido</div>
            <select x-model="filterMode"
                    class="mt-1 w-full rounded-md border border-gray-300 bg-white text-gray-900 text-xs font-semibold py-1 px-2">
                <option value="all">Mostrar Todos</option>
                <option value="review">Apenas p/ Conferir (&lt; 88% ou diverg.)</option>
                <option value="unconfirmed">Apenas Não Confirmados</option>
            </select>
        </div>
    </div>

    {{-- Tabela Principal de Conferência Lado a Lado --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
                <thead class="bg-gray-900 text-white uppercase font-bold">
                    <tr>
                        <th class="px-2 py-3 text-center w-8">#</th>
                        <th class="px-2 py-3 text-center w-36">Print F11 × Foto Oficial</th>
                        <th class="px-3 py-3 text-left min-w-[290px]">Modelo / Ref. / Cor / Preço</th>
                        <template x-for="sz in sizeCols" :key="sz">
                            <th class="px-1 py-3 text-center w-12" x-text="sz"></th>
                        </template>
                        <th class="px-2 py-3 text-center w-16">Total</th>
                        <th class="px-2 py-3 text-center w-12">OK</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 text-gray-900">
                    <template x-for="it in filteredItems()" :key="it.id">
                        <tr :class="it.grade_divergencia ? 'bg-red-50/70' : (it.confirmado ? 'bg-emerald-50/30' : 'bg-white hover:bg-gray-50')">
                            {{-- # --}}
                            <td class="px-2 py-2 text-center font-bold text-gray-700 align-top">
                                <div x-text="it.ordem"></div>
                                <div class="text-[10px] text-gray-500 font-normal mt-0.5"
                                     x-text="it.original_filename.slice(-13, -5)"></div>
                            </td>

                            {{-- Comparação Visual Lado a Lado --}}
                            <td class="px-2 py-2 align-top">
                                <div class="flex items-center justify-center gap-1.5">
                                    <button type="button" @click="zoomPrintUrl = it.print_url; zoomTitle = '#' + it.ordem + ' — ' + it.original_filename"
                                            class="group relative w-16 h-16 rounded-lg border border-gray-300 bg-white overflow-hidden shrink-0 hover:ring-2 hover:ring-indigo-500"
                                            title="Clique para abrir o print completo">
                                        <img :src="it.crop_url || it.print_url" class="w-full h-full object-contain p-0.5" alt="Print F11">
                                        <span class="absolute bottom-0 inset-x-0 bg-gray-900/75 text-white text-[9px] font-bold text-center py-0.2">PRINT</span>
                                    </button>

                                    <div class="relative w-16 h-16 rounded-lg border border-gray-300 bg-white overflow-hidden shrink-0 flex items-center justify-center">
                                        <template x-if="it.matched_image_url">
                                            <img :src="it.matched_image_url" class="w-full h-full object-contain p-0.5" alt="Foto Oficial">
                                        </template>
                                        <template x-if="!it.matched_image_url">
                                            <span class="text-[10px] text-gray-400 text-center px-1">Sem foto</span>
                                        </template>
                                        <span class="absolute bottom-0 inset-x-0 bg-indigo-900/75 text-white text-[9px] font-bold text-center py-0.2">MATCH</span>
                                    </div>
                                </div>

                                {{-- Badge de Confiança --}}
                                <div class="mt-1.5 text-center">
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold"
                                          :class="badgeClass(it)">
                                        <span x-text="sourceLabel(it)"></span>
                                        <span x-show="it.match_confidence > 0" x-text="Math.round(it.match_confidence) + '%'"></span>
                                    </span>
                                    <span x-show="it.memorizado" class="ml-0.5 inline-flex items-center px-1.5 py-0.5 rounded-full text-[9px] font-bold bg-purple-100 text-purple-800" title="Salvo na memória visual">
                                        <i class="fas fa-brain"></i>
                                    </span>
                                </div>
                            </td>

                            {{-- Campos Editáveis + Candidatos Top-5 + Busca/Lens --}}
                            <td class="px-3 py-2 align-top">
                                <div class="grid grid-cols-12 gap-1.5">
                                    <div class="col-span-8">
                                        <input type="text" x-model="it.modelo" @change="saveItem(it)"
                                               placeholder="Nome oficial do modelo..."
                                               class="w-full rounded border border-gray-300 bg-white text-gray-900 px-2 py-1 text-xs font-bold focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="col-span-4">
                                        <input type="text" x-model="it.codigo_ref" @change="saveItem(it)"
                                               placeholder="Ref. 5 dig."
                                               class="w-full rounded border border-gray-300 bg-white text-gray-900 px-2 py-1 text-xs font-mono text-center focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="col-span-7">
                                        <input type="text" x-model="it.cor" @change="saveItem(it)"
                                               placeholder="Cor..."
                                               class="w-full rounded border border-gray-300 bg-white text-gray-900 px-2 py-1 text-xs focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                    <div class="col-span-5 flex items-center gap-1">
                                        <span class="text-gray-600 font-semibold">R$</span>
                                        <input type="number" step="0.01" x-model.number="it.preco_site" @change="saveItem(it)"
                                               class="w-full rounded border border-gray-300 bg-white text-gray-900 px-2 py-1 text-xs text-right focus:ring-1 focus:ring-indigo-500">
                                    </div>
                                </div>

                                {{-- Barra de Troca Rápida (Top-5 + Catálogo + Lens) --}}
                                <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                    <template x-for="(cand, cIdx) in (it.candidates || []).slice(0, 4)" :key="cIdx">
                                        <button type="button" @click="applyCandidate(it, cand)"
                                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border text-[10px] transition"
                                                :class="(it.codigo_ref && cand.codigo_ref === it.codigo_ref && (it.cor || '').toLowerCase() === (cand.cor || '').toLowerCase())
                                                    ? 'bg-indigo-100 border-indigo-400 text-indigo-900 font-bold'
                                                    : 'bg-gray-100 hover:bg-indigo-50 border-gray-300 text-gray-800'"
                                                :title="(cand.modelo || '') + ' - ' + (cand.cor || '') + ' (' + Math.round(cand.score || 0) + '%)'">
                                            <span x-text="'#' + (cIdx + 1) + ' ' + (cand.codigo_ref || 'Ref') + ' ' + ((cand.cor || '').slice(0, 10))"></span>
                                            <span class="text-gray-500" x-text="Math.round(cand.score || 0) + '%'"></span>
                                        </button>
                                    </template>

                                    <button type="button" @click="openCatalogSearch(it)"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-gray-800 hover:bg-gray-900 text-white text-[10px] font-semibold">
                                        <i class="fas fa-search"></i> Catálogo
                                    </button>

                                    @if($lensConfigured)
                                        <button type="button" @click="runLens(it)" :disabled="it.lens_loading"
                                                class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-blue-600 hover:bg-blue-700 text-white text-[10px] font-semibold disabled:opacity-60">
                                            <i class="fas" :class="it.lens_loading ? 'fa-spinner fa-spin' : 'fa-camera'"></i> Lens API
                                        </button>
                                    @endif

                                    <a :href="it.crop_url || it.print_url" target="_blank" download
                                       class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-gray-200 hover:bg-gray-300 text-gray-800 text-[10px] font-semibold"
                                       title="Baixar só o recorte da foto F11 para jogar no Google Lens">
                                        <i class="fas fa-crop"></i>
                                    </a>

                                    <a x-show="it.product_url" :href="it.product_url" target="_blank"
                                       class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-blue-50 hover:bg-blue-100 text-blue-800 border border-blue-200 text-[10px] font-semibold"
                                       title="Abrir produto na loja">
                                        <i class="fas fa-external-link-alt"></i>
                                    </a>

                                    <span x-show="it.saving" class="text-[10px] text-indigo-600 font-semibold">Salvando...</span>
                                    <span x-show="it.saved_flash" class="text-[10px] text-emerald-700 font-semibold"><i class="fas fa-check"></i> Salvo</span>
                                </div>
                            </td>

                            {{-- Grade Editável --}}
                            <template x-for="sz in sizeCols" :key="sz">
                                <td class="px-1 py-2 text-center align-middle">
                                    <input type="number" min="0"
                                           x-model.number="it.grade[sz]"
                                           @change="recalcItem(it); saveItem(it)"
                                           class="w-11 rounded border border-gray-300 bg-white text-gray-900 px-1 py-1 text-xs text-center font-semibold focus:ring-1 focus:ring-indigo-500"
                                           :class="(it.grade[sz] || 0) > 0 ? 'border-indigo-300 bg-indigo-50/40 font-bold text-gray-900' : 'text-gray-400'">
                                </td>
                            </template>

                            {{-- Total + Validação Matemática --}}
                            <td class="px-2 py-2 text-center align-middle">
                                <div class="text-sm font-bold text-gray-900" x-text="it.grade_total_calculado"></div>
                                <template x-if="it.grade_divergencia">
                                    <div class="mt-0.5 px-1.5 py-0.5 rounded bg-red-600 text-white text-[10px] font-bold"
                                         x-text="'Print: ' + it.grade_total_lido"></div>
                                </template>
                                <template x-if="!it.grade_divergencia && it.grade_total_lido > 0">
                                    <div class="text-[10px] text-emerald-700 font-semibold"><i class="fas fa-check"></i> Bate</div>
                                </template>
                            </td>

                            {{-- Checkbox Confirmado --}}
                            <td class="px-2 py-2 text-center align-middle">
                                <input type="checkbox" x-model="it.confirmado" @change="saveItem(it)"
                                       class="w-4 h-4 rounded border-gray-400 text-emerald-600 focus:ring-emerald-500 cursor-pointer">
                            </td>
                        </tr>
                    </template>
                </tbody>

                {{-- Rodapé Totais --}}
                <tfoot class="bg-gray-100 text-gray-900 font-bold border-t-2 border-gray-300">
                    <tr>
                        <td colspan="3" class="px-3 py-3 text-right uppercase text-xs">
                            Total Geral (<span x-text="items.length"></span> variações · <span x-text="formatBRL(grandTotalValor())"></span>)
                        </td>
                        <template x-for="sz in sizeCols" :key="'tot_' + sz">
                            <td class="px-1 py-3 text-center text-xs" x-text="sizeTotal(sz)"></td>
                        </template>
                        <td class="px-2 py-3 text-center text-sm text-indigo-800" x-text="grandTotalPares()"></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    {{-- Modal Zoom do Print Completo --}}
    <div x-show="zoomPrintUrl" x-cloak class="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4"
         @click.self="zoomPrintUrl = ''" @keydown.escape.window="zoomPrintUrl = ''">
        <div class="bg-white rounded-xl max-w-lg w-full max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
            <div class="px-4 py-3 bg-gray-900 text-white flex items-center justify-between">
                <span class="text-sm font-bold" x-text="zoomTitle"></span>
                <button type="button" @click="zoomPrintUrl = ''" class="text-gray-200 hover:text-white"><i class="fas fa-times"></i></button>
            </div>
            <div class="p-4 overflow-auto flex justify-center bg-gray-100">
                <img :src="zoomPrintUrl" class="max-h-[75vh] object-contain rounded shadow" alt="Print completo">
            </div>
        </div>
    </div>

    {{-- Modal Busca Instantânea no Catálogo Local --}}
    <div x-show="catalogModalItem" x-cloak class="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4"
         @click.self="catalogModalItem = null" @keydown.escape.window="catalogModalItem = null">
        <div class="bg-white rounded-xl max-w-2xl w-full max-h-[85vh] flex flex-col overflow-hidden shadow-2xl">
            <div class="px-5 py-3.5 bg-gray-900 text-white flex items-center justify-between">
                <span class="text-sm font-bold"><i class="fas fa-search mr-2"></i>Buscar Modelo no Catálogo Local</span>
                <button type="button" @click="catalogModalItem = null" class="text-gray-200 hover:text-white"><i class="fas fa-times"></i></button>
            </div>
            <div class="p-4 border-b border-gray-200 bg-gray-50 flex items-center gap-3">
                <template x-if="catalogModalItem">
                    <img :src="catalogModalItem.crop_url || catalogModalItem.print_url"
                         class="w-16 h-16 rounded-lg border border-gray-300 bg-white object-contain p-1 shrink-0">
                </template>
                <div class="flex-1">
                    <input type="text" x-model="catalogQuery" @input.debounce.250ms="doCatalogSearch()"
                           x-ref="catalogSearchInput"
                           placeholder="Digite código (ex: 38215), nome (ex: Nabeela, Kitten, Free) ou cor..."
                           class="w-full rounded-lg border border-gray-300 bg-white text-gray-900 px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
                </div>
            </div>
            <div class="p-4 overflow-y-auto space-y-2 flex-1 bg-white">
                <div x-show="catalogSearching" class="text-center text-sm text-gray-600 py-6">
                    <i class="fas fa-spinner fa-spin mr-1"></i> Buscando...
                </div>
                <div x-show="!catalogSearching && catalogResults.length === 0" class="text-center text-sm text-gray-600 py-6">
                    Digite pelo menos 2 caracteres para buscar nos {{ $catalogTotal }} modelos indexados.
                </div>
                <template x-for="c in catalogResults" :key="c.id">
                    <button type="button" @click="pickFromCatalog(c)"
                            class="w-full flex items-center gap-3 p-2.5 rounded-lg border border-gray-200 hover:border-indigo-400 hover:bg-indigo-50 text-left transition">
                        <img :src="c.display_image_url" class="w-14 h-14 rounded border border-gray-200 bg-white object-contain p-0.5 shrink-0">
                        <div class="flex-1 min-w-0">
                            <div class="font-bold text-gray-900 text-sm truncate" x-text="c.modelo"></div>
                            <div class="text-xs text-gray-600">
                                Ref: <strong class="font-mono text-gray-900" x-text="c.codigo_ref || '-'"></strong>
                                · Cor: <strong x-text="c.cor || '-'"></strong>
                                · Site: <strong x-text="c.preco_site ? formatBRL(c.preco_site) : '-'"></strong>
                            </div>
                        </div>
                        <span x-show="c.is_memory" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 text-purple-800">Memória</span>
                    </button>
                </template>
            </div>
        </div>
    </div>

    {{-- Modal Enviar para Google Sheets --}}
    <div x-show="showSheetsModal" x-cloak class="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4"
         @click.self="showSheetsModal = false">
        <div class="bg-white rounded-xl max-w-lg w-full overflow-hidden shadow-2xl">
            <div class="px-5 py-3.5 bg-green-800 text-white flex items-center justify-between" style="background-color:#166534;color:#ffffff;">
                <span class="text-sm font-bold"><i class="fas fa-table mr-2"></i>Enviar Lote para Google Sheets</span>
                <button type="button" @click="showSheetsModal = false" class="text-green-100 hover:text-white"><i class="fas fa-times"></i></button>
            </div>
            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">URL da Planilha Google Sheets</label>
                    <input type="text" x-model="sheetUrl"
                           class="w-full rounded-lg border border-gray-300 bg-white text-gray-900 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">Nome da Aba</label>
                    <input type="text" x-model="sheetTab"
                           class="w-full rounded-lg border border-gray-300 bg-white text-gray-900 px-3 py-2 text-sm">
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="showSheetsModal = false"
                            style="background-color:#e5e7eb;color:#111827;"
                            class="px-4 py-2 rounded-lg text-sm font-semibold bg-gray-200 hover:bg-gray-300 text-gray-900">
                        Cancelar
                    </button>
                    <button type="button" @click="exportGoogleSheets()" :disabled="exportingSheets"
                            style="background-color:#15803d;color:#ffffff;"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-bold bg-green-700 hover:bg-green-800 text-white disabled:opacity-60">
                        <i class="fas" :class="exportingSheets ? 'fa-spinner fa-spin' : 'fa-paper-plane'"></i>
                        <span x-text="exportingSheets ? 'Enviando...' : 'Gravar na Planilha'"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function melissaReview(initialItems, sizeCols, defaultSheetUrl) {
    return {
        items: initialItems,
        sizeCols: sizeCols,
        filterMode: 'all',
        zoomPrintUrl: '',
        zoomTitle: '',
        toastMsg: '',
        toastError: false,
        memorizing: false,
        showSheetsModal: false,
        exportingSheets: false,
        sheetUrl: defaultSheetUrl,
        sheetTab: 'Página1',

        catalogModalItem: null,
        catalogQuery: '',
        catalogResults: [],
        catalogSearching: false,

        filteredItems() {
            if (this.filterMode === 'review') {
                return this.items.filter(i => i.match_confidence < 88 || i.grade_divergencia || !i.modelo);
            }
            if (this.filterMode === 'unconfirmed') {
                return this.items.filter(i => !i.confirmado);
            }
            return this.items;
        },

        recalcItem(it) {
            let sum = 0;
            for (const sz of this.sizeCols) {
                sum += Number(it.grade[sz] || 0);
            }
            it.grade_total_calculado = sum;
            it.grade_divergencia = (it.grade_total_lido > 0 && sum !== it.grade_total_lido);
        },

        sizeTotal(sz) {
            return this.items.reduce((acc, it) => acc + Number(it.grade[sz] || 0), 0);
        },

        grandTotalPares() {
            return this.items.reduce((acc, it) => acc + Number(it.grade_total_calculado || 0), 0);
        },

        grandTotalValor() {
            return this.items.reduce((acc, it) => acc + (Number(it.grade_total_calculado || 0) * Number(it.preco_site || 0)), 0);
        },

        formatBRL(v) {
            return 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },

        badgeClass(it) {
            if (it.match_source === 'memory' || it.match_confidence >= 90) return 'bg-emerald-100 text-emerald-900 border border-emerald-300';
            if (it.match_confidence >= 80) return 'bg-amber-100 text-amber-900 border border-amber-300';
            return 'bg-red-100 text-red-900 border border-red-300';
        },

        sourceLabel(it) {
            const map = { memory: 'Memória', catalog: 'Catálogo', google_lens: 'Lens', manual: 'Manual', unmatched: 'Sem match' };
            return map[it.match_source] || it.match_source;
        },

        async saveItem(it) {
            it.saving = true;
            it.saved_flash = false;
            try {
                const res = await fetch(`/admin/melissa-grade/item/${it.id}`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        catalog_item_id: it.catalog_item_id,
                        modelo: it.modelo,
                        codigo_ref: it.codigo_ref,
                        cor: it.cor,
                        preco_site: it.preco_site || 0,
                        product_url: it.product_url,
                        matched_image_url: it.matched_image_url,
                        match_source: it.match_source,
                        match_confidence: it.match_confidence,
                        grade_json: it.grade,
                        confirmado: it.confirmado,
                    }),
                });
                if (res.ok) {
                    it.saved_flash = true;
                    setTimeout(() => it.saved_flash = false, 1500);
                }
            } finally {
                it.saving = false;
            }
        },

        applyCandidate(it, cand) {
            it.catalog_item_id = cand.catalog_item_id || null;
            it.modelo = cand.modelo || '';
            it.codigo_ref = cand.codigo_ref || '';
            it.cor = cand.cor || '';
            it.preco_site = cand.preco_site || 0;
            it.product_url = cand.product_url || '';
            it.matched_image_url = cand.display_image_url || cand.image_url || '';
            it.match_source = cand.is_memory ? 'memory' : (cand.source === 'google_lens' ? 'google_lens' : 'catalog');
            it.match_confidence = Number(cand.score || 95);
            it.confirmado = true;
            this.saveItem(it);
        },

        openCatalogSearch(it) {
            this.catalogModalItem = it;
            this.catalogQuery = it.codigo_ref || (it.modelo ? it.modelo.split(' ').slice(0, 2).join(' ') : '');
            this.catalogResults = [];
            this.$nextTick(() => {
                if (this.$refs.catalogSearchInput) this.$refs.catalogSearchInput.focus();
                if (this.catalogQuery.length >= 2) this.doCatalogSearch();
            });
        },

        async doCatalogSearch() {
            if (this.catalogQuery.trim().length < 2) {
                this.catalogResults = [];
                return;
            }
            this.catalogSearching = true;
            try {
                const res = await fetch(`{{ route('admin.melissa-grade.catalog.search') }}?q=${encodeURIComponent(this.catalogQuery)}`);
                const data = await res.json();
                this.catalogResults = data.items || [];
            } finally {
                this.catalogSearching = false;
            }
        },

        pickFromCatalog(c) {
            const it = this.catalogModalItem;
            if (!it) return;
            it.catalog_item_id = c.id;
            it.modelo = c.modelo || '';
            it.codigo_ref = c.codigo_ref || '';
            it.cor = c.cor || '';
            it.preco_site = c.preco_site || 0;
            it.product_url = c.product_url || '';
            it.matched_image_url = c.display_image_url || '';
            it.match_source = 'manual';
            it.match_confidence = 100;
            it.confirmado = true;
            this.catalogModalItem = null;
            this.saveItem(it);
        },

        async runLens(it) {
            it.lens_loading = true;
            this.toastMsg = '';
            try {
                const res = await fetch(`/admin/melissa-grade/item/${it.id}/lens`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                });
                const data = await res.json();
                if (data.ok && data.results && data.results.length > 0) {
                    const top = data.results[0];
                    it.modelo = top.modelo || it.modelo;
                    it.codigo_ref = top.codigo_ref || it.codigo_ref;
                    it.preco_site = top.preco_site || it.preco_site;
                    it.product_url = top.product_url || it.product_url;
                    it.matched_image_url = top.image_url || it.matched_image_url;
                    it.match_source = 'google_lens';
                    it.match_confidence = 85;
                    this.saveItem(it);
                    this.toastError = false;
                    this.toastMsg = `Google Lens retornou: ${top.modelo}`;
                } else {
                    this.toastError = true;
                    this.toastMsg = data.error || 'Nenhum resultado encontrado no Google Lens.';
                }
            } finally {
                it.lens_loading = false;
            }
        },

        async memorizeAll() {
            this.memorizing = true;
            this.toastMsg = '';
            this.toastError = false;
            try {
                const res = await fetch("{{ route('admin.melissa-grade.memorize', $batch) }}", {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    this.toastError = true;
                    this.toastMsg = data.message || 'Erro ao memorizar.';
                } else {
                    this.toastMsg = data.message;
                    this.items.forEach(i => { if (i.modelo) { i.memorizado = true; i.confirmado = true; } });
                }
            } catch (e) {
                this.toastError = true;
                this.toastMsg = 'Erro de rede: ' + e.message;
            } finally {
                this.memorizing = false;
            }
        },

        async exportGoogleSheets() {
            this.exportingSheets = true;
            this.toastMsg = '';
            this.toastError = false;
            try {
                const res = await fetch("{{ route('admin.melissa-grade.export.sheets', $batch) }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        google_sheet_url: this.sheetUrl,
                        tab_name: this.sheetTab,
                    }),
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    this.toastError = true;
                    this.toastMsg = data.message || 'Erro ao enviar para o Google Sheets.';
                } else {
                    this.showSheetsModal = false;
                    this.toastMsg = data.message;
                }
            } catch (e) {
                this.toastError = true;
                this.toastMsg = 'Erro de rede: ' + e.message;
            } finally {
                this.exportingSheets = false;
            }
        },
    };
}
</script>
@endsection
