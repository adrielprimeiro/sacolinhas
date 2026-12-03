@extends('layouts.app')

@section('title', isset($avaliacao) ? 'Editar Avaliação' : 'Nova Avaliação')

@section('content')
<style>
  #user_list .user-item.active { background: #eff6ff; }
</style>

<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
    {{-- Breadcrumbs --}}
    <div class="mb-6">
        <nav class="flex" aria-label="Breadcrumb">
            <ol class="inline-flex items-center space-x-1 md:space-x-3">
                <li class="inline-flex items-center">
                    <a href="{{ route('admin.avaliacoes.index') }}" class="text-gray-700 hover:text-blue-600 inline-flex items-center text-sm font-medium">
                        Avaliações de Desapegos
                    </a>
                </li>
                <li>
                    <div class="flex items-center">
                        <i class="fas fa-chevron-right text-gray-400 text-xs mx-2"></i>
                        <span class="text-gray-500 text-sm font-medium">{{ isset($avaliacao) ? 'Editar' : 'Nova' }}</span>
                    </div>
                </li>
            </ol>
        </nav>
    </div>

    {{-- Alertas de Erro / Validação --}}
    @if (session('error'))
        <div class="mb-4 bg-red-50 border-l-4 border-red-500 p-4 rounded text-sm text-red-700 shadow-sm">
            <div class="font-bold flex items-center gap-1.5 mb-1 text-red-800">
                <i class="fas fa-exclamation-circle"></i> Atenção
            </div>
            <div>{{ session('error') }}</div>
        </div>
    @endif

    @if ($errors->any())
        <div class="mb-4 bg-red-50 border-l-4 border-red-500 p-4 rounded text-sm text-red-700 shadow-sm">
            <div class="font-bold flex items-center gap-1.5 mb-1 text-red-800">
                <i class="fas fa-exclamation-triangle"></i> Não foi possível salvar o lote. Corrija os detalhes abaixo:
            </div>
            <ul class="list-disc list-inside text-xs space-y-1 mt-1 text-red-600">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <script>
        window.avaliacaoConfig = {
            categorias: @json($categorias),
            marcas: @json($marcas),
            parceiros: @json($parceiros ?? []),
            editingAvaliacao: @json(isset($avaliacao) ? $avaliacao : null),
            editingItems: @json(isset($avaliacao) ? $avaliacao->items : []),
            oldItemsJson: @json(old('items_json', '')),
            oldFornecedorId: @json(old('fornecedor_id', '')),
            oldTipoCliente: @json(old('tipo_cliente', '')),
            oldTipoCompra: @json(old('tipo_compra', '')),
            oldPrefixoCodigo: @json(old('prefixo_codigo', '')),
            oldParceiroId: @json(old('parceiro_id', '')),
            oldTaxaCadastroPeca: @json(old('taxa_cadastro_peca', '')),
            oldComissaoParceiroPorcentagem: @json(old('comissao_parceiro_porcentagem', '')),
            oldFrete: @json(old('frete', '')),
            oldObservacoes: @json(old('observacoes', ''))
        };
    </script>

    {{-- Card Principal (Padrão de Layout de Pedidos) --}}
    <div class="bg-white shadow-lg rounded-lg p-4"
         id="evaluation-container"
         x-data="evaluationForm(window.avaliacaoConfig)"
         @user-selected.window="onUserSelected($event.detail)">
        
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 mb-4 pb-2 border-b border-gray-100">
            <h1 class="text-2xl sm:text-3xl font-semibold text-gray-800">
                {{ isset($avaliacao) ? 'Editar Lote de Avaliação #' . str_pad($avaliacao->id, 5, '0', STR_PAD_LEFT) : 'Nova Avaliação (Entrada)' }}
            </h1>

            {{-- Indicador visual de salvamento e recuperação --}}
            <div class="flex items-center gap-3 text-xs">
                <span x-show="isSavingSilently" class="text-blue-600 font-medium inline-flex items-center gap-1.5">
                    <i class="fas fa-spinner fa-spin"></i> Salvando rascunho...
                </span>
                <span x-show="!isSavingSilently && lastSavedAt" class="text-emerald-700 font-medium inline-flex items-center gap-1.5 bg-emerald-50 px-2 py-1 rounded">
                    <i class="fas fa-check-circle text-emerald-600"></i> Salvo às <span x-text="lastSavedAt"></span>
                </span>
                <div x-show="hasRestoredLocalDraft" x-cloak class="bg-amber-100 text-amber-900 px-2.5 py-1 rounded font-medium flex items-center gap-1.5">
                    <i class="fas fa-history text-amber-700"></i> Rascunho recuperado
                    <button type="button" @click="clearLocalDraft()" class="underline text-amber-900 font-bold ml-1 hover:text-red-700" title="Apagar rascunho recuperado">Limpar</button>
                </div>
            </div>
        </div>

        <form action="{{ isset($avaliacao) ? route('admin.avaliacoes.update', $avaliacao) : route('admin.avaliacoes.store') }}" method="POST" id="evaluation-form" @submit="onSubmit($event)">
            @csrf
            @if (isset($avaliacao))
                @method('PUT')
            @endif

            {{-- Grid de Informações Principais --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                {{-- Fornecedor / Cliente (Busca Autocomplete idêntica a Pedidos) --}}
                @php
                    $oldUserText = '';
                    if (isset($avaliacao)) {
                        if ($avaliacao->pessoa) {
                            $oldUserText = $avaliacao->pessoa->nome . ' (Fornecedor)';
                        } else if ($avaliacao->user) {
                            $oldUserText = $avaliacao->user->name;
                            if ($avaliacao->user->apelido) {
                                $oldUserText .= ' (' . $avaliacao->user->apelido . ')';
                            }
                        }
                    } elseif (old('fornecedor_id')) {
                        $rawOld = old('fornecedor_id');
                        if (str_starts_with($rawOld, 'user_')) {
                            $u = \App\Models\User::find(str_replace('user_', '', $rawOld));
                            if ($u) $oldUserText = $u->name . ($u->apelido ? ' (' . $u->apelido . ')' : '');
                        } elseif (str_starts_with($rawOld, 'pessoa_')) {
                            $p = \App\Models\Pessoa::find(str_replace('pessoa_', '', $rawOld));
                            if ($p) $oldUserText = $p->nome . ' (Fornecedor)';
                        }
                    }
                @endphp
                <div class="relative">
                    <label for="user_search" class="block text-sm font-medium text-gray-700 mb-1">Fornecedor / Cliente <span class="text-red-500">*</span></label>
                    <input id="user_search" type="text" autofocus
                           class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm"
                           placeholder="Digite nome ou e-mail..."
                           autocomplete="off"
                           value="{{ $oldUserText }}">
                    <input type="hidden" name="fornecedor_id" id="fornecedor_id_hidden" :value="fornecedorId">
                    <div id="user_list" class="absolute left-0 right-0 mt-1 bg-white border border-gray-200 rounded-md shadow-lg hidden overflow-auto" style="max-height: 260px; z-index: 9999;"></div>
                </div>

                {{-- Status de Adesão --}}
                <div>
                    <label for="tipo_cliente" class="block text-sm font-medium text-gray-700 mb-1">Status de Adesão <span class="text-red-500">*</span></label>
                    <select id="tipo_cliente" x-model="tipoCliente" disabled
                            class="mt-1 block w-full border border-gray-300 bg-gray-50 text-gray-500 cursor-not-allowed rounded-md shadow-sm py-2 px-3 sm:text-sm">
                        <option value="fora_clube">Fora do Clube (Regra Geral)</option>
                        <option value="clube">Do Clube (Clube de Assinatura)</option>
                    </select>
                    <input type="hidden" name="tipo_cliente" :value="tipoCliente">
                </div>

                {{-- Tipo de Entrada (Regime) --}}
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label for="tipo_compra" class="block text-sm font-medium text-gray-700">Tipo de Entrada (Regime) <span class="text-red-500">*</span></label>
                        <span x-show="isParceiroPreConfigured" x-cloak class="text-[11px] font-bold text-indigo-700 bg-indigo-50 border border-indigo-200 px-2 py-0.5 rounded">
                            <i class="fas fa-lock mr-1 text-indigo-600"></i> Regime Parceria Travado
                        </span>
                    </div>
                    <select name="tipo_compra" id="tipo_compra" x-model="tipoCompra" @change="recalculateAll()"
                            :disabled="isParceiroPreConfigured"
                            :class="isParceiroPreConfigured ? 'bg-gray-100 text-gray-800 cursor-not-allowed font-semibold' : 'bg-white text-gray-900'"
                            class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm">
                        <option value="avaliados">Avaliados (Avaliação e Precificação de Desapegos)</option>
                        <option value="direta">Compra Direta (Multiplica pelo Markup Contábil)</option>
                        <option value="parceria">Parceria / Consignação (Peças de Brechós Parceiros)</option>
                    </select>
                    <template x-if="isParceiroPreConfigured">
                        <input type="hidden" name="tipo_compra" value="parceria">
                    </template>
                </div>

                {{-- Custo de Frete --}}
                <div x-show="tipoCompra !== 'parceria'">
                    <label for="frete_display" class="block text-sm font-medium text-gray-700 mb-1">Custo de Frete Total (R$)</label>
                    <input type="text" id="frete_display" x-model="freteRaw" 
                           @input="updateFrete()"
                           @blur="formatFrete()"
                           class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm"
                           placeholder="0,00">
                    <input type="hidden" name="frete" :value="frete">
                </div>

                {{-- Configurações de Parceria / Consignação --}}
                @if (isset($avaliacao))
                    {{-- Em Editar Lote: Informações da Parceria em texto simples sem ocupar o espaço do card --}}
                    <div x-show="tipoCompra === 'parceria'" x-cloak class="md:col-span-2 bg-indigo-50/70 border border-indigo-200/80 rounded-lg px-4 py-2.5 text-xs text-gray-700 flex flex-wrap items-center justify-between gap-y-2 gap-x-4">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="inline-flex items-center gap-1.5 font-bold text-indigo-900">
                                <i class="fas fa-handshake text-indigo-600"></i> Parceria / Consignação:
                                <strong class="text-indigo-950 font-black" x-text="parceiroPreConfiguredNome || (parceiros.find(p => p.id == parceiroId)?.nome) || '{{ $avaliacao->parceiro->nome ?? 'Parceiro' }}'"></strong>
                            </span>
                            <span class="text-gray-300">|</span>
                            <span><strong>Prefixo SKU:</strong> <span class="font-mono font-bold text-indigo-800" x-text="prefixoCodigo || '{{ $avaliacao->prefixo_codigo ?? 'PAR' }}'"></span></span>
                            <span class="text-gray-300">|</span>
                            <span><strong>Taxa Cadastro:</strong> R$ <span x-text="taxaCadastroPecaRaw || '{{ number_format((float)($avaliacao->taxa_cadastro_peca ?: 0), 2, ',', '.') }}'"></span>/peça</span>
                            <span class="text-gray-300">|</span>
                            <span><strong>Comissão Mania:</strong> <span class="font-bold text-gray-900" x-text="comissaoParceiroPorcentagem || '{{ number_format((float)($avaliacao->comissao_parceiro_porcentagem ?: 20), 1, ',', '.') }}'"></span>% sobre a venda</span>
                        </div>
                        <span class="inline-flex items-center gap-1 text-[11px] font-bold text-indigo-700">
                            <i class="fas fa-lock text-[10px]"></i> Condições do Parceiro
                        </span>

                        {{-- Hidden inputs para manter a submissão dos dados intacta --}}
                        <input type="hidden" name="parceiro_id" :value="parceiroId">
                        <input type="hidden" name="prefixo_codigo" :value="prefixoCodigo">
                        <input type="hidden" name="taxa_cadastro_peca" :value="taxaCadastroPeca">
                        <input type="hidden" name="comissao_parceiro_porcentagem" :value="comissaoParceiroPorcentagem">
                    </div>
                @else
                    {{-- Em Nova Avaliação: Card de Configuração quando criar novo lote --}}
                    <div x-show="tipoCompra === 'parceria'" x-cloak class="md:col-span-2 transition-all">
                        {{-- Se o parceiro já foi pré-vinculado pelo fornecedor selecionado, exibe em texto simples compacto --}}
                        <template x-if="isParceiroPreConfigured">
                            <div class="bg-indigo-50/70 border border-indigo-200/80 rounded-lg px-4 py-2.5 text-xs text-gray-700 flex flex-wrap items-center justify-between gap-y-2 gap-x-4">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span class="inline-flex items-center gap-1.5 font-bold text-indigo-900">
                                        <i class="fas fa-handshake text-indigo-600"></i> Parceria / Consignação:
                                        <strong class="text-indigo-950 font-black" x-text="parceiroPreConfiguredNome"></strong>
                                    </span>
                                    <span class="text-gray-300">|</span>
                                    <span><strong>Prefixo SKU:</strong> <span class="font-mono font-bold text-indigo-800" x-text="prefixoCodigo || 'PAR'"></span></span>
                                    <span class="text-gray-300">|</span>
                                    <span><strong>Taxa Cadastro:</strong> R$ <span x-text="taxaCadastroPecaRaw || '0,00'"></span>/peça</span>
                                    <span class="text-gray-300">|</span>
                                    <span><strong>Comissão Mania:</strong> <span class="font-bold text-gray-900" x-text="comissaoParceiroPorcentagem || 20"></span>% sobre a venda</span>
                                </div>
                                <span class="inline-flex items-center gap-1 text-[11px] font-bold text-indigo-700">
                                    <i class="fas fa-lock text-[10px]"></i> Condições do Parceiro
                                </span>
                                <input type="hidden" name="parceiro_id" :value="parceiroId">
                                <input type="hidden" name="prefixo_codigo" :value="prefixoCodigo">
                                <input type="hidden" name="taxa_cadastro_peca" :value="taxaCadastroPeca">
                                <input type="hidden" name="comissao_parceiro_porcentagem" :value="comissaoParceiroPorcentagem">
                            </div>
                        </template>

                        {{-- Se não for pré-vinculado, exibe os campos para seleção do parceiro --}}
                        <template x-if="!isParceiroPreConfigured">
                            <div class="bg-indigo-50 border border-indigo-200 rounded-lg p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2 mb-3 pb-2 border-b border-indigo-200">
                                    <div class="flex items-center gap-2 text-indigo-900 font-bold text-sm">
                                        <i class="fas fa-handshake text-indigo-600"></i> Configuração da Parceria & Consignação
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4 text-xs">
                                    <div>
                                        <label class="block font-medium text-gray-700 mb-1">Brechó Parceiro <span class="text-red-500">*</span></label>
                                        <select name="parceiro_id" x-model="parceiroId" @change="onParceiroChange()"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-2 px-2.5 text-xs focus:ring-indigo-500 focus:border-indigo-500 font-medium bg-white text-gray-900">
                                            <option value="">Selecione o Parceiro...</option>
                                            <template x-for="p in parceiros" :key="p.id">
                                                <option :value="p.id" x-text="p.nome" :selected="p.id == parceiroId"></option>
                                            </template>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block font-medium text-gray-700 mb-1">Prefixo do Código (SKU)</label>
                                        <input type="text" name="prefixo_codigo" x-model="prefixoCodigo" maxlength="6"
                                               placeholder="Ex: TCB, BDM"
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-2 px-2.5 uppercase text-xs focus:ring-indigo-500 focus:border-indigo-500 bg-white text-gray-900 font-bold">
                                        <span class="text-[10px] text-gray-500" x-text="'Ex: ' + (prefixoCodigo || 'PAR') + '-00089-001'"></span>
                                    </div>
                                    <div>
                                        <label class="block font-medium text-gray-700 mb-1">Taxa Cadastro / Peça (R$)</label>
                                        <input type="text" x-model="taxaCadastroPecaRaw" @input="updateTaxaCadastro()" @blur="formatTaxaCadastro()"
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-2 px-2.5 text-xs focus:ring-indigo-500 focus:border-indigo-500 bg-white text-gray-900 font-medium">
                                        <input type="hidden" name="taxa_cadastro_peca" :value="taxaCadastroPeca">
                                        <span class="text-[10px] text-gray-500">Custo de catalogação acordado</span>
                                    </div>
                                    <div>
                                        <label class="block font-medium text-gray-700 mb-1">Comissão da Mania (%)</label>
                                        <input type="number" step="0.5" min="0" max="100" name="comissao_parceiro_porcentagem" 
                                               x-model="comissaoParceiroPorcentagem" @input="recalculateAll()"
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-2 px-2.5 text-xs focus:ring-indigo-500 focus:border-indigo-500 bg-white text-gray-900 font-medium">
                                        <span class="text-[10px] text-gray-500">% sobre venda (Mania)</span>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                @endif
            </div>

            {{-- Observações --}}
            <div class="mb-6">
                <label for="avaliacao_observacoes" class="block text-sm font-medium text-gray-700 mb-1">Observações do Lote</label>
                <textarea name="observacoes" id="avaliacao_observacoes" x-model="observacoes" rows="2"
                          class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm"
                          placeholder="Detalhes adicionais (marcas, defeitos, observações gerais)..."></textarea>
            </div>

            {{-- Grid de Itens --}}
            <div class="bg-white border border-gray-200 rounded-lg p-4 mb-4 shadow-sm">
                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3 mb-4 pb-3 border-b border-gray-100">
                    <div class="flex items-center gap-2.5">
                        <h2 class="text-xl font-semibold text-gray-800 flex items-center gap-2">
                            <i class="fas fa-tshirt text-blue-500"></i> Peças para Avaliação
                        </h2>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold bg-blue-50 text-blue-800 border border-blue-200"
                              x-text="items.filter(i => i.nome && i.nome.trim()).length + ' peça(s)'"></span>
                    </div>

                    @if(!auth()->check() || !auth()->user()->isBrechoParceiro())
                    {{-- Campo Leitor de QR Code para Importação Rápida de Peças (Exclusivo Taco Balaio) --}}
                    <div x-show="isTacoBalaioSelected()" x-cloak
                         style="background-color: #eef2ff; border: 1px solid #c7d2fe;"
                         class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 rounded-lg p-2">
                        <div class="relative flex-1 sm:w-72">
                            <div class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none">
                                <i class="fas fa-qrcode text-sm" style="color: #4338ca;"></i>
                            </div>
                            <input type="text"
                                   id="qr-import-input"
                                   x-model="qrImportCode"
                                   @keydown.enter.prevent="importByQrCode()"
                                   placeholder="Ler QR Code / código Taco Balaio..."
                                   autocomplete="off"
                                   style="background-color: #ffffff; color: #111827; border: 1px solid #818cf8;"
                                   class="block w-full pl-8 pr-8 py-1.5 text-xs font-semibold rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                            <button type="button"
                                    x-show="qrImportCode && !isImportingQr"
                                    x-cloak
                                    @click="qrImportCode = ''; $nextTick(() => document.getElementById('qr-import-input')?.focus())"
                                    style="color: #6b7280; background: transparent;"
                                    class="absolute inset-y-0 right-0 pr-2 flex items-center"
                                    title="Limpar campo">
                                <i class="fas fa-times text-xs"></i>
                            </button>
                            <div x-show="isImportingQr" x-cloak class="absolute inset-y-0 right-0 pr-2.5 flex items-center pointer-events-none" style="color: #4338ca;">
                                <i class="fas fa-spinner fa-spin text-xs"></i>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                    @click="importByQrCode()"
                                    :disabled="isImportingQr || !qrImportCode.trim()"
                                    style="background-color: #4338ca; color: #ffffff; border: 1px solid #3730a3;"
                                    class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-bold disabled:opacity-50 disabled:cursor-not-allowed rounded-md shadow-sm transition whitespace-nowrap">
                                <i class="fas fa-file-import" style="color: #ffffff;"></i>
                                <span>Importar</span>
                            </button>
                            <button type="button"
                                    @click="openQrCameraModal()"
                                    title="Abrir câmera para ler QR Code da etiqueta"
                                    style="background-color: #ffffff; color: #1e293b; border: 1.5px solid #475569;"
                                    class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-bold rounded-md shadow-sm transition whitespace-nowrap">
                                <i class="fas fa-camera" style="color: #1e293b;"></i>
                                <span>Câmera</span>
                            </button>
                        </div>
                    </div>
                    @endif
                </div>

                @if(!auth()->check() || !auth()->user()->isBrechoParceiro())
                {{-- Feedback Visual da Importação por QR Code --}}
                <div x-show="isTacoBalaioSelected() && qrImportFeedback.message" x-cloak
                     :style="qrImportFeedback.type === 'success'
                        ? 'background-color: #ecfdf5; border: 1px solid #6ee7b7; color: #064e3b;'
                        : (qrImportFeedback.type === 'warning'
                            ? 'background-color: #fffbeb; border: 1px solid #fcd34d; color: #78350f;'
                            : 'background-color: #fef2f2; border: 1px solid #fca5a5; color: #7f1d1d;')"
                     class="mb-3 px-3 py-2 rounded-lg text-xs font-semibold flex items-center justify-between gap-2 shadow-sm">
                    <div class="flex items-center gap-2">
                        <i class="fas"
                           :class="{
                              'fa-check-circle': qrImportFeedback.type === 'success',
                              'fa-exclamation-triangle': qrImportFeedback.type === 'warning',
                              'fa-times-circle': qrImportFeedback.type === 'error'
                           }"
                           :style="qrImportFeedback.type === 'success' ? 'color: #059669;' : (qrImportFeedback.type === 'warning' ? 'color: #d97706;' : 'color: #dc2626;')"></i>
                        <span x-text="qrImportFeedback.message"></span>
                    </div>
                    <button type="button" @click="qrImportFeedback.message = ''" style="background: transparent; color: inherit;" class="opacity-70 hover:opacity-100 px-1">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                @endif

                <div class="overflow-x-auto pb-36">
                    <table class="min-w-full table-fixed divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-gray-600 text-[10px] uppercase font-bold tracking-wider">
                            <tr>
                                <th class="px-1 py-3 text-left" style="width: 28%;">Categoria / Nome</th>
                                <th class="px-1 py-3 text-center" style="width: 28%;">Marca</th>
                                <th class="px-1 py-3 text-center" style="width: 6%;" x-show="tipoCompra === 'avaliados'">Conserv.</th>
                                <th class="px-1 py-3 text-center" style="width: 3%;" x-show="tipoCompra === 'avaliados'">Curadoria</th>
                                <th class="px-1 py-3 text-center" style="width: 5%;" x-show="tipoCompra === 'avaliados'">Local</th>
                                <th class="px-1 py-3 text-center" style="width: 9%;">Cor / Tam</th>
                                <th class="px-1 py-3 text-center" style="width: 8%;" x-show="tipoCompra === 'avaliados'">Preço Base</th>
                                <th class="px-1 py-3 text-center" style="width: 8%;" x-show="tipoCompra === 'direta'">Custo</th>
                                <th class="px-1 py-3 text-left pl-4" style="width: 13%;">Preço Venda / Repasse</th>
                                <th class="px-1 py-3 text-center w-12"></th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <template x-for="(item, index) in items" :key="index">
                                <tr class="hover:bg-gray-50">
                                     {{-- Categoria e Nome --}}
                                     <td class="px-1 py-2 align-top" style="width: 28%;">
                                         <div class="relative mb-2" @click.away="item.showCatDropdown = false">
                                             <!-- Campo de busca -->
                                             <div class="relative">
                                                 <input 
                                                     type="text" 
                                                     placeholder="Pesquisar categoria..." 
                                                     x-model="item.catSearch"
                                                     @focus="item.showCatDropdown = true; item.activeCatIndex = 0; $el.select();"
                                                     @input="item.showCatDropdown = true; item.categoria_id = ''; item.activeCatIndex = 0;"
                                                     @keydown.arrow-down.prevent="item.activeCatIndex = Math.min((getFilteredCategorias(item).length || 1) - 1, (item.activeCatIndex ?? 0) + 1)"
                                                     @keydown.arrow-up.prevent="item.activeCatIndex = Math.max(0, (item.activeCatIndex ?? 0) - 1)"
                                                     @keydown.enter.prevent="if (item.showCatDropdown && getFilteredCategorias(item).length > 0) { selectCategory(item, getFilteredCategorias(item)[item.activeCatIndex ?? 0], index); }"
                                                     class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 pl-2.5 pr-8 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs"
                                                 >
                                                 <div class="absolute inset-y-0 right-0 pr-2.5 flex items-center pointer-events-none text-gray-400">
                                                     <i class="fas fa-search text-[10px]"></i>
                                                 </div>
                                             </div>
                                             
                                             <!-- Campo ID oculto -->
                                             <input type="hidden"  :value="item.categoria_id">

                                             <!-- Dropdown flutuante de categorias -->
                                             <div 
                                                 x-show="item.showCatDropdown" 
                                                 x-cloak
                                                 class="absolute z-30 mt-1 w-full bg-white shadow-xl max-h-48 rounded-md py-1 text-xs ring-1 ring-black ring-opacity-5 overflow-auto focus:outline-none border border-gray-200"
                                             >
                                                 <template x-for="(cat, catIdx) in getFilteredCategorias(item)" :key="cat.id">
                                                     <button 
                                                         type="button"
                                                         @click="selectCategory(item, cat, index)"
                                                         :class="item.activeCatIndex === catIdx ? 'bg-blue-50 text-blue-900' : 'text-gray-900'"
                                                         class="w-full text-left px-3 py-1.5 hover:bg-indigo-50 focus:bg-indigo-50 transition-colors border-b border-gray-100 flex justify-between items-center gap-2"
                                                     >
                                                         <span class="font-semibold text-gray-700" x-html="item.catSearch ? cat.path : cat.formatted_name"></span>
                                                         <span class="text-[10px] text-gray-400 font-medium" x-text="`R$ ${parseFloat(cat.preco_base).toFixed(2)}`"></span>
                                                     </button>
                                                 </template>
                                                 <div x-show="getFilteredCategorias(item).length === 0" class="px-3 py-2 text-gray-400 text-center font-medium">
                                                     Nenhuma categoria encontrada
                                                 </div>
                                             </div>
                                         </div>
                                         
                                         <!-- Nome customizado do Item -->
                                         <input type="text" :id="`item-nome-${index}`"  x-model="item.nome" required placeholder="Nome/Descrição do item..."
                                                @keydown.enter.prevent="document.getElementById('item-brand-search-' + index)?.focus()"
                                                @blur="item.nome = capitalizeWords(item.nome)"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-2.5 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs">
                                         <div x-show="item.source_codigo" x-cloak class="mt-1 flex items-center gap-1.5 text-[10px]">
                                             <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-800 border border-indigo-200 font-mono font-bold">
                                                 <i class="fas fa-qrcode text-[9px] text-indigo-600"></i>
                                                 <span x-text="item.source_codigo"></span>
                                             </span>
                                             <span class="text-gray-500 truncate" x-show="item.source_brecho_nome" x-text="item.source_brecho_nome"></span>
                                         </div>
                                     </td>

                                     {{-- Marca --}}
                                     <td class="px-1 py-2 align-top" style="width: 28%;">
                                         <div class="relative mb-2" @click.away="item.showBrandDropdown = false">
                                             <!-- Campo de busca -->
                                             <div class="relative">
                                                 <input 
                                                     :id="`item-brand-search-${index}`"
                                                     type="text" 
                                                     placeholder="Pesquisar marca..." 
                                                     x-model="item.brandSearch"
                                                     @focus="item.showBrandDropdown = true; item.activeBrandIndex = 0; $el.select();"
                                                     @input="item.showBrandDropdown = true; item.marca_id = ''; item.activeBrandIndex = 0;"
                                                     @keydown.arrow-down.prevent="item.activeBrandIndex = Math.min((getFilteredMarcas(item).length || 1) - 1, (item.activeBrandIndex ?? 0) + 1)"
                                                     @keydown.arrow-up.prevent="item.activeBrandIndex = Math.max(0, (item.activeBrandIndex ?? 0) - 1)"
                                                     @keydown.enter.prevent="if (item.showBrandDropdown && getFilteredMarcas(item).length > 0) { selectBrand(item, getFilteredMarcas(item)[item.activeBrandIndex ?? 0], index); }"
                                                     class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 pl-2.5 pr-8 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs"
                                                     autocomplete="off"
                                                 >
                                                 <div class="absolute inset-y-0 right-0 pr-2.5 flex items-center pointer-events-none text-gray-400">
                                                     <i class="fas fa-search text-[10px]"></i>
                                                 </div>
                                             </div>
                                             
                                             <!-- Campo ID oculto -->
                                             <input type="hidden"  :value="item.marca_id">

                                             <!-- Dropdown flutuante de marcas -->
                                             <div 
                                                 x-show="item.showBrandDropdown" 
                                                 x-cloak
                                                 class="absolute left-0 right-0 z-30 mt-1 bg-white shadow-xl max-h-48 rounded-md py-1 text-xs ring-1 ring-black ring-opacity-5 overflow-auto focus:outline-none border border-gray-200"
                                             >
                                                 <template x-for="(brand, bIdx) in getFilteredMarcas(item)" :key="brand.id">
                                                     <button 
                                                         type="button"
                                                         @click="selectBrand(item, brand, index)"
                                                         :class="item.activeBrandIndex === bIdx ? 'bg-blue-50 text-blue-900' : 'text-gray-900'"
                                                         class="w-full text-left px-3 py-1.5 hover:bg-indigo-50 focus:bg-indigo-50 transition-colors border-b border-gray-100 flex justify-between items-center gap-2"
                                                     >
                                                         <span class="font-semibold text-gray-700" x-text="brand.nome"></span>
                                                         <span class="text-[10px] text-gray-400 font-medium" x-text="`(${parseInt(brand.porcentagem_valor)}%)`"></span>
                                                     </button>
                                                 </template>
                                                 <div x-show="getFilteredMarcas(item).length === 0" class="px-3 py-2 text-center font-medium">
                                                     <span class="text-gray-400 block mb-2">Nenhuma marca encontrada</span>
                                                     <button type="button" @click="openNovaMarcaModal(item, index)" class="text-blue-600 text-xs font-bold hover:underline">
                                                         + Adicionar Nova Marca
                                                     </button>
                                                 </div>
                                             </div>
                                         </div>
                                         
                                         <!-- Nome textual da Marca selecionada/customizada -->
                                         <input type="text" :id="`item-marca-text-${index}`"  x-model="item.marca" required placeholder="Marca..."
                                                readonly tabindex="-1"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-2.5 bg-gray-100 cursor-not-allowed text-xs">
                                     </td>

                                    {{-- Conservação --}}
                                    <td class="px-1 py-2 text-center align-top" style="width: 6%;" x-show="tipoCompra === 'avaliados'">
                                        <select  x-model="item.estado" @change="recalculateItem(item)"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-1 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs text-center">
                                            <option value="Novo">Novo</option>
                                            <option value="Seminovo">Seminovo</option>
                                            <option value="Usado">Usado</option>
                                        </select>
                                    </td>

                                    {{-- Curadoria --}}
                                    <td class="px-1 py-2 text-center align-top" style="width: 3%;" x-show="tipoCompra === 'avaliados'">
                                        <select  x-model="item.nota_curadoria" 
                                                @change="recalculateItem(item)"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-1 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs text-center">
                                            <template x-for="n in 10">
                                                <option :value="n" x-text="n" :selected="item.nota_curadoria == n"></option>
                                            </template>
                                        </select>
                                    </td>

                                    {{-- Local --}}
                                    <td class="px-1 py-2 text-center align-top" style="width: 5%;" x-show="tipoCompra === 'avaliados'">
                                        <select  x-model="item.motivo_curadoria"
                                                class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-1 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs text-center">
                                            <option value="Cadastro">Cadastro</option>
                                            <option value="Lavação">Lavação</option>
                                            <option value="Bolinha">Bolinha</option>
                                            <option value="Limpeza">Limpeza</option>
                                        </select>
                                    </td>

                                    {{-- Cor / Tam --}}
                                    <td class="px-1 py-2 align-top" style="width: 9%;">
                                        <input type="text"  x-model="item.cor" placeholder="Cor"
                                               @blur="item.cor = capitalizeWords(item.cor)"
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-2 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs mb-2">
                                        <input type="text"  x-model="item.tamanho" placeholder="Tam"
                                               @blur="item.tamanho = (item.tamanho || '').toUpperCase().trim()"
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-2 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs">
                                    </td>

                                    {{-- Preço Base --}}
                                    <td class="px-1 py-2 text-center align-top" style="width: 8%;">
                                        <input type="text" x-model="item.preco_base_raw" 
                                               @input="normalizePrecoBase(item); recalculateItem(item);"
                                               @blur="formatPrecoBaseRaw(item);"
                                               @keydown="onPrecoBaseKeyDown($event)"
                                               required
                                               class="block w-full border border-gray-300 rounded-md shadow-sm py-1.5 px-2.5 focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-xs text-center">
                                        <input type="hidden"  :value="item.preco_base">
                                        <input type="hidden"  :value="item.is_fixed_price ? 1 : 0">
                                    </td>

                                    {{-- Resultados --}}
                                    <td class="px-1 py-2 text-left pl-4 text-xs whitespace-nowrap align-top" style="width: 13%;">
                                        <div class="font-bold text-gray-900 flex items-center h-5">
                                            <span>Venda: R$&nbsp;</span>
                                            <input type="number" step="0.01" min="0" 
                                                   class="w-16 px-1 py-0 text-xs font-bold text-gray-900 border border-gray-300 rounded shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-right h-5" 
                                                   x-model="item.preco_venda" 
                                                   @input="item.venda_editada = true; recalculateItem(item, true)">
                                        </div>
                                        <div class="text-[10px] text-gray-500 mt-0.5" x-show="tipoCompra === 'avaliados'">
                                            Taxa Curad: <span x-text="formatCurrency(item.taxa_curadoria)"></span>
                                        </div>
                                        <template x-if="tipoCompra === 'parceria'">
                                            <div class="text-[11px] text-indigo-700 font-bold mt-0.5">
                                                Repasse: <span x-text="formatCurrency(item.payout_dinheiro)"></span>
                                            </div>
                                        </template>
                                        <template x-if="tipoCompra !== 'parceria'">
                                            <div>
                                                <div class="text-[10px] text-blue-600 font-semibold mt-0.5">
                                                    Crédito: <span x-text="formatCurrency(item.payout_credito)"></span>
                                                </div>
                                                <div class="text-[10px] text-green-600 font-semibold">
                                                    Dinheiro: <span x-text="formatCurrency(item.payout_dinheiro)"></span>
                                                </div>
                                            </div>
                                        </template>
                                    </td>

                                    {{-- Ações --}}
                                    <td class="px-1 py-2 text-center align-top whitespace-nowrap">
                                        <button type="button" @click="duplicateItem(index)" title="Duplicar Peça"
                                                class="text-blue-500 hover:text-blue-700 transition-colors w-8 h-8 rounded-lg hover:bg-blue-50 inline-flex items-center justify-center border border-transparent hover:border-blue-100">
                                            <i class="far fa-copy text-xs"></i>
                                        </button>
                                        <button type="button" @click="removeItem(index)" title="Remover Peça"
                                                class="text-red-500 hover:text-red-700 transition-colors w-8 h-8 rounded-lg hover:bg-red-50 inline-flex items-center justify-center border border-transparent hover:border-red-100">
                                            <i class="far fa-trash-alt text-xs"></i>
                                        </button>
                                    </td>
                                </tr>
                              </template>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="9" class="px-1 py-4">
                                    <button type="button" id="btn-add-item" @click="addItem(true)"
                                            :disabled="!canAddItem()"
                                            :class="!canAddItem() ? 'bg-gray-300 text-gray-400 cursor-not-allowed' : 'bg-blue-600 hover:bg-blue-700 text-white'"
                                            class="w-full text-sm font-bold py-2.5 px-4 rounded-lg shadow border border-transparent transition duration-200 flex justify-center items-center gap-2">
                                        <i class="fas fa-plus"></i> Adicionar Peça
                                    </button>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            {{-- Resumo e Totais --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 items-end bg-gray-50 rounded-lg p-6 border border-gray-100 mb-6">
                <div>
                    <h3 class="text-sm font-bold text-gray-500 uppercase tracking-wider mb-2">Totais Estimados do Lote</h3>
                    <div class="space-y-1.5 text-xs text-gray-600">
                        <div class="flex justify-between">
                            <span>Quantidade de Peças:</span>
                            <span class="font-semibold text-gray-900" x-text="items.length"></span>
                        </div>
                        <div class="flex justify-between" x-show="parseFloat(frete) > 0">
                            <span>Frete por Item:</span>
                            <span class="font-semibold text-gray-900" x-text="formatCurrency(frete / (items.length || 1))"></span>
                        </div>
                        <div class="flex justify-between border-t border-gray-200 pt-2 text-sm font-bold text-gray-900">
                            <span>Total Venda Estimado:</span>
                            <span class="text-green-600" x-text="formatCurrency(totalVenda)"></span>
                        </div>
                    </div>
                </div>

                <div class="bg-white border border-gray-200 rounded-lg p-4 space-y-2">
                    <span class="block text-[10px] font-bold text-gray-400 uppercase tracking-widest" x-text="tipoCompra === 'parceria' ? 'Repasse Estimado ao Parceiro' : 'Total Repasse Fornecedor'"></span>
                    <template x-if="tipoCompra === 'parceria'">
                        <div class="space-y-1.5">
                            <div class="flex justify-between items-center">
                                <span class="text-xs text-gray-500">Repasse das Peças:</span>
                                <span class="font-black text-lg text-indigo-700" x-text="formatCurrency(totalPayoutDinheiro)"></span>
                            </div>
                            <div class="text-[11px] text-gray-400 pt-1 border-t border-gray-100 flex items-center justify-between">
                                <span>Comissão Mania (<span x-text="comissaoParceiroPorcentagem || 20"></span>%):</span>
                                <span class="font-semibold text-gray-600" x-text="formatCurrency(totalVenda * ((comissaoParceiroPorcentagem || 20) / 100))"></span>
                            </div>
                        </div>
                    </template>
                    <template x-if="tipoCompra !== 'parceria'">
                        <div>
                            <div class="flex justify-between items-center">
                                <span class="text-xs text-gray-500">Repasse Crédito:</span>
                                <span class="font-black text-lg text-blue-600" x-text="formatCurrency(totalPayoutCredito)"></span>
                            </div>
                            <div class="flex justify-between items-center border-t border-gray-100 pt-1">
                                <span class="text-xs text-gray-500">Repasse Dinheiro:</span>
                                <span class="font-black text-lg text-green-600" x-text="formatCurrency(totalPayoutDinheiro)"></span>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            {{-- Botões de Submissão --}}
            <div class="flex justify-end gap-3">
                <a href="{{ route('admin.avaliacoes.index') }}"
                   class="bg-white py-2.5 px-5 border border-gray-300 rounded-lg text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none transition">
                    Cancelar
                </a>
                <button type="submit" :disabled="isSubmitting"
                        class="bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm py-2.5 px-5 rounded-lg shadow-sm transition disabled:opacity-50 flex items-center gap-2">
                    <span x-show="!isSubmitting"><i class="far fa-save mr-1.5"></i> Salvar Lote em Rascunho</span>
                    <span x-show="isSubmitting"><i class="fas fa-spinner fa-spin mr-1.5"></i> Salvando...</span>
                </button>
            </div>

        <!-- Modal Nova Marca -->
        <div x-show="showMarcaModal" x-cloak class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
            <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
                <div x-show="showMarcaModal" x-transition.opacity class="fixed inset-0 bg-gray-500 bg-opacity-75 transition-opacity" aria-hidden="true" @click="showMarcaModal = false"></div>
                <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
                <div x-show="showMarcaModal" x-transition.scale class="inline-block align-bottom bg-white rounded-lg text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full">
                    <div class="bg-white px-4 pt-5 pb-4 sm:p-6 sm:pb-4">
                        <h3 class="text-lg leading-6 font-medium text-gray-900" id="modal-title">Adicionar Nova Marca</h3>
                        <div class="mt-4">
                            <label class="block text-sm font-medium text-gray-700">Nome da Marca</label>
                            <input type="text" x-model="novaMarcaForm.nome" class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm">
                        </div>
                        <div class="mt-4">
                            <label class="block text-sm font-medium text-gray-700">Porcentagem (%)</label>
                            <input type="number" x-model="novaMarcaForm.porcentagem_valor" class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500 sm:text-sm">
                        </div>
                    </div>
                    <div class="bg-gray-50 px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse">
                        <button type="button" @click="salvarNovaMarca()" :disabled="salvandoMarca" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-blue-600 text-base font-medium text-white hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500 sm:ml-3 sm:w-auto sm:text-sm disabled:opacity-50">
                            <span x-show="!salvandoMarca">Salvar</span>
                            <span x-show="salvandoMarca">Salvando...</span>
                        </button>
                        <button type="button" @click="showMarcaModal = false" class="mt-3 w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 sm:mt-0 sm:ml-3 sm:w-auto sm:text-sm">
                            Cancelar
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Leitor de QR Code (Câmera) -->
        @if(!auth()->check() || !auth()->user()->isBrechoParceiro())
        <div x-show="showQrCameraModal" x-cloak class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" style="z-index: 99999;">
            <div class="flex items-center justify-center min-h-screen px-4 py-6 text-center">
                <div x-show="showQrCameraModal" x-transition.opacity class="fixed inset-0 transition-opacity" style="background-color: rgba(15, 23, 42, 0.75);" @click="closeQrCameraModal()"></div>

                <div x-show="showQrCameraModal" x-transition.scale class="relative inline-block w-full max-w-md rounded-xl text-left overflow-hidden shadow-2xl transform transition-all" style="background-color: #ffffff; border: 1px solid #cbd5e1;">
                    <div class="px-4 py-3 flex items-center justify-between" style="background-color: #1e293b; color: #ffffff;">
                        <div class="flex items-center gap-2">
                            <i class="fas fa-qrcode" style="color: #a5b4fc;"></i>
                            <h3 class="text-sm font-bold" style="color: #ffffff; margin: 0;">Leitor de QR Code — Taco Balaio</h3>
                        </div>
                        <button type="button" @click="closeQrCameraModal()" style="color: #e2e8f0; background: transparent;" class="p-1">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>

                    <div class="p-4 space-y-3" style="background-color: #ffffff; color: #111827;">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <label class="inline-flex items-center gap-2 font-semibold cursor-pointer select-none" style="color: #1f2937;">
                                <input type="checkbox" x-model="qrContinuousMode" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                <span>Leitura contínua (várias peças seguidas)</span>
                            </label>
                            <span class="px-2 py-0.5 rounded-full font-bold text-[11px]"
                                  style="background-color: #e0e7ff; color: #312e81;"
                                  x-text="qrSessionImportedCount + ' importada(s)'"></span>
                        </div>

                        <div class="relative w-full rounded-lg overflow-hidden" style="min-height: 260px; background-color: #000000; border: 1px solid #cbd5e1;">
                            <div id="avaliacao-qr-reader" class="w-full"></div>
                        </div>

                        <div x-show="qrCameraStatus" x-cloak class="text-xs rounded-md px-3 py-2 font-medium flex items-center gap-2" style="background-color: #f3f4f6; color: #1f2937; border: 1px solid #e5e7eb;">
                            <i class="fas fa-info-circle" style="color: #4338ca;"></i>
                            <span x-text="qrCameraStatus"></span>
                        </div>

                        <div x-show="qrImportFeedback.message" x-cloak
                             :style="qrImportFeedback.type === 'success'
                                ? 'background-color: #ecfdf5; border: 1px solid #6ee7b7; color: #064e3b;'
                                : (qrImportFeedback.type === 'warning'
                                    ? 'background-color: #fffbeb; border: 1px solid #fcd34d; color: #78350f;'
                                    : 'background-color: #fef2f2; border: 1px solid #fca5a5; color: #7f1d1d;')"
                             class="px-3 py-2 rounded-md text-xs font-bold flex items-center gap-2">
                            <i class="fas"
                               :class="{
                                  'fa-check-circle': qrImportFeedback.type === 'success',
                                  'fa-exclamation-triangle': qrImportFeedback.type === 'warning',
                                  'fa-times-circle': qrImportFeedback.type === 'error'
                               }"
                               :style="qrImportFeedback.type === 'success' ? 'color: #059669;' : (qrImportFeedback.type === 'warning' ? 'color: #d97706;' : 'color: #dc2626;')"></i>
                            <span x-text="qrImportFeedback.message"></span>
                        </div>
                    </div>

                    <div class="px-4 py-3 flex justify-end" style="background-color: #f9fafb; border-top: 1px solid #e5e7eb;">
                        <button type="button" @click="closeQrCameraModal()"
                                style="background-color: #ffffff; color: #111827; border: 1.5px solid #9ca3af;"
                                class="px-4 py-2 text-xs font-bold rounded-lg shadow-sm transition">
                            Fechar Leitor
                        </button>
                    </div>
                </div>
            </div>
        </div>
        @endif

        </form>
    </div>
</div>

<script>
function evaluationForm(config) {
    return {
        categorias: config.categorias,
        marcas: config.marcas,
        parceiros: config.parceiros || [],
        parceiroId: '',
        prefixoCodigo: 'PAR',
        taxaCadastroPeca: 1.80,
        taxaCadastroPecaRaw: '1,80',
        comissaoParceiroPorcentagem: 20.00,
        isParceiroPreConfigured: false,
        parceiroPreConfiguredNome: '',
        frete: 0.00,
        freteRaw: '0,00',
        observacoes: '',
        fornecedorId: '',
        tipoCliente: 'fora_clube',
        tipoCompra: 'avaliados',
        items: [],
        totalVenda: 0,
        totalPayoutCredito: 0,
        totalPayoutDinheiro: 0,
        showMarcaModal: false,
        salvandoMarca: false,
        novaMarcaForm: { nome: '', porcentagem_valor: 100 },
        marcaTargetItem: null,
        marcaTargetIndex: null,
        isSavingSilently: false,
        pendingSilentSave: false,
        isSubmitting: false,
        lastSavedAt: null,
        hasRestoredLocalDraft: false,
        qrImportCode: '',
        isImportingQr: false,
        qrImportFeedback: { type: '', message: '' },
        showQrCameraModal: false,
        qrContinuousMode: true,
        qrSessionImportedCount: 0,
        qrCameraStatus: '',
        qrScannerInstance: null,
        qrLastScannedCode: '',
        qrLastScannedAt: 0,

        mapLoadedItem(item) {
            let matchedMarcaId = item.marca_id;
            if (!matchedMarcaId && item.marca) {
                let lowerName = item.marca.toLowerCase().replace('_', ' ');
                const matchedBrand = this.marcas.find(m => m.nome.toLowerCase().replace('_', ' ') === lowerName);
                if (matchedBrand) {
                    matchedMarcaId = matchedBrand.id;
                }
            }
            if (!matchedMarcaId && !item.marca) {
                const semMarca = this.marcas.find(m => m.nome.toLowerCase() === 'sem marca' || m.nome.toLowerCase() === 'sem_marca');
                matchedMarcaId = semMarca ? semMarca.id : (this.marcas[0] ? this.marcas[0].id : '');
            }

            const catObj = this.categorias.find(c => c.id == item.categoria_id);
            const brandObj = matchedMarcaId ? this.marcas.find(b => b.id == matchedMarcaId) : null;

            const isSemMarca = brandObj && (brandObj.nome.toLowerCase() === 'sem marca' || brandObj.nome.toLowerCase() === 'sem_marca');
            const precoBase = parseFloat(item.preco_base || 0);

            return {
                id: item.id || null,
                source_item_id: item.source_item_id || null,
                source_codigo: item.source_codigo || '',
                source_brecho_id: item.source_brecho_id || null,
                source_brecho_nome: item.source_brecho_nome || '',
                categoria_id: item.categoria_id || '',
                catSearch: item.catSearch || (catObj ? (catObj.path || catObj.formatted_name || catObj.name) : (item.categoria && item.categoria.name ? item.categoria.name : '')),
                showCatDropdown: false,
                activeCatIndex: 0,
                marca_id: matchedMarcaId || '',
                brandSearch: item.brandSearch || ((brandObj && !isSemMarca) ? (brandObj.nome + ' (' + parseInt(brandObj.porcentagem_valor) + '%)') : (item.marca || '')),
                showBrandDropdown: false,
                activeBrandIndex: 0,
                nome: item.nome || '',
                marca: isSemMarca ? (item.marca || 'Sem Marca') : (item.marca || (brandObj ? brandObj.nome : '')),
                estado: item.estado || 'Seminovo',
                nota_curadoria: item.nota_curadoria || 10,
                motivo_curadoria: item.motivo_curadoria || 'Cadastro',
                cor: item.cor || '',
                tamanho: item.tamanho || '',
                preco_base: precoBase,
                preco_base_raw: (item.is_fixed_price ? '*' : '') + precoBase.toFixed(2).replace('.', ','),
                is_fixed_price: !!item.is_fixed_price,
                preco_venda: parseFloat(item.preco_venda || 0),
                venda_editada: !!item.venda_editada,
                taxa_curadoria: parseFloat(item.taxa_curadoria || 0),
                payout_credito: parseFloat(item.payout_credito || 0),
                payout_dinheiro: parseFloat(item.payout_dinheiro || 0)
            };
        },

        onParceiroChange() {
            if (!this.parceiroId) return;
            const p = this.parceiros.find(x => x.id == this.parceiroId);
            if (p) {
                if (p.prefixo_codigo) {
                    this.prefixoCodigo = p.prefixo_codigo;
                } else if (p.nome) {
                    const words = p.nome.trim().split(/\s+/);
                    let acronym = '';
                    if (words.length >= 3) {
                        acronym = (words[0][0] + words[1][0] + words[2][0]).toUpperCase();
                    } else if (words.length === 2) {
                        acronym = (words[0].substring(0, 2) + words[1][0]).toUpperCase();
                    } else {
                        acronym = words[0].substring(0, 3).toUpperCase();
                    }
                    this.prefixoCodigo = acronym;
                }

                if (p.taxa_cadastro_peca !== null && p.taxa_cadastro_peca !== undefined && p.taxa_cadastro_peca !== '') {
                    this.taxaCadastroPeca = parseFloat(p.taxa_cadastro_peca);
                    this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                }
                if (p.comissao_porcentagem !== null && p.comissao_porcentagem !== undefined && p.comissao_porcentagem !== '') {
                    this.comissaoParceiroPorcentagem = parseFloat(p.comissao_porcentagem);
                }
            }
            this.recalculateAll();
        },

        updateTaxaCadastro() {
            let val = (this.taxaCadastroPecaRaw || '').replace(/[^\d,.-]/g, '').replace(',', '.');
            this.taxaCadastroPeca = parseFloat(val) || 0.00;
            this.recalculateAll();
        },

        formatTaxaCadastro() {
            this.taxaCadastroPecaRaw = parseFloat(this.taxaCadastroPeca || 0).toFixed(2).replace('.', ',');
        },

        persistToLocalStorage() {
            if (config.editingAvaliacao) return;
            const valid = this.items.filter(i => (i.nome && i.nome.trim()) || i.categoria_id || i.preco_base > 0);
            if (valid.length > 0) {
                const userSearchEl = document.getElementById('user_search');
                localStorage.setItem('minhamania_avaliacao_draft', JSON.stringify({
                    timestamp: Date.now(),
                    fornecedorId: this.fornecedorId,
                    fornecedorText: userSearchEl ? userSearchEl.value : '',
                    tipoCliente: this.tipoCliente,
                    tipoCompra: this.tipoCompra,
                    parceiroId: this.parceiroId,
                    prefixoCodigo: this.prefixoCodigo,
                    taxaCadastroPeca: this.taxaCadastroPeca,
                    comissaoParceiroPorcentagem: this.comissaoParceiroPorcentagem,
                    frete: this.frete,
                    observacoes: this.observacoes,
                    items: valid
                }));
            }
        },

        clearLocalDraft() {
            if (confirm('Deseja realmente descartar o rascunho recuperado e começar uma nova avaliação em branco?')) {
                localStorage.removeItem('minhamania_avaliacao_draft');
                this.items = [];
                this.addItem(false);
                this.hasRestoredLocalDraft = false;
            }
        },

        init() {
            if (config.editingAvaliacao) {
                const av = config.editingAvaliacao;
                this.frete = parseFloat(av.frete || 0);
                this.freteRaw = this.frete.toFixed(2).replace('.', ',');
                this.observacoes = av.observacoes || '';
                this.fornecedorId = av.pessoa_id ? 'pessoa_' + av.pessoa_id : (av.user_id ? 'user_' + av.user_id : '');
                this.tipoCliente = av.tipo_cliente || 'fora_clube';
                this.tipoCompra = av.tipo_compra || 'avaliados';
                this.parceiroId = av.parceiro_id || '';
                this.prefixoCodigo = av.prefixo_codigo || 'PAR';
                this.taxaCadastroPeca = parseFloat(av.taxa_cadastro_peca !== null && av.taxa_cadastro_peca !== undefined ? av.taxa_cadastro_peca : 1.80);
                this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                this.comissaoParceiroPorcentagem = parseFloat(av.comissao_parceiro_porcentagem !== null && av.comissao_parceiro_porcentagem !== undefined ? av.comissao_parceiro_porcentagem : 20.00);
                this.items = (config.editingItems || []).map(item => this.mapLoadedItem(item));

                if (this.tipoCompra === 'parceria' && this.parceiroId) {
                    const p = this.parceiros.find(x => x.id == this.parceiroId);
                    this.isParceiroPreConfigured = true;
                    this.parceiroPreConfiguredNome = p ? p.nome : (av.parceiro ? av.parceiro.nome : 'Parceiro');
                } else if (this.fornecedorId) {
                    const p = this.parceiros.find(x => x.fornecedor_id == this.fornecedorId);
                    if (p) {
                        this.tipoCompra = 'parceria';
                        this.parceiroId = p.id;
                        this.isParceiroPreConfigured = true;
                        this.parceiroPreConfiguredNome = p.nome;
                    }
                }
            } else {
                let loaded = false;

                // 1. Tentar recuperar de old() do Laravel (se houve redirect)
                if (config.oldItemsJson) {
                    try {
                        const parsed = JSON.parse(config.oldItemsJson);
                        if (Array.isArray(parsed) && parsed.length > 0) {
                            this.items = parsed.map(item => this.mapLoadedItem(item));
                            loaded = true;
                        }
                    } catch (e) {
                        console.error('Erro ao ler oldItemsJson', e);
                    }
                }
                if (config.oldFornecedorId) {
                    this.fornecedorId = config.oldFornecedorId;
                }
                if (config.oldTipoCliente) {
                    this.tipoCliente = config.oldTipoCliente;
                }
                if (config.oldTipoCompra) {
                    this.tipoCompra = config.oldTipoCompra;
                }
                if (config.oldParceiroId) {
                    this.parceiroId = config.oldParceiroId;
                }
                if (config.oldPrefixoCodigo) {
                    this.prefixoCodigo = config.oldPrefixoCodigo;
                }
                if (config.oldTaxaCadastroPeca !== null && config.oldTaxaCadastroPeca !== '') {
                    this.taxaCadastroPeca = parseFloat(config.oldTaxaCadastroPeca || 1.80);
                    this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                }
                if (config.oldComissaoParceiroPorcentagem !== null && config.oldComissaoParceiroPorcentagem !== '') {
                    this.comissaoParceiroPorcentagem = parseFloat(config.oldComissaoParceiroPorcentagem || 20.00);
                }
                if (config.oldFrete) {
                    this.frete = parseFloat(config.oldFrete || 0);
                    this.freteRaw = this.frete.toFixed(2).replace('.', ',');
                }
                if (config.oldObservacoes) {
                    this.observacoes = config.oldObservacoes;
                }

                // 2. Se não veio de old(), verificar se há rascunho salvo no localStorage
                if (!loaded) {
                    try {
                        const saved = localStorage.getItem('minhamania_avaliacao_draft');
                        if (saved) {
                            const draft = JSON.parse(saved);
                            if (draft && Array.isArray(draft.items) && draft.items.length > 0 && (Date.now() - (draft.timestamp || 0) < 86400000)) {
                                this.items = draft.items.map(item => this.mapLoadedItem(item));
                                if (draft.fornecedorId && !this.fornecedorId) {
                                    this.fornecedorId = draft.fornecedorId;
                                }
                                if (draft.tipoCliente && !config.oldTipoCliente) {
                                    this.tipoCliente = draft.tipoCliente;
                                }
                                if (draft.tipoCompra && !config.oldTipoCompra) {
                                    this.tipoCompra = draft.tipoCompra;
                                }
                                if (draft.parceiroId && !config.oldParceiroId) {
                                    this.parceiroId = draft.parceiroId;
                                }
                                if (draft.prefixoCodigo && !config.oldPrefixoCodigo) {
                                    this.prefixoCodigo = draft.prefixoCodigo;
                                }
                                if (draft.taxaCadastroPeca !== undefined && !config.oldTaxaCadastroPeca) {
                                    this.taxaCadastroPeca = parseFloat(draft.taxaCadastroPeca || 1.80);
                                    this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                                }
                                if (draft.comissaoParceiroPorcentagem !== undefined && !config.oldComissaoParceiroPorcentagem) {
                                    this.comissaoParceiroPorcentagem = parseFloat(draft.comissaoParceiroPorcentagem || 20.00);
                                }
                                if (draft.fornecedorText && document.getElementById('user_search')) {
                                    document.getElementById('user_search').value = draft.fornecedorText;
                                }
                                this.hasRestoredLocalDraft = true;
                                loaded = true;
                            }
                        }
                    } catch (e) {
                        console.error('Erro ao ler localStorage', e);
                    }
                }

                if (this.tipoCompra === 'parceria' && this.parceiroId) {
                    const p = this.parceiros.find(x => x.id == this.parceiroId);
                    if (p) {
                        this.isParceiroPreConfigured = true;
                        this.parceiroPreConfiguredNome = p.nome;
                    }
                } else if (this.fornecedorId) {
                    const p = this.parceiros.find(x => x.fornecedor_id == this.fornecedorId);
                    if (p) {
                        this.tipoCompra = 'parceria';
                        this.parceiroId = p.id;
                        this.isParceiroPreConfigured = true;
                        this.parceiroPreConfiguredNome = p.nome;
                    }
                }

            }

            if (this.items.length === 0) {
                this.addItem(false);
            }

            this.recalculateAll();

            // Salva backup local periodicamente a cada 3 segundos
            if (!config.editingAvaliacao) {
                setInterval(() => {
                    this.persistToLocalStorage();
                }, 3000);
            }
        },

        isTacoBalaioSelected() {
            if (this.tipoCompra !== 'parceria') return false;
            if (String(this.parceiroId) === '2') return true;
            const p = this.parceiros.find(x => x.id == this.parceiroId);
            const nome = (this.parceiroPreConfiguredNome || (p ? p.nome : '') || '').toLowerCase();
            const slug = (p && p.slug ? p.slug : '').toLowerCase();
            return nome.includes('taco balaio') || slug.includes('taco-balaio');
        },

        onUserSelected(detail) {
            this.fornecedorId = detail.id;
            this.tipoCliente = detail.tipo_cliente || 'fora_clube';
            if (detail.parceiro) {
                this.tipoCompra = 'parceria';
                this.parceiroId = detail.parceiro.id;
                this.prefixoCodigo = detail.parceiro.prefixo_codigo || 'PAR';
                this.taxaCadastroPeca = parseFloat(detail.parceiro.taxa_cadastro_peca !== undefined && detail.parceiro.taxa_cadastro_peca !== null ? detail.parceiro.taxa_cadastro_peca : 1.80);
                this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                this.comissaoParceiroPorcentagem = parseFloat(detail.parceiro.comissao_porcentagem !== undefined && detail.parceiro.comissao_porcentagem !== null ? detail.parceiro.comissao_porcentagem : 20.00);
                this.isParceiroPreConfigured = true;
                this.parceiroPreConfiguredNome = detail.parceiro.nome;
            } else {
                if (this.isParceiroPreConfigured) {
                    this.isParceiroPreConfigured = false;
                    this.parceiroPreConfiguredNome = '';
                    if (this.tipoCompra === 'parceria') {
                        this.tipoCompra = 'avaliados';
                        this.parceiroId = '';
                    }
                }
            }
            this.recalculateAll();
            if (this.isTacoBalaioSelected()) {
                this.$nextTick(() => document.getElementById('qr-import-input')?.focus());
            }
        },

        canAddItem() {
            if (this.items.length === 0) return true;
            const lastItem = this.items[this.items.length - 1];
            return !!(lastItem.categoria_id && lastItem.nome && lastItem.nome.trim());
        },

        addItem(focusNew = false) {
            if (this.canAddItem() && this.items.length > 0) {
                this.saveSilently();
            }

            const semMarca = this.marcas.find(m => m.nome.toLowerCase() === 'sem marca' || m.nome.toLowerCase() === 'sem_marca');
            const defaultMarcaId = semMarca ? semMarca.id : '';

            this.items.push({
                categoria_id: '',
                catSearch: '',
                showCatDropdown: false,
                activeCatIndex: 0,
                nome: '',
                marca_id: defaultMarcaId,
                brandSearch: '',
                showBrandDropdown: false,
                activeBrandIndex: 0,
                marca: '',
                estado: 'Seminovo',
                nota_curadoria: 10,
                motivo_curadoria: 'Cadastro',
                cor: '',
                tamanho: '',
                preco_base: 0.00,
                preco_base_raw: '0,00',
                is_fixed_price: false,
                preco_venda: 0.00,
                venda_editada: false,
                taxa_curadoria: 0.00,
                payout_credito: 0.00,
                payout_dinheiro: 0.00
            });
            this.recalculateAll();

            if (focusNew) {
                this.$nextTick(() => {
                    const inputs = document.querySelectorAll('input[placeholder="Pesquisar categoria..."]');
                    if (inputs && inputs.length > 0) {
                        inputs[inputs.length - 1].focus();
                    }
                });
            }
        },

        duplicateItem(index) {
            const original = this.items[index];
            const duplicate = JSON.parse(JSON.stringify(original));
            if (duplicate.id) {
                delete duplicate.id;
            }
            duplicate.source_item_id = null;
            duplicate.source_codigo = '';
            duplicate.source_brecho_id = null;
            duplicate.source_brecho_nome = '';
            this.items.splice(index + 1, 0, duplicate);
            this.recalculateAll();
            this.saveSilently();
        },

        playQrBeep(type = 'success') {
            try {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                const ctx = new AudioCtx();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);

                if (type === 'success') {
                    osc.type = 'sine';
                    osc.frequency.setValueAtTime(880, ctx.currentTime);
                    osc.frequency.setValueAtTime(1320, ctx.currentTime + 0.07);
                    gain.gain.setValueAtTime(0.12, ctx.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.18);
                    osc.start();
                    osc.stop(ctx.currentTime + 0.18);
                } else {
                    osc.type = 'triangle';
                    osc.frequency.setValueAtTime(260, ctx.currentTime);
                    gain.gain.setValueAtTime(0.14, ctx.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
                    osc.start();
                    osc.stop(ctx.currentTime + 0.25);
                }
            } catch (e) {}
        },

        async importByQrCode(overrideCode = null, fromCamera = false) {
            const rawCode = (overrideCode !== null ? String(overrideCode) : String(this.qrImportCode || '')).trim();
            if (!rawCode || this.isImportingQr) return;

            this.isImportingQr = true;
            try {
                const params = new URLSearchParams({ code: rawCode });
                if (this.parceiroId) {
                    params.append('parceiro_id', this.parceiroId);
                }

                const res = await fetch('{{ route("admin.avaliacoes.import-item-qr") }}?' + params.toString(), {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const data = await res.json();

                if (!res.ok || !data.success || !data.item) {
                    this.playQrBeep('error');
                    this.qrImportFeedback = {
                        type: 'error',
                        message: data.message || `Peça "${rawCode}" não encontrada.`
                    };
                    if (!fromCamera) {
                        this.qrImportCode = '';
                        this.$nextTick(() => document.getElementById('qr-import-input')?.focus());
                    }
                    return;
                }

                const imp = data.item;

                // Se nenhum fornecedor foi selecionado ainda e a peça veio de um brechó parceiro (ex: Taco Balaio), auto-seleciona o parceiro
                if (!this.fornecedorId && data.parceiro && data.parceiro.fornecedor_id) {
                    this.fornecedorId = data.parceiro.fornecedor_id;
                    this.tipoCliente = data.parceiro.tipo_cliente || 'fora_clube';
                    this.tipoCompra = 'parceria';
                    this.parceiroId = data.parceiro.id;
                    this.prefixoCodigo = data.parceiro.prefixo_codigo || 'PAR';
                    this.taxaCadastroPeca = parseFloat(data.parceiro.taxa_cadastro_peca ?? 1.80);
                    this.taxaCadastroPecaRaw = this.taxaCadastroPeca.toFixed(2).replace('.', ',');
                    this.comissaoParceiroPorcentagem = parseFloat(data.parceiro.comissao_porcentagem ?? 20.00);
                    this.isParceiroPreConfigured = true;
                    this.parceiroPreConfiguredNome = data.parceiro.nome;

                    const userSearchEl = document.getElementById('user_search');
                    const hiddenEl = document.getElementById('fornecedor_id_hidden');
                    if (userSearchEl) userSearchEl.value = data.parceiro.fornecedor_text || data.parceiro.nome;
                    if (hiddenEl) hiddenEl.value = data.parceiro.fornecedor_id;
                }

                // Evita duplicar a mesma etiqueta bipada duas vezes no mesmo lote
                const alreadyExists = this.items.some(it =>
                    (it.source_item_id && it.source_item_id == imp.source_item_id) ||
                    (it.source_codigo && imp.source_codigo &&
                     it.source_codigo.toUpperCase() === imp.source_codigo.toUpperCase() &&
                     it.source_brecho_id == imp.source_brecho_id)
                );

                if (alreadyExists) {
                    this.playQrBeep('warning');
                    this.qrImportFeedback = {
                        type: 'warning',
                        message: `A peça #${imp.source_codigo} (${imp.nome}) já foi importada neste lote.`
                    };
                    if (!fromCamera) {
                        this.qrImportCode = '';
                        this.$nextTick(() => document.getElementById('qr-import-input')?.focus());
                    }
                    return;
                }

                // Monta os campos da linha importada
                const catObj = imp.categoria_id ? this.categorias.find(c => c.id == imp.categoria_id) : null;
                const catSearchText = catObj ? (catObj.path || catObj.name) : (imp.categoria_nome || '');

                let brandSearchText = '';
                let marcaText = imp.marca || 'Sem Marca';
                if (imp.marca_id) {
                    const brandObj = this.marcas.find(b => b.id == imp.marca_id);
                    const pct = brandObj ? parseInt(brandObj.porcentagem_valor) : parseInt(imp.marca_porcentagem || 100);
                    brandSearchText = (imp.marca || (brandObj ? brandObj.nome : 'Sem Marca')) + ' (' + pct + '%)';
                    marcaText = imp.marca || (brandObj ? brandObj.nome : 'Sem Marca');
                } else if (imp.marca) {
                    brandSearchText = imp.marca;
                    marcaText = imp.marca;
                }

                const precoNum = parseFloat(imp.preco || 0);
                const isFixed = (this.tipoCompra !== 'parceria');

                const importedRow = {
                    id: null,
                    source_item_id: imp.source_item_id,
                    source_codigo: imp.source_codigo,
                    source_brecho_id: imp.source_brecho_id,
                    source_brecho_nome: imp.source_brecho_nome || '',
                    categoria_id: imp.categoria_id || '',
                    catSearch: catSearchText,
                    showCatDropdown: false,
                    activeCatIndex: 0,
                    nome: imp.nome || '',
                    marca_id: imp.marca_id || '',
                    brandSearch: brandSearchText,
                    showBrandDropdown: false,
                    activeBrandIndex: 0,
                    marca: marcaText,
                    estado: imp.estado || 'Seminovo',
                    nota_curadoria: 10,
                    motivo_curadoria: 'Cadastro',
                    cor: imp.cor || '',
                    tamanho: imp.tamanho || '',
                    preco_base: precoNum,
                    preco_base_raw: (isFixed ? '*' : '') + precoNum.toFixed(2).replace('.', ','),
                    is_fixed_price: isFixed,
                    preco_venda: precoNum,
                    venda_editada: false,
                    taxa_curadoria: 0.00,
                    payout_credito: 0.00,
                    payout_dinheiro: 0.00
                };

                // Se a última linha (ou única linha) estiver totalmente em branco, substitui em vez de deixar linha vazia
                const lastIdx = this.items.length - 1;
                const lastRow = lastIdx >= 0 ? this.items[lastIdx] : null;
                const isLastRowBlank = lastRow &&
                    (!lastRow.nome || !lastRow.nome.trim()) &&
                    !lastRow.categoria_id &&
                    parseFloat(lastRow.preco_base || 0) === 0;

                if (isLastRowBlank) {
                    this.items.splice(lastIdx, 1, importedRow);
                } else {
                    this.items.push(importedRow);
                }

                this.recalculateAll();
                this.persistToLocalStorage();
                this.$nextTick(() => this.saveSilently());
                this.playQrBeep('success');

                const notes = [];
                if (imp.source_status && !['disponivel', 'estoque'].includes(String(imp.source_status).toLowerCase())) {
                    notes.push(`status no parceiro: ${imp.source_status}`);
                }
                if (!imp.categoria_id) {
                    notes.push('selecione a categoria manualmente');
                }
                const extraNote = notes.length > 0 ? ` (Obs: ${notes.join(' | ')})` : '';
                const precoFmt = precoNum.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

                this.qrImportFeedback = {
                    type: 'success',
                    message: `Peça #${imp.source_codigo} — ${imp.nome} (R$ ${precoFmt}) importada de ${imp.source_brecho_nome}!${extraNote}`
                };

                if (fromCamera) {
                    this.qrSessionImportedCount++;
                    if (!this.qrContinuousMode) {
                        this.closeQrCameraModal();
                    }
                } else {
                    this.qrImportCode = '';
                    this.$nextTick(() => {
                        document.getElementById('qr-import-input')?.focus();
                    });
                }
            } catch (e) {
                console.error('Erro ao importar item por QR Code:', e);
                this.playQrBeep('error');
                this.qrImportFeedback = {
                    type: 'error',
                    message: 'Erro de comunicação ao buscar a peça pelo QR Code.'
                };
            } finally {
                this.isImportingQr = false;
            }
        },

        loadHtml5QrcodeLib() {
            return new Promise((resolve, reject) => {
                if (window.Html5Qrcode) {
                    resolve();
                    return;
                }
                const script = document.createElement('script');
                script.src = 'https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js';
                script.onload = () => resolve();
                script.onerror = () => {
                    const fallback = document.createElement('script');
                    fallback.src = 'https://unpkg.com/html5-qrcode';
                    fallback.onload = () => resolve();
                    fallback.onerror = () => reject(new Error('Falha ao carregar biblioteca de leitor QR Code.'));
                    document.head.appendChild(fallback);
                };
                document.head.appendChild(script);
            });
        },

        async openQrCameraModal() {
            this.showQrCameraModal = true;
            this.qrSessionImportedCount = 0;
            this.qrCameraStatus = 'Iniciando câmera...';

            try {
                await this.loadHtml5QrcodeLib();
                await this.$nextTick();

                if (this.qrScannerInstance) {
                    try { await this.qrScannerInstance.stop(); } catch (e) {}
                    try { this.qrScannerInstance.clear(); } catch (e) {}
                    this.qrScannerInstance = null;
                }

                this.qrScannerInstance = new Html5Qrcode('avaliacao-qr-reader');
                await this.qrScannerInstance.start(
                    { facingMode: 'environment' },
                    { fps: 10, qrbox: { width: 220, height: 220 } },
                    (decodedText) => {
                        const cleaned = String(decodedText || '').trim();
                        if (!cleaned) return;
                        const now = Date.now();
                        if (cleaned === this.qrLastScannedCode && (now - this.qrLastScannedAt) < 2500) {
                            return;
                        }
                        this.qrLastScannedCode = cleaned;
                        this.qrLastScannedAt = now;
                        this.importByQrCode(cleaned, true);
                    }
                );
                this.qrCameraStatus = 'Aponte a câmera para o QR Code da etiqueta.';
            } catch (err) {
                console.error('Erro ao iniciar câmera QR:', err);
                this.qrCameraStatus = 'Não foi possível acessar a câmera. Verifique as permissões do navegador ou use o leitor USB / digitação no campo ao lado.';
            }
        },

        async closeQrCameraModal() {
            if (this.qrScannerInstance) {
                try { await this.qrScannerInstance.stop(); } catch (e) {}
                try { this.qrScannerInstance.clear(); } catch (e) {}
                this.qrScannerInstance = null;
            }
            this.showQrCameraModal = false;
            this.qrCameraStatus = '';
            this.$nextTick(() => document.getElementById('qr-import-input')?.focus());
        },

        openNovaMarcaModal(item, index) {
            this.marcaTargetItem = item;
            this.marcaTargetIndex = index;
            this.novaMarcaForm.nome = item.brandSearch || '';
            this.novaMarcaForm.porcentagem_valor = 100;
            this.showMarcaModal = true;
        },

        async salvarNovaMarca() {
            if (!this.novaMarcaForm.nome) return;
            this.salvandoMarca = true;
            try {
                const formData = new FormData();
                formData.append('nome', this.novaMarcaForm.nome);
                formData.append('porcentagem_valor', this.novaMarcaForm.porcentagem_valor);
                formData.append('ajax', '1');
                formData.append('_token', document.querySelector('input[name="_token"]').value);

                const res = await fetch('{{ route("admin.marcas.store") }}', {
                    method: 'POST',
                    body: formData,
                    headers: { 'Accept': 'application/json' }
                });
                
                if (res.ok) {
                    const data = await res.json();
                    if (data.success && data.marca) {
                        this.marcas.push(data.marca);
                        if (this.marcaTargetItem !== null) {
                            this.selectBrand(this.marcaTargetItem, data.marca, this.marcaTargetIndex);
                        }
                        this.showMarcaModal = false;
                    }
                } else {
                    const err = await res.json();
                    alert(err.message || 'Erro ao salvar marca. Pode já existir.');
                }
            } catch (e) {
                alert('Erro de conexão ao tentar salvar a marca.');
            } finally {
                this.salvandoMarca = false;
            }
        },

        async saveSilently() {
            if (!this.fornecedorId) return;
            const validItems = this.items.filter(i => i.nome && i.nome.trim() !== '');
            if (validItems.length === 0) return;

            if (this.isSavingSilently) {
                this.pendingSilentSave = true;
                return;
            }
            
            const form = document.getElementById('evaluation-form');
            if (!form) return;

            this.isSavingSilently = true;
            try {
                const formData = new FormData(form);
                formData.append('ajax', '1');
                
                const defaultSemMarca = this.marcas.find(m => m.nome.toLowerCase() === 'sem marca' || m.nome.toLowerCase() === 'sem_marca');
                const defaultMarcaId = defaultSemMarca ? defaultSemMarca.id : (this.marcas[0] ? this.marcas[0].id : 1);

                const itemsToSend = validItems.map(item => {
                    const copy = Object.assign({}, item);
                    if (!copy.marca_id) {
                        const searchTxt = (copy.brandSearch || copy.marca || '').trim().toLowerCase();
                        if (searchTxt) {
                            const matched = this.marcas.find(m => m.nome.toLowerCase() === searchTxt);
                            if (matched) {
                                copy.marca_id = matched.id;
                                copy.marca = matched.nome;
                            } else {
                                copy.marca_id = '';
                                copy.marca = copy.marca || copy.brandSearch;
                            }
                        } else {
                            copy.marca_id = defaultMarcaId;
                            copy.marca = defaultSemMarca ? defaultSemMarca.nome : 'Sem Marca';
                        }
                    }
                    return copy;
                });

                formData.append('items_json', JSON.stringify(itemsToSend));

                const res = await fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });
                
                if (res.ok) {
                    const data = await res.json();
                    if (data.success && data.id) {
                        this.lastSavedAt = new Date().toLocaleTimeString('pt-BR');
                        if (!form.action.endsWith('/' + data.id)) {
                            form.action = '{{ url("admin/avaliacoes") }}/' + data.id;
                            if (!form.querySelector('input[name="_method"]')) {
                                const methodInput = document.createElement('input');
                                methodInput.type = 'hidden';
                                methodInput.name = '_method';
                                methodInput.value = 'PUT';
                                form.appendChild(methodInput);
                            }
                            const title = document.querySelector('h1');
                            if (title && title.innerText.includes('Nova')) {
                                title.innerText = 'Editar Lote de Avaliação #' + String(data.id).padStart(5, '0');
                            }
                        }
                    }
                } else {
                    const err = await res.json();
                    console.error('Auto-save falhou com erro do servidor:', err);
                }
            } catch (e) {
                console.error('Auto-save falhou na requisição', e);
            } finally {
                this.isSavingSilently = false;
                if (this.pendingSilentSave) {
                    this.pendingSilentSave = false;
                    this.saveSilently();
                }
            }
        },

        removeItem(index) {
            this.items.splice(index, 1);
            if (this.items.length === 0) {
                this.addItem(false);
            } else {
                this.recalculateAll();
            }
        },

        getFilteredCategorias(item) {
            const query = (item.catSearch || '').toLowerCase().trim();
            if (!query) {
                return this.categorias;
            }
            return this.categorias.filter(c => c.name.toLowerCase().includes(query));
        },

        selectCategory(item, cat, index) {
            item.categoria_id = cat.id;
            item.catSearch = cat.name;
            item.nome = this.capitalizeWords(this.singularizePortuguese(cat.name));
            item.preco_base = parseFloat(cat.preco_base);
            item.preco_base_raw = parseFloat(cat.preco_base || 0).toFixed(2).replace('.', ',');
            item.is_fixed_price = false;
            item.venda_editada = false;
            item.showCatDropdown = false;
            this.recalculateItem(item);

            this.$nextTick(() => {
                const inputEl = document.getElementById(`item-nome-${index}`);
                if (inputEl) {
                    inputEl.focus();
                }
            });
        },

        getFilteredMarcas(item) {
            let query = (item.brandSearch || '').trim();
            const idx = query.indexOf('(');
            if (idx >= 0) {
                query = query.substring(0, idx).trim();
            }
            query = query.toLowerCase();

            if (!query) {
                return this.marcas;
            }
            return this.marcas.filter(m => m.nome.toLowerCase().includes(query));
        },

        selectBrand(item, brand, index) {
            item.marca_id = brand.id;
            const isSemMarca = brand && (brand.nome.toLowerCase() === 'sem marca' || brand.nome.toLowerCase() === 'sem_marca');
            item.brandSearch = isSemMarca ? '' : (brand.nome + ' (' + parseInt(brand.porcentagem_valor) + '%)');
            item.marca = isSemMarca ? '' : brand.nome;
            item.venda_editada = false;
            item.showBrandDropdown = false;
            this.recalculateItem(item);

            this.$nextTick(() => {
                const inputEl = document.getElementById(`item-marca-text-${index}`);
                if (inputEl) {
                    inputEl.focus();
                }
            });
        },

        normalizePrecoBase(item) {
            let rawStr = (item.preco_base_raw || '').toString().trim();
            item.is_fixed_price = rawStr.startsWith('*');
            if (item.is_fixed_price) {
                rawStr = rawStr.substring(1);
            }
            let cleaned = rawStr.replace(',', '.');
            let val = parseFloat(cleaned);
            item.preco_base = isNaN(val) ? 0 : val;
        },

        formatPrecoBaseRaw(item) {
            let val = parseFloat(item.preco_base || 0);
            item.preco_base_raw = (item.is_fixed_price ? '*' : '') + val.toFixed(2).replace('.', ',');
        },

        updateFrete() {
            let cleaned = (this.freteRaw || '').toString().replace(',', '.');
            let val = parseFloat(cleaned);
            this.frete = isNaN(val) ? 0 : val;
            this.recalculateAll();
        },

        formatFrete() {
            let val = parseFloat(this.frete || 0);
            this.freteRaw = val.toFixed(2).replace('.', ',');
        },

        onPrecoBaseKeyDown(e) {
            if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                const btn = document.getElementById('btn-add-item');
                if (btn) {
                    btn.focus();
                }
            }
        },

        capitalizeWords(str) {
            if (!str) return '';
            const prepositions = ['de', 'da', 'do', 'dos', 'das', 'com', 'em', 'para', 'e'];
            return str.toString().trim().split(/\s+/).map(w => {
                let lower = w.toLowerCase();
                if (prepositions.includes(lower)) {
                    return lower;
                }
                return w.charAt(0).toUpperCase() + w.slice(1).toLowerCase();
            }).join(' ');
        },

        singularizePortuguese(phrase) {
            if (!phrase) return '';
            
            const words = phrase.trim().split(/\s+/);
            const singularizedWords = words.map(w => {
                const lower = w.toLowerCase();
                const exceptions = ['tênis', 'óculos', 'lápis', 'pires', 'vírus', 'clube', 'status', 'jeans', 'grátis'];
                if (exceptions.includes(lower)) {
                    return w;
                }
                
                if (lower.endsWith('ões')) {
                    return w.slice(0, -3) + 'ão';
                }
                if (lower.endsWith('éis')) {
                    return w.slice(0, -3) + 'el';
                }
                if (lower.endsWith('ais')) {
                    return w.slice(0, -3) + 'al';
                }
                if (lower.endsWith('eis')) {
                    return w.slice(0, -3) + 'el';
                }
                if (lower.endsWith('is')) {
                    if (lower.endsWith('ntis')) {
                        return w.slice(0, -3) + 'il';
                    }
                    if (lower.endsWith('uis')) {
                        return w.slice(0, -3) + 'ul';
                    }
                    if (lower.endsWith('nis')) {
                        return w.slice(0, -1);
                    }
                    return w.slice(0, -1);
                }
                if (lower.endsWith('res')) {
                    return w.slice(0, -2);
                }
                if (lower.endsWith('s')) {
                    if (lower.endsWith('ts')) {
                        return w.slice(0, -1);
                    }
                    if (lower.endsWith('ys')) {
                        return w.slice(0, -1);
                    }
                    return w.slice(0, -1);
                }
                return w;
            });
            
            return singularizedWords.join(' ');
        },

        recalculateItem(item, skipVendaCalc = false) {
            const numItems = this.items.length || 1;
            const freteUnitario = parseFloat(this.frete || 0) / numItems;

            if (this.tipoCompra === 'direta') {
                if (!skipVendaCalc && !item.venda_editada) {
                    if (item.is_fixed_price) {
                        item.preco_venda = parseFloat(item.preco_base || 0);
                    } else {
                        item.preco_venda = parseFloat(item.preco_base || 0) * 2.023121387;
                    }
                }
                item.taxa_curadoria = 0.00;
                item.payout_credito = parseFloat(item.preco_base || 0);
                item.payout_dinheiro = parseFloat(item.preco_base || 0);
            } else if (this.tipoCompra === 'parceria') {
                if (!skipVendaCalc && !item.venda_editada) {
                    item.preco_venda = parseFloat(item.preco_base || 0);
                }
                item.taxa_curadoria = 0.00;
                const comissaoPct = parseFloat(this.comissaoParceiroPorcentagem !== null && this.comissaoParceiroPorcentagem !== undefined ? this.comissaoParceiroPorcentagem : 20.00);
                const repassePct = Math.max(0, (100.00 - comissaoPct) / 100.00);
                const taxaCad = parseFloat(this.taxaCadastroPeca || 0.00);
                const precoV = parseFloat(item.preco_venda || 0);
                const payoutEstimado = Math.max(0, (precoV * repassePct) - taxaCad);
                item.payout_credito = payoutEstimado;
                item.payout_dinheiro = payoutEstimado;
            } else {
                const brand = this.marcas.find(m => m.id == item.marca_id);
                const brandPct = brand ? parseFloat(brand.porcentagem_valor) : 100.00;

                if (!skipVendaCalc && !item.venda_editada) {
                    if (item.is_fixed_price) {
                        item.preco_venda = parseFloat(item.preco_base || 0);
                    } else {
                        let calcVenda = (parseFloat(item.preco_base || 0) * (brandPct / 100.00));
                        item.preco_venda = Math.round(calcVenda / 5) * 5;
                    }
                }

                const nota = parseInt(item.nota_curadoria) || 10;
                if (nota === 10) {
                    item.taxa_curadoria = 0.00;
                } else if (nota === 1) {
                    item.taxa_curadoria = 10.00;
                } else {
                    item.taxa_curadoria = parseFloat(10 - nota);
                }

                if (this.tipoCliente === 'clube') {
                    const payCredit = (item.preco_venda * 0.50) - freteUnitario - item.taxa_curadoria;
                    const payCash = (item.preco_venda * 0.40) - freteUnitario - item.taxa_curadoria;
                    item.payout_credito = Math.max(0.00, payCredit);
                    item.payout_dinheiro = Math.max(0.00, payCash);
                } else {
                    const payCredit = (item.preco_venda * 0.40) - freteUnitario - item.taxa_curadoria;
                    const payCash = (item.preco_venda * 0.30) - freteUnitario - item.taxa_curadoria;
                    item.payout_credito = Math.max(0.00, payCredit);
                    item.payout_dinheiro = Math.max(0.00, payCash);
                }
            }
            
            this.sumTotals();
        },

        recalculateAll() {
            this.items.forEach(item => this.recalculateItem(item));
        },

        sumTotals() {
            this.totalVenda = this.items.reduce((sum, item) => sum + parseFloat(item.preco_venda || 0), 0);
            this.totalPayoutCredito = this.items.reduce((sum, item) => sum + parseFloat(item.payout_credito || 0), 0);
            this.totalPayoutDinheiro = this.items.reduce((sum, item) => sum + parseFloat(item.payout_dinheiro || 0), 0);
        },

        formatCurrency(value) {
            return 'R$ ' + parseFloat(value).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },

        async onSubmit(event) {
            event.preventDefault();

            if (this.isSubmitting) return;

            // 1. Validar Fornecedor
            if (!this.fornecedorId) {
                alert('Por favor, selecione um Fornecedor / Cliente válido pesquisando pelo nome.');
                document.getElementById('user_search')?.focus();
                return;
            }

            // 1.1 Validar Parceiro se for Consignação
            if (this.tipoCompra === 'parceria' && !this.parceiroId) {
                alert('Por favor, selecione o Brechó Parceiro para este lote de consignação.');
                return;
            }

            // 2. Pre-processar itens e validar
            const defaultSemMarca = this.marcas.find(m => m.nome.toLowerCase() === 'sem marca' || m.nome.toLowerCase() === 'sem_marca');
            const defaultMarcaId = defaultSemMarca ? defaultSemMarca.id : (this.marcas[0] ? this.marcas[0].id : 1);

            let validItems = this.items.filter(item => (item.nome && item.nome.trim()) || item.categoria_id || item.preco_base > 0);
            
            if (validItems.length === 0) {
                alert('Adicione pelo menos 1 peça com nome para salvar o lote.');
                return;
            }

            for (let i = 0; i < validItems.length; i++) {
                const item = validItems[i];
                if (!item.nome || !item.nome.trim()) {
                    alert(`Por favor, preencha o nome/descrição da peça #${i + 1}.`);
                    document.getElementById(`item-nome-${i}`)?.focus();
                    return;
                }
                if (!item.categoria_id) {
                    alert(`Por favor, selecione uma categoria válida para a peça #${i + 1} (${item.nome}).`);
                    return;
                }
                if (!item.marca_id) {
                    const searchTxt = (item.brandSearch || item.marca || '').trim().toLowerCase();
                    if (searchTxt) {
                        const matched = this.marcas.find(m => m.nome.toLowerCase() === searchTxt);
                        if (matched) {
                            item.marca_id = matched.id;
                            item.marca = matched.nome;
                        } else {
                            item.marca = item.brandSearch || item.marca;
                        }
                    } else {
                        item.marca_id = defaultMarcaId;
                        item.marca = defaultSemMarca ? defaultSemMarca.nome : 'Sem Marca';
                    }
                }
            }

            this.isSubmitting = true;

            const form = document.getElementById('evaluation-form');
            const formData = new FormData(form);
            formData.append('ajax', '1');
            formData.append('items_json', JSON.stringify(validItems));

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                const data = await response.json();

                if (response.ok && data.success) {
                    localStorage.removeItem('minhamania_avaliacao_draft');
                    window.location.href = '{{ route("admin.avaliacoes.index") }}';
                } else {
                    this.isSubmitting = false;
                    let errorMsg = data.message || 'Erro ao salvar o lote.';
                    if (data.errors) {
                        const details = Object.values(data.errors).flat().join('\n- ');
                        errorMsg += '\n- ' + details;
                    }
                    alert('Não foi possível salvar o lote:\n' + errorMsg + '\n\nSeus dados NÃO foram perdidos e continuam na tela para correção.');
                }
            } catch (err) {
                this.isSubmitting = false;
                console.error(err);
                alert('Erro de comunicação com o servidor ao salvar o lote. Seus dados continuam preservados na tela. Tente clicar em salvar novamente.');
            }
        }
    };
}

