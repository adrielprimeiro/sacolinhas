@extends('layouts.app')

@section('title', 'Importador de Grade Melissa (Continente)')

@section('content')
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6" x-data="melissaGradeIndex()">

    {{-- Cabeçalho --}}
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-0.5 text-xs font-bold uppercase rounded-full bg-indigo-100 text-indigo-800 border border-indigo-200">
                    Exclusivo Matriz
                </span>
                <span class="px-2.5 py-0.5 text-xs font-semibold rounded-full bg-emerald-100 text-emerald-800 border border-emerald-200">
                    Motor Híbrido (Catálogo + Memória + Lens)
                </span>
            </div>
            <h1 class="text-2xl font-bold text-gray-900 mt-1">Importador de Grade — Clube Melissa Continente</h1>
            <p class="text-sm text-gray-600 mt-0.5">
                Arraste os prints semanais do WhatsApp: o sistema recorta a miniatura F11, reconhece modelo/cor pela base visual local e lê todas as grades automaticamente.
            </p>
        </div>

        <div class="flex items-center gap-2">
            <button type="button"
                    @click="syncCatalog(false)"
                    :disabled="syncing"
                    style="background-color:#111827;color:#ffffff;"
                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-lg text-sm font-semibold bg-gray-900 hover:bg-gray-800 text-white shadow-sm transition disabled:opacity-60">
                <i class="fas" :class="syncing ? 'fa-spinner fa-spin' : 'fa-rotate'"></i>
                <span x-text="syncing ? 'Sincronizando Catálogo...' : 'Sincronizar Catálogo Melissa'"></span>
            </button>
        </div>
    </div>

    {{-- Alertas --}}
    @if(session('success'))
        <div class="mb-4 p-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm flex items-center gap-2">
            <i class="fas fa-check-circle text-emerald-600"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif
    @if(session('error'))
        <div class="mb-4 p-4 rounded-lg bg-red-50 border border-red-200 text-red-900 text-sm flex items-center gap-2">
            <i class="fas fa-exclamation-triangle text-red-600"></i>
            <span>{{ session('error') }}</span>
        </div>
    @endif
    @if($errors->any())
        <div class="mb-4 p-4 rounded-lg bg-red-50 border border-red-200 text-red-900 text-sm">
            <ul class="list-disc pl-5 space-y-1">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div x-show="syncMessage" x-cloak class="mb-4 p-4 rounded-lg text-sm flex items-center justify-between border"
         :class="syncError ? 'bg-red-50 border-red-200 text-red-900' : 'bg-emerald-50 border-emerald-200 text-emerald-900'">
        <div class="flex items-center gap-2">
            <i class="fas" :class="syncError ? 'fa-exclamation-circle text-red-600' : 'fa-check-circle text-emerald-600'"></i>
            <span x-text="syncMessage"></span>
        </div>
        <button type="button" @click="syncMessage = ''" class="text-gray-600 hover:text-gray-900"><i class="fas fa-times"></i></button>
    </div>

    {{-- Cards de Status do Motor Híbrido --}}
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">Catálogo Oficial Indexado</span>
                <span class="w-8 h-8 rounded-lg bg-indigo-100 text-indigo-700 flex items-center justify-center">
                    <i class="fas fa-database"></i>
                </span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-gray-900" x-text="catalogTotal">{{ $catalogTotal }}</span>
                <span class="text-xs text-gray-600">SKUs com vetor visual</span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
                Último sync: {{ $lastSync ? \Carbon\Carbon::parse($lastSync)->format('d/m/Y H:i') : 'Ainda não sincronizado' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">Memória Visual Aprendida</span>
                <span class="w-8 h-8 rounded-lg bg-emerald-100 text-emerald-700 flex items-center justify-center">
                    <i class="fas fa-brain"></i>
                </span>
            </div>
            <div class="mt-2 flex items-baseline gap-2">
                <span class="text-2xl font-bold text-gray-900" x-text="memoryTotal">{{ $memoryTotal }}</span>
                <span class="text-xs text-gray-600">prints memorizados</span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
                Cada modelo confirmado fica gravado para match ~99% nos próximos lotes.
            </p>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">Fallback Google Lens API</span>
                <span class="w-8 h-8 rounded-lg {{ $lensConfigured ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-700' }} flex items-center justify-center">
                    <i class="fas fa-camera-retro"></i>
                </span>
            </div>
            <div class="mt-2 flex items-center gap-2">
                @if($lensConfigured)
                    <span class="px-2 py-0.5 text-xs font-bold rounded bg-emerald-100 text-emerald-800">Ativa (Automático &lt; 82%)</span>
                @else
                    <span class="px-2 py-0.5 text-xs font-bold rounded bg-amber-100 text-amber-900">Modo Manual (Opcional)</span>
                @endif
            </div>
            <p class="text-xs text-gray-500 mt-1">
                @if($lensConfigured)
                    Consulta automática quando a confiança local ficar abaixo de 82%.
                @else
                    Para fallback automático via API, adicione <code class="text-gray-800 bg-gray-100 px-1 rounded">SERPAPI_KEY</code> ou <code class="text-gray-800 bg-gray-100 px-1 rounded">SEARCHAPI_KEY</code> no <code class="text-gray-800 bg-gray-100 px-1 rounded">.env</code>.
                @endif
            </p>
        </div>
    </div>

    {{-- Formulário de Upload (Drag & Drop) --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-xs p-6 mb-8">
        <h2 class="text-lg font-bold text-gray-900 mb-1 flex items-center gap-2">
            <i class="fas fa-cloud-upload-alt text-indigo-600"></i>
            Processar Novo Lote de Prints
        </h2>
        <p class="text-xs text-gray-600 mb-4">
            Selecione ou arraste todos os prints da semana de uma vez (até 120 imagens). Em ~15–25 segundos a tela de conferência lado a lado abrirá pronta.
        </p>

        <form action="{{ route('admin.melissa-grade.upload') }}" method="POST" enctype="multipart/form-data"
              @submit="submitting = true">
            @csrf

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Nome do Lote</label>
                    <input type="text" name="titulo"
                           value="Lote Continente {{ now()->format('d/m/Y') }}"
                           class="w-full rounded-lg border border-gray-300 bg-white text-gray-900 px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Planilha Google Sheets Destino (opcional)</label>
                    <input type="text" name="google_sheet_url"
                           value="{{ $defaultSheetUrl }}"
                           placeholder="https://docs.google.com/spreadsheets/d/..."
                           class="w-full rounded-lg border border-gray-300 bg-white text-gray-900 px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
                </div>
            </div>

            <div class="border-2 border-dashed rounded-xl p-8 text-center transition cursor-pointer"
                 :class="dragging ? 'border-indigo-500 bg-indigo-50' : 'border-gray-300 bg-gray-50 hover:bg-gray-100'"
                 @dragover.prevent="dragging = true"
                 @dragleave.prevent="dragging = false"
                 @drop.prevent="handleDrop($event)"
                 @click="$refs.fileInput.click()">
                <input type="file" name="images[]" x-ref="fileInput" multiple accept="image/*" class="hidden"
                       @change="handleSelect($event)">
                <i class="fas fa-images text-3xl text-indigo-500 mb-2"></i>
                <p class="text-sm font-semibold text-gray-900">
                    Clique para selecionar ou arraste os prints do WhatsApp aqui
                </p>
                <p class="text-xs text-gray-600 mt-1">
                    Formatos aceitos: JPEG, PNG, WEBP · Os arquivos serão ordenados automaticamente pela hora do print
                </p>
                <div x-show="fileCount > 0" x-cloak class="mt-3 inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-indigo-600 text-white text-xs font-bold">
                    <i class="fas fa-check"></i>
                    <span x-text="fileCount + ' imagem(ns) pronta(s) para processar'"></span>
                </div>
            </div>

            <div class="mt-4 flex items-center justify-between gap-4">
                <p class="text-xs text-gray-600">
                    @if($catalogTotal === 0)
                        <span class="text-amber-800 font-semibold"><i class="fas fa-info-circle mr-1"></i>Dica: clique em "Sincronizar Catálogo Melissa" acima antes do primeiro lote.</span>
                    @else
                        Base pronta com <strong>{{ $catalogTotal + $memoryTotal }}</strong> vetores visuais.
                    @endif
                </p>

                <button type="submit"
                        :disabled="submitting || fileCount === 0"
                        style="background-color:#4f46e5;color:#ffffff;"
                        class="inline-flex items-center gap-2 px-6 py-2.5 rounded-lg text-sm font-bold bg-indigo-600 hover:bg-indigo-700 text-white shadow-sm transition disabled:opacity-50">
                    <i class="fas" :class="submitting ? 'fa-spinner fa-spin' : 'fa-wand-magic-sparkles'"></i>
                    <span x-text="submitting ? 'Processando prints e identificando modelos...' : 'Processar Lote Agora'"></span>
                </button>
            </div>
        </form>
    </div>

    {{-- Lotes Recentes --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-xs overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 class="text-base font-bold text-gray-900">Lotes Recentes</h2>
            <span class="text-xs text-gray-600">{{ $batches->count() }} lote(s)</span>
        </div>

        @if($batches->isEmpty())
            <div class="p-8 text-center text-sm text-gray-600">
                Nenhum lote processado ainda. Envie os prints acima para começar.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-100 text-gray-800 text-xs uppercase font-bold">
                        <tr>
                            <th class="px-4 py-3 text-left">Lote</th>
                            <th class="px-4 py-3 text-center">Prints</th>
                            <th class="px-4 py-3 text-center">Total Pares</th>
                            <th class="px-4 py-3 text-right">Valor Ref. Site</th>
                            <th class="px-4 py-3 text-center">Conferência</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-900">
                        @foreach($batches as $b)
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3">
                                    <a href="{{ route('admin.melissa-grade.show', $b) }}" class="font-bold text-indigo-700 hover:underline">
                                        {{ $b->titulo }}
                                    </a>
                                    <div class="text-xs text-gray-500">
                                        {{ $b->created_at->format('d/m/Y H:i') }}
                                        @if($b->log_resumo) · {{ $b->log_resumo }} @endif
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-center font-semibold">{{ $b->items_count }}</td>
                                <td class="px-4 py-3 text-center font-bold text-gray-900">{{ $b->total_pares }}</td>
                                <td class="px-4 py-3 text-right font-semibold text-gray-800">
                                    R$ {{ number_format($b->valor_total_ref, 2, ',', '.') }}
                                </td>
                                <td class="px-4 py-3 text-center text-xs">
                                    <span class="px-2 py-0.5 rounded-full font-semibold bg-emerald-100 text-emerald-800">
                                        {{ $b->confirmados_count }}/{{ $b->items_count }} ok
                                    </span>
                                    @if($b->divergencias_count > 0)
                                        <span class="ml-1 px-2 py-0.5 rounded-full font-semibold bg-red-100 text-red-800">
                                            {{ $b->divergencias_count }} div.
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-center">
                                    @if($b->status === 'concluido')
                                        <span class="px-2 py-0.5 text-xs font-bold rounded bg-emerald-100 text-emerald-800">Exportado</span>
                                    @elseif($b->status === 'erro')
                                        <span class="px-2 py-0.5 text-xs font-bold rounded bg-red-100 text-red-800">Erro</span>
                                    @else
                                        <span class="px-2 py-0.5 text-xs font-bold rounded bg-amber-100 text-amber-900">Em revisão</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap space-x-1">
                                    <a href="{{ route('admin.melissa-grade.show', $b) }}"
                                       style="background-color:#4f46e5;color:#ffffff;"
                                       class="inline-flex items-center gap-1 px-3 py-1.5 rounded-md text-xs font-semibold bg-indigo-600 hover:bg-indigo-700 text-white">
                                        <i class="fas fa-eye"></i> Conferir
                                    </a>
                                    <a href="{{ route('admin.melissa-grade.export.xlsx', $b) }}"
                                       style="background-color:#059669;color:#ffffff;"
                                       class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-md text-xs font-semibold bg-green-600 hover:bg-green-700 text-white"
                                       title="Baixar Excel">
                                        <i class="fas fa-file-excel"></i>
                                    </a>
                                    <form action="{{ route('admin.melissa-grade.destroy', $b) }}" method="POST" class="inline"
                                          onsubmit="return confirm('Remover este lote e os prints temporários?')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit"
                                                class="inline-flex items-center px-2.5 py-1.5 rounded-md text-xs font-semibold bg-gray-200 hover:bg-red-600 hover:text-white text-gray-800 transition"
                                                title="Excluir lote">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<script>
function melissaGradeIndex() {
    return {
        dragging: false,
        submitting: false,
        syncing: false,
        fileCount: 0,
        catalogTotal: {{ (int) $catalogTotal }},
        memoryTotal: {{ (int) $memoryTotal }},
        syncMessage: '',
        syncError: false,

        handleSelect(e) {
            this.fileCount = e.target.files ? e.target.files.length : 0;
        },

        handleDrop(e) {
            this.dragging = false;
            const dt = new DataTransfer();
            for (const f of e.dataTransfer.files) {
                if (f.type.startsWith('image/')) dt.items.add(f);
            }
            this.$refs.fileInput.files = dt.files;
            this.fileCount = dt.files.length;
        },

        async syncCatalog(force) {
            this.syncing = true;
            this.syncMessage = '';
            this.syncError = false;
            try {
                const res = await fetch("{{ route('admin.melissa-grade.sync-catalog') }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ force }),
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    this.syncError = true;
                    this.syncMessage = data.message || 'Erro ao sincronizar catálogo.';
                } else {
                    this.syncMessage = data.message;
                    if (data.summary) {
                        this.catalogTotal = (data.summary.db_total || 0) - (data.summary.db_memory_total || 0);
                        this.memoryTotal = data.summary.db_memory_total || 0;
                    }
                }
            } catch (err) {
                this.syncError = true;
                this.syncMessage = 'Falha de rede: ' + err.message;
            } finally {
                this.syncing = false;
            }
        }
    };
}
</script>
@endsection
