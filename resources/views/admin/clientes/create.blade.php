@extends('layouts.app')
@section('title', 'Novo Cliente')
@section('brand_route', 'admin.clientes.index')
@section('brand_icon', 'fas fa-users')

@section('content')
<div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
    <div>
        <h1 class="text-2xl font-black text-gray-800">Novo Cliente</h1>
        <p class="text-sm text-gray-400 mt-0.5">Cadastre um cliente rapidamente com geração automática de e-mail e limite de crédito</p>
    </div>
    <div>
        <a href="{{ route('admin.clientes.index') }}" 
           class="inline-flex items-center gap-2 bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-200 text-sm font-bold px-4 py-2.5 rounded-xl transition">
            <i class="fas fa-arrow-left"></i> Voltar
        </a>
    </div>
</div>

{{-- Alertas de Validação --}}
@if ($errors->any())
    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl mb-6" role="alert">
        <h6 class="font-bold flex items-center gap-2"><i class="fas fa-exclamation-triangle"></i> Erros encontrados:</h6>
        <ul class="list-disc pl-5 mt-1.5 text-xs font-semibold">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

{{-- Card do Formulário --}}
<div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 max-w-2xl mx-auto">
    <form action="{{ route('admin.clientes.store') }}" method="POST" id="form-novo-cliente">
        @csrf
        
        <div class="space-y-4">
            {{-- Nome --}}
            <div>
                <label for="name" class="block text-xs font-bold text-gray-500 uppercase mb-1">Nome Completo</label>
                <input type="text" name="name" id="name" value="{{ old('name') }}"
                       placeholder="Ex: João Silva"
                       class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-300 focus:outline-none @error('name') border-red-500 @enderror">
                <p class="text-[10px] text-gray-400 mt-1">
                    <i class="fas fa-info-circle"></i>
                    @if(empty($isParceiro))
                        Se deixado em branco, usaremos o usuário do Instagram, YouTube ou TikTok como nome.
                    @else
                        Se deixado em branco, usaremos o usuário do Instagram ou TikTok como nome.
                    @endif
                </p>
            </div>

            @if(empty($isParceiro))
                @php
                    $oldSoc = old('social_handles', []);
                    $createIg = is_array($oldSoc['instagram'] ?? null) ? array_values($oldSoc['instagram']) : (old('instagram') ? [old('instagram')] : ['']);
                    $createYt = is_array($oldSoc['youtube'] ?? null) ? array_values($oldSoc['youtube']) : (old('youtube') ? [old('youtube')] : ['']);
                    $createTt = is_array($oldSoc['tiktok'] ?? null) ? array_values($oldSoc['tiktok']) : (old('tiktok') ? [old('tiktok')] : ['']);
                @endphp
                <div class="space-y-3"
                     x-data="{
                        handles: {
                            instagram: @js($createIg),
                            youtube: @js($createYt),
                            tiktok: @js($createTt)
                        },
                        add(p) { this.handles[p].push(''); },
                        remove(p, i) { if (this.handles[p].length <= 1) this.handles[p][0] = ''; else this.handles[p].splice(i, 1); }
                     }">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        {{-- Instagram(s) --}}
                        <div class="bg-pink-50/40 border border-pink-200 rounded-xl p-3 space-y-2">
                            <div class="flex items-center justify-between">
                                <label class="block text-xs font-bold text-pink-900 uppercase">
                                    <i class="fab fa-instagram text-pink-600 mr-1"></i> Instagram(s)
                                </label>
                                <button type="button" @click="add('instagram')"
                                        class="text-[11px] font-bold px-2 py-0.5 rounded-lg bg-pink-600 hover:bg-pink-700 text-white transition cursor-pointer">
                                    <i class="fas fa-plus"></i> Outro IG
                                </button>
                            </div>
                            <template x-for="(val, idx) in handles.instagram" :key="'cig-' + idx">
                                <div class="flex items-center gap-1">
                                    <div class="flex flex-1">
                                        <span class="inline-flex items-center px-2.5 rounded-l-lg border border-r-0 border-pink-200 bg-white text-pink-700 font-bold text-xs">@</span>
                                        <input type="text" name="social_handles[instagram][]" x-model="handles.instagram[idx]"
                                               @input="handles.instagram[idx] = handles.instagram[idx].replace(/^@+/, ''); updateClientPreview()"
                                               placeholder="maria_silva"
                                               class="social-preview-input w-full border border-pink-200 bg-white text-gray-900 rounded-r-lg px-2.5 py-2 text-sm focus:ring-2 focus:ring-pink-300 focus:outline-none">
                                    </div>
                                    <button type="button" x-show="handles.instagram.length > 1" @click="remove('instagram', idx); updateClientPreview()"
                                            class="w-8 h-8 rounded-lg bg-white hover:bg-red-100 border border-gray-200 text-gray-600 hover:text-red-700 flex items-center justify-center cursor-pointer">
                                        <i class="fas fa-times text-xs"></i>
                                    </button>
                                </div>
                            </template>
                        </div>

                        {{-- YouTube(s) --}}
                        <div class="bg-red-50/40 border border-red-200 rounded-xl p-3 space-y-2">
                            <div class="flex items-center justify-between">
                                <label class="block text-xs font-bold text-red-900 uppercase">
                                    <i class="fab fa-youtube text-red-600 mr-1"></i> YouTube
                                </label>
                                <button type="button" @click="add('youtube')"
                                        class="text-[11px] font-bold px-2 py-0.5 rounded-lg bg-red-600 hover:bg-red-700 text-white transition cursor-pointer">
                                    <i class="fas fa-plus"></i> Outro YT
                                </button>
                            </div>
                            <template x-for="(val, idx) in handles.youtube" :key="'cyt-' + idx">
                                <div class="flex items-center gap-1">
                                    <div class="flex flex-1">
                                        <span class="inline-flex items-center px-2.5 rounded-l-lg border border-r-0 border-red-200 bg-white text-red-700 font-bold text-xs">@</span>
                                        <input type="text" name="social_handles[youtube][]" x-model="handles.youtube[idx]"
                                               @input="handles.youtube[idx] = handles.youtube[idx].replace(/^@+/, ''); updateClientPreview()"
                                               placeholder="canal_youtube"
                                               class="social-preview-input w-full border border-red-200 bg-white text-gray-900 rounded-r-lg px-2.5 py-2 text-sm focus:ring-2 focus:ring-red-300 focus:outline-none">
                                    </div>
                                    <button type="button" x-show="handles.youtube.length > 1" @click="remove('youtube', idx); updateClientPreview()"
                                            class="w-8 h-8 rounded-lg bg-white hover:bg-red-100 border border-gray-200 text-gray-600 hover:text-red-700 flex items-center justify-center cursor-pointer">
                                        <i class="fas fa-times text-xs"></i>
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- TikTok(s) --}}
                    <div class="bg-gray-50 border border-gray-200 rounded-xl p-3 space-y-2">
                        <div class="flex items-center justify-between">
                            <label class="block text-xs font-bold text-gray-800 uppercase">
                                <i class="fab fa-tiktok text-gray-900 mr-1"></i> TikTok
                            </label>
                            <button type="button" @click="add('tiktok')"
                                    class="text-[11px] font-bold px-2 py-0.5 rounded-lg bg-gray-900 hover:bg-black text-white transition cursor-pointer">
                                <i class="fas fa-plus"></i> Outro TikTok
                            </button>
                        </div>
                        <template x-for="(val, idx) in handles.tiktok" :key="'ctt-' + idx">
                            <div class="flex items-center gap-1">
                                <div class="flex flex-1">
                                    <span class="inline-flex items-center px-2.5 rounded-l-lg border border-r-0 border-gray-300 bg-white text-gray-700 font-bold text-xs">@</span>
                                    <input type="text" name="social_handles[tiktok][]" x-model="handles.tiktok[idx]"
                                           @input="handles.tiktok[idx] = handles.tiktok[idx].replace(/^@+/, ''); updateClientPreview()"
                                           placeholder="usuario_tiktok"
                                           class="social-preview-input w-full border border-gray-300 bg-white text-gray-900 rounded-r-lg px-2.5 py-2 text-sm focus:ring-2 focus:ring-gray-400 focus:outline-none">
                                </div>
                                <button type="button" x-show="handles.tiktok.length > 1" @click="remove('tiktok', idx); updateClientPreview()"
                                        class="w-8 h-8 rounded-lg bg-white hover:bg-red-100 border border-gray-200 text-gray-600 hover:text-red-700 flex items-center justify-center cursor-pointer">
                                    <i class="fas fa-times text-xs"></i>
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
            @else
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    {{-- Instagram --}}
                    <div>
                        <label for="instagram" class="block text-xs font-bold text-gray-500 uppercase mb-1">
                            <i class="fab fa-instagram text-pink-500 mr-1"></i> Instagram
                        </label>
                        <div class="flex">
                            <span class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-gray-200 bg-gray-50 text-gray-500 text-sm">@</span>
                            <input type="text" name="instagram" id="instagram" value="{{ old('instagram') }}"
                                   placeholder="usuario"
                                   class="w-full border border-gray-200 rounded-r-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-300 focus:outline-none">
                        </div>
                        <p class="text-[10px] text-gray-400 mt-1">Apenas o nome de usuário (ex: maria_silva)</p>
                    </div>

                    {{-- TikTok --}}
                    <div>
                        <label for="tiktok" class="block text-xs font-bold text-gray-500 uppercase mb-1">
                            <i class="fab fa-tiktok text-black mr-1"></i> TikTok
                        </label>
                        <div class="flex">
                            <span class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-gray-200 bg-gray-50 text-gray-500 text-sm">@</span>
                            <input type="text" name="tiktok" id="tiktok" value="{{ old('tiktok') }}"
                                   placeholder="usuario"
                                   class="w-full border border-gray-200 rounded-r-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-300 focus:outline-none">
                        </div>
                        <p class="text-[10px] text-gray-400 mt-1">Apenas o nome de usuário (ex: maria_silva)</p>
                    </div>
                </div>
            @endif

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                {{-- Telefone / WhatsApp --}}
                <div>
                    <label for="telefone" class="block text-xs font-bold text-gray-500 uppercase mb-1">
                        <i class="fab fa-whatsapp text-emerald-500 mr-1"></i> Telefone / WhatsApp
                    </label>
                    <div class="flex">
                        <span class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-gray-200 bg-gray-50 text-gray-500 text-sm"><i class="fas fa-phone"></i></span>
                        <input type="text" name="telefone" id="telefone" value="{{ old('telefone', old('phone', old('whatsapp'))) }}"
                               placeholder="(11) 99999-9999"
                               class="w-full border border-gray-200 rounded-r-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-300 focus:outline-none @error('telefone') border-red-500 @enderror">
                    </div>
                    <p class="text-[10px] text-gray-400 mt-1">Celular com DDD para mensagens e avisos</p>
                </div>

                {{-- Limite de Crédito --}}
                <div>
                    <label for="limite_credito" class="block text-xs font-bold text-gray-500 uppercase mb-1">
                        <i class="fas fa-wallet text-indigo-500 mr-1"></i> Limite de Crédito (R$)
                    </label>
                    <div class="flex">
                        <span class="inline-flex items-center px-3 rounded-l-lg border border-r-0 border-gray-200 bg-gray-50 text-gray-500 text-sm">R$</span>
                        <input type="number" step="0.01" min="0" name="limite_credito" id="limite_credito" 
                               value="{{ old('limite_credito', '300.00') }}"
                               placeholder="300,00"
                               class="w-full border border-gray-200 rounded-r-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-300 focus:outline-none @error('limite_credito') border-red-500 @enderror">
                    </div>
                    <p class="text-[10px] text-gray-400 mt-1">Limite inicial (Padrão: R$ 300,00)</p>
                </div>
            </div>

            {{-- Caixa de Preview em Tempo Real --}}
            <div id="preview-box" class="bg-gray-50 border border-gray-150 rounded-xl p-4 hidden">
                <h6 class="text-xs font-bold text-gray-500 flex items-center gap-1.5 mb-2"><i class="fas fa-eye"></i> Prévia do Cliente:</h6>
                <div class="text-xs text-gray-600 space-y-1">
                    <p><i class="fas fa-user text-gray-400 w-4"></i> <strong>Nome Usado:</strong> <span id="preview-nome">—</span></p>
                    <p><i class="fas fa-envelope text-gray-400 w-4"></i> <strong>E-mail Gerado:</strong> <span id="preview-email">—</span></p>
                </div>
            </div>
        </div>

        {{-- Botões --}}
        <div class="flex justify-end gap-3 mt-6 pt-4 border-t border-gray-100">
            <a href="{{ route('admin.clientes.index') }}" 
               class="bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-200 font-bold px-5 py-2.5 rounded-xl text-sm transition">
                Cancelar
            </a>
            <button type="submit" 
                    class="bg-indigo-600 hover:bg-indigo-700 text-white font-semibold px-6 py-2.5 rounded-xl text-sm transition shadow-sm">
                <i class="fas fa-save mr-1.5"></i> Salvar Cliente
            </button>
        </div>
    </form>