// Autocomplete Usuário (Vanilla) - Idêntico ao de Pedidos
document.addEventListener('DOMContentLoaded', function () {
  var input = document.getElementById('user_search');
  var hidden = document.getElementById('fornecedor_id_hidden');
  var list = document.getElementById('user_list');

  if (!input || !hidden || !list) return;

  // Evitar submissão do formulário ao pressionar Enter nos campos de input
  var form = document.getElementById('evaluation-form');
  if (form) {
    form.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT') {
        e.preventDefault();
        return false;
      }
    });
  }

  var debounceTimer = null;
  var abortCtrl = null;

  var activeIndex = -1;
  var currentItems = [];

  function escapeHtml(s) {
    s = (s === null || s === undefined) ? '' : String(s);
    return s.replace(/&/g,'&amp;')
            .replace(/</g,'&lt;')
            .replace(/>/g,'&gt;')
            .replace(/\"/g,'&quot;')
            .replace(/'/g,'&#039;');
  }

  function showList() {
    list.classList.remove('hidden');
    list.style.display = 'block';
  }

  function hideList() {
    list.classList.add('hidden');
    list.style.display = 'none';
    activeIndex = -1;
    currentItems = [];
  }

  function setListHtml(html) {
    list.innerHTML = html;
    showList();
  }

  function showLoading() {
    setListHtml('<div class="px-3 py-2 text-sm text-gray-500">Buscando...</div>');
  }

  function showEmpty(q) {
    setListHtml('<div class="px-3 py-2 text-sm text-gray-500">Nenhum resultado para "' + escapeHtml(q) + '"</div>');
  }

  function showError() {
    setListHtml('<div class="px-3 py-2 text-sm text-red-600">Erro ao buscar usuários</div>');
  }

  function setActive(index) {
    var items = list.querySelectorAll('.user-item');
    if (!items.length) return;

    if (index < 0) index = items.length - 1;
    if (index >= items.length) index = 0;

    activeIndex = index;

    for (var i = 0; i < items.length; i++) {
      items[i].classList.remove('bg-blue-50', 'text-blue-900');
    }
    items[activeIndex].classList.add('bg-blue-50', 'text-blue-900');

    if (items[activeIndex].scrollIntoView) {
      items[activeIndex].scrollIntoView({ block: 'nearest' });
    }
  }

  function selectUser(user) {
    input.value = user && user.text ? String(user.text) : '';
    hidden.value = user && user.id ? user.id : '';
    
    // Dispara evento para o AlpineJS sincronizar
    window.dispatchEvent(new CustomEvent('user-selected', {
      detail: {
        id: user.id,
        tipo_cliente: user.tipo_cliente || 'fora_clube',
        parceiro: user.parceiro || null
      }
    }));
    
    hideList();
  }

  function fetchUsers(q) {
    var query = (q === null || q === undefined) ? '' : String(q);
    query = query.trim();

    if (query.length === 0) {
      hidden.value = '';
      hideList();
      return;
    }

    if (query.length < 2) {
      hideList();
      return;
    }

    if (abortCtrl) abortCtrl.abort();
    abortCtrl = new AbortController();

    showLoading();

    fetch('/admin/avaliacoes/search-fornecedor-cliente?q=' + encodeURIComponent(query), {
      method: 'GET',
      headers: { 'Accept': 'application/json' },
      signal: abortCtrl.signal
    })
    .then(function (res) {
      if (!res.ok) throw new Error('HTTP ' + res.status);
      return res.json();
    })
    .then(function (data) {
      renderResults(query, data);
    })
    .catch(function (e) {
      if (e && e.name === 'AbortError') return;
      showError();
    });
  }

  function normalizeResponse(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.data)) return data.data;
    return [];
  }

  function renderResults(q, data) {
    var users = normalizeResponse(data);

    currentItems = users;
    activeIndex = users.length > 0 ? 0 : -1;

    if (!users.length) {
      showEmpty(q);
      return;
    }

    var qLower = String(q || '').toLowerCase();
    var html = '';

    for (var i = 0; i < users.length; i++) {
      var u = users[i] || {};
      var rawName = (u.text === null || u.text === undefined) ? '' : String(u.text);

      var safeId = escapeHtml(u.id);
      var safeName = escapeHtml(rawName);

      var displayName = safeName;
      var pos = qLower ? rawName.toLowerCase().indexOf(qLower) : -1;
      if (pos >= 0 && qLower.length > 0) {
        displayName =
          escapeHtml(rawName.substring(0, pos)) +
          '<strong>' + escapeHtml(rawName.substring(pos, pos + qLower.length)) + '</strong>' +
          escapeHtml(rawName.substring(pos + qLower.length));
      }

      var parceiroBadge = '';
      if (u.parceiro) {
        parceiroBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-indigo-100 text-indigo-800 border border-indigo-200"><i class="fas fa-handshake mr-1"></i> Parceiro</span>';
      }

      html += ''
        + '<button type="button" '
        + 'class="user-item w-full text-left px-3 py-2 text-sm hover:bg-gray-50 border-b border-gray-100" '
        + 'data-idx="' + i + '">'
        +   '<div class="flex items-center justify-between gap-3">'
        +     '<div class="font-medium text-gray-900">' + displayName + '</div>'
        +     (parceiroBadge ? '<div class="flex-shrink-0">' + parceiroBadge + '</div>' : '')
        +   '</div>'
        + '</button>';
    }

    setListHtml(html);

    var last = list.querySelector('.user-item:last-child');
    if (last) last.classList.remove('border-b');

    if (activeIndex >= 0) {
      setActive(activeIndex);
    }
  }

  input.addEventListener('input', function () {
    clearTimeout(debounceTimer);
    var q = input.value;
    debounceTimer = setTimeout(function () { fetchUsers(q); }, 250);
  });

  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (activeIndex >= 0 && currentItems[activeIndex]) {
        selectUser(currentItems[activeIndex]);
      }
      return;
    }

    if (list.classList.contains('hidden')) return;

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setActive(activeIndex + 1);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive(activeIndex - 1);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      hideList();
    }
  });

  list.addEventListener('click', function (e) {
    var btn = e.target.closest('.user-item');
    if (!btn) return;

    var idx = parseInt(btn.getAttribute('data-idx'), 10);
    if (currentItems[idx]) selectUser(currentItems[idx]);
  });

  document.addEventListener('click', function (e) {
    if (e.target.closest('#user_search') || e.target.closest('#user_list')) return;
    hideList();
  });

  hideList();
  setTimeout(function () {
    input.focus();
  }, 50);
});
</script>
@endsection