</div>

<script>
    function updateClientPreview() {
        const inputName = document.getElementById('name');
        const previewBox = document.getElementById('preview-box');
        const previewNome = document.getElementById('preview-nome');
        const previewEmail = document.getElementById('preview-email');
        if (!inputName || !previewBox) return;

        const nameVal = inputName.value.trim();
        const firstVal = (selector) => {
            const nodes = document.querySelectorAll(selector);
            for (const n of nodes) {
                const v = (n.value || '').replace(/^@+/, '').trim();
                if (v) return v;
            }
            return '';
        };

        const instaVal = firstVal('input[name="social_handles[instagram][]"], #instagram');
        const ytVal = firstVal('input[name="social_handles[youtube][]"]');
        const tiktokVal = firstVal('input[name="social_handles[tiktok][]"], #tiktok');

        const finalName = nameVal || instaVal || ytVal || tiktokVal;

        if (finalName) {
            const safeEmailName = finalName.toLowerCase().replace(/[^a-z0-9]/g, '');
            previewNome.textContent = finalName;
            previewEmail.textContent = safeEmailName ? `${safeEmailName}@mania.com` : '—';
            previewBox.classList.remove('hidden');
        } else {
            previewBox.classList.add('hidden');
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        ['#name', '#instagram', '#tiktok'].forEach(sel => {
            const el = document.querySelector(sel);
            if (el) el.addEventListener('input', updateClientPreview);
        });
        updateClientPreview();
    });
</script>
@endsection
