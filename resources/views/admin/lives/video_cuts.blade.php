@extends('layouts.app')

@section('title', 'Cortes de Vídeo da Live')

@section('content')
<style>
    /* Estilos de rolagem visíveis e universais para modais no Tailwind 2.2 */
    .custom-modal-scroll {
        scrollbar-width: thin !important;
        scrollbar-color: #94a3b8 #f1f5f9 !important;
    }
    .custom-modal-scroll::-webkit-scrollbar,
    #trans-modal-results-list::-webkit-scrollbar,
    #transcription-sentences-list::-webkit-scrollbar,
    #batch-render-failures-list::-webkit-scrollbar {
        width: 10px !important;
        height: 10px !important;
        display: block !important;
    }
    .custom-modal-scroll::-webkit-scrollbar-track,
    #trans-modal-results-list::-webkit-scrollbar-track,
    #transcription-sentences-list::-webkit-scrollbar-track,
    #batch-render-failures-list::-webkit-scrollbar-track {
        background: #f1f5f9 !important;
        border-radius: 8px !important;
    }
    .custom-modal-scroll::-webkit-scrollbar-thumb,
    #trans-modal-results-list::-webkit-scrollbar-thumb,
    #transcription-sentences-list::-webkit-scrollbar-thumb,
    #batch-render-failures-list::-webkit-scrollbar-thumb {
        background-color: #94a3b8 !important;
        border-radius: 8px !important;
        border: 2px solid #f1f5f9 !important;
    }
    .custom-modal-scroll::-webkit-scrollbar-thumb:hover,
    #trans-modal-results-list::-webkit-scrollbar-thumb:hover,
    #transcription-sentences-list::-webkit-scrollbar-thumb:hover,
    #batch-render-failures-list::-webkit-scrollbar-thumb:hover {
        background-color: #64748b !important;
    }
</style>
<div class="container mx-auto p-4 sm:p-6 max-w-7xl">
    
    @if(session('success'))
        <div class="mb-5 bg-emerald-50 border border-emerald-300 text-emerald-900 px-4 py-3 rounded-2xl flex items-center gap-3 shadow-sm">
            <i class="fas fa-check-circle text-emerald-600 text-xl shrink-0"></i>
            <div class="font-bold text-sm leading-snug">{{ session('success') }}</div>
        </div>
    @endif

    @if(session('error'))
        <div class="mb-5 bg-red-50 border border-red-300 text-red-900 px-4 py-3 rounded-2xl flex items-center gap-3 shadow-sm">
            <i class="fas fa-exclamation-triangle text-red-600 text-xl shrink-0"></i>
            <div class="font-bold text-sm leading-snug">{{ session('error') }}</div>
        </div>
    @endif

    <!-- Cálculo dos Status das Etapas (Passos 1 a 6) -->
    @php
        $step1Done = !empty($recordingUrl);
        $step2Done = !empty($transcriptionData) && count($transcriptionData) > 0;
        $step3Done = ($stats['total_items'] > 0 && $stats['items_with_cuts'] >= $stats['total_items']);
        $step3Partial = ($stats['items_with_cuts'] > 0 && $stats['items_with_cuts'] < $stats['total_items']);
        $step4Done = ($stats['total_items'] > 0 && $stats['items_rendered'] >= $stats['total_items']);
        $step4Partial = ($stats['items_rendered'] > 0 && $stats['items_rendered'] < $stats['total_items']);
        $step5Done = ($stats['total_items'] > 0 && ($stats['items_edited'] ?? 0) >= $stats['total_items']);
        $step5Partial = (($stats['items_edited'] ?? 0) > 0);
        $step6Done = ($stats['total_items'] > 0 && ($stats['items_published_total'] ?? 0) >= $stats['total_items']);
        $step6Partial = (($stats['items_published_total'] ?? 0) > 0);
    @endphp

    <!-- Top Header Bar -->
    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="flex flex-col sm:flex-row sm:items-center gap-4">
            <a href="{{ route('admin.live-chat.dashboard', ['live_id' => $live->id]) }}" class="w-10 h-10 rounded-xl bg-gray-100 hover:bg-gray-200 flex items-center justify-center text-gray-700 transition shadow-xs shrink-0" title="Voltar ao Painel da Live">
                <i class="fas fa-arrow-left"></i>
            </a>
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black uppercase tracking-wider bg-indigo-100 text-indigo-800 border border-indigo-200">
                        Cortes & Vídeos
                    </span>
                    <span class="text-xs text-gray-500 font-bold">
                        {{ $live->data ? $live->data->format('d/m/Y') : 'Data n/d' }} &bull; {{ $live->tipo_live_formatado }}
                    </span>
                    @if($live->ativo)
                        <span class="bg-red-600 text-white text-[10px] font-black px-2 py-0.5 rounded-full animate-pulse flex items-center gap-1 shadow-xs">
                            <span class="w-1.5 h-1.5 rounded-full bg-white animate-ping"></span> AO VIVO
                        </span>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-3 mt-1.5">
                    <h1 class="text-xl sm:text-2xl font-black text-gray-900 flex items-center gap-2">
                        <i class="fas fa-film text-indigo-600"></i>
                        <span>Fatiador de Vídeos</span>
                    </h1>

                    <!-- Seletor de Live -->
                    @if(isset($lives) && count($lives) > 0)
                        <div class="flex items-center gap-2 bg-indigo-50/70 border border-indigo-200 rounded-xl px-2.5 py-1 shadow-xs">
                            <label for="live-selector-cuts" class="text-xs font-black text-indigo-900 flex items-center gap-1">
                                <i class="fas fa-video text-indigo-600"></i> Live:
                            </label>
                            <select 
                                id="live-selector-cuts" 
                                onchange="if(this.value) window.location.href = '/admin/lives/' + this.value + '/cortes'"
                                class="text-xs font-black text-gray-900 bg-white border border-indigo-200 rounded-lg px-2 py-1 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none cursor-pointer max-w-[200px] sm:max-w-[260px] truncate"
                            >
                                @foreach($lives as $l)
                                    <option value="{{ $l->id }}" {{ $l->id == $live->id ? 'selected' : '' }}>
                                        #{{ $l->id }} - {{ $l->nome ?: 'Live de ' . date('d/m', strtotime($l->created_at)) }} {{ $l->ativo ? '🔴' : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <!-- Badges / Stats & Ação Principal -->
        <div class="flex flex-wrap items-center gap-2.5">
            <div class="bg-gray-50 border border-gray-200 px-3.5 py-1.5 rounded-xl flex items-center gap-3 shadow-xs">
                <div class="text-center">
                    <div class="text-[10px] uppercase font-bold text-gray-500">Itens</div>
                    <div id="stat-total-items" class="text-sm font-black text-gray-900">{{ $stats['total_items'] }}</div>
                </div>
                <div class="w-px h-5 bg-gray-200"></div>
                <div class="text-center">
                    <div class="text-[10px] uppercase font-bold text-teal-700">Minutados (IA)</div>
                    <div id="stat-items-with-cuts" class="text-sm font-black text-teal-800">{{ $stats['items_with_cuts'] }}</div>
                </div>
                <div class="w-px h-5 bg-gray-200"></div>
                <div class="text-center">
                    <div class="text-[10px] uppercase font-bold text-indigo-700">Fatiados</div>
                    <div id="stat-items-rendered" class="text-sm font-black text-indigo-800">{{ $stats['items_rendered'] }}</div>
                </div>
                <div class="w-px h-5 bg-gray-200"></div>
                <div class="text-center">
                    <div class="text-[10px] uppercase font-bold text-purple-700">Editados (Selo)</div>
                    <div id="stat-items-edited" class="text-sm font-black text-purple-800">{{ $stats['items_edited'] ?? 0 }}</div>
                </div>
            </div>

            <!-- Filtro de Início por Código -->
            <div class="flex items-center gap-1 bg-white border border-gray-200 rounded-xl px-2.5 py-1.5 shadow-xs" title="Defina um código para processar apenas dele em diante (ex: 20)">
                <span class="text-[10px] uppercase font-extrabold text-gray-500 whitespace-nowrap">A partir do #:</span>
                <input type="number" id="global-start-code" placeholder="Tudo" min="1" class="w-14 px-1 py-0.5 text-xs font-black text-center bg-gray-50 border border-gray-300 rounded-lg focus:bg-white focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 text-gray-900">
            </div>

            <!-- Ajuste de Sincronia de Áudio & Reparo de Sinal -->
            <div class="flex items-center gap-1.5 bg-white border border-gray-200 rounded-xl px-2.5 py-1.5 shadow-xs" title="Compensação de atraso do som em relação aos movimentos da boca">
                <i class="fas fa-volume-high text-indigo-600 text-xs"></i>
                <span class="text-[10px] uppercase font-extrabold text-gray-500 whitespace-nowrap">Sincronia:</span>
                <select id="header-audio-offset" onchange="handleAudioOffsetChange(this.value)" class="audio-offset-select text-xs font-black bg-gray-50 border border-gray-300 rounded-lg px-2 py-0.5 focus:bg-white focus:border-indigo-500 text-gray-900 cursor-pointer">
                    <option value="0.0" {{ abs(($live->audio_offset_sec ?? 0) - 0.0) < 0.05 ? 'selected' : '' }}>0.0s (Padrão)</option>
                    <option value="0.5" {{ abs(($live->audio_offset_sec ?? 0) - 0.5) < 0.05 ? 'selected' : '' }}>+0.5s</option>
                    <option value="0.8" {{ abs(($live->audio_offset_sec ?? 0) - 0.8) < 0.05 ? 'selected' : '' }}>+0.8s</option>
                    <option value="1.0" {{ abs(($live->audio_offset_sec ?? 0) - 1.0) < 0.05 ? 'selected' : '' }}>+1.0s</option>
                    <option value="1.2" {{ abs(($live->audio_offset_sec ?? 0) - 1.2) < 0.05 ? 'selected' : '' }}>+1.2s</option>
                    <option value="1.5" {{ abs(($live->audio_offset_sec ?? 0) - 1.5) < 0.05 ? 'selected' : '' }}>+1.5s</option>
                    <option value="2.0" {{ abs(($live->audio_offset_sec ?? 0) - 2.0) < 0.05 ? 'selected' : '' }}>+2.0s</option>
                    @if(!in_array(round($live->audio_offset_sec ?? 0, 1), [0.0, 0.5, 0.8, 1.0, 1.2, 1.5, 2.0]))
                    <option value="{{ $live->audio_offset_sec }}" selected>{{ sprintf('%+.2fs', $live->audio_offset_sec) }}</option>
                    @endif
                </select>
                <button type="button" onclick="repairLiveRecording()" id="btn-repair-recording" title="Escanear e reparar congelamentos/sincronia da transmissão com FFmpeg" class="px-2 py-0.5 rounded-lg text-xs font-bold bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 transition active:scale-95 cursor-pointer flex items-center gap-1 shadow-2xs">
                    <i class="fas fa-wrench text-indigo-600 text-[10px]"></i>
                    <span class="text-[11px] font-extrabold">Reparar Sinal</span>
                </button>
            </div>

            <!-- PASSOS INDIVIDUAIS (1 A 6) -->
            <div class="inline-flex rounded-xl shadow-xs border border-gray-200 bg-gray-100 p-1 gap-1 flex-wrap">
                <!-- 1. Baixar Vídeo -->
                <button type="button" onclick="openStep1Modal()" id="btn-step1-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step1Done ? 'background-color: #16a34a; color: #ffffff !important;' : 'background-color: #d97706; color: #ffffff !important;' }}" title="Passo 1: Baixar ou carregar gravação da live">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">1</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Baixar Vídeo</span>
                    @if($step1Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>

                <!-- 2. Transcrever -->
                <button type="button" onclick="openStep2Modal()" id="btn-step2-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step2Done ? 'background-color: #16a34a; color: #ffffff !important;' : 'background-color: #0d9488; color: #ffffff !important;' }}" title="Passo 2: Transcrever áudio com Whisper IA">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">2</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Transcrever</span>
                    @if($step2Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>

                <!-- 3. Minutar IA -->
                <button type="button" onclick="openStep3Modal()" id="btn-step3-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step3Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step3Partial ? 'background-color: #9333ea; color: #ffffff !important;' : 'background-color: #6b7280; color: #ffffff !important;') }}" title="Passo 3: Minutar peças com Severino IA">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">3</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Minutar IA</span>
                    @if($step3Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>

                <!-- 4. Fatiar -->
                <button type="button" onclick="openStep4Modal()" id="btn-step4-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step4Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step4Partial ? 'background-color: #4f46e5; color: #ffffff !important;' : 'background-color: #6b7280; color: #ffffff !important;') }}" title="Passo 4: Gerar cortes MP4 com FFmpeg">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">4</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Fatiar</span>
                    @if($step4Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>

                <!-- 5. Edição (Selo/Marca) -->
                <button type="button" onclick="openStep5Modal()" id="btn-step5-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step5Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step5Partial ? 'background-color: #9333ea; color: #ffffff !important;' : 'background-color: #6b7280; color: #ffffff !important;') }}" title="Passo 5: Aplicar Selo de Autenticidade e Logo da Marca">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">5</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Edição</span>
                    @if($step5Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>

                <!-- 6. Publicar -->
                <button type="button" onclick="openStep6Modal()" id="btn-step6-header" class="px-2.5 py-1.5 rounded-lg text-xs font-extrabold flex items-center gap-1.5 transition active:scale-95 cursor-pointer shadow-xs" style="{{ $step6Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step6Partial ? 'background-color: #2563eb; color: #ffffff !important;' : 'background-color: #6b7280; color: #ffffff !important;') }}" title="Passo 6: Publicar nas redes sociais (YouTube, TikTok, Instagram)">
                    <span class="w-4 h-4 rounded-full flex items-center justify-center text-[10px] font-black" style="background-color: rgba(255,255,255,0.25); color: #ffffff !important;">6</span>
                    <span style="color: #ffffff !important; font-weight: 800;">Publicar</span>
                    @if($step6Done) <i class="fas fa-check text-white text-[10px]"></i> @endif
                </button>
            </div>

            @if(!empty($youtubeAccount))
                <button type="button" onclick="batchUploadToYouTube()" id="btn-youtube-batch" class="bg-red-600 hover:bg-red-700 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #dc2626; color: #ffffff !important;" title="Publicar todas as peças não-vendidas no canal '{{ $youtubeAccount->channel_name }}'">
                    <i class="fab fa-youtube text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 800;">Publicar Shorts</span>
                </button>
            @else
                <a href="{{ route('admin.youtube.connect') }}" class="bg-red-600 hover:bg-red-700 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #dc2626; color: #ffffff !important;" title="Conectar Canal do YouTube para postar Shorts automaticamente">
                    <i class="fab fa-youtube text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 800;">Conectar YouTube</span>
                </a>
            @endif

            <button type="button" onclick="openTikTokWebUploader()" id="btn-tiktok-batch" class="bg-slate-900 hover:bg-black text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #0f172a; color: #ffffff !important;" title="Abrir TikTok Web Creator para envio de vídeos">
                <i class="fab fa-tiktok text-white"></i>
                <span style="color: #ffffff !important; font-weight: 800;">TikTok Web</span>
            </button>

            @if(!empty($instagramAccount))
                <button type="button" onclick="batchUploadToInstagram()" id="btn-instagram-batch" class="hover:opacity-95 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;" title="Publicar todas as peças não-vendidas no Instagram Reels '{{ $instagramAccount->channel_name }}'">
                    <i class="fab fa-instagram text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 800;">Publicar Instagram</span>
                </button>
            @else
                <a href="{{ route('admin.instagram.connect') }}" class="hover:opacity-95 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;" title="Conectar Conta do Instagram para postar Reels automaticamente">
                    <i class="fab fa-instagram text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 800;">Conectar Instagram</span>
                </a>
            @endif

            <button type="button" onclick="openCutAuditModal()" id="btn-audit-cuts-header" class="bg-emerald-700 hover:bg-emerald-800 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #047857; color: #ffffff !important;" title="Auditar se cada corte de vídeo corresponde ao item cadastrado (Transcrição + Visão IA + Grade Visual)">
                <i class="fas fa-shield-alt text-white"></i>
                <span style="color: #ffffff !important; font-weight: 800;">Auditar Cortes</span>
                @if(($stats['items_audit_mismatch'] ?? 0) > 0)
                    <span id="header-audit-mismatch-pill" class="px-1.5 py-0.5 rounded-full text-[10px] font-black" style="background-color: #dc2626; color: #ffffff !important;">{{ $stats['items_audit_mismatch'] }}</span>
                @else
                    <span id="header-audit-mismatch-pill" class="hidden px-1.5 py-0.5 rounded-full text-[10px] font-black" style="background-color: #dc2626; color: #ffffff !important;">0</span>
                @endif
            </button>

            <button type="button" onclick="triggerAutoProcess()" id="btn-auto-process" class="bg-gradient-to-r from-purple-600 to-indigo-600 hover:from-purple-700 hover:to-indigo-700 text-white font-extrabold px-3 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" title="Executar todo o fluxo automaticamente">
                <i class="fas fa-magic text-white"></i>
                <span class="text-white font-black">Auto-Processar Tudo</span>
            </button>
        </div>
    </div>

    <!-- LINHA DO TEMPO COMPACTA (TIMELINE DE PONTOS 1 A 6) -->
    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-3 sm:p-4 mb-6" style="background-color: #ffffff;">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            
            <!-- TRACK DA LINHA DO TEMPO -->
            <div class="flex-1 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 sm:gap-3">
                
                <!-- PONTO 1: VÍDEO -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep1Modal()" title="Passo 1: Baixar ou carregar gravação da live">
                    <div id="stepper-badge-1" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step1Done ? 'background-color: #16a34a; color: #ffffff !important;' : 'background-color: #d97706; color: #ffffff !important;' }}">
                        {!! $step1Done ? '<i class="fas fa-check"></i>' : '1' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">1. Vídeo da Live</div>
                        <div id="stepper-status-1" class="text-[11px] font-semibold" style="{{ $step1Done ? 'color: #15803d;' : 'color: #b45309;' }}">
                            {{ $step1Done ? '✓ Gravado' : 'Pendente' }}
                        </div>
                    </div>
                </div>

                <!-- LINHA CONECTORA 1-2 -->
                <div id="stepper-line-1" class="hidden sm:block flex-1 h-0.5 mx-1" style="{{ $step1Done ? 'background-color: #16a34a;' : 'background-color: #e5e7eb;' }}"></div>

                <!-- PONTO 2: TRANSCRIÇÃO -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep2Modal()" title="Passo 2: Transcrever áudio com Whisper IA">
                    <div id="stepper-badge-2" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step2Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step1Done ? 'background-color: #0d9488; color: #ffffff !important;' : 'background-color: #9ca3af; color: #ffffff !important;') }}">
                        {!! $step2Done ? '<i class="fas fa-check"></i>' : '2' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">2. Transcrição</div>
                        <div id="stepper-status-2" class="text-[11px] font-semibold" style="{{ $step2Done ? 'color: #15803d;' : 'color: #0f766e;' }}">
                            {{ $step2Done ? '✓ ' . count($transcriptionData) . ' falas' : 'Pendente' }}
                        </div>
                    </div>
                </div>

                <!-- LINHA CONECTORA 2-3 -->
                <div id="stepper-line-2" class="hidden sm:block flex-1 h-0.5 mx-1" style="{{ $step2Done ? 'background-color: #16a34a;' : 'background-color: #e5e7eb;' }}"></div>

                <!-- PONTO 3: MINUTAGEM IA -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep3Modal()" title="Passo 3: Minutar peças com Severino IA">
                    <div id="stepper-badge-3" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step3Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step3Partial ? 'background-color: #9333ea; color: #ffffff !important;' : 'background-color: #9ca3af; color: #ffffff !important;') }}">
                        {!! $step3Done ? '<i class="fas fa-check"></i>' : '3' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">3. Minutagem IA</div>
                        <div id="stepper-status-3" class="text-[11px] font-semibold" style="{{ $step3Done ? 'color: #15803d;' : ($step3Partial ? 'color: #7e22ce;' : 'color: #4b5563;') }}">
                            {{ $stats['items_with_cuts'] }}/{{ $stats['total_items'] }} minutados
                        </div>
                        @if(($stats['items_without_cuts'] ?? 0) > 0)
                            <button type="button" onclick="event.stopPropagation(); setItemsFilter('unminuted')" class="text-[10px] font-black px-1.5 py-0.5 rounded-md mt-0.5 inline-flex items-center gap-1 cursor-pointer transition active:scale-95 shadow-2xs" style="background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;" title="Filtrar apenas os itens que não foram minutados">
                                <i class="fas fa-exclamation-circle text-amber-600"></i> Ver {{ $stats['items_without_cuts'] }} pendente(s)
                            </button>
                        @endif
                    </div>
                </div>

                <!-- LINHA CONECTORA 3-4 -->
                <div id="stepper-line-3" class="hidden sm:block flex-1 h-0.5 mx-1" style="{{ $step3Done ? 'background-color: #16a34a;' : 'background-color: #e5e7eb;' }}"></div>

                <!-- PONTO 4: FATIAMENTO FFmpeg -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep4Modal()" title="Passo 4: Gerar cortes MP4 com FFmpeg">
                    <div id="stepper-badge-4" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step4Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step4Partial ? 'background-color: #4f46e5; color: #ffffff !important;' : 'background-color: #9ca3af; color: #ffffff !important;') }}">
                        {!! $step4Done ? '<i class="fas fa-check"></i>' : '4' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">4. Fatiamento</div>
                        <div id="stepper-status-4" class="text-[11px] font-semibold" style="{{ $step4Done ? 'color: #15803d;' : ($step4Partial ? 'color: #4338ca;' : 'color: #4b5563;') }}">
                            {{ $stats['items_rendered'] }}/{{ $stats['total_items'] }} prontos
                        </div>
                    </div>
                </div>

                <!-- LINHA CONECTORA 4-5 -->
                <div id="stepper-line-4" class="hidden sm:block flex-1 h-0.5 mx-1" style="{{ $step4Done ? 'background-color: #16a34a;' : 'background-color: #e5e7eb;' }}"></div>

                <!-- PONTO 5: EDIÇÃO (SELO & MARCA) -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep5Modal()" title="Passo 5: Aplicar Selo de Autenticidade e Logo da Marca">
                    <div id="stepper-badge-5" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step5Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step5Partial ? 'background-color: #9333ea; color: #ffffff !important;' : 'background-color: #9ca3af; color: #ffffff !important;') }}">
                        {!! $step5Done ? '<i class="fas fa-check"></i>' : '5' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">5. Edição</div>
                        <div id="stepper-status-5" class="text-[11px] font-semibold" style="{{ $step5Done ? 'color: #15803d;' : ($step5Partial ? 'color: #7e22ce;' : 'color: #4b5563;') }}">
                            {{ $stats['items_edited'] ?? 0 }}/{{ $stats['total_items'] }} com selo
                        </div>
                    </div>
                </div>

                <!-- LINHA CONECTORA 5-6 -->
                <div id="stepper-line-5" class="hidden sm:block flex-1 h-0.5 mx-1" style="{{ $step5Done ? 'background-color: #16a34a;' : 'background-color: #e5e7eb;' }}"></div>

                <!-- PONTO 6: PUBLICAÇÃO -->
                <div class="flex items-center gap-2 cursor-pointer group p-1.5 rounded-xl hover:bg-gray-50 transition" onclick="openStep6Modal()" title="Passo 6: Opções de publicação para YouTube, TikTok e Instagram">
                    <div id="stepper-badge-6" class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-black shrink-0 shadow-xs"
                         style="{{ $step6Done ? 'background-color: #16a34a; color: #ffffff !important;' : ($step6Partial ? 'background-color: #2563eb; color: #ffffff !important;' : 'background-color: #9ca3af; color: #ffffff !important;') }}">
                        {!! $step6Done ? '<i class="fas fa-check"></i>' : '6' !!}
                    </div>
                    <div>
                        <div class="text-xs font-bold leading-tight" style="color: #111827;">6. Publicação</div>
                        <div id="stepper-status-6" class="text-[11px] font-semibold" style="{{ $step6Done ? 'color: #15803d;' : ($step6Partial ? 'color: #1d4ed8;' : 'color: #4b5563;') }}">
                            {{ $stats['items_published_total'] ?? 0 }}/{{ $stats['total_items'] }} no ar
                        </div>
                    </div>
                </div>

            </div>

            <!-- AÇÕES RÁPIDAS NA PONTA DIREITA -->
            <div class="flex items-center gap-2 pt-2 lg:pt-0 lg:pl-3 lg:border-l lg:border-gray-200 shrink-0">
                @if(!empty($youtubeAccount))
                    <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-xl text-xs font-bold border" style="background-color: #fef2f2; color: #991b1b; border-color: #fecaca;" title="Canal YouTube conectado: {{ $youtubeAccount->channel_name }}">
                        <i class="fab fa-youtube text-red-600"></i>
                        <span class="max-w-[120px] truncate">{{ $youtubeAccount->channel_name }}</span>
                        <a href="{{ route('admin.youtube.disconnect') }}" onclick="return confirm('Deseja realmente desconectar o canal {{ $youtubeAccount->channel_name }}?')" class="text-gray-400 hover:text-red-700 ml-1 transition" title="Desconectar / Trocar Canal">
                            <i class="fas fa-times"></i>
                        </a>
                    </div>
                @endif

                @if(!empty($tiktokAccount))
                    <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-xl text-xs font-bold border" style="background-color: #f1f5f9; color: #0f172a; border-color: #cbd5e1;" title="Conta TikTok conectada: {{ $tiktokAccount->channel_name }}">
                        <i class="fab fa-tiktok text-slate-900"></i>
                        <span class="max-w-[120px] truncate">{{ $tiktokAccount->channel_name }}</span>
                    </div>
                @endif

                <a href="{{ route('admin.lives.cortes.social.live', ['liveId' => $live->id]) }}" 
                   class="inline-flex items-center gap-1.5 font-bold px-3 py-1.5 rounded-xl text-xs transition shadow-xs"
                   style="background-color: #fdf2f8; color: #be185d !important; border: 1px solid #fbcfe8;">
                    <i class="fas fa-film text-pink-600"></i>
                    <span>Feed Redes</span>
                </a>
            </div>

        </div>
    </div>

    <!-- BANNER DE PROGRESSO IA ASSÍNCRONO -->
    <div id="ai-process-progress-box" class="hidden mb-6 bg-indigo-50 text-indigo-950 rounded-2xl p-5 shadow-xl border border-indigo-200">
        <div class="flex items-center justify-between mb-2">
            <div class="flex items-center gap-3">
                <i class="fas fa-robot text-2xl text-indigo-600 animate-pulse"></i>
                <div>
                    <h4 class="text-sm font-black text-indigo-900">Processamento Automático com IA</h4>
                    <p id="ai-process-text" class="text-xs text-indigo-700 mt-0.5">Iniciando extração e transcrição do áudio...</p>
                </div>
            </div>
            <span id="ai-process-pct" class="text-lg font-black text-indigo-600 font-mono">0%</span>
        </div>
        <div class="w-full bg-indigo-100 rounded-full h-3.5 overflow-hidden border border-indigo-200">
            <div id="ai-process-bar" class="h-full w-0 transition-all duration-300 rounded-full" style="background: linear-gradient(90deg, #4f46e5 0%, #06b6d4 100%);"></div>
        </div>
    </div>

    <!-- Main Grid -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">


        <!-- COLUNA ESQUERDA: PLAYER DE VÍDEO & TRANSCRIÇÃO (LARGURA 5) -->
        <div class="lg:col-span-5 space-y-5">
            
            <!-- Card Player de Vídeo -->
            <div class="bg-white rounded-2xl border border-gray-200 p-4 shadow-sm sticky top-4 overflow-y-auto" style="max-height: calc(100vh - 2rem);">
                <div class="flex items-center justify-between mb-3 pb-2 border-b border-gray-100">
                    <h3 class="font-black text-sm text-gray-800 flex items-center gap-2">
                        <i class="fas fa-play-circle text-indigo-600"></i>
                        Gravação Completa da Live
                    </h3>
                    <button type="button" onclick="toggleUploadModal()" class="text-xs text-indigo-600 hover:text-indigo-800 font-bold flex items-center gap-1 cursor-pointer">
                        <i class="fas fa-upload"></i> {{ $recordingUrl ? 'Trocar Vídeo' : 'Enviar Vídeo' }}
                    </button>
                </div>

                <!-- Video Container (Adaptado para Vídeos Verticais e Horizontais) -->
                <div class="relative bg-black rounded-xl overflow-hidden flex items-center justify-center border border-gray-300 group" style="max-height: 42vh; height: 360px;">
                    @if($recordingUrl)
                        <video id="live-main-player" src="{{ $recordingUrl }}" controls class="w-full h-full object-contain" style="max-height: 42vh;" preload="metadata"></video>
                        <!-- Legendas Flutuantes Dinâmicas (Ao vivo enquanto o vídeo toca) -->
                        <div id="live-player-captions" class="absolute bottom-12 inset-x-3 pointer-events-none text-center z-20 hidden transition-all duration-200">
                            <span id="caption-text-pill" class="inline-block font-extrabold text-xs sm:text-sm px-3.5 py-1.5 rounded-xl shadow-2xl tracking-wide max-w-[95%] leading-snug" style="background-color: rgba(0, 0, 0, 0.88); color: #ffffff !important; border: 1px solid rgba(255, 255, 255, 0.25);">
                            </span>
                        </div>
                    @else
                        <div id="no-video-placeholder" class="text-center p-6 text-gray-400">
                            <i class="fas fa-video-slash text-4xl mb-3 text-gray-300"></i>
                            <p class="text-xs font-bold text-gray-700">Nenhum arquivo de vídeo carregado.</p>
                            <p class="text-[11px] text-gray-500 mt-1">Faça o upload do .mp4 ou defina o caminho da gravação do OBS.</p>
                            <button type="button" onclick="toggleUploadModal()" class="mt-4 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs px-4 py-2 rounded-xl transition shadow" style="background-color: #4f46e5; color: #ffffff !important;">
                                <i class="fas fa-cloud-upload-alt mr-1"></i> Carregar Gravação
                            </button>
                        </div>
                    @endif
                </div>

                <!-- Controles Avançados do Player -->
                <div class="mt-3 bg-gray-50 p-3 rounded-xl border border-gray-200 space-y-2.5">
                    
                    <!-- Linha 1: Display de Tempo & Pulos Rápidos -->
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <!-- Play/Pause, CC & Tempo -->
                        <div class="flex items-center gap-2">
                            <button type="button" onclick="togglePlayPause()" id="btn-play-pause" title="Play / Pause (Espaço)" class="w-8 h-8 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white flex items-center justify-center text-xs shadow-xs transition active:scale-95 cursor-pointer">
                                <i class="fas fa-play" id="icon-play-pause"></i>
                            </button>
                            <button type="button" onclick="togglePlayerCaptions()" id="btn-toggle-captions" title="Ativar/Desativar Legendas no Player" class="px-2 py-1 bg-amber-500 hover:bg-amber-600 text-white font-extrabold text-[10px] rounded-lg shadow-2xs transition active:scale-95 cursor-pointer flex items-center gap-1" style="background-color: #f59e0b; color: #ffffff !important;">
                                <i class="fas fa-closed-captioning"></i> CC
                            </button>
                            <div class="flex items-center gap-1 font-mono text-xs font-black">
                                <span class="text-indigo-700" id="player-current-time">00:00:00</span>
                                <span class="text-gray-400">/</span>
                                <span class="text-gray-500 text-[11px]" id="player-duration">00:00:00</span>
                            </div>
                        </div>

                        <!-- Pulos de Tempo -->
                        <div class="flex items-center gap-1">
                            <button type="button" onclick="jumpVideo(-10)" title="Voltar 10s" class="px-2 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                -10s
                            </button>
                            <button type="button" onclick="jumpVideo(-5)" title="Voltar 5s (←)" class="px-2 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                -5s
                            </button>
                            <button type="button" onclick="jumpVideo(-1)" title="Voltar 1s (Shift+←)" class="px-1.5 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                -1s
                            </button>
                            <button type="button" onclick="jumpVideo(1)" title="Avançar 1s (Shift+→)" class="px-1.5 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                +1s
                            </button>
                            <button type="button" onclick="jumpVideo(5)" title="Avançar 5s (→)" class="px-2 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                +5s
                            </button>
                            <button type="button" onclick="jumpVideo(10)" title="Avançar 10s" class="px-2 py-1 bg-white hover:bg-gray-200 text-gray-700 font-extrabold text-[10px] rounded-lg border border-gray-300 transition active:scale-95 cursor-pointer shadow-2xs">
                                +10s
                            </button>
                        </div>
                    </div>

                    <!-- Linha 2: Velocidade de Reprodução & Botões de Marcação -->
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-200">
                        <!-- Seletor de Velocidade -->
                        <div class="flex items-center gap-1">
                            <span class="text-[10px] font-bold text-gray-500 uppercase mr-0.5">Velocidade:</span>
                            @foreach([0.5, 0.75, 1.0, 1.25, 1.5, 2.0] as $speed)
                                <button type="button" onclick="setPlaybackRate({{ $speed }})" id="btn-speed-{{ str_replace('.', '_', $speed) }}" class="speed-btn px-1.5 py-0.5 rounded text-[10px] font-mono font-bold border transition cursor-pointer {{ $speed == 1.0 ? 'bg-indigo-600 text-white border-indigo-600 shadow-2xs' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100' }}">
                                    {{ $speed }}x
                                </button>
                            @endforeach
                        </div>

                        <!-- Botões de Marcação Rápida -->
                        <div class="flex items-center gap-1.5">
                            <button type="button" onclick="markCurrentTimeToActiveItem('start')" title="Marcar tempo atual como Início (I)" class="bg-green-100 hover:bg-green-200 text-green-800 border border-green-300 text-xs font-extrabold px-2.5 py-1 rounded-lg transition flex items-center gap-1 active:scale-95 cursor-pointer shadow-2xs">
                                <i class="fas fa-step-forward text-[10px]"></i> Início
                            </button>
                            <button type="button" onclick="markCurrentTimeToActiveItem('end')" title="Marcar tempo atual como Fim (O)" class="bg-amber-100 hover:bg-amber-200 text-amber-800 border border-amber-300 text-xs font-extrabold px-2.5 py-1 rounded-lg transition flex items-center gap-1 active:scale-95 cursor-pointer shadow-2xs">
                                <i class="fas fa-stop text-[10px]"></i> Fim
                            </button>
                        </div>
                    </div>

                    <!-- Linha 3: Dica de Atalhos de Teclado -->
                    <div class="pt-1.5 border-t border-gray-200 flex items-center justify-between text-[10px] text-gray-500 font-medium">
                        <span class="flex items-center gap-1 font-semibold text-gray-600">
                            <i class="fas fa-keyboard text-indigo-500"></i> Atalhos:
                        </span>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">Espaço</kbd> Play/Pause</span>
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">← / →</kbd> ±5s</span>
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">I</kbd> Início</span>
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">O</kbd> Fim</span>
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">P</kbd> Prévia</span>
                            <span><kbd class="px-1 py-0.5 bg-white border border-gray-300 rounded text-[9px] font-mono shadow-2xs">C</kbd> Foto Capa</span>
                        </div>
                    </div>

                </div>

                <!-- Ações IA de Transcrição -->
                <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between gap-2">
                    <button type="button" onclick="autoDetectWithAI()" id="btn-auto-detect" class="flex-1 bg-teal-600 hover:bg-teal-700 text-white font-extrabold py-2 px-3 rounded-xl text-xs transition shadow flex items-center justify-center gap-1.5 cursor-pointer active:scale-95" style="background-color: #0d9488; color: #ffffff !important;">
                        <i class="fas fa-wand-magic-sparkles"></i>
                        <span style="color: #ffffff !important; font-weight: 800;">Auto-Detectar com IA</span>
                    </button>
                    <button type="button" onclick="toggleTranscriptionModal()" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold py-2 px-3 rounded-xl text-xs transition flex items-center gap-1.5 cursor-pointer border border-gray-300">
                        <i class="fas fa-file-alt text-gray-600"></i>
                        <span>Transcrição</span>
                    </button>
                </div>
            </div>

            <!-- Card de Dicas de Padrão de Fala -->
            <div class="bg-indigo-50 rounded-2xl border border-indigo-200 p-4 text-xs text-indigo-900 leading-relaxed shadow-xs">
                <div class="font-black text-indigo-950 flex items-center gap-1.5 mb-1.5 text-sm">
                    <i class="fas fa-lightbulb text-amber-500"></i>
                    Como funciona o corte inteligente:
                </div>
                <p class="text-xs text-indigo-800 leading-normal">
                    O algoritmo localiza a frase em que o <b>código</b> foi falado. Ele varre para trás até o início da apresentação da peça (gatilhos como <i>"Olha essa peça..."</i>) e varre para frente até o fechamento (<i>"Passando..."</i> ou entrega aos bastidores).
                </p>
            </div>

        </div>

        <!-- COLUNA DIREITA: LISTA DE ITENS & MINUTAGEM (LARGURA 7) -->
        <div class="lg:col-span-7 space-y-4">
            
            <!-- TOOLBAR DE FILTROS E BUSCA DOS ITENS -->
            <div class="bg-white p-3.5 rounded-2xl border border-gray-200 shadow-sm space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div class="text-xs font-black text-gray-900 flex items-center gap-2">
                        <i class="fas fa-tshirt text-indigo-600"></i>
                        <span>Itens da Live (<span id="items-visible-counter">{{ count($liveItems) }}</span> / {{ count($liveItems) }})</span>
                    </div>
                    
                    <!-- Busca rápida -->
                    <div class="relative w-full sm:w-56">
                        <div class="absolute inset-y-0 left-0 flex items-center pl-2.5 pointer-events-none text-gray-400">
                            <i class="fas fa-search text-[11px]"></i>
                        </div>
                        <input type="text" 
                               id="items-filter-search-input"
                               oninput="handleItemSearch(this.value)"
                               placeholder="Buscar #cód, produto..." 
                               class="w-full bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-xl focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 block pl-7 p-1.5 font-medium shadow-2xs">
                    </div>
                </div>

                <!-- Abas de Filtro de Itens -->
                <div class="flex flex-wrap items-center gap-1.5 pt-2 border-t border-gray-100">
                    <button type="button" 
                            onclick="setItemsFilter('all')"
                            data-filter="all"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                            style="background-color: #1f2937; color: #ffffff;">
                        <span>Todos</span>
                        <span class="px-1 py-0.2 rounded-full text-[10px] opacity-80">{{ count($liveItems) }}</span>
                    </button>

                    <button type="button" 
                            onclick="setItemsFilter('unminuted')"
                            data-filter="unminuted"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs {{ ($stats['items_without_cuts'] ?? 0) > 0 ? 'animate-pulse' : '' }}"
                            style="background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;">
                        <i class="fas fa-exclamation-triangle text-amber-600"></i>
                        <span>Não Minutados</span>
                        <span class="px-1.5 py-0.2 rounded-full text-[10px] font-black" style="background-color: #f59e0b; color: #ffffff;">{{ $stats['items_without_cuts'] ?? 0 }}</span>
                    </button>

                    <button type="button" 
                            onclick="setItemsFilter('minuted')"
                            data-filter="minuted"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                            style="background-color: #f3f4f6; color: #374151;">
                        <i class="fas fa-check-circle text-teal-600"></i>
                        <span>Minutados</span>
                        <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-gray-200 text-gray-700">{{ $stats['items_with_cuts'] }}</span>
                    </button>

                    <button type="button" 
                            onclick="setItemsFilter('rendered')"
                            data-filter="rendered"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                            style="background-color: #f3f4f6; color: #374151;">
                        <i class="fas fa-video text-green-600"></i>
                        <span>Vídeos Prontos</span>
                        <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-gray-200 text-gray-700">{{ $stats['items_rendered'] }}</span>
                    </button>

                    <button type="button" 
                            onclick="setItemsFilter('edited')"
                            data-filter="edited"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                            style="background-color: #f3f4f6; color: #374151;">
                        <i class="fas fa-wand-magic-sparkles text-purple-600"></i>
                        <span>Editados (Selo)</span>
                        <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-gray-200 text-gray-700">{{ $stats['items_edited'] ?? 0 }}</span>
                    </button>

                    @php
                        $auditIssuesTotal = (int) (($stats['items_audit_mismatch'] ?? 0) + ($stats['items_audit_warning'] ?? 0));
                    @endphp
                    <button type="button"
                            onclick="setItemsFilter('audit_issues')"
                            data-filter="audit_issues"
                            id="tab-filter-audit-issues"
                            class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                            style="background-color: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;">
                        <i class="fas fa-shield-alt text-red-600"></i>
                        <span>Auditoria</span>
                        <span id="tab-audit-issues-count" class="px-1.5 py-0.2 rounded-full text-[10px] font-black" style="background-color: #dc2626; color: #ffffff !important;">{{ $auditIssuesTotal }}</span>
                    </button>

                    @if(($stats['items_without_thumbnail'] ?? 0) > 0)
                        <button type="button"
                                onclick="setItemsFilter('no_thumbnail')"
                                data-filter="no_thumbnail"
                                id="tab-filter-no-thumbnail"
                                class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs"
                                style="background-color: #fef3c7; color: #92400e; border: 1px solid #f59e0b;">
                            <i class="fas fa-image text-amber-700"></i>
                            <span>Sem Capa</span>
                            <span class="px-1.5 py-0.2 rounded-full text-[10px] font-black" style="background-color: #d97706; color: #ffffff !important;">{{ $stats['items_without_thumbnail'] }}</span>
                        </button>
                    @endif

                    @if(($stats['items_invalid_times'] ?? 0) > 0)
                        <button type="button" 
                                onclick="setItemsFilter('invalid_time')"
                                data-filter="invalid_time"
                                class="item-filter-tab px-2.5 py-1 rounded-xl text-xs font-black transition cursor-pointer flex items-center gap-1 shadow-2xs animate-pulse"
                                style="background-color: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;">
                            <i class="fas fa-clock text-rose-600"></i>
                            <span>Horário Inválido</span>
                            <span class="px-1.5 py-0.2 rounded-full text-[10px] font-black" style="background-color: #dc2626; color: #ffffff !important;">{{ $stats['items_invalid_times'] }}</span>
                        </button>
                    @endif

                    <div class="ml-auto flex items-center">
                        <label class="inline-flex items-center gap-1.5 px-3 py-1 bg-indigo-50 hover:bg-indigo-100 rounded-xl border border-indigo-200 cursor-pointer text-xs font-bold text-indigo-900 transition shadow-2xs select-none" title="Aplica automaticamente o Carimbo de Estado (Novo/Seminovo/Usado), Card com Tamanho/Preço e Logo da Marca nos vídeos">
                            <input type="checkbox" id="toggle-apply-overlays" class="rounded text-indigo-600 focus:ring-indigo-500 w-3.5 h-3.5 cursor-pointer" checked>
                            <i class="fas fa-stamp text-indigo-600 text-[11px]"></i>
                            <span>Selo & Marca</span>
                        </label>
                    </div>
                </div>
            </div>

            <!-- Banner de Alerta de Descompasso em Cascata (ex: a partir do #311) -->
            <div id="cascade-drift-alert" class="{{ !empty($auditDrift['has_cascade_drift']) ? '' : 'hidden' }} p-4 bg-red-50 border-2 border-red-400 rounded-2xl text-xs text-red-950 shadow-sm space-y-2.5">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div class="font-black text-red-900 text-sm flex items-center gap-2">
                        <i class="fas fa-exclamation-triangle text-red-600 text-base"></i>
                        <span id="cascade-drift-text">{{ $auditDrift['summary'] ?? '' }}</span>
                    </div>
                    <button type="button" onclick="openCutAuditModal('issues')" class="shrink-0 px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer" style="background-color: #111827; color: #ffffff !important;">
                        <i class="fas fa-th-large mr-1"></i> Conferir em Grade Visual
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="btn-cascade-unlink"
                            data-start-code="{{ $auditDrift['first_bad_code'] ?? '' }}"
                            onclick="unlinkCutsFromStoreBatch('from_code', this.getAttribute('data-start-code'))"
                            class="px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer shadow-xs"
                            style="background-color: #dc2626; color: #ffffff !important;">
                        <i class="fas fa-unlink mr-1"></i> Remover Vídeos da Loja a partir do #<span id="cascade-code-label-1">{{ $auditDrift['first_bad_code'] ?? '' }}</span>
                    </button>
                    <button type="button" id="btn-cascade-reminute"
                            data-start-code="{{ $auditDrift['first_bad_code'] ?? '' }}"
                            onclick="jumpToCascadeFix(this.getAttribute('data-start-code'))"
                            class="px-3 py-1.5 rounded-xl font-extrabold text-xs transition cursor-pointer shadow-xs"
                            style="background-color: #7e22ce; color: #ffffff !important;">
                        <i class="fas fa-wand-magic-sparkles mr-1"></i> Re-minutar IA a partir do #<span id="cascade-code-label-2">{{ $auditDrift['first_bad_code'] ?? '' }}</span>
                    </button>
                </div>
            </div>

            <!-- Banner de Alerta de Capas Faltantes / Cortes Pendentes de Re-fatiar -->
            @if(($stats['items_without_thumbnail'] ?? 0) > 0 || ($stats['items_pending_recut'] ?? 0) > 0)
                <div id="missing-covers-alert" class="p-4 bg-amber-50 border-2 border-amber-400 rounded-2xl text-xs text-amber-950 shadow-sm space-y-2.5">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div class="font-black text-amber-950 text-sm flex items-center gap-2">
                            <i class="fas fa-images text-amber-700 text-base"></i>
                            <span>
                                @if(($stats['items_pending_recut'] ?? 0) > 0 && ($stats['items_without_thumbnail'] ?? 0) > 0)
                                    {{ $stats['items_pending_recut'] }} corte(s) pendente(s) de re-fatiar (Passo 4) e {{ $stats['items_without_thumbnail'] }} sem capa vinculada (fora do site)
                                @elseif(($stats['items_pending_recut'] ?? 0) > 0)
                                    {{ $stats['items_pending_recut'] }} corte(s) re-minutado(s) aguardando re-fatiar o vídeo MP4 no Passo 4
                                @else
                                    {{ $stats['items_without_thumbnail'] }} corte(s) sem capa vinculada ao produto (bloqueados na Loja Online)
                                @endif
                            </span>
                        </div>
                    </div>
                    <p class="text-[11px] text-amber-900 font-semibold leading-relaxed">
                        @if(($stats['items_pending_recut'] ?? 0) > 0)
                            <strong>Dica rápida:</strong> você <strong>não</strong> precisa clicar em <em>3 Miniaturas IA</em> item por item. Rodando o <strong>Passo 4 (Fatiar Pendentes)</strong> o sistema refatia os vídeos MP4 nos horários novos, gera as 3 miniaturas e vincula a capa na Loja automaticamente. Se quiser gerar apenas as capas em segundos agora, use <strong>Gerar Capas Faltantes (Lote)</strong>.
                        @else
                            Você <strong>não</strong> precisa gerar capa manualmente item por item — clique abaixo para extrair e vincular automaticamente todas as capas faltantes em lote.
                        @endif
                    </p>
                    <div class="flex flex-wrap items-center gap-2">
                        @if(($stats['items_pending_recut'] ?? 0) > 0)
                            <button type="button"
                                    onclick="openStep4Modal()"
                                    class="px-3.5 py-2 rounded-xl font-extrabold text-xs transition cursor-pointer shadow-xs flex items-center gap-1.5"
                                    style="background-color: #4f46e5; color: #ffffff !important;">
                                <i class="fas fa-scissors"></i>
                                <span>Fatiar Pendentes — Passo 4 ({{ $stats['items_pending_recut'] }})</span>
                            </button>
                        @endif
                        <button type="button"
                                onclick="batchGenerateMissingThumbnails(this)"
                                class="px-3.5 py-2 rounded-xl font-extrabold text-xs transition cursor-pointer shadow-xs flex items-center gap-1.5"
                                style="background-color: #047857; color: #ffffff !important;">
                            <i class="fas fa-images"></i>
                            <span>Gerar Capas Faltantes em Lote</span>
                        </button>
                    </div>
                </div>
            @endif

            <!-- Banner Informativo quando filtrado por Não Minutados -->
            <div id="filter-unminuted-banner" class="hidden p-3.5 bg-amber-50 border border-amber-300 rounded-2xl text-xs text-amber-950 shadow-xs">
                <div class="font-black flex items-center gap-2 text-amber-900 text-xs">
                    <i class="fas fa-info-circle text-amber-600"></i>
                    <span>Exibindo itens sem minutagem detectada pela IA</span>
                </div>
                <p class="text-[11px] text-amber-900 mt-1 leading-relaxed font-medium">
                    Estes itens não tiveram correspondência direta na fala do áudio. Clique no item para carregar o vídeo, navegue até o trecho em que a peça aparece e clique em <b>Início (I)</b> e <b>Fim (O)</b> para salvar.
                </p>
            </div>

            <!-- Banner Informativo quando filtrado por Horário Inválido -->
            <div id="filter-invalid-time-banner" class="hidden p-3.5 bg-rose-50 border border-rose-300 rounded-2xl text-xs text-rose-950 shadow-xs">
                <div class="font-black flex items-center gap-2 text-rose-900 text-xs">
                    <i class="fas fa-exclamation-circle text-rose-600"></i>
                    <span>Exibindo itens com horário além da duração do vídeo gravado ({{ $videoDurationFormatted ?? '' }})</span>
                </div>
                <p class="text-[11px] text-rose-900 mt-1 leading-relaxed font-medium">
                    Estes itens receberam um horário inicial superior à duração do vídeo gravado. Clique na lupinha roxa <i class="fas fa-search text-purple-700"></i> para localizar a fala correta na transcrição e ajustar a minutagem antes de fatiar.
                </p>
            </div>

            <!-- Notice quando a busca/filtro não encontra nenhum item -->
            <div id="items-filter-empty-notice" class="hidden bg-white p-8 rounded-2xl border border-gray-200 text-center shadow-xs">
                <i class="fas fa-search text-gray-300 text-3xl mb-2"></i>
                <h4 class="text-xs font-bold text-gray-800">Nenhum item encontrado com este filtro</h4>
                <p class="text-[11px] text-gray-500 mt-0.5">Tente selecionar outra aba ou limpar o campo de busca.</p>
                <button type="button" onclick="setItemsFilter('all'); document.getElementById('items-filter-search-input').value = ''; handleItemSearch('');" class="mt-3 px-3 py-1.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-800 font-bold text-xs transition border border-gray-300">
                    Restaurar Todos os Itens
                </button>
            </div>

            <!-- Lista de Cards de Itens -->
            <div class="space-y-3" id="live-items-list-container">
                @forelse($liveItems as $item)
                    @php
                        $hasCutTimes = $item['cut_start_sec'] !== null && $item['cut_end_sec'] !== null;
                        $isEdited = ($item['video_cut_status'] ?? '') === 'edited';
                        $cutSt = $item['video_cut_status'] ?? '';
                        $isReused = ($cutSt === 'reused');
                        $isSoldCleaned = ($cutSt === 'sold_cleaned');
                        $isReplaced = ($cutSt === 'replaced');
                        $isRendered = ($cutSt !== 'pending') && (in_array($cutSt, ['recorded', 'edited']) || !empty($item['video_cut_url']));
                        $isAlreadyResolved = $isRendered || $isReused || $isSoldCleaned || $isReplaced;
                        $cutElig = $item['cut_eligibility'] ?? 'cut';
                        $reusedFromLiveId = $item['reused_from_live_id'] ?? null;
                        $isInvalidTime = !empty($item['is_past_video']);
                        $auditSt = $item['audit_status'] ?? '';
                        $auditScore = $item['audit_score'] ?? null;
                        $auditReason = $item['audit_reason'] ?? null;
                        $isAuditBad = in_array($auditSt, ['mismatch', 'rejected'], true);
                        $isAuditWarn = ($auditSt === 'warning');
                        $isAuditGood = in_array($auditSt, ['ok', 'approved'], true);
                        $hasZeroPrice = (float) ($item['item_price_raw'] ?? 0) <= 0;
                        $hasThumb = !empty($item['has_thumbnail']);
                    @endphp
                    <div id="item-card-{{ $item['live_item_id'] }}" 
                         data-has-cut="{{ $hasCutTimes ? '1' : '0' }}"
                         data-is-rendered="{{ $isRendered ? '1' : '0' }}"
                         data-is-resolved="{{ $isAlreadyResolved ? '1' : '0' }}"
                         data-cut-eligibility="{{ $cutElig }}"
                         data-is-edited="{{ $isEdited ? '1' : '0' }}"
                         data-is-invalid-time="{{ $isInvalidTime ? '1' : '0' }}"
                         data-has-thumbnail="{{ $hasThumb ? '1' : '0' }}"
                         data-is-pending-recut="{{ $cutSt === 'pending' ? '1' : '0' }}"
                         data-audit-status="{{ $auditSt }}"
                         data-code="{{ $item['codigo_live'] }}"
                         data-search="{{ strtolower($item['codigo_live'] . ' ' . $item['item_codigo'] . ' ' . $item['item_name'] . ' ' . ($item['buyer_name'] ?? '')) }}"
                         onclick="selectActiveItem({{ $item['live_item_id'] }}, '{{ $item['cut_start_formatted'] ?: ($item['cut_start_sec'] ?? 0) }}')"
                         class="item-card bg-white hover:bg-gray-50 rounded-2xl border {{ $isAuditBad ? 'border-red-500 bg-red-50/40' : ($isEdited ? 'border-purple-400 bg-purple-50/20' : ($isRendered ? 'border-green-400 bg-green-50/20' : ($isReused ? 'border-blue-300 bg-blue-50/20' : ($isInvalidTime ? 'border-rose-400 bg-rose-50/20' : ($hasCutTimes ? 'border-indigo-300' : 'border-amber-300 bg-amber-50/30'))))) }} p-4 transition duration-150 shadow-sm cursor-pointer relative group">
                        
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            
                            <!-- Foto & Infos do Produto -->
                            <div class="flex items-center gap-3 min-w-0">
                                <img id="item-avatar-{{ $item['live_item_id'] }}" src="{{ $item['item_image'] }}" class="w-14 h-14 rounded-xl object-cover bg-gray-100 border border-gray-200 shrink-0" onerror="this.src='https://placehold.co/100x100?text=Sem+Foto'" />
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span class="px-2 py-0.5 rounded-lg text-xs font-black bg-indigo-600 text-white shadow-xs" style="background-color: #4f46e5; color: #ffffff !important;">
                                             #{{ $item['codigo_live'] }}
                                        </span>
                                        <!-- Badge Dinâmico de Auditoria Corte x Item -->
                                        <span id="badge-audit-{{ $item['live_item_id'] }}"
                                              class="{{ $auditSt ? '' : 'hidden' }} px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs"
                                              style="{{ $isAuditBad ? 'background-color: #dc2626; color: #ffffff !important;' : ($isAuditWarn ? 'background-color: #fef3c7; color: #92400e; border: 1px solid #f59e0b;' : ($isAuditGood ? 'background-color: #15803d; color: #ffffff !important;' : '')) }}">
                                            @if($auditSt === 'approved')
                                                <i class="fas fa-check-double"></i> Aprovado Loja
                                            @elseif($auditSt === 'ok')
                                                <i class="fas fa-check-circle"></i> Corte OK {{ $auditScore !== null ? "({$auditScore}%)" : '' }}
                                            @elseif($auditSt === 'warning')
                                                <i class="fas fa-exclamation-triangle"></i> Conferir {{ $auditScore !== null ? "({$auditScore}%)" : '' }}
                                            @elseif($auditSt === 'rejected')
                                                <i class="fas fa-ban"></i> Removido da Loja
                                            @elseif($auditSt === 'mismatch')
                                                <i class="fas fa-times-circle"></i> Incompatível!
                                            @endif
                                        </span>
                                        @if($hasZeroPrice)
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-gray-200 text-gray-800 border border-gray-300" title="Peça com preço R$ 0,00 — bloqueada na Loja Online">
                                                Sem preço (fora do site)
                                            </span>
                                        @endif
                                        @if(!$hasThumb && !in_array($cutSt, ['sold_cleaned', 'reused', 'replaced'], true) && $auditSt !== 'rejected')
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs" style="background-color: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;" title="Peça sem capa vinculada (items.image / item_media) — bloqueada na Loja Online">
                                                <i class="fas fa-image"></i> Sem capa (fora do site)
                                            </span>
                                        @endif
                                        @if($cutSt === 'pending')
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs" style="background-color: #fef3c7; color: #92400e; border: 1px solid #f59e0b;" title="Minutagem alterada — vídeo MP4 e capas ainda são antigos e precisam ser re-fatiados no Passo 4">
                                                <i class="fas fa-scissors"></i> Re-fatiar (Passo 4)
                                            </span>
                                        @endif
                                        @if(!$hasCutTimes)
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-amber-100 text-amber-900 border border-amber-300 flex items-center gap-1 shadow-xs">
                                                <i class="fas fa-exclamation-triangle text-amber-600"></i> Não Minutado
                                            </span>
                                        @elseif($isInvalidTime)
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-rose-100 text-rose-800 border border-rose-300 flex items-center gap-1 shadow-xs" title="O horário deste item ({{ $item['cut_start_formatted'] }}) ultrapassa o final do vídeo ({{ $videoDurationFormatted ?? '' }})">
                                                <i class="fas fa-clock text-rose-600"></i> Além do Vídeo
                                            </span>
                                        @endif
                                        @php
                                            $isGold = !empty($item['review_quality']) && $item['review_quality'] === 'gold';
                                            $isAdjusted = !empty($item['is_reviewed']) && !$isGold;
                                        @endphp
                                        <span id="badge-gold-{{ $item['live_item_id'] }}" class="{{ $isGold ? '' : 'hidden' }} px-2 py-0.5 rounded-lg text-[10px] font-black bg-amber-100 text-amber-900 border border-amber-300 flex items-center gap-1 shadow-xs" title="Corte memorizado como padrão-ouro para o aprendizado do Severino">
                                             <i class="fas fa-crown text-amber-600"></i> Padrão-Ouro
                                        </span>
                                        <span id="badge-adj-{{ $item['live_item_id'] }}" class="{{ $isAdjusted ? '' : 'hidden' }} px-2 py-0.5 rounded-lg text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200 flex items-center gap-1 shadow-xs" title="Corte ajustado manualmente">
                                            <i class="fas fa-user-check text-blue-600"></i> Revisado
                                        </span>
                                        @if($isEdited)
                                            <span id="badge-status-{{ $item['live_item_id'] }}" class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-purple-600 text-white flex items-center gap-1 shadow-xs" style="background-color: #9333ea; color: #ffffff !important;" title="Selo de Estado e Logo da Marca aplicados no corte">
                                                <i class="fas fa-wand-magic-sparkles"></i> Editado ✓
                                            </span>
                                        @elseif($isRendered)
                                            <span id="badge-status-{{ $item['live_item_id'] }}" class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-green-600 text-white flex items-center gap-1 shadow-xs" style="background-color: #16a34a; color: #ffffff !important;" title="Corte fatiado em MP4">
                                                <i class="fas fa-check-circle"></i> Fatiado
                                            </span>
                                        @elseif($isReused)
                                            <span id="badge-status-{{ $item['live_item_id'] }}" class="px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs" style="background-color: #e0f2fe; color: #075985; border: 1px solid #7dd3fc;" title="{{ $item['cut_eligibility_reason'] ?? 'Vídeo válido reaproveitado de live anterior' }} — clique na tesoura individual se quiser substituir">
                                                <i class="fas fa-recycle"></i> Reaproveitado {{ $reusedFromLiveId ? "(Live #{$reusedFromLiveId})" : '' }}
                                            </span>
                                        @elseif($isSoldCleaned)
                                            <span id="badge-status-{{ $item['live_item_id'] }}" class="px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs" style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;" title="Corte pulado/limpo pois o item já possui pedido fechado ou status definitivo">
                                                <i class="fas fa-box-check"></i> Pedido / Limpo
                                            </span>
                                        @elseif($isReplaced)
                                            <span id="badge-status-{{ $item['live_item_id'] }}" class="px-2 py-0.5 rounded-lg text-[10px] font-black flex items-center gap-1 shadow-xs" style="background-color: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe;" title="Corte antigo substituído por vídeo mais recente de outra live">
                                                <i class="fas fa-exchange-alt"></i> Substituído
                                            </span>
                                        @elseif($cutElig === 'reuse')
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold flex items-center gap-1 shadow-xs" style="background-color: #f0f9ff; color: #0369a1; border: 1px solid #bae6fd;" title="{{ $item['cut_eligibility_reason'] ?? 'Já possui vídeo válido de live anterior — será reaproveitado no Modo Inteligente' }}">
                                                <i class="fas fa-recycle"></i> Já tem vídeo {{ $reusedFromLiveId ? "(Live #{$reusedFromLiveId})" : '' }}
                                            </span>
                                        @elseif($cutElig === 'skip_pedido')
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold flex items-center gap-1 shadow-xs" style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;" title="{{ $item['cut_eligibility_reason'] ?? 'Item já em pedido fechado — será pulado no Modo Inteligente' }}">
                                                <i class="fas fa-box"></i> Em Pedido
                                            </span>
                                        @endif
                                    </div>
                                    <h4 class="text-sm font-extrabold text-gray-900 truncate mt-1">{{ $item['item_name'] }}</h4>
                                    <div class="text-xs text-gray-600 font-semibold">
                                        Cód: {{ $item['item_codigo'] }}
                                        @if(!empty($item['item_tamanho'])) &bull; Tam {{ $item['item_tamanho'] }} @endif
                                        @if(!empty($item['item_marca'])) &bull; {{ $item['item_marca'] }} @endif
                                        &bull; R$ {{ $item['item_price'] }}
                                    </div>
                                    <div id="audit-reason-{{ $item['live_item_id'] }}"
                                         class="{{ ($isAuditBad || $isAuditWarn) && $auditReason ? '' : 'hidden' }} mt-1 px-2 py-1 rounded-lg"
                                         style="font-size: 11px; font-weight: 700; {{ $isAuditBad ? 'background-color: #fee2e2; color: #991b1b; border: 1px solid #fecaca;' : 'background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;' }}">
                                        {{ $auditReason }}
                                    </div>
                                </div>
                            </div>

                            <!-- Minutagem & Controles -->
                            <div class="flex flex-wrap items-center gap-2 shrink-0 justify-end" onclick="event.stopPropagation();">
                                
                                <div class="flex items-center gap-1.5 bg-gray-100 p-1.5 rounded-xl border border-gray-200">
                                    <!-- Início -->
                                    <div class="text-center">
                                        <label class="block text-[9px] font-bold uppercase text-gray-500">Início</label>
                                        <input type="text"
                                               id="input-start-{{ $item['live_item_id'] }}"
                                               value="{{ $item['cut_start_formatted'] ?? '' }}" 
                                               placeholder="00:00:00"
                                               class="w-20 px-1.5 py-1 text-xs font-mono font-bold text-center bg-white text-green-700 rounded-lg border border-gray-300 focus:border-green-500 focus:ring-1 focus:ring-green-500 shadow-2xs">
                                    </div>

                                    <span class="text-gray-400 font-bold text-xs mt-3">➔</span>

                                    <!-- Fim -->
                                    <div class="text-center">
                                        <label class="block text-[9px] font-bold uppercase text-gray-500">Fim</label>
                                        <input type="text"
                                               id="input-end-{{ $item['live_item_id'] }}"
                                               value="{{ $item['cut_end_formatted'] ?? '' }}" 
                                               placeholder="00:00:00"
                                               class="w-20 px-1.5 py-1 text-xs font-mono font-bold text-center bg-white text-amber-700 rounded-lg border border-gray-300 focus:border-amber-500 focus:ring-1 focus:ring-amber-500 shadow-2xs">
                                    </div>

                                    <!-- Salvar Tempo -->
                                    <button type="button" onclick="saveItemCutTime({{ $item['live_item_id'] }})" title="Salvar Minutagem & Ensinar Severino (Enter)" class="mt-3 p-1.5 text-gray-600 hover:text-gray-900 bg-white hover:bg-gray-200 rounded-lg transition border border-gray-200 shadow-xs cursor-pointer">
                                        <i class="fas fa-save text-xs"></i>
                                    </button>

                                    <!-- Buscar na Transcrição -->
                                    <button type="button" 
                                            onclick="openTranscriptionSearchModalFromButton(this)"
                                            data-item-id="{{ $item['live_item_id'] }}"
                                            data-live-code="{{ $item['codigo_live'] }}"
                                            data-item-name="{{ $item['item_name'] }}"
                                            data-item-codigo="{{ $item['item_codigo'] ?? '' }}"
                                            title="Buscar trechos na Transcrição para o item #{{ $item['codigo_live'] }}" 
                                            class="mt-3 p-1.5 text-purple-700 hover:text-purple-900 bg-purple-50 hover:bg-purple-100 rounded-lg transition border border-purple-200 shadow-xs cursor-pointer">
                                        <i class="fas fa-search text-xs"></i>
                                    </button>
                                </div>


                                <!-- Ações de Vídeo & Severino -->
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <!-- Botão Bateu (Aprovar corte manualmente e liberar na Loja Online) -->
                                    <button type="button"
                                            id="btn-audit-approve-{{ $item['live_item_id'] }}"
                                            onclick="saveCutAuditDecision({{ $item['live_item_id'] }}, 'approve', this)"
                                            title="{{ $auditSt === 'approved' ? 'Corte já aprovado para a Loja (clique para revalidar vínculo de vídeo/capa)' : 'Bateu — confirmar que o corte corresponde à peça e liberar na Loja Online' }}"
                                            class="px-2.5 py-2 rounded-xl text-xs font-extrabold transition cursor-pointer active:scale-95 shadow-xs flex items-center gap-1 shrink-0"
                                            style="{{ $auditSt === 'approved' ? 'background-color: #dcfce7; color: #14532d !important; border: 1px solid #86efac;' : 'background-color: #15803d; color: #ffffff !important; border: 1px solid #166534;' }}">
                                        <i class="fas {{ $auditSt === 'approved' ? 'fa-check-double' : 'fa-check' }}"></i>
                                        <span>Bateu</span>
                                    </button>

                                    <!-- Botão Visão IA Individual (conferir foto + fala) -->
                                    <button type="button"
                                            onclick="runSingleVisionAudit({{ $item['live_item_id'] }}, this)"
                                            title="Verificar com Visão IA (Gemini compara a thumbnail e a fala com o cadastro do item)"
                                            class="p-2 rounded-xl text-xs transition cursor-pointer shadow-xs"
                                            style="background-color: #ecfdf5; color: #065f46; border: 1px solid #6ee7b7;">
                                        <i class="fas fa-eye"></i>
                                    </button>

                                    <!-- Botão Reprovar e Excluir Corte (deixa item sem vídeo) -->
                                    <button type="button"
                                            onclick="saveCutAuditDecision({{ $item['live_item_id'] }}, 'reject', this)"
                                            title="Corte ERRADO — excluir o corte, apagar vídeo/capa da live e deixar este item sem vídeo"
                                            class="p-2 rounded-xl text-xs transition cursor-pointer shadow-xs"
                                            style="background-color: #fef2f2; color: #b91c1c; border: 1px solid #fca5a5;">
                                        <i class="fas fa-ban"></i>
                                    </button>

                                    <!-- Botão Refazer Corte Exclusivo com IA (re-localiza + re-fatia + confere com Visão IA) -->
                                    <button type="button"
                                            onclick="redoSingleCutFromAudit({{ $item['live_item_id'] }}, this)"
                                            title="Refazer corte exclusivo deste código (IA re-localiza o trecho certo na live, refatia e valida a foto)"
                                            class="p-2 rounded-xl text-xs transition cursor-pointer shadow-xs"
                                            style="background-color: #fffbeb; color: #b45309; border: 1px solid #fcd34d;">
                                        <i class="fas fa-sync-alt"></i>
                                    </button>

                                    <!-- Botão Aprovar Padrão Ouro para Treinar o Severino -->
                                    <button type="button" 
                                            onclick="approveItemCut({{ $item['live_item_id'] }})" 
                                            id="btn-approve-{{ $item['live_item_id'] }}" 
                                            title="{{ $isGold ? 'Corte já memorizado como Padrão-Ouro pelo Severino' : 'Aprovar corte como Padrão-Ouro (Severino aprende este modelo)' }}" 
                                            class="p-2 rounded-xl text-xs transition cursor-pointer active:scale-95 shadow-xs flex items-center justify-center {{ $isGold ? 'bg-amber-500 text-white font-black' : 'bg-amber-50 hover:bg-amber-100 text-amber-700 border border-amber-300' }}">
                                        <i class="fas {{ $isGold ? 'fa-crown' : 'fa-thumbs-up' }}"></i>
                                    </button>

                                    <button type="button" onclick="previewItemClip({{ $item['live_item_id'] }})" title="Reproduzir Trecho Marcado no Player" class="bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 p-2 rounded-xl text-xs transition cursor-pointer active:scale-95 shadow-xs">
                                        <i class="fas fa-play"></i>
                                    </button>

                                    <button type="button" onclick="captureThumbnailFromPlayer({{ $item['live_item_id'] }})" id="btn-thumb-{{ $item['live_item_id'] }}" title="Capturar Frame Atual do Player como Capa/Thumbnail (Atalho C)" class="bg-amber-500 hover:bg-amber-600 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer active:scale-95" style="background-color: #f59e0b; color: #ffffff !important;">
                                        <i class="fas fa-camera"></i>
                                    </button>

                                    <!-- Passo 4: Fatiar Corte FFmpeg -->
                                    <button type="button" onclick="generateSingleClip({{ $item['live_item_id'] }})" id="btn-cut-{{ $item['live_item_id'] }}" title="Passo 4: Gerar Corte Individual com FFmpeg" class="bg-teal-600 hover:bg-teal-700 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer active:scale-95" style="background-color: #0d9488; color: #ffffff !important;">
                                        <i class="fas fa-scissors"></i>
                                    </button>

                                    <!-- Passo 5: Aplicar Edição Visual (Selo & Marca) -->
                                    <button type="button" 
                                            onclick="applyItemEdition({{ $item['live_item_id'] }})" 
                                            id="btn-edition-{{ $item['live_item_id'] }}" 
                                            title="Passo 5: Aplicar Edição Visual (Selo Original/Seminovo/Usado, Card e Marca)" 
                                            class="p-2 rounded-xl text-xs transition cursor-pointer active:scale-95 shadow-xs flex items-center justify-center {{ $isEdited ? 'bg-purple-600 text-white font-black' : 'bg-purple-50 hover:bg-purple-100 text-purple-700 border border-purple-200' }}"
                                            style="{{ $isEdited ? 'background-color: #9333ea; color: #ffffff !important;' : '' }}">
                                        <i class="fas fa-wand-magic-sparkles"></i>
                                    </button>

                                    @if($isRendered)
                                        <a href="{{ $item['video_cut_url'] }}" target="_blank" title="Assistir / Baixar Vídeo Cortado" class="bg-green-600 hover:bg-green-700 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer" style="background-color: #16a34a; color: #ffffff !important;">
                                            <i class="fas fa-external-link-alt"></i>
                                        </a>

                                        @if(!empty($item['youtube_video_id']))
                                            <a href="{{ $item['youtube_url'] ?: ('https://youtube.com/shorts/' . $item['youtube_video_id']) }}" 
                                               target="_blank" 
                                               title="{{ $item['youtube_status'] === 'sold_updated' ? 'Short no YouTube (Carimbado como VENDIDO 🔴)' : 'Assistir Short no YouTube' }}" 
                                               class="bg-red-600 hover:bg-red-700 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" 
                                               style="background-color: #dc2626; color: #ffffff !important;">
                                                <i class="fab fa-youtube text-white"></i>
                                                @if($item['youtube_status'] === 'sold_updated')
                                                    <span class="text-[9px] bg-red-950 px-1 py-0.5 rounded font-black text-white">VENDIDO</span>
                                                @endif
                                            </a>
                                        @else
                                            <button type="button" 
                                                    onclick="uploadCutToYouTube({{ $item['live_item_id'] }})" 
                                                    id="btn-yt-{{ $item['live_item_id'] }}" 
                                                    title="Publicar este corte no YouTube Shorts" 
                                                    class="bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 p-2 rounded-xl text-xs transition shadow-xs cursor-pointer active:scale-95">
                                                <i class="fab fa-youtube text-red-600"></i>
                                            </button>
                                        @endif

                                        @if(!empty($item['tiktok_publish_id']) || ($item['tiktok_status'] ?? '') === 'published')
                                            <a href="{{ $item['tiktok_url'] ?: 'https://www.tiktok.com' }}" 
                                               target="_blank" 
                                               title="Publicado no TikTok" 
                                               class="bg-slate-900 hover:bg-black text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" 
                                               style="background-color: #0f172a; color: #ffffff !important;">
                                                <i class="fab fa-tiktok text-white"></i>
                                                <span class="text-[9px] bg-emerald-600 px-1 py-0.5 rounded font-black text-white">✓</span>
                                            </a>
                                        @else
                                            <button type="button" 
                                                    onclick="uploadCutToTikTok({{ $item['live_item_id'] }})" 
                                                    id="btn-tiktok-{{ $item['live_item_id'] }}" 
                                                    title="Publicar este corte no TikTok via Navegador" 
                                                    class="bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-300 p-2 rounded-xl text-xs transition shadow-xs cursor-pointer active:scale-95">
                                                <i class="fab fa-tiktok text-slate-900"></i>
                                            </button>
                                        @endif

                                        @if(!empty($item['instagram_media_id']))
                                            <a href="{{ $item['instagram_url'] ?: 'https://www.instagram.com' }}" 
                                               target="_blank" 
                                               title="Publicado no Instagram Reels" 
                                               class="hover:opacity-95 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" 
                                               style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;">
                                                <i class="fab fa-instagram text-white"></i>
                                            </a>
                                        @else
                                            <button type="button" 
                                                    onclick="uploadCutToInstagram({{ $item['live_item_id'] }})" 
                                                    id="btn-instagram-{{ $item['live_item_id'] }}" 
                                                    title="Publicar este corte no Instagram Reels" 
                                                    class="bg-pink-50 hover:bg-pink-100 text-pink-700 border border-pink-200 p-2 rounded-xl text-xs transition shadow-xs cursor-pointer active:scale-95">
                                                <i class="fab fa-instagram text-pink-600"></i>
                                            </button>
                                        @endif
                                    @endif
                                </div>

                            </div>

                        </div>

                        <!-- Galeria de Miniaturas Inteligentes (3 Opções ou Capturas Manuais) -->
                        <div class="mt-3 pt-2.5 border-t border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2" onclick="event.stopPropagation();">
                            <div class="flex items-center gap-1.5 flex-wrap" id="candidates-container-{{ $item['live_item_id'] }}">
                                <span class="text-[10px] font-bold text-gray-400 uppercase mr-1 flex items-center gap-1">
                                    <i class="fas fa-images text-indigo-500"></i> Capa:
                                </span>
                                @if(!empty($item['thumbnail_candidates']))
                                    @foreach($item['thumbnail_candidates'] as $cIdx => $cand)
                                        @php
                                            $isCandActive = !empty($cand['path']) && ($cand['path'] === $item['raw_image_path'] || str_contains($item['item_image'], basename($cand['path'])));
                                        @endphp
                                        <button type="button" 
                                                onclick="selectItemCandidateThumbnail({{ $item['live_item_id'] }}, '{{ $cand['path'] }}', '{{ $cand['url'] }}', this)"
                                                title="Clique para definir como capa oficial ({{ $cand['label'] ?? 'Opção' }})"
                                                class="candidate-thumb-btn relative rounded-lg overflow-hidden border-2 transition active:scale-95 cursor-pointer shadow-2xs group/thumb {{ $isCandActive ? 'border-green-500 ring-2 ring-green-400/50' : 'border-gray-200 hover:border-indigo-400 opacity-75 hover:opacity-100' }}"
                                                style="width: 52px; height: 52px;">
                                            <img src="{{ $cand['url'] }}" class="w-full h-full object-cover" />
                                            <span class="absolute bottom-0 inset-x-0 bg-black/75 text-[8px] font-black text-white text-center py-0.5 truncate px-0.5">
                                                {{ $cand['label'] ?? ('Opção ' . ($cIdx + 1)) }}
                                            </span>
                                            <span class="cand-badge-active {{ $isCandActive ? '' : 'hidden' }} absolute top-0.5 right-0.5 bg-green-600 text-white rounded-full w-3.5 h-3.5 flex items-center justify-center text-[8px] font-bold shadow-xs">
                                                <i class="fas fa-check"></i>
                                            </span>
                                        </button>
                                    @endforeach
                                @else
                                    <span class="text-[11px] text-gray-400 italic">Miniaturas ainda não geradas</span>
                                @endif
                            </div>

                            <div class="flex items-center gap-1.5 shrink-0">
                                <button type="button" 
                                        onclick="generateSmartThumbnails({{ $item['live_item_id'] }})" 
                                        id="btn-gen-thumbs-{{ $item['live_item_id'] }}"
                                        title="Extrair 3 miniaturas inteligentes de alta nitidez com IA/FFmpeg" 
                                        class="text-[10px] font-extrabold text-indigo-700 hover:text-indigo-900 bg-indigo-50 hover:bg-indigo-100 border border-indigo-200 px-2 py-1 rounded-lg transition active:scale-95 flex items-center gap-1 cursor-pointer">
                                    <i class="fas fa-wand-magic-sparkles text-indigo-600"></i>
                                    <span>3 Miniaturas IA</span>
                                </button>
                            </div>
                        </div>

                        <!-- Snippet de Transcrição -->
                        <div id="snippet-container-{{ $item['live_item_id'] }}" class="mt-2.5 pt-2 border-t border-gray-100 text-[11px] text-gray-600 italic bg-gray-50/70 p-2 rounded-lg {{ empty($item['transcription_snippet']) ? 'hidden' : '' }}">
                            <i class="fas fa-quote-left text-[9px] text-indigo-500 mr-1"></i>
                            <span id="snippet-text-{{ $item['live_item_id'] }}">{{ $item['transcription_snippet'] ?? '' }}</span>
                        </div>

                    </div>
                @empty
                    <div class="bg-white border border-gray-200 rounded-2xl p-8 text-center text-gray-500 shadow-sm">
                        <i class="fas fa-box-open text-4xl mb-3 text-gray-300"></i>
                        <p class="text-sm font-bold text-gray-700">Nenhum produto vinculado a esta live ainda.</p>
                        <p class="text-xs text-gray-400 mt-1">Os produtos bipados na live aparecerão automaticamente nesta lista.</p>
                    </div>
                @endforelse
            </div>

        </div>

    </div>

</div>

<!-- ==================================================== -->
<!-- PASSO 1: MODAL BAIXAR / CARREGAR VÍDEO DA LIVE       -->
<!-- ==================================================== -->
<div id="modal-upload-video" onclick="if(event.target === this) toggleUploadModal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-purple-100 text-purple-900 border border-purple-200">Automação 1 a 5</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-video text-indigo-600"></i> 1. Vídeo da Live & Automação Completa
                </h3>
            </div>
            <button type="button" onclick="toggleUploadModal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        @if(!empty($recordingUrl))
            <div class="mb-4 p-3 bg-emerald-50 border border-emerald-200 rounded-xl flex items-center justify-between text-xs text-emerald-950">
                <div class="flex items-center gap-2 min-w-0 pr-2">
                    <i class="fas fa-check-circle text-emerald-600 text-base shrink-0"></i>
                    <div class="truncate">
                        <div class="font-bold text-emerald-900">Vídeo atualmente salvo no servidor:</div>
                        <div class="text-[11px] text-emerald-800 font-mono truncate">{{ $live->recording_filename ?: basename($live->recording_path) }}</div>
                    </div>
                </div>
                <button type="button" onclick="seekPlayer(0)" class="text-xs bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-2.5 py-1 rounded-lg shrink-0 transition cursor-pointer" style="background-color: #059669; color: #ffffff !important;">
                    Ver no Player
                </button>
            </div>
        @endif

        <form id="form-upload-video" onsubmit="handleVideoUpload(event)" class="space-y-4">
            <div>
                <label for="video-path-manual-input" class="block text-xs font-bold text-gray-900 mb-1 flex items-center justify-between">
                    <span>Link do Instagram (Reel/Live), YouTube ou TikTok:</span>
                    <button type="button" onclick="pasteClipboardToManualPath()" class="text-[11px] text-indigo-600 hover:text-indigo-800 font-extrabold flex items-center gap-1 cursor-pointer">
                        <i class="fas fa-paste"></i> Colar do Teclado
                    </button>
                </label>
                <div class="relative">
                    <input 
                        type="text" 
                        id="video-path-manual-input" 
                        name="video_path_manual" 
                        onblur="this.value = sanitizeInstagramUrl(this.value)"
                        onpaste="setTimeout(() => this.value = sanitizeInstagramUrl(this.value), 20)"
                        onkeydown="if(event.key === 'Enter') { event.preventDefault(); startFullPipelineFromStep1(); }"
                        placeholder="Ex: https://www.youtube.com/watch?v=... ou https://www.instagram.com/p/..." 
                        class="w-full pl-3.5 pr-10 py-2.5 text-xs bg-white text-gray-900 rounded-xl border-2 border-indigo-400 focus:border-indigo-600 font-medium outline-none transition shadow-xs"
                    >
                    <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-indigo-600">
                        <i class="fas fa-link text-sm"></i>
                    </div>
                </div>
                <p class="text-[11px] text-gray-600 mt-1 font-medium">Cole a URL pública ou não listada do vídeo no <strong>YouTube</strong>, <strong>Instagram</strong> ou <strong>TikTok</strong> para baixar e processar.</p>

                <div class="mt-2.5 pt-2 border-t border-indigo-100 flex items-center gap-2">
                    <input type="checkbox" id="force-reprocess-check-step1" name="force_step1" class="rounded text-indigo-600 focus:ring-indigo-500 w-4 h-4 cursor-pointer" checked>
                    <label for="force-reprocess-check-step1" class="text-xs font-semibold text-gray-800 cursor-pointer select-none">
                        Substituir gravação anterior e refazer todo o processo do zero (download, transcrição e cortes)
                    </label>
                </div>
            </div>

            <!-- CARD DE AÇÃO PRINCIPAL: AUTOMAÇÃO COMPLETA DAS FASES 1 A 5 -->
            <div class="p-4 bg-gradient-to-br from-indigo-50 via-purple-50 to-pink-50 border-2 border-indigo-400 rounded-2xl space-y-2.5 shadow-xs">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2 text-xs font-black text-indigo-950">
                        <span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-black" style="background-color: #4f46e5; color: #ffffff !important;">🚀</span>
                        <span>Automação Completa (Fases 1, 2, 3, 4 e 5)</span>
                    </div>
                    <span class="text-[10px] font-black uppercase tracking-wider px-2 py-0.5 rounded-full bg-indigo-600 text-white" style="background-color: #4f46e5; color: #ffffff !important;">Mais Rápido • Paralelo</span>
                </div>
                <div class="text-[11px] text-gray-800 space-y-1 font-medium leading-relaxed">
                    <p class="flex items-center gap-1.5"><i class="fas fa-check-circle text-emerald-600"></i> <strong>1. Vídeo:</strong> Baixa a gravação em alta resolução via yt-dlp.</p>
                    <p class="flex items-center gap-1.5"><i class="fas fa-check-circle text-emerald-600"></i> <strong>2. Whisper IA:</strong> Transcreve áudio com blocos paralelos.</p>
                    <p class="flex items-center gap-1.5"><i class="fas fa-check-circle text-emerald-600"></i> <strong>3. Minutagem:</strong> Mapeia as peças da live com Severino IA.</p>
                    <p class="flex items-center gap-1.5"><i class="fas fa-check-circle text-emerald-600"></i> <strong>4. Fatiamento:</strong> Gera cortes FFmpeg em paralelo (2 workers).</p>
                    <p class="flex items-center gap-1.5"><i class="fas fa-check-circle text-emerald-600"></i> <strong>5. Edição:</strong> Aplica selo de estado e marca d'água em paralelo.</p>
                </div>
                <button 
                    type="button" 
                    id="btn-auto-process-step1" 
                    onclick="startFullPipelineFromStep1()" 
                    class="w-full py-3 px-4 rounded-xl text-xs font-black text-white shadow-md flex items-center justify-center gap-2 cursor-pointer transition active:scale-95" 
                    style="background-color: #4f46e5; color: #ffffff !important;"
                >
                    <i class="fas fa-bolt text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 900;">Processar Tudo Automático (Fases 1 a 5)</span>
                </button>
            </div>

            <div class="relative flex py-1 items-center">
                <div class="flex-grow border-t border-gray-200"></div>
                <span class="flex-shrink mx-3 text-gray-500 text-[10px] uppercase font-bold">OU ENVIE UM ARQUIVO DO COMPUTADOR</span>
                <div class="flex-grow border-t border-gray-200"></div>
            </div>

            <div>
                <label for="video-file-input" class="block text-xs font-bold text-gray-900 mb-1">Arquivo de Vídeo (.mp4, .mov, .mkv):</label>
                <input type="file" id="video-file-input" name="video_file" accept="video/*" class="w-full text-xs text-gray-700 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-indigo-600 file:text-white hover:file:bg-indigo-700 cursor-pointer bg-gray-50 p-2 rounded-xl border border-gray-300">
            </div>

            <div id="upload-progress-box" class="hidden space-y-1.5 p-3 bg-indigo-50 border border-indigo-200 rounded-xl">
                <div class="flex justify-between text-xs text-indigo-950 font-bold">
                    <span id="upload-progress-text">Processando download...</span>
                    <span id="upload-progress-pct" class="font-mono text-indigo-700">0%</span>
                </div>
                <div class="w-full bg-gray-200 rounded-full h-2.5 overflow-hidden">
                    <div id="upload-progress-bar" class="bg-indigo-600 h-full w-0 transition-all duration-150"></div>
                </div>
            </div>

            <div class="pt-3 flex justify-between items-center border-t border-gray-200">
                <button type="button" onclick="toggleUploadModal(false)" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 transition cursor-pointer">Fechar</button>
                <button type="submit" id="btn-submit-upload" class="bg-gray-700 hover:bg-gray-800 text-white px-4 py-2 rounded-xl text-xs font-bold transition shadow-xs flex items-center gap-1.5 cursor-pointer" style="background-color: #374151; color: #ffffff !important;" title="Apenas faz o download/upload da gravação sem fatiar ou editar">
                    <i class="fas fa-download text-white"></i>
                    <span class="text-white">Apenas Baixar Vídeo (Passo 1)</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ==================================================== -->
<!-- PASSO 2: MODAL TRANSCREVER ÁUDIO COM WHISPER IA      -->
<!-- ==================================================== -->
<div id="modal-step2-transcription" onclick="if(event.target === this) toggleStep2Modal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-teal-100 text-teal-900 border border-teal-200">Passo 2 de 6</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-microphone-lines text-teal-600"></i> Passo 2: Transcrever Áudio com IA (Whisper)
                </h3>
            </div>
            <button type="button" onclick="toggleStep2Modal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        <div class="space-y-4">
            <div class="p-3.5 bg-teal-50 border border-teal-200 rounded-xl text-xs text-teal-950 font-medium">
                <p class="font-bold flex items-center gap-1.5 text-teal-900">
                    <i class="fas fa-info-circle text-teal-600"></i> Somente Transcrição:
                </p>
                <p class="mt-1 text-teal-950 text-[11px] leading-relaxed">
                    Extrai a faixa de áudio do vídeo salvo no <strong>Passo 1</strong> e utiliza IA Whisper para transcrever tudo o que foi falado na live com timestamps exatos. 
                    <strong>Não altera minutagens de peças nem gera arquivos de corte.</strong>
                </p>
            </div>

            @if(empty($recordingUrl))
                <div class="p-3.5 bg-red-50 border border-red-200 rounded-xl text-xs text-red-950 font-medium flex items-start gap-2.5">
                    <i class="fas fa-exclamation-triangle text-red-600 text-base shrink-0 mt-0.5"></i>
                    <div>
                        <div class="font-bold text-red-900">Nenhum vídeo salvo no Passo 1!</div>
                        <div class="text-[11px] text-red-800 mt-0.5">Você precisa primeiro baixar ou carregar a gravação da live no Passo 1 antes de iniciar a transcrição de áudio.</div>
                        <button type="button" onclick="toggleStep2Modal(false); openStep1Modal();" class="mt-2.5 bg-red-600 hover:bg-red-700 text-white font-extrabold px-3 py-1.5 rounded-lg text-xs transition cursor-pointer shadow-xs" style="background-color: #dc2626; color: #ffffff !important;">
                            <i class="fas fa-arrow-left mr-1"></i> Ir para Passo 1: Baixar Vídeo
                        </button>
                    </div>
                </div>
            @else
                <div class="p-3.5 {{ $step2Done ? 'bg-emerald-50 border-emerald-200 text-emerald-950' : 'bg-amber-50 border-amber-200 text-amber-950' }} border rounded-xl text-xs font-medium">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <i class="fas {{ $step2Done ? 'fa-check-circle text-emerald-600' : 'fa-clock text-amber-600' }} text-base shrink-0"></i>
                            <div>
                                <div class="font-bold {{ $step2Done ? 'text-emerald-900' : 'text-amber-900' }}">
                                    {{ $step2Done ? '✓ Transcrição ativa' : '⏳ Transcrição ainda não realizada' }}
                                </div>
                                <div class="text-[11px] {{ $step2Done ? 'text-emerald-800' : 'text-amber-800' }}">
                                    {{ $step2Done ? count($transcriptionData) . ' frases transcritas e indexadas.' : 'O vídeo gravado está pronto para ser transcrito.' }}
                                </div>
                            </div>
                        </div>
                        @if($step2Done)
                            <button type="button" onclick="toggleStep2Modal(false); toggleTranscriptionModal();" class="text-xs bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-2.5 py-1 rounded-lg shrink-0 transition cursor-pointer shadow-xs" style="background-color: #059669; color: #ffffff !important;">
                                Ver Frases
                            </button>
                        @endif
                    </div>
                </div>

                <div class="pt-2 flex flex-col sm:flex-row items-center justify-between gap-2 border-t border-gray-200">
                    <button type="button" onclick="promptPasteTranscription()" class="text-xs text-indigo-600 hover:text-indigo-800 font-bold flex items-center gap-1 cursor-pointer">
                        <i class="fas fa-paste"></i> Colar JSON Manualmente
                    </button>
                    <div class="flex items-center gap-2 w-full sm:w-auto justify-end">
                        <button type="button" onclick="toggleStep2Modal(false)" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 transition cursor-pointer">
                            Fechar
                        </button>
                        <button type="button" onclick="executeStep2Transcription()" id="btn-execute-step2" class="bg-teal-600 hover:bg-teal-700 text-white font-extrabold px-5 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #0d9488; color: #ffffff !important;">
                            <i class="fas fa-play text-white"></i>
                            <span class="text-white font-black">{{ $step2Done ? 'Retranscrever Áudio' : 'Iniciar Transcrição IA (Passo 2)' }}</span>
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- PASSO 3: MODAL MINUTAR PEÇAS COM SEVERINO IA         -->
<!-- ==================================================== -->
<div id="modal-step3-minutagem" onclick="if(event.target === this) toggleStep3Modal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-purple-100 text-purple-900 border border-purple-200">Passo 3 de 6</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-wand-magic-sparkles text-purple-600"></i> Passo 3: Minutar Peças com Severino IA
                </h3>
            </div>
            <button type="button" onclick="toggleStep3Modal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        <div class="space-y-4">
            <div class="p-3.5 bg-purple-50 border border-purple-200 rounded-xl text-xs text-purple-950 font-medium">
                <p class="font-bold flex items-center gap-1.5 text-purple-900">
                    <i class="fas fa-info-circle text-purple-600"></i> Somente Minutagem:
                </p>
                <p class="mt-1 text-purple-950 text-[11px] leading-relaxed">
                    O Severino IA analisa o texto da transcrição (Passo 2) e cruza com a lista de peças cadastradas na live para definir o início e fim de cada produto. 
                    <strong>Não renderiza arquivos de vídeo nem altera o áudio.</strong>
                </p>
            </div>

            @if(empty($transcriptionData) || count($transcriptionData) == 0)
                <div class="p-3.5 bg-red-50 border border-red-200 rounded-xl text-xs text-red-950 font-medium flex items-start gap-2.5">
                    <i class="fas fa-exclamation-triangle text-red-600 text-base shrink-0 mt-0.5"></i>
                    <div>
                        <div class="font-bold text-red-900">Transcrição não encontrada!</div>
                        <div class="text-[11px] text-red-800 mt-0.5">Você precisa primeiro transcrever o áudio no Passo 2 antes de iniciar a minutagem inteligente.</div>
                        <button type="button" onclick="toggleStep3Modal(false); openStep2Modal();" class="mt-2.5 bg-red-600 hover:bg-red-700 text-white font-extrabold px-3 py-1.5 rounded-lg text-xs transition cursor-pointer shadow-xs" style="background-color: #dc2626; color: #ffffff !important;">
                            <i class="fas fa-arrow-left mr-1"></i> Ir para Passo 2: Transcrever Áudio
                        </button>
                    </div>
                </div>
            @else
                <div class="p-3.5 bg-indigo-50 border border-indigo-200 rounded-xl text-xs text-indigo-950">
                    <div class="flex items-center justify-between font-bold text-indigo-900 mb-1">
                        <span>Progresso Atual das Peças:</span>
                        <span class="font-mono text-indigo-950 font-extrabold">{{ $stats['items_with_cuts'] }} / {{ $stats['total_items'] }} minutadas</span>
                    </div>
                    <div class="text-[11px] text-indigo-900">
                        @if(($stats['items_without_cuts'] ?? 0) > 0)
                            Restam <strong>{{ $stats['items_without_cuts'] }} peça(s)</strong> sem minutagem definida.
                        @else
                            ✓ Todas as peças desta live já possuem minutagem!
                        @endif
                    </div>
                </div>

                <div class="space-y-2.5 border border-gray-200 rounded-xl p-3 bg-gray-50">
                    <div class="text-xs font-bold text-gray-900 mb-1">Escolha o modo de minutagem:</div>
                    
                    <label class="flex items-start gap-2 text-xs text-gray-900 font-medium cursor-pointer p-2 rounded-lg bg-white border border-gray-200 hover:border-purple-300 transition">
                        <input type="radio" name="step3_mode" value="unreviewed" checked class="mt-0.5 text-purple-600 focus:ring-purple-500">
                        <div>
                            <span class="font-bold text-gray-900">Apenas peças pendentes / sem minutagem (Recomendado)</span>
                            <p class="text-[11px] text-gray-600">Preserva todas as peças já minutadas ou revisadas manualmente e processa só o que falta.</p>
                        </div>
                    </label>

                    <label class="flex items-start gap-2 text-xs text-gray-900 font-medium cursor-pointer p-2 rounded-lg bg-white border border-gray-200 hover:border-purple-300 transition">
                        <input type="radio" name="step3_mode" value="all" class="mt-0.5 text-purple-600 focus:ring-purple-500">
                        <div>
                            <span class="font-bold text-gray-900">Todas as peças do zero</span>
                            <p class="text-[11px] text-gray-600">Recalcula a minutagem de todos os itens da live com base na transcrição.</p>
                        </div>
                    </label>

                    <label class="flex items-start gap-2 text-xs text-gray-900 font-medium cursor-pointer p-2 rounded-lg bg-white border border-gray-200 hover:border-purple-300 transition">
                        <input type="radio" name="step3_mode" value="from_code" class="mt-0.5 text-purple-600 focus:ring-purple-500">
                        <div class="flex-1">
                            <span class="font-bold text-gray-900">A partir de um código específico</span>
                            <div class="flex items-center gap-2 mt-1">
                                <span class="text-[11px] text-gray-600">Código da peça inicial: #</span>
                                <input type="number" id="step3-start-code" placeholder="Ex: 50" class="w-20 px-2 py-1 text-xs bg-white text-gray-900 rounded-lg border border-gray-300 font-bold">
                            </div>
                        </div>
                    </label>
                </div>

                <div class="pt-3 flex justify-end gap-2 border-t border-gray-200">
                    <button type="button" onclick="toggleStep3Modal(false)" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 transition cursor-pointer">
                        Cancelar
                    </button>
                    <button type="button" onclick="executeStep3Minutagem()" id="btn-execute-step3" class="bg-purple-600 hover:bg-purple-700 text-white font-extrabold px-5 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer" style="background-color: #9333ea; color: #ffffff !important;">
                        <i class="fas fa-wand-magic-sparkles text-white"></i>
                        <span class="text-white font-black">Iniciar Minutagem IA (Passo 3)</span>
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- PASSO 4: MODAL FATIAMENTO DE VÍDEO COM FFmpeg        -->
<!-- ==================================================== -->
<div id="modal-step4-fatiamento" onclick="if(event.target === this) toggleStep4Modal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-indigo-100 text-indigo-900 border border-indigo-200">Passo 4 de 6</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-scissors text-indigo-600"></i> Passo 4: Gerar Cortes de Vídeo (FFmpeg)
                </h3>
            </div>
            <button type="button" onclick="toggleStep4Modal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        <div class="space-y-4">
            <div class="p-3.5 bg-indigo-50 border border-indigo-200 rounded-xl text-xs text-indigo-950 font-medium">
                <p class="font-bold flex items-center gap-1.5 text-indigo-900">
                    <i class="fas fa-info-circle text-indigo-600"></i> Somente Renderização de Cortes:
                </p>
                <p class="mt-1 text-indigo-950 text-[11px] leading-relaxed">
                    Renderiza os vídeos individuais (.mp4) de cada peça em alta resolução com legendas automáticas e capas de abertura. 
                    <strong>Não altera transcrições nem minutagens.</strong>
                </p>
            </div>

            @if($stats['items_with_cuts'] == 0)
                <div class="p-3.5 bg-red-50 border border-red-200 rounded-xl text-xs text-red-950 font-medium flex items-start gap-2.5">
                    <i class="fas fa-exclamation-triangle text-red-600 text-base shrink-0 mt-0.5"></i>
                    <div>
                        <div class="font-bold text-red-900">Nenhuma peça minutada ainda!</div>
                        <div class="text-[11px] text-red-800 mt-0.5">Você precisa definir os tempos de início e fim no Passo 3 antes de renderizar os vídeos.</div>
                        <button type="button" onclick="toggleStep4Modal(false); openStep3Modal();" class="mt-2.5 bg-red-600 hover:bg-red-700 text-white font-extrabold px-3 py-1.5 rounded-lg text-xs transition cursor-pointer shadow-xs" style="background-color: #dc2626; color: #ffffff !important;">
                            <i class="fas fa-arrow-left mr-1"></i> Ir para Passo 3: Minutar Peças
                        </button>
                    </div>
                </div>
            @else
                <div class="p-3.5 bg-gray-50 border border-gray-200 rounded-xl text-xs text-gray-800 space-y-1.5">
                    <div class="flex items-center justify-between font-bold text-gray-900">
                        <span>Vídeos Renderizados:</span>
                        <span class="font-mono text-emerald-800 font-extrabold">{{ $stats['items_rendered'] }} / {{ $stats['total_items'] }} prontos</span>
                    </div>
                    @php
                        $resolvedCount = ($stats['items_rendered'] ?? 0) + ($stats['items_reused'] ?? 0) + ($stats['items_skipped_sold'] ?? 0);
                        $pendingCuts = max(0, ($stats['total_items'] ?? 0) - $resolvedCount);
                        $smartPendingCuts = (int) ($stats['items_smart_pending'] ?? $pendingCuts);
                        $wouldReuseTotal = (int) ($stats['items_would_reuse'] ?? 0) + (int) ($stats['items_reused'] ?? 0);
                        $wouldSkipPedidoTotal = (int) ($stats['items_would_skip_pedido'] ?? 0) + (int) ($stats['items_skipped_sold'] ?? 0);
                    @endphp
                    <div class="text-[11px] text-gray-700 space-y-1">
                        @if($pendingCuts > 0)
                            <div>Restam <strong>{{ $pendingCuts }} item(ns)</strong> pendente(s) na fila ({{ $smartPendingCuts }} corte(s) novo(s) no Modo Inteligente).</div>
                        @else
                            <div>✓ Todos os vídeos desta live já foram resolvidos (fatiados, reaproveitados ou pulados)!</div>
                        @endif
                        @if($wouldReuseTotal > 0 || $wouldSkipPedidoTotal > 0)
                            <div class="flex flex-wrap gap-1.5 pt-1">
                                @if($wouldReuseTotal > 0)
                                    <span style="background-color: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; font-size: 10px; font-weight: 800;" class="px-2 py-0.5 rounded-md">
                                        ♻️ {{ $wouldReuseTotal }} já têm vídeo válido (reaproveitados)
                                    </span>
                                @endif
                                @if($wouldSkipPedidoTotal > 0)
                                    <span style="background-color: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; font-size: 10px; font-weight: 800;" class="px-2 py-0.5 rounded-md">
                                        📦 {{ $wouldSkipPedidoTotal }} em pedido fechado (pulados)
                                    </span>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Modo Inteligente de Economia (Reaproveitamento + Pedidos) -->
                <label class="p-3 rounded-xl flex items-start gap-2.5 cursor-pointer" style="background-color: #ecfdf5; border: 1px solid #a7f3d0;">
                    <input type="checkbox" id="toggle-smart-cut-mode" checked class="mt-0.5 rounded text-emerald-600 focus:ring-emerald-500">
                    <div style="color: #065f46;" class="text-[11px] leading-snug">
                        <strong style="color: #064e3b;">Modo Inteligente (Recomendado):</strong>
                        reaproveita vídeos válidos de lives anteriores (exceto se &lt;12s, rejeitado ou se o preço mudou) e pula peças já fechadas em <strong>pedido</strong>.
                        <span style="color: #047857; display: block; margin-top: 2px;">✓ Peças em <strong>sacolinha aberta</strong> continuam sendo fatiadas normalmente para a cliente ver no portal.</span>
                    </div>
                </label>

                <!-- Configuração de Sincronia de Áudio (Compensação de Lip-Sync) -->
                <div class="p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-xl space-y-2">
                    <label class="text-xs font-black text-indigo-950 flex items-center justify-between">
                        <span class="flex items-center gap-1.5">
                            <i class="fas fa-volume-high text-indigo-600"></i> Sincronia de Áudio (Compensação de Atraso):
                        </span>
                        <span class="text-[10px] font-bold text-indigo-700 bg-indigo-100 px-2 py-0.5 rounded-md">Lip-Sync</span>
                    </label>
                    <p class="text-[11px] text-indigo-900 leading-relaxed">
                        Se o som da live estiver atrasado em relação aos movimentos da boca, selecione o adiantamento de áudio abaixo para que voz, lábios e legendas fiquem 100% sincronizados:
                    </p>
                    <div class="flex items-center gap-2">
                        <select id="modal-audio-offset" onchange="handleAudioOffsetChange(this.value)" class="audio-offset-select text-xs font-black bg-white border border-indigo-300 rounded-lg px-2.5 py-1.5 focus:border-indigo-600 text-gray-900 cursor-pointer flex-1">
                            <option value="0.0" {{ abs(($live->audio_offset_sec ?? 0) - 0.0) < 0.05 ? 'selected' : '' }}>0.0s (Padrão - Sem compensação)</option>
                            <option value="0.5" {{ abs(($live->audio_offset_sec ?? 0) - 0.5) < 0.05 ? 'selected' : '' }}>+0.5s (Atraso leve)</option>
                            <option value="0.8" {{ abs(($live->audio_offset_sec ?? 0) - 0.8) < 0.05 ? 'selected' : '' }}>+0.8s (Atraso médio)</option>
                            <option value="1.0" {{ abs(($live->audio_offset_sec ?? 0) - 1.0) < 0.05 ? 'selected' : '' }}>+1.0s (Atraso comum)</option>
                            <option value="1.2" {{ abs(($live->audio_offset_sec ?? 0) - 1.2) < 0.05 ? 'selected' : '' }}>+1.2s (Recomendado Live 359 - Alinhamento Perfeito)</option>
                            <option value="1.5" {{ abs(($live->audio_offset_sec ?? 0) - 1.5) < 0.05 ? 'selected' : '' }}>+1.5s (Atraso alto)</option>
                            <option value="2.0" {{ abs(($live->audio_offset_sec ?? 0) - 2.0) < 0.05 ? 'selected' : '' }}>+2.0s (Atraso severo)</option>
                            @if(!in_array(round($live->audio_offset_sec ?? 0, 1), [0.0, 0.5, 0.8, 1.0, 1.2, 1.5, 2.0]))
                            <option value="{{ $live->audio_offset_sec }}" selected>{{ sprintf('%+.2fs', $live->audio_offset_sec) }}</option>
                            @endif
                        </select>
                    </div>
                </div>

                <div class="pt-3 flex flex-col gap-2.5 border-t border-gray-200">
                    @if($pendingCuts > 0)
                        <button type="button" onclick="toggleStep4Modal(false); generateAllClips(false);" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold px-5 py-2.5 rounded-xl text-xs shadow-md flex items-center justify-center gap-2 transition active:scale-95 cursor-pointer" style="background-color: #4f46e5; color: #ffffff !important;">
                            <i class="fas fa-play text-white"></i>
                            <span class="text-white font-black">Fatiar Apenas os {{ $pendingCuts }} Pendentes</span>
                        </button>
                    @endif

                    <button type="button" onclick="toggleStep4Modal(false); generateAllClips(true);" class="w-full {{ $pendingCuts > 0 ? 'bg-gray-100 hover:bg-gray-200 text-gray-800' : 'bg-indigo-600 hover:bg-indigo-700 text-white' }} font-extrabold px-5 py-2.5 rounded-xl text-xs border border-gray-300 shadow-xs flex items-center justify-center gap-2 transition active:scale-95 cursor-pointer" style="{{ $pendingCuts > 0 ? 'color: #1f2937 !important;' : 'background-color: #4f46e5; color: #ffffff !important;' }}">
                        <i class="fas fa-rotate {{ $pendingCuts > 0 ? 'text-gray-600' : 'text-white' }}"></i>
                        <span>Forçar Refatiar Todos os {{ $stats['total_items'] }} Vídeos</span>
                    </button>

                    <button type="button" onclick="toggleStep4Modal(false)" class="w-full px-4 py-2 rounded-xl text-xs font-bold text-gray-600 hover:text-gray-900 transition text-center cursor-pointer">
                        Cancelar
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- PASSO 5: MODAL EDIÇÃO VISUAL (SELO DE ESTADO & MARCA) -->
<!-- ==================================================== -->
<div id="modal-step5-edicao" onclick="if(event.target === this) toggleStep5Modal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-purple-100 text-purple-900 border border-purple-200">Passo 5 de 6</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-wand-magic-sparkles text-purple-600"></i> Passo 5: Edição Visual (Selo & Marca)
                </h3>
            </div>
            <button type="button" onclick="toggleStep5Modal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        <div class="space-y-4">
            <!-- Seletor de Estilo dos Motions -->
            <div class="p-3.5 bg-gray-50 border border-gray-200 rounded-2xl space-y-2">
                <label class="text-xs font-black text-gray-900 block flex items-center gap-1.5">
                    <i class="fas fa-film text-purple-600"></i> Estilo dos Motions & Layout:
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-purple-300 bg-purple-50/60 cursor-pointer hover:bg-purple-100/50 transition">
                        <input type="radio" name="edition_style" value="reel_canvas" checked class="mt-0.5 text-purple-600 focus:ring-purple-500">
                        <div>
                            <div class="text-xs font-black text-purple-950 flex items-center gap-1.5">
                                <i class="fas fa-mobile-screen-button text-purple-600"></i>
                                <span>Reel Canvas 2027 (Recomendado)</span>
                            </div>
                            <div class="text-[10px] text-purple-900 mt-1 leading-relaxed">
                                Formato trending do Instagram: fundo canvas com micro-pontos, vídeo em card arredondado com borda sunset e card de motions dockado.
                            </div>
                        </div>
                    </label>
                    <label class="flex items-start gap-2.5 p-3 rounded-xl border border-gray-200 bg-white cursor-pointer hover:bg-gray-50 transition">
                        <input type="radio" name="edition_style" value="fullscreen" class="mt-0.5 text-purple-600 focus:ring-purple-500">
                        <div>
                            <div class="text-xs font-black text-gray-900 flex items-center gap-1.5">
                                <i class="fas fa-expand text-gray-600"></i>
                                <span>Fullscreen Motions</span>
                            </div>
                            <div class="text-[10px] text-gray-600 mt-1 leading-relaxed">
                                Mantém o vídeo em tela cheia original com carimbo realista na batida e card flutuante em glassmorphism.
                            </div>
                        </div>
                    </label>
                </div>
            </div>

            <div class="p-3.5 bg-purple-50 border border-purple-200 rounded-xl text-xs text-purple-950 font-medium">
                <p class="font-bold flex items-center gap-1.5 text-purple-900">
                    <i class="fas fa-stamp text-purple-600"></i> Elementos e Motions Aplicados:
                </p>
                <div class="mt-2 space-y-1.5 text-[11px] text-purple-950">
                    <div class="flex items-center gap-2">
                        <span class="w-5 h-5 rounded-full bg-purple-200 text-purple-900 flex items-center justify-center font-bold text-[10px] shrink-0">1</span>
                        <span><strong>Carimbo Realista:</strong> Batida de carimbo físico (Novo, Seminovo ou Usado) com textura grunge e inclinação em -11°.</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="w-5 h-5 rounded-full bg-purple-200 text-purple-900 flex items-center justify-center font-bold text-[10px] shrink-0">2</span>
                        <span><strong>Card Glassmorphism:</strong> Entrada suave (slide-in) com Marca, Tamanho e Preço em destaque.</span>
                    </div>
                </div>
            </div>

            @php
                $pendingEdition = max(0, $stats['items_rendered'] - ($stats['items_edited'] ?? 0));
            @endphp

            @if($stats['items_rendered'] == 0)
                <div class="p-3.5 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-950 font-medium flex items-start gap-2.5">
                    <i class="fas fa-exclamation-triangle text-amber-600 text-base shrink-0 mt-0.5"></i>
                    <div>
                        <div class="font-bold text-amber-900">Nenhum vídeo fatiado ainda!</div>
                        <div class="text-[11px] text-amber-800 mt-0.5">Você pode fatiar os vídeos no Passo 4 antes de aplicar a edição, ou aplicar diretamente (o sistema fatiará e aplicará a edição em seguida).</div>
                    </div>
                </div>
            @else
                <div class="p-3.5 bg-gray-50 border border-gray-200 rounded-xl text-xs text-gray-800 space-y-1.5">
                    <div class="flex items-center justify-between font-bold text-gray-900">
                        <span>Status da Edição Visual:</span>
                        <span class="font-mono text-purple-800 font-extrabold">{{ $stats['items_edited'] ?? 0 }} / {{ $stats['items_rendered'] }} com selo</span>
                    </div>
                    <div class="text-[11px] text-gray-600">
                        @if($pendingEdition > 0)
                            Restam <strong>{{ $pendingEdition }} corte(s)</strong> fatiado(s) sem a edição visual aplicada.
                        @else
                            ✓ Todos os {{ $stats['items_edited'] ?? 0 }} vídeos fatiados já estão editados com selo e marca!
                        @endif
                    </div>
                </div>
            @endif

            <div class="pt-3 flex flex-col gap-2.5 border-t border-gray-200">
                @if($pendingEdition > 0)
                    <button type="button" onclick="executeBatchEdition(false)" class="w-full bg-purple-600 hover:bg-purple-700 text-white font-extrabold px-5 py-2.5 rounded-xl text-xs shadow-md flex items-center justify-center gap-2 transition active:scale-95 cursor-pointer" style="background-color: #9333ea; color: #ffffff !important;">
                        <i class="fas fa-wand-magic-sparkles text-white"></i>
                        <span class="text-white font-black">Aplicar Edição nos {{ $pendingEdition }} Cortes Pendentes</span>
                    </button>
                @endif

                <button type="button" onclick="executeBatchEdition(true)" class="w-full {{ $pendingEdition > 0 ? 'bg-gray-100 hover:bg-gray-200 text-gray-800' : 'bg-purple-600 hover:bg-purple-700 text-white' }} font-extrabold px-5 py-2.5 rounded-xl text-xs border border-gray-300 shadow-xs flex items-center justify-center gap-2 transition active:scale-95 cursor-pointer" style="{{ $pendingEdition > 0 ? 'color: #1f2937 !important;' : 'background-color: #9333ea; color: #ffffff !important;' }}">
                    <i class="fas fa-rotate {{ $pendingEdition > 0 ? 'text-gray-600' : 'text-white' }}"></i>
                    <span>Reaplicar Selos & Marcas em Todos os Vídeos</span>
                </button>

                <button type="button" onclick="toggleStep5Modal(false)" class="w-full px-4 py-2 rounded-xl text-xs font-bold text-gray-600 hover:text-gray-900 transition text-center cursor-pointer">
                    Cancelar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- PASSO 6: MODAL PUBLICAÇÃO MULTI-REDE                -->
<!-- ==================================================== -->
<div id="modal-step6-publicacao" onclick="if(event.target === this) toggleStep6Modal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-xl w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <div>
                <span class="text-[10px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-md bg-blue-100 text-blue-900 border border-blue-200">Passo 6 de 6</span>
                <h3 class="text-lg font-black text-gray-900 flex items-center gap-2 mt-1">
                    <i class="fas fa-share-nodes text-blue-600"></i> Passo 6: Publicação de Vídeos nas Redes
                </h3>
            </div>
            <button type="button" onclick="toggleStep6Modal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold cursor-pointer leading-none">&times;</button>
        </div>

        <div class="space-y-4">
            <p class="text-xs text-gray-600 font-medium">
                Escolha para qual rede social você deseja publicar os vídeos cortados e editados:
            </p>

            <!-- Cards de Canais / Redes -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <!-- YouTube Shorts -->
                <div class="border rounded-2xl p-3.5 flex flex-col justify-between {{ !empty($youtubeAccount) ? 'border-red-200 bg-red-50/30' : 'border-gray-200 bg-gray-50' }}">
                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <i class="fab fa-youtube text-2xl text-red-600"></i>
                            <span class="text-[10px] font-mono font-bold text-gray-600">{{ $stats['items_youtube'] ?? 0 }} postados</span>
                        </div>
                        <h4 class="text-xs font-black text-gray-900">YouTube Shorts</h4>
                        <p class="text-[11px] text-gray-500 mt-0.5">
                            @if(!empty($youtubeAccount))
                                <span class="text-emerald-700 font-bold flex items-center gap-1">
                                    <i class="fas fa-check-circle text-xs"></i> {{ $youtubeAccount->channel_name }}
                                </span>
                            @else
                                <span class="text-gray-500">Canal desconectado</span>
                            @endif
                        </p>
                    </div>
                    <div class="mt-3 pt-2.5 border-t border-gray-200">
                        @if(!empty($youtubeAccount))
                            <div class="flex flex-col gap-1.5">
                                <button type="button" onclick="toggleStep6Modal(false); batchUploadToYouTube();" class="w-full bg-red-600 hover:bg-red-700 text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background-color: #dc2626; color: #ffffff !important;">
                                    <i class="fab fa-youtube text-white"></i> Publicar Shorts
                                </button>
                                <a href="{{ route('admin.youtube.disconnect') }}" onclick="return confirm('Deseja realmente desconectar o canal {{ $youtubeAccount->channel_name }} do YouTube?')" class="text-center text-[11px] text-gray-500 hover:text-red-600 hover:underline py-0.5 font-bold transition">
                                    <i class="fas fa-sign-out-alt"></i> Desconectar / Trocar Canal
                                </a>
                            </div>
                        @else
                            <a href="{{ route('admin.youtube.connect') }}" class="w-full bg-red-600 hover:bg-red-700 text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background-color: #dc2626; color: #ffffff !important;">
                                Conectar Canal
                            </a>
                        @endif
                    </div>
                </div>

                <!-- TikTok -->
                <div class="border rounded-2xl p-3.5 flex flex-col justify-between {{ !empty($tiktokAccount) ? 'border-slate-300 bg-slate-50' : 'border-gray-200 bg-gray-50' }}">
                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <i class="fab fa-tiktok text-2xl text-slate-900"></i>
                            <span class="text-[10px] font-mono font-bold text-gray-600">{{ $stats['items_tiktok'] ?? 0 }} postados</span>
                        </div>
                        <h4 class="text-xs font-black text-gray-900">TikTok</h4>
                        <p class="text-[11px] text-gray-500 mt-0.5">
                            @if(!empty($tiktokAccount))
                                <span class="text-emerald-700 font-bold flex items-center gap-1">
                                    <i class="fas fa-check-circle text-xs"></i> {{ $tiktokAccount->channel_name }}
                                </span>
                            @else
                                <span class="text-gray-500">Conta desconectada</span>
                            @endif
                        </p>
                    </div>
                    <div class="mt-3 pt-2.5 border-t border-gray-200">
                        @if(!empty($tiktokAccount))
                            <div class="flex flex-col gap-1.5">
                                <button type="button" onclick="toggleStep6Modal(false); batchUploadToTikTok();" class="w-full bg-slate-900 hover:bg-black text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background-color: #0f172a; color: #ffffff !important;">
                                    <i class="fab fa-tiktok text-white"></i> Publicar TikTok
                                </button>
                                <a href="{{ route('admin.tiktok.disconnect') }}" onclick="return confirm('Deseja realmente desconectar a conta do TikTok?')" class="text-center text-[11px] text-gray-500 hover:text-slate-900 hover:underline py-0.5 font-bold transition">
                                    <i class="fas fa-sign-out-alt"></i> Desconectar / Trocar Conta
                                </a>
                            </div>
                        @else
                            <a href="{{ route('admin.tiktok.connect') }}" class="w-full bg-slate-900 hover:bg-black text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background-color: #0f172a; color: #ffffff !important;">
                                Conectar TikTok
                            </a>
                        @endif
                    </div>
                </div>

                <!-- Instagram Reels -->
                <div class="border rounded-2xl p-3.5 flex flex-col justify-between {{ !empty($instagramAccount) ? 'border-pink-200 bg-pink-50/30' : 'border-gray-200 bg-gray-50' }}">
                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <i class="fab fa-instagram text-2xl text-pink-600"></i>
                            <span class="text-[10px] font-mono font-bold text-gray-600">{{ $stats['items_instagram'] ?? 0 }} postados</span>
                        </div>
                        <h4 class="text-xs font-black text-gray-900">Instagram Reels</h4>
                        <p class="text-[11px] text-gray-500 mt-0.5">
                            @if(!empty($instagramAccount))
                                <span class="text-emerald-700 font-bold flex items-center gap-1">
                                    <i class="fas fa-check-circle text-xs"></i> {{ $instagramAccount->channel_name }}
                                </span>
                            @else
                                <span class="text-gray-500">Conta desconectada</span>
                            @endif
                        </p>
                    </div>
                    <div class="mt-3 pt-2.5 border-t border-gray-200">
                        @if(!empty($instagramAccount))
                            <div class="flex flex-col gap-1.5">
                                <button type="button" onclick="toggleStep6Modal(false); batchUploadToInstagram();" class="w-full hover:opacity-95 text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;">
                                    <i class="fab fa-instagram text-white"></i> Publicar Reels
                                </button>
                                <div class="flex items-center justify-center gap-3 py-0.5">
                                    <a href="{{ route('admin.instagram.connect') }}" class="text-[11px] text-pink-700 hover:text-pink-900 hover:underline font-bold transition">
                                        <i class="fas fa-sync-alt"></i> Reconectar
                                    </a>
                                    <span class="text-gray-300">|</span>
                                    <a href="{{ route('admin.instagram.disconnect') }}" onclick="return confirm('Deseja realmente desconectar a conta do Instagram?')" class="text-[11px] text-gray-500 hover:text-pink-600 hover:underline font-bold transition">
                                        <i class="fas fa-sign-out-alt"></i> Desconectar
                                    </a>
                                </div>
                            </div>
                        @else
                            <a href="{{ route('admin.instagram.connect') }}" class="w-full hover:opacity-95 text-white font-extrabold py-2 px-3 rounded-xl text-xs transition active:scale-95 shadow-xs cursor-pointer flex items-center justify-center gap-1.5" style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;">
                                Conectar Instagram
                            </a>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Central de Redes & Download -->
            <div class="p-3.5 bg-gray-50 border border-gray-200 rounded-xl text-xs flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <i class="fas fa-film text-gray-600 text-base"></i>
                    <div>
                        <div class="font-bold text-gray-900">Feed Social Completo</div>
                        <div class="text-[11px] text-gray-500">Visualize todas as peças, status de upload em cada rede e links diretos.</div>
                    </div>
                </div>
                <a href="{{ route('admin.lives.cortes.social.live', ['liveId' => $live->id]) }}" class="px-3 py-1.5 rounded-lg bg-white border border-gray-300 hover:bg-gray-100 text-gray-800 font-bold transition shadow-xs">
                    Abrir Feed
                </a>
            </div>

            <div class="pt-2 flex justify-end">
                <button type="button" onclick="toggleStep6Modal(false)" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-600 hover:text-gray-900 transition text-center cursor-pointer">
                    Fechar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL DE PROGRESSO DE FATIAMENTO EM TEMPO REAL (PASSO 4) -->
<div id="modal-batch-render-progress" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; padding: 1rem; background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-3xl text-gray-900 shadow-2xl" style="width: 100%; max-width: 38rem; height: 86vh; max-height: 86vh; display: flex; flex-direction: column; overflow: hidden; background-color: #ffffff; border-radius: 1.5rem; border: 1px solid #e5e7eb; padding: 1.5rem; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); box-sizing: border-box;">
        
        <div style="flex-shrink: 0; margin-bottom: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid #f3f4f6; display: flex; align-items: center; justify-content: space-between;">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-indigo-50 border border-indigo-200 flex items-center justify-center text-indigo-600 shrink-0">
                    <i class="fas fa-scissors text-base animate-pulse"></i>
                </div>
                <div>
                    <h3 class="text-sm font-black text-gray-900" id="batch-render-modal-title">Fatiando Vídeos com FFmpeg</h3>
                    <p class="text-xs text-gray-500 font-medium" id="batch-render-modal-subtitle">Passo 4 de 4 • Processando cortes individuais</p>
                </div>
            </div>
            <span id="batch-render-pct-badge" class="px-2.5 py-1 rounded-xl text-xs font-mono font-black bg-indigo-600 text-white shadow-xs" style="background-color: #4f46e5; color: #ffffff !important;">0%</span>
        </div>

        <div class="custom-modal-scroll space-y-4" style="flex: 1 1 0%; min-height: 0; overflow-y: auto; padding-right: 0.25rem;">
            <!-- Card do Item Atual Sendo Cortado -->
            <div id="batch-render-current-card" class="bg-indigo-50 rounded-2xl p-4 border border-indigo-200 space-y-2">
                <div class="flex items-center justify-between text-xs font-bold text-indigo-950">
                    <span class="flex items-center gap-1.5">
                        <i class="fas fa-film text-indigo-600"></i> Cortando agora:
                    </span>
                    <span id="batch-render-counter" class="font-mono text-indigo-800">0 / 0</span>
                </div>
                <div class="flex items-center gap-2.5">
                    <span id="batch-render-item-code" class="px-2 py-0.5 rounded-lg text-xs font-black bg-indigo-600 text-white shrink-0 shadow-xs" style="background-color: #4f46e5; color: #ffffff !important;">#-</span>
                    <h4 id="batch-render-item-name" class="text-sm font-extrabold text-gray-900 truncate">Iniciando...</h4>
                </div>
                <div class="text-xs text-gray-600 flex items-center justify-between pt-1 font-medium">
                    <span id="batch-render-time-range" class="font-mono text-gray-700 font-bold">00:00:00 ➔ 00:00:00</span>
                    <span id="batch-render-item-spinner" class="flex items-center gap-1 text-indigo-800 font-bold">
                        <i class="fas fa-circle-notch fa-spin text-xs"></i> Processando FFmpeg...
                    </span>
                </div>
            </div>

            <!-- Barra de Progresso Geral -->
            <div class="space-y-1.5">
                <div class="flex items-center justify-between text-xs font-bold text-gray-700">
                    <span>Progresso Geral</span>
                    <span id="batch-render-pct-text">0% concluído</span>
                </div>
                <div class="w-full bg-gray-100 rounded-full h-3.5 overflow-hidden border border-gray-300">
                    <div id="batch-render-progress-bar" class="h-full bg-indigo-600 transition-all duration-300 rounded-full" style="width: 0%; background-color: #4f46e5;"></div>
                </div>
            </div>

            <!-- Estatísticas em Tempo Real -->
            <div class="grid grid-cols-3 gap-2 text-center">
                <div class="bg-green-50 border border-green-200 rounded-xl p-2.5 shadow-xs">
                    <div id="batch-render-success-count" class="text-base font-black text-green-800 font-mono">0</div>
                    <div class="text-xs font-bold text-green-950 uppercase">Prontos</div>
                </div>
                <div class="bg-amber-50 border border-amber-200 rounded-xl p-2.5 shadow-xs">
                    <div id="batch-render-pending-count" class="text-base font-black text-amber-800 font-mono">0</div>
                    <div class="text-xs font-bold text-amber-950 uppercase">Restantes</div>
                </div>
                <div id="batch-render-failed-card" class="bg-rose-50 border border-rose-200 rounded-xl p-2.5 shadow-xs">
                    <div id="batch-render-failed-count" class="text-base font-black text-rose-800 font-mono">0</div>
                    <div class="text-xs font-bold text-rose-950 uppercase">Falhas</div>
                </div>
            </div>

            <!-- Painel Detalhado de Itens que Falharam (Visível apenas se houver falhas) -->
            <div id="batch-render-failures-box" class="hidden bg-rose-50 border border-rose-300 rounded-2xl p-4 text-xs space-y-2.5 shadow-xs">
                <div class="flex items-center justify-between border-b border-rose-200 pb-2">
                    <div class="flex items-center gap-1.5 font-black text-rose-900 text-xs">
                        <i class="fas fa-triangle-exclamation text-rose-600"></i>
                        <span>Itens que Não Puderam ser Fatiados</span>
                    </div>
                    <span id="batch-render-failures-badge" class="px-2 py-0.5 rounded-lg bg-rose-200 text-rose-900 font-mono font-bold text-xs">0</span>
                </div>
                <p class="text-xs text-rose-800 leading-snug font-medium">
                    Veja abaixo os motivos detalhados de cada falha. Ajuste os horários ou verifique os trechos na transcrição:
                </p>
                <div id="batch-render-failures-list" class="custom-modal-scroll space-y-2 pr-1" style="max-height: 12rem; overflow-y: auto;">
                    <!-- Cards de itens com falha inseridos dinamicamente -->
                </div>
            </div>
        </div>

        <!-- Rodapé do Modal -->
        <div style="flex-shrink: 0; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid #e5e7eb; display: flex; align-items: center; justify-content: space-between;">
            <p id="batch-render-footer-tip" class="text-xs text-gray-500 font-medium">
                <i class="fas fa-info-circle text-indigo-600 mr-1"></i> Mantenha esta aba aberta enquanto corta.
            </p>
            <div id="batch-render-actions" class="flex items-center gap-2">
                <button type="button" id="btn-cancel-batch-render" onclick="cancelBatchRender()" class="px-4 py-2 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-300 transition cursor-pointer shadow-xs">
                    Parar Fatiamento
                </button>
            </div>
        </div>

    </div>
</div>

<!-- MODAL TRANSCRIÇÃO -->
<div id="modal-transcription" onclick="if(event.target === this) toggleTranscriptionModal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; padding: 1rem; background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl shadow-2xl text-gray-800" style="width: 100%; max-width: 48rem; height: 86vh; max-height: 86vh; display: flex; flex-direction: column; overflow: hidden; padding: 1.25rem; box-sizing: border-box; background-color: #ffffff; border-radius: 1rem; border: 1px solid #e5e7eb; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);">
        <div style="flex-shrink: 0; margin-bottom: 0.75rem; padding-bottom: 0.75rem; border-bottom: 1px solid #e5e7eb; display: flex; align-items: center; justify-content: space-between;">
            <h3 class="text-base sm:text-lg font-black text-gray-900 flex items-center gap-2">
                <i class="fas fa-closed-captioning text-teal-600"></i> Transcrição da Live com Timestamps
            </h3>
            <button type="button" onclick="toggleTranscriptionModal(false)" class="text-gray-400 hover:text-gray-700 text-3xl font-bold leading-none cursor-pointer p-1" title="Fechar">&times;</button>
        </div>

        <div class="custom-modal-scroll space-y-2 pr-1" id="transcription-sentences-list" style="flex: 1 1 0%; min-height: 0; overflow-y: scroll; overflow-x: hidden; -webkit-overflow-scrolling: touch; border: 1px solid #d1d5db; border-radius: 0.75rem; padding: 0.75rem; background-color: #f9fafb;">
            @forelse($transcriptionData as $idx => $st)
                <div onclick="seekPlayer({{ $st['start'] ?? 0 }})" class="p-2.5 rounded-xl bg-white hover:bg-indigo-50 border border-gray-200 cursor-pointer transition flex items-start gap-2.5 shadow-xs">
                    <span class="text-xs font-mono font-bold bg-indigo-100 text-indigo-700 border border-indigo-200 px-2 py-0.5 rounded-lg shrink-0 mt-0.5">
                        {{ gmdate(($st['start'] ?? 0) >= 3600 ? 'H:i:s' : 'i:s', (int) ($st['start'] ?? 0)) }}
                    </span>
                    <p class="text-xs text-gray-800 leading-relaxed font-medium">{{ $st['text'] ?? '' }}</p>
                </div>
            @empty
                <div class="text-center py-10 text-gray-400">
                    <i class="fas fa-comment-slash text-3xl mb-2 text-gray-300"></i>
                    <p class="text-xs font-bold text-gray-700">Nenhuma frase transcrita ainda.</p>
                    <p class="text-xs text-gray-500 mt-1">Cole a transcrição abaixo em formato JSON ou utilize a captura em tempo real.</p>
                </div>
            @endforelse
        </div>

        <div style="flex-shrink: 0; margin-top: 0.75rem; padding-top: 0.75rem; border-top: 1px solid #e5e7eb; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.5rem;">
            <div class="flex items-center gap-2">
                <button type="button" onclick="transcribeAudioWithAI()" id="btn-transcribe-ai" class="bg-teal-600 hover:bg-teal-700 text-white font-extrabold text-xs px-3.5 py-2 rounded-xl transition shadow-xs flex items-center gap-1.5 cursor-pointer" style="background-color: #0d9488; color: #ffffff !important;">
                    <i class="fas fa-microphone-lines text-white"></i>
                    <span style="color: #ffffff !important; font-weight: 800;">Transcrever Áudio com IA</span>
                </button>
                <button type="button" onclick="promptPasteTranscription()" class="text-xs text-indigo-600 hover:text-indigo-800 font-bold flex items-center gap-1">
                    <i class="fas fa-paste"></i> Colar JSON
                </button>
            </div>
            <button type="button" onclick="toggleTranscriptionModal(false)" class="bg-gray-100 hover:bg-gray-200 text-gray-800 text-xs font-bold px-4 py-2 rounded-xl transition border border-gray-300 cursor-pointer shadow-xs">Fechar</button>
        </div>
    </div>
</div>

<!-- MODAL DE BUSCA NA TRANSCRIÇÃO POR ITEM -->
<div id="modal-item-transcription-search" 
     onclick="if(event.target === this) closeTranscriptionSearchModal()"
     class="fixed inset-0 z-50 flex items-center justify-center hidden" 
     style="position: fixed; inset: 0; z-index: 9999; display: none; align-items: center; justify-content: center; padding: 1rem; background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl shadow-2xl text-gray-900" 
         style="width: 100%; max-width: 50rem; height: 86vh; max-height: 86vh; display: flex; flex-direction: column; overflow: hidden; padding: 1.25rem; box-sizing: border-box; background-color: #ffffff; border-radius: 1rem; border: 1px solid #e5e7eb; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);">
        
        <!-- Header -->
        <div style="flex-shrink: 0; margin-bottom: 0.75rem; padding-bottom: 0.75rem; border-bottom: 1px solid #e5e7eb; display: flex; align-items: center; justify-content: space-between;">
            <div style="min-width: 0; padding-right: 0.5rem;">
                <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <span class="px-2.5 py-1 rounded-lg text-xs font-black bg-purple-700 text-white shadow-xs" style="background-color: #6b21a8; color: #ffffff !important;">
                        Item #<span id="trans-modal-item-code">-</span>
                    </span>
                    <h3 class="text-sm sm:text-base font-extrabold text-gray-900 truncate" style="max-width: 26rem;" id="trans-modal-item-name">Buscar na Transcrição</h3>
                    <span id="trans-modal-item-sku" class="text-xs text-gray-500 font-bold"></span>
                </div>
            </div>
            <button type="button" onclick="closeTranscriptionSearchModal()" class="text-gray-400 hover:text-gray-700 text-3xl font-bold leading-none cursor-pointer p-1" title="Fechar modal (Esc)">&times;</button>
        </div>

        <!-- Barra de Busca e Sugestões -->
        <div style="flex-shrink: 0; margin-bottom: 0.5rem; display: flex; flex-direction: column; gap: 0.375rem;">
            <div class="relative">
                <div class="absolute inset-y-0 left-0 flex items-center pl-2.5 pointer-events-none text-purple-700">
                    <i class="fas fa-search text-xs"></i>
                </div>
                <input type="text" 
                       id="trans-modal-search-input" 
                       oninput="handleTranscriptionModalSearchInput(this.value)"
                       placeholder="Filtrar falas deste item ou digitar palavra..." 
                       class="w-full pl-8 pr-16 py-1.5 text-xs bg-gray-50 text-gray-900 rounded-xl border border-gray-300 focus:bg-white focus:border-purple-600 focus:ring-1 focus:ring-purple-200 font-bold transition shadow-xs">
                <div class="absolute inset-y-0 right-0 flex items-center pr-1.5">
                    <button type="button" 
                            onclick="clearTranscriptionModalSearch()" 
                            class="text-xs text-gray-600 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 px-2 py-0.5 rounded-lg font-bold cursor-pointer transition border border-gray-300" 
                            title="Limpar busca">
                        Limpar
                    </button>
                </div>
            </div>

            <!-- Sugestões / Pílulas de Termos do Item -->
            <div style="display: flex; align-items: center; gap: 0.25rem; flex-wrap: wrap;" class="text-xs font-semibold text-gray-700">
                <span class="text-xs text-gray-500 uppercase font-bold mr-0.5 flex items-center gap-1">
                    <i class="fas fa-tags text-purple-700"></i> Termos:
                </span>
                <div id="trans-modal-pills-container" style="display: flex; align-items: center; gap: 0.25rem; flex-wrap: wrap;">
                    <!-- Geradas dinamicamente via JS -->
                </div>
            </div>

            <!-- Banner de Alerta quando Minutagem for Aplicada -->
            <div id="trans-modal-applied-alert" class="hidden p-2 rounded-xl bg-green-50 border border-green-300 text-green-950 text-xs font-bold flex items-center justify-between transition shadow-xs">
                <span id="trans-modal-applied-text" class="flex items-center gap-1 text-xs">
                    <i class="fas fa-check-circle text-green-600 text-xs"></i> Minutagem aplicada e salva com sucesso!
                </span>
                <button type="button" onclick="previewCurrentAppliedCut()" class="text-xs text-green-800 hover:text-green-950 font-black underline flex items-center gap-1 cursor-pointer">
                    <i class="fas fa-play text-xs"></i> Ouvir Corte
                </button>
            </div>
        </div>

        <!-- Abas de Filtro por Categoria -->
        <div id="trans-modal-tabs-wrapper" style="flex-shrink: 0; margin-bottom: 0.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid #e5e7eb; display: flex; align-items: center; gap: 0.375rem; overflow-x: auto;">
            <!-- Abas geradas dinamicamente via JS (Código | Descrição | Todas) -->
        </div>

        <!-- Contador de Resultados & Instruções -->
        <div style="flex-shrink: 0; margin-bottom: 0.375rem; display: flex; align-items: center; justify-content: space-between;" class="text-xs text-gray-600 px-0.5 font-medium">
            <span>Resultados: <strong id="trans-modal-results-count" class="text-purple-800 font-black">0</strong> trecho(s)</span>
            <span class="text-xs text-gray-700 font-bold">👉 Clique em <strong class="text-teal-700">Usar no Corte</strong> para definir o corte deste item</span>
        </div>

        <!-- Lista de Resultados (Scrollable & Strict Flex Containment) -->
        <div id="trans-modal-results-list" 
             class="custom-modal-scroll" 
             style="flex: 1 1 0%; min-height: 0; overflow-y: scroll; overflow-x: hidden; -webkit-overflow-scrolling: touch; border: 1px solid #d1d5db; border-radius: 0.75rem; padding: 0.625rem; background-color: #f9fafb; display: flex; flex-direction: column; gap: 0.625rem;">
            <!-- Renderizado dinamicamente via JS -->
        </div>

        <!-- Rodapé do Modal -->
        <div style="flex-shrink: 0; margin-top: 0.625rem; padding-top: 0.625rem; border-top: 1px solid #e5e7eb; display: flex; align-items: center; justify-content: space-between;">
            <div class="text-xs text-gray-600 flex items-center gap-1.5 font-medium truncate pr-2">
                <i class="fas fa-info-circle text-indigo-600 shrink-0"></i>
                <span class="truncate">O corte inclui 5s de introdução antes da fala e duração padrão de ~45s.</span>
            </div>
            <button type="button" onclick="closeTranscriptionSearchModal()" class="bg-gray-200 hover:bg-gray-300 text-gray-800 text-xs font-bold px-5 py-2 rounded-xl transition border border-gray-400 cursor-pointer shadow-xs shrink-0">
                Fechar Janela
            </button>
        </div>

    </div>
</div>

<!-- MODAL AUTO-PROCESSAR INSTAGRAM -->
<div id="modal-auto-process-instagram" onclick="if(event.target === this) toggleAutoProcessModal(false)" class="fixed inset-0 z-50 flex items-center justify-center hidden p-4" style="background-color: rgba(17, 24, 39, 0.8);">
    <div class="bg-white border border-gray-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl text-gray-800 animate-in fade-in zoom-in-95 duration-150">
        <div class="flex items-center justify-between pb-3 border-b border-gray-200 mb-4">
            <h3 class="text-lg font-black text-gray-900 flex items-center gap-2">
                <i class="fab fa-instagram text-pink-600 text-xl"></i>
                <span>Auto-Processar Gravação da Live</span>
            </h3>
            <button type="button" onclick="toggleAutoProcessModal(false)" class="text-gray-400 hover:text-gray-700 text-2xl font-bold leading-none cursor-pointer">&times;</button>
        </div>

        <form id="form-auto-process" onsubmit="submitAutoProcess(event)" class="space-y-4">
            <div class="bg-indigo-50/70 border border-indigo-200 rounded-xl p-3.5 text-xs text-indigo-950">
                <p class="font-bold flex items-center gap-1.5 text-indigo-900">
                    <i class="fas fa-magic text-indigo-600"></i> Fluxo 100% Automático:
                </p>
                <div class="mt-1.5 text-indigo-900 space-y-1 text-[11px] leading-relaxed">
                    <div><i class="fas fa-check-circle text-indigo-600 mr-1"></i> Baixa o vídeo do YouTube ou Instagram (ou usa o vídeo já carregado)</div>
                    <div><i class="fas fa-check-circle text-indigo-600 mr-1"></i> Extrai o áudio e transcreve com IA Whisper</div>
                    <div><i class="fas fa-check-circle text-indigo-600 mr-1"></i> Detecta minutagens e códigos com Severino IA</div>
                    <div><i class="fas fa-check-circle text-indigo-600 mr-1"></i> Gera os cortes (.mp4) e capas para todos os itens</div>
                </div>
            </div>

            <div>
                <label for="auto-process-url-input" class="block text-xs font-bold text-gray-900 mb-1.5 flex items-center justify-between">
                    <span>Link da Live (YouTube ou Instagram):</span>
                    <button type="button" onclick="pasteClipboardToUrlInput()" class="text-[11px] text-indigo-600 hover:text-indigo-800 font-extrabold flex items-center gap-1 cursor-pointer">
                        <i class="fas fa-paste"></i> Colar do Teclado
                    </button>
                </label>
                <input 
                    type="url" 
                    id="auto-process-url-input" 
                    name="url" 
                    onblur="this.value = sanitizeInstagramUrl(this.value)"
                    onpaste="setTimeout(() => this.value = sanitizeInstagramUrl(this.value), 20)"
                    placeholder="Ex: https://youtube.com/live/... ou https://www.instagram.com/reel/..." 
                    class="w-full px-3.5 py-2.5 text-xs bg-white text-gray-900 rounded-xl border border-gray-300 focus:border-indigo-600 focus:ring-2 focus:ring-indigo-200 font-medium placeholder-gray-400 outline-none transition"
                >
                <p class="text-[11px] text-gray-600 mt-1.5">
                    Cole o link público ou não listado da live no <strong>YouTube</strong> ou <strong>Instagram</strong>. Se o vídeo já estiver carregado, pode deixar em branco.
                </p>

                <div class="mt-3 pt-2.5 border-t border-gray-100 flex items-center gap-2">
                    <input type="checkbox" id="force-reprocess-check" name="force" class="rounded text-indigo-600 focus:ring-indigo-500 w-4 h-4 cursor-pointer">
                    <label for="force-reprocess-check" class="text-xs font-semibold text-gray-700 cursor-pointer select-none">
                        Substituir gravação anterior e refazer todo o processo do zero (download, transcrição e cortes)
                    </label>
                </div>
            </div>

            <div class="pt-3 flex justify-end gap-2.5 border-t border-gray-200">
                <button type="button" onclick="toggleAutoProcessModal(false)" class="px-4 py-2 rounded-xl text-xs font-bold text-gray-700 hover:text-gray-900 bg-gray-100 hover:bg-gray-200 transition cursor-pointer">
                    Cancelar
                </button>
                <button type="submit" id="btn-submit-auto-process" class="bg-gradient-to-r from-purple-600 to-indigo-600 hover:from-purple-700 hover:to-indigo-700 text-white font-extrabold px-5 py-2 rounded-xl text-xs shadow-md flex items-center gap-1.5 transition active:scale-95 cursor-pointer">
                    <i class="fas fa-play text-white"></i>
                    <span class="text-white font-black">Iniciar Auto-Processamento</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL DE AUDITORIA & CONFERÊNCIA VISUAL RÁPIDA (CORTE x ITEM)             -->
<!-- ========================================================================= -->
<div id="cut-audit-modal"
     onclick="if(event.target === this) closeCutAuditModal()"
     style="display: none; position: fixed; inset: 0; z-index: 9999; background-color: rgba(15, 23, 42, 0.82); padding: 16px; align-items: center; justify-content: center;">
    <div style="background-color: #ffffff; border-radius: 20px; border: 1px solid #e5e7eb; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.45); width: 100%; max-width: 1200px; height: 90vh; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden;">
        <!-- Header do Modal -->
        <div style="padding: 16px 20px; border-bottom: 1px solid #e5e7eb; background-color: #f9fafb; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; flex-shrink: 0;">
            <div>
                <h3 style="margin: 0; font-size: 18px; font-weight: 900; color: #111827; display: flex; align-items: center; gap: 8px;">
                    <i class="fas fa-shield-alt" style="color: #047857;"></i>
                    <span>Auditoria &amp; Conferência Visual — Corte × Item</span>
                </h3>
                <p style="margin: 4px 0 0 0; font-size: 12px; color: #4b5563; font-weight: 600;">
                    1) Clique em <strong>Auditar Tudo Rápido</strong> &bull; 2) Veja em vermelho onde o vídeo descompassou do item &bull; 3) Clique em <strong>Remover da Loja</strong> para tirar os cortes errados do site.
                </p>
            </div>
            <button type="button" onclick="closeCutAuditModal()" aria-label="Fechar"
                    style="width: 36px; height: 36px; border-radius: 10px; background-color: #ffffff; border: 1px solid #d1d5db; color: #1f2937; display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 16px; font-weight: 700;">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <!-- Barra de Controles de Auditoria -->
        <div style="padding: 12px 20px; border-bottom: 1px solid #e5e7eb; background-color: #ffffff; flex-shrink: 0;">
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                <button type="button" id="btn-run-fast-audit" onclick="runBatchCutAudit(false)"
                        style="padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 800; background-color: #047857; color: #ffffff !important; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-bolt"></i>
                    <span>Auditar Tudo Rápido (Transcrição)</span>
                </button>

                <button type="button" id="btn-run-vision-audit" onclick="runBatchCutAudit(true)"
                        title="Gemini analisa a foto da thumbnail + fala dos itens suspeitos/pendentes em lotes de até 40 fotos por clique"
                        style="padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 800; background-color: #4f46e5; color: #ffffff !important; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-eye"></i>
                    <span>Auditar Suspeitos c/ Visão IA (Gemini)</span>
                </button>

                <button type="button" id="btn-batch-missing-thumbs" onclick="batchGenerateMissingThumbnails(this)"
                        title="Extrair 3 Miniaturas IA e vincular capa em lote para todos os itens sem capa ou com capa desatualizada"
                        style="padding: 8px 14px; border-radius: 10px; font-size: 12px; font-weight: 800; background-color: #0f766e; color: #ffffff !important; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-images"></i>
                    <span>Gerar Capas Faltantes (Lote)</span>
                </button>

                <div style="display: inline-flex; align-items: center; gap: 6px; background-color: #fef2f2; border: 1px solid #fecaca; border-radius: 10px; padding: 5px 10px; margin-left: auto;">
                    <span style="font-size: 11px; font-weight: 800; color: #991b1b;">Tirar da Loja a partir do #:</span>
                    <input type="number" id="audit-unlink-from-code" min="1" placeholder="Ex: 311" value="{{ $auditDrift['first_bad_code'] ?? '' }}"
                           style="width: 68px; padding: 4px 6px; font-size: 12px; font-weight: 800; text-align: center; background-color: #ffffff; border: 1px solid #fca5a5; border-radius: 8px; color: #111827;">
                    <button type="button" onclick="unlinkCutsFromStoreBatch('from_code', document.getElementById('audit-unlink-from-code').value)"
                            style="padding: 5px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; background-color: #dc2626; color: #ffffff !important; border: none; cursor: pointer;">
                        Remover da Loja
                    </button>
                </div>

                <button type="button" onclick="unlinkCutsFromStoreBatch('mismatches')"
                        style="padding: 8px 12px; border-radius: 10px; font-size: 11px; font-weight: 800; border: 1px solid #fca5a5; background-color: #ffffff; color: #991b1b; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                    <i class="fas fa-trash-alt"></i>
                    <span>Limpar Todos Incompatíveis</span>
                </button>
            </div>

            <!-- Filtros da Grade + Feedback -->
            <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-top: 10px; padding-top: 10px; border-top: 1px solid #f3f4f6;">
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px;">
                    <button type="button" onclick="setAuditGridFilter('all')" data-grid-filter="all" class="audit-grid-filter-btn" style="padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; border: none; background-color: #111827; color: #ffffff !important;">Todos (<span id="grid-cnt-all">0</span>)</button>
                    <button type="button" onclick="setAuditGridFilter('mismatch')" data-grid-filter="mismatch" class="audit-grid-filter-btn" style="padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; border: 1px solid #fca5a5; background-color: #fee2e2; color: #991b1b;">❌ Errados (<span id="grid-cnt-mismatch">0</span>)</button>
                    <button type="button" onclick="setAuditGridFilter('warning')" data-grid-filter="warning" class="audit-grid-filter-btn" style="padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; border: 1px solid #fcd34d; background-color: #fef3c7; color: #92400e;">⚠️ Conferir (<span id="grid-cnt-warning">0</span>)</button>
                    <button type="button" onclick="setAuditGridFilter('ok')" data-grid-filter="ok" class="audit-grid-filter-btn" style="padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; border: 1px solid #86efac; background-color: #dcfce7; color: #166534;">✅ OK (<span id="grid-cnt-ok">0</span>)</button>
                    <button type="button" onclick="setAuditGridFilter('pending')" data-grid-filter="pending" class="audit-grid-filter-btn" style="padding: 5px 12px; border-radius: 8px; font-size: 12px; font-weight: 800; cursor: pointer; border: 1px solid #d1d5db; background-color: #f3f4f6; color: #374151;">Pendentes (<span id="grid-cnt-pending">0</span>)</button>
                </div>
                <div id="audit-modal-feedback" style="font-size: 12px; font-weight: 700; color: #1f2937;"></div>
            </div>
        </div>

        <!-- Wrapper de scroll separado do Grid (impede o colapso de altura dos cards no Chrome!) -->
        <div class="custom-modal-scroll" style="flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px 20px; background-color: #f3f4f6;">
            <div id="audit-visual-grid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 16px;"></div>
            <div id="audit-load-more-wrap" style="display: none; text-align: center; margin-top: 18px;">
                <button type="button" onclick="loadMoreAuditCards()" style="padding: 10px 24px; border-radius: 12px; font-size: 13px; font-weight: 800; background-color: #111827; color: #ffffff !important; border: none; cursor: pointer;">
                    Carregar mais itens...
                </button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    const liveId = {{ $live->id }};
    const csrfToken = '{{ csrf_token() }}';
    let transcriptionData = @json($transcriptionData ?? []);
    let captionsEnabled = true;
    let activeLiveItemId = null;
    let previewTimer = null;
    let currentItemFilter = 'all';
    let currentItemSearch = '';

    function setItemsFilter(filterType) {
        currentItemFilter = filterType;

        // Atualiza estilo das abas
        document.querySelectorAll('.item-filter-tab').forEach(btn => {
            const f = btn.getAttribute('data-filter');
            if (f === filterType) {
                btn.style.backgroundColor = '#1f2937';
                btn.style.color = '#ffffff';
            } else {
                if (f === 'unminuted' || f === 'no_thumbnail') {
                    btn.style.backgroundColor = '#fef3c7';
                    btn.style.color = '#92400e';
                } else if (f === 'invalid_time' || f === 'audit_issues') {
                    btn.style.backgroundColor = '#fee2e2';
                    btn.style.color = '#991b1b';
                } else {
                    btn.style.backgroundColor = '#f3f4f6';
                    btn.style.color = '#374151';
                }
            }
        });

        // Banner informativo de Não Minutados
        const bannerUnminuted = document.getElementById('filter-unminuted-banner');
        if (bannerUnminuted) {
            if (filterType === 'unminuted') {
                bannerUnminuted.classList.remove('hidden');
            } else {
                bannerUnminuted.classList.add('hidden');
            }
        }

        // Banner informativo de Horário Inválido
        const bannerInvalid = document.getElementById('filter-invalid-time-banner');
        if (bannerInvalid) {
            if (filterType === 'invalid_time') {
                bannerInvalid.classList.remove('hidden');
            } else {
                bannerInvalid.classList.add('hidden');
            }
        }

        applyItemCardFilters();
    }

    function handleItemSearch(term) {
        currentItemSearch = String(term || '').toLowerCase().trim().replace(/^#/, '');
        applyItemCardFilters();
    }

    function applyItemCardFilters() {
        const cards = document.querySelectorAll('.item-card');
        let visibleCount = 0;

        cards.forEach(card => {
            const hasCut = card.getAttribute('data-has-cut') === '1';
            const isRendered = card.getAttribute('data-is-rendered') === '1';
            const isEdited = card.getAttribute('data-is-edited') === '1';
            const isInvalidTime = card.getAttribute('data-is-invalid-time') === '1';
            const hasThumbnail = card.getAttribute('data-has-thumbnail') === '1';
            const auditStatus = (card.getAttribute('data-audit-status') || '').toLowerCase();
            const searchData = (card.getAttribute('data-search') || '').toLowerCase();
            const code = (card.getAttribute('data-code') || '').toLowerCase();

            let matchesTab = true;
            if (currentItemFilter === 'unminuted') {
                matchesTab = !hasCut;
            } else if (currentItemFilter === 'minuted') {
                matchesTab = hasCut;
            } else if (currentItemFilter === 'rendered') {
                matchesTab = isRendered;
            } else if (currentItemFilter === 'edited') {
                matchesTab = isEdited;
            } else if (currentItemFilter === 'invalid_time') {
                matchesTab = isInvalidTime;
            } else if (currentItemFilter === 'no_thumbnail') {
                matchesTab = hasCut && !hasThumbnail && auditStatus !== 'rejected';
            } else if (currentItemFilter === 'audit_issues') {
                matchesTab = (auditStatus === 'mismatch' || auditStatus === 'rejected' || auditStatus === 'warning');
            }

            let matchesSearch = true;
            if (currentItemSearch !== '') {
                matchesSearch = searchData.includes(currentItemSearch) || code === currentItemSearch;
            }

            if (matchesTab && matchesSearch) {
                card.classList.remove('hidden');
                visibleCount++;
            } else {
                card.classList.add('hidden');
            }
        });

        const emptyNotice = document.getElementById('items-filter-empty-notice');
        if (emptyNotice) {
            if (visibleCount === 0) {
                emptyNotice.classList.remove('hidden');
            } else {
                emptyNotice.classList.add('hidden');
            }
        }

        const countEl = document.getElementById('items-visible-counter');
        if (countEl) countEl.textContent = visibleCount;
    }

    const player = document.getElementById("live-main-player");

    // Sincronizar display de tempo do player e legendas em tempo real
    if (player) {
        player.addEventListener('timeupdate', () => {
            const cur = document.getElementById("player-current-time");
            if (cur) cur.textContent = formatTime(player.currentTime);

            updatePlayerCaptionText(player.currentTime);
        });

        player.addEventListener('loadedmetadata', () => {
            const dur = document.getElementById("player-duration");
            if (dur) dur.textContent = formatTime(player.duration);
        });

        player.addEventListener('play', updatePlayPauseIcon);
        player.addEventListener('pause', updatePlayPauseIcon);
    }

    function togglePlayerCaptions() {
        captionsEnabled = !captionsEnabled;
        const btn = document.getElementById("btn-toggle-captions");
        const container = document.getElementById("live-player-captions");

        if (btn) {
            if (captionsEnabled) {
                btn.style.backgroundColor = '#f59e0b';
                btn.classList.add('shadow-2xs');
                btn.title = "Legendas Ativadas (Clique para desativar)";
            } else {
                btn.style.backgroundColor = '#6b7280';
                btn.classList.remove('shadow-2xs');
                btn.title = "Legendas Desativadas (Clique para ativar)";
            }
        }

        if (!captionsEnabled && container) {
            container.classList.add('hidden');
        } else if (player) {
            updatePlayerCaptionText(player.currentTime);
        }
    }

    function updatePlayerCaptionText(currentTime) {
        const container = document.getElementById("live-player-captions");
        const textPill = document.getElementById("caption-text-pill");
        if (!container || !textPill) return;

        if (!captionsEnabled || !Array.isArray(transcriptionData) || transcriptionData.length === 0) {
            container.classList.add('hidden');
            return;
        }

        // Procura fala correspondente ao tempo atual
        const match = transcriptionData.find(item => {
            const st = parseFloat(item.start ?? item.start_sec ?? 0);
            const en = parseFloat(item.end ?? item.end_sec ?? (st + 3));
            return currentTime >= st && currentTime <= en;
        });

        if (match && match.text && match.text.trim().length > 0) {
            textPill.textContent = match.text.trim();
            container.classList.remove('hidden');
        } else {
            container.classList.add('hidden');
        }
    }

    function formatTime(sec) {
        if (!sec || isNaN(sec)) return "00:00:00";
        const s = Math.floor(sec);
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const rem = s % 60;
        return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}:${String(rem).padStart(2, '0')}`;
    }

    function parseTimeToSec(val) {
        if (val === null || val === undefined || val === '') return null;
        if (typeof val === 'number') return val;
        val = String(val).trim().replace(',', '.');
        if (!val.includes(':')) {
            const num = parseFloat(val);
            return isNaN(num) ? null : num;
        }
        const parts = val.split(':').map(p => parseFloat(p.trim()) || 0);
        if (parts.length === 3) {
            return (parts[0] * 3600) + (parts[1] * 60) + parts[2];
        } else if (parts.length === 2) {
            return (parts[0] * 60) + parts[1];
        }
        return null;
    }

    function togglePlayPause() {
        if (!player) return;
        if (player.paused) {
            player.play().catch(() => {});
        } else {
            player.pause();
        }
    }

    function updatePlayPauseIcon() {
        const icon = document.getElementById("icon-play-pause");
        if (!icon || !player) return;
        if (player.paused) {
            icon.className = "fas fa-play";
        } else {
            icon.className = "fas fa-pause";
        }
    }

    function jumpVideo(deltaSec) {
        if (!player) return;
        player.currentTime = Math.max(0, Math.min(player.duration || 999999, player.currentTime + deltaSec));
    }

    function setPlaybackRate(rate) {
        if (!player) return;
        player.playbackRate = rate;
        document.querySelectorAll('.speed-btn').forEach(btn => {
            btn.classList.remove('bg-indigo-600', 'text-white', 'border-indigo-600', 'shadow-2xs');
            btn.classList.add('bg-white', 'text-gray-700', 'border-gray-300');
        });
        const activeBtn = document.getElementById(`btn-speed-${String(rate).replace('.', '_')}`);
        if (activeBtn) {
            activeBtn.classList.remove('bg-white', 'text-gray-700', 'border-gray-300');
            activeBtn.classList.add('bg-indigo-600', 'text-white', 'border-indigo-600', 'shadow-2xs');
        }
    }

    function selectActiveItem(itemId, startTime) {
        activeLiveItemId = itemId;
        document.querySelectorAll('.item-card').forEach(el => {
            el.classList.remove('ring-2', 'ring-indigo-500', 'bg-indigo-50/40');
        });
        const activeCard = document.getElementById(`item-card-${itemId}`);
        if (activeCard) {
            activeCard.classList.add('ring-2', 'ring-indigo-500', 'bg-indigo-50/40');
        }

        if (player && startTime !== null && startTime !== undefined && startTime !== '') {
            const sec = parseTimeToSec(startTime);
            if (sec !== null) player.currentTime = sec;
        }
    }

    function markCurrentTimeToActiveItem(type) {
        if (!activeLiveItemId) {
            alert("Selecione um item na lista ao lado primeiro!");
            return;
        }
        if (!player) return;

        const formatted = formatTime(player.currentTime);
        const input = document.getElementById(`input-${type}-${activeLiveItemId}`);
        if (input) {
            input.value = formatted;
            saveItemCutTime(activeLiveItemId);
        }
    }

    function seekPlayer(sec) {
        if (player) {
            player.currentTime = parseFloat(sec);
            player.play().catch(() => {});
            toggleTranscriptionModal();
        }
    }

    function previewItemClip(itemId) {
        if (!player) {
            alert("Carregue o vídeo da live para visualizar o preview.");
            return;
        }

        const startInput = document.getElementById(`input-start-${itemId}`);
        const endInput = document.getElementById(`input-end-${itemId}`);
        const start = parseTimeToSec(startInput ? startInput.value : '');
        const end = parseTimeToSec(endInput ? endInput.value : '');

        if (start === null || end === null || end <= start) {
            alert("Defina os tempos de início e fim válidos no formato HH:MM:SS ou MM:SS (ex: 01:15:20 ou 10:30).");
            return;
        }

        if (previewTimer) clearTimeout(previewTimer);

        player.currentTime = start;
        player.play();

        const durationMs = (end - start) * 1000;
        previewTimer = setTimeout(() => {
            player.pause();
        }, durationMs);
    }

    async function saveItemCutTime(itemId) {
        const startInput = document.getElementById(`input-start-${itemId}`);
        const endInput = document.getElementById(`input-end-${itemId}`);
        const startVal = startInput ? startInput.value.trim() : '';
        const endVal = endInput ? endInput.value.trim() : '';

        const start = parseTimeToSec(startVal);
        const end = parseTimeToSec(endVal);

        if (start === null || end === null || end <= start) {
            return;
        }

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/save-timestamp/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    cut_start_sec: startVal,
                    cut_end_sec: endVal
                })
            });
            const data = await res.json();
            if (data.success) {
                const card = document.getElementById(`item-card-${itemId}`);
                if (card) card.classList.add('border-indigo-400');
                if (startInput && data.cut_start_formatted) startInput.value = data.cut_start_formatted;
                if (endInput && data.cut_end_formatted) endInput.value = data.cut_end_formatted;

                const snipBox = document.getElementById(`snippet-container-${itemId}`);
                const snipText = document.getElementById(`snippet-text-${itemId}`);
                if (snipText && data.snippet !== undefined) snipText.textContent = data.snippet;
                if (snipBox) {
                    if (data.snippet && data.snippet.trim() !== '') {
                        snipBox.classList.remove('hidden');
                    } else {
                        snipBox.classList.add('hidden');
                    }
                }

                const badgeAdj = document.getElementById(`badge-adj-${itemId}`);
                if (badgeAdj) badgeAdj.classList.remove('hidden');
            }
        } catch (e) {
            console.error("Erro ao salvar minutagem:", e);
        }
    }

    async function approveItemCut(itemId) {
        const btn = document.getElementById(`btn-approve-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/approve/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();
            if (data.success) {
                if (btn) {
                    btn.className = 'p-2 rounded-xl text-xs transition cursor-pointer active:scale-95 shadow-xs flex items-center justify-center bg-amber-500 text-white font-black';
                    btn.innerHTML = '<i class="fas fa-crown"></i>';
                    btn.title = 'Corte memorizado como Padrão-Ouro pelo Severino';
                }
                const badgeGold = document.getElementById(`badge-gold-${itemId}`);
                if (badgeGold) badgeGold.classList.remove('hidden');
                const badgeAdj = document.getElementById(`badge-adj-${itemId}`);
                if (badgeAdj) badgeAdj.classList.add('hidden');
                
                alert('🌟 ' + data.message);
            } else {
                if (btn) btn.innerHTML = oldHtml;
                alert('Atenção: ' + (data.message || 'Não foi possível aprovar o corte.'));
            }
        } catch (e) {
            if (btn) btn.innerHTML = oldHtml;
            alert('Falha na conexão ao aprovar corte.');
        }
    }

    // Atalhos globais de teclado para edição rápida
    document.addEventListener('keydown', (e) => {
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName)) {
            if (e.key === 'Enter' && activeLiveItemId) {
                saveItemCutTime(activeLiveItemId);
            }
            return;
        }

        if (!player) return;

        if (e.code === 'Space' || e.key === 'k') {
            e.preventDefault();
            togglePlayPause();
        } else if (e.key === 'ArrowLeft' || e.key === 'j') {
            e.preventDefault();
            jumpVideo(e.shiftKey ? -1 : -5);
        } else if (e.key === 'ArrowRight' || e.key === 'l') {
            e.preventDefault();
            jumpVideo(e.shiftKey ? 1 : 5);
        } else if (e.key.toLowerCase() === 'i' || e.key === '[') {
            e.preventDefault();
            markCurrentTimeToActiveItem('start');
        } else if (e.key.toLowerCase() === 'o' || e.key === ']') {
            e.preventDefault();
            markCurrentTimeToActiveItem('end');
        } else if (e.key.toLowerCase() === 'p' && activeLiveItemId) {
            e.preventDefault();
            previewItemClip(activeLiveItemId);
        } else if (e.key.toLowerCase() === 'c' && activeLiveItemId) {
            e.preventDefault();
            captureThumbnailFromPlayer(activeLiveItemId);
        } else if (e.key === '1') {
            setPlaybackRate(1.0);
        } else if (e.key === '2') {
            setPlaybackRate(1.25);
        } else if (e.key === '3') {
            setPlaybackRate(1.5);
        } else if (e.key === '4') {
            setPlaybackRate(2.0);
        } else if (e.key === '5') {
            setPlaybackRate(0.75);
        }
    });

    let transcribePollTimer = null;


    function startTranscriptionPolling() {
        const progressBox = document.getElementById("ai-process-progress-box");
        if (progressBox) {
            progressBox.classList.remove("hidden");
            progressBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        const btns = [
            document.getElementById("btn-auto-detect-header"),
            document.getElementById("btn-auto-detect"),
            document.getElementById("btn-step2-header"),
            document.getElementById("btn-step3-header"),
            document.getElementById("btn-transcribe-ai"),
            document.getElementById("btn-execute-step2"),
            document.getElementById("btn-execute-step3")
        ].filter(Boolean);

        btns.forEach(b => {
            b.disabled = true;
            b.innerHTML = `<i class="fas fa-spinner fa-spin mr-1"></i> Processando IA...`;
        });

        if (transcribePollTimer) clearInterval(transcribePollTimer);

        transcribePollTimer = setInterval(async () => {
            try {
                const res = await fetch(`/admin/lives/${liveId}/cortes/transcribe-status`);
                if (!res.ok) return;
                const data = await res.json();

                if (data.status === 'processing') {
                    const textEl = document.getElementById("ai-process-text");
                    const pctEl = document.getElementById("ai-process-pct");
                    const barEl = document.getElementById("ai-process-bar");
                    const progress = data.progress || 0;
                    if (textEl) textEl.textContent = data.message || 'Processando com IA...';
                    if (pctEl) pctEl.textContent = `${progress}%`;
                    if (barEl) barEl.style.width = `${progress}%`;

                    // Atualiza visualmente o Stepper no topo (Passos 1 a 5)
                    const msg = (data.message || '').toLowerCase();
                    const isStep1 = msg.includes('baixando') || msg.includes('download') || progress <= 20;
                    const isStep2 = msg.includes('transcri') || msg.includes('whisper') || msg.includes('áudio') || msg.includes('audio');
                    const isStep3 = msg.includes('minut') || msg.includes('detectando');
                    const isStep4 = msg.includes('fatia') || msg.includes('corte');
                    const isStep5 = msg.includes('selo') || msg.includes('marca') || msg.includes('edição') || msg.includes('edicao');

                    const b1 = document.getElementById("stepper-badge-1");
                    const s1 = document.getElementById("stepper-status-1");
                    const b2 = document.getElementById("stepper-badge-2");
                    const s2 = document.getElementById("stepper-status-2");
                    const b3 = document.getElementById("stepper-badge-3");
                    const s3 = document.getElementById("stepper-status-3");
                    const b4 = document.getElementById("stepper-badge-4");
                    const s4 = document.getElementById("stepper-status-4");
                    const b5 = document.getElementById("stepper-badge-5");
                    const s5 = document.getElementById("stepper-status-5");

                    if (isStep1) {
                        if (b1) { b1.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b1.style.backgroundColor = '#d97706'; }
                        if (s1) { s1.innerHTML = `⚡ Baixando ${progress}%`; s1.style.color = '#b45309'; }
                    } else if (progress >= 20) {
                        if (b1) { b1.innerHTML = '<i class="fas fa-check"></i>'; b1.style.backgroundColor = '#16a34a'; }
                        if (s1) { s1.innerHTML = '✓ Gravado'; s1.style.color = '#15803d'; }
                    }

                    if (isStep2) {
                        if (b2) { b2.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b2.style.backgroundColor = '#0d9488'; }
                        if (s2) { s2.innerHTML = `⚡ Transcrevendo ${progress}%`; s2.style.color = '#0f766e'; }
                    } else if (progress >= 65) {
                        if (b2) { b2.innerHTML = '<i class="fas fa-check"></i>'; b2.style.backgroundColor = '#16a34a'; }
                        if (s2) { s2.innerHTML = '✓ Transcrito'; s2.style.color = '#15803d'; }
                    }

                    if (isStep3) {
                        if (b3) { b3.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b3.style.backgroundColor = '#9333ea'; }
                        if (s3) { s3.innerHTML = `⚡ Minutando ${progress}%`; s3.style.color = '#7e22ce'; }
                    } else if (progress >= 75) {
                        if (b3) { b3.innerHTML = '<i class="fas fa-check"></i>'; b3.style.backgroundColor = '#16a34a'; }
                        if (s3) { s3.innerHTML = '✓ Minutado'; s3.style.color = '#15803d'; }
                    }

                    if (isStep4) {
                        if (b4) { b4.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b4.style.backgroundColor = '#2563eb'; }
                        if (s4) { s4.innerHTML = `⚡ Fatiando ${progress}%`; s4.style.color = '#1d4ed8'; }
                    } else if (progress >= 89) {
                        if (b4) { b4.innerHTML = '<i class="fas fa-check"></i>'; b4.style.backgroundColor = '#16a34a'; }
                        if (s4) { s4.innerHTML = '✓ Fatiado'; s4.style.color = '#15803d'; }
                    }

                    if (isStep5) {
                        if (b5) { b5.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b5.style.backgroundColor = '#9333ea'; }
                        if (s5) { s5.innerHTML = `⚡ Editando ${progress}%`; s5.style.color = '#7e22ce'; }
                    }
                } else if (data.status === 'completed') {
                    clearInterval(transcribePollTimer);
                    const barEl = document.getElementById("ai-process-bar");
                    if (barEl) barEl.style.width = '100%';
                    const textEl = document.getElementById("ai-process-text");
                    if (textEl) textEl.textContent = '✅ ' + (data.message || 'Processamento IA concluído com sucesso! Recarregando...');

                    ['1', '2', '3', '4', '5'].forEach(num => {
                        const badge = document.getElementById(`stepper-badge-${num}`);
                        if (badge) { badge.innerHTML = '<i class="fas fa-check"></i>'; badge.style.backgroundColor = '#16a34a'; }
                    });

                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                } else if (data.status === 'error') {
                    clearInterval(transcribePollTimer);
                    alert("Atenção: " + (data.message || 'Erro durante o processamento com IA.'));
                    if (progressBox) progressBox.classList.add("hidden");
                    window.location.reload();
                }
            } catch (e) {
                console.error("Erro ao consultar status:", e);
            }
        }, 2000);
    }

    async function transcribeAudioWithAI(skipConfirm = false) {
        if (!skipConfirm && !confirm("Deseja extrair o áudio e gerar a transcrição completa com IA em segundo plano?")) return;

        const btn = document.getElementById("btn-transcribe-ai") || document.getElementById("btn-execute-step2");
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin mr-1"></i> Iniciando Whisper...`;
        }

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/transcribe`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.is_async) {
                const transModal = document.getElementById("modal-transcription");
                if (transModal && !transModal.classList.contains("hidden")) {
                    toggleTranscriptionModal(false);
                }
                startTranscriptionPolling();
            } else if (data.success) {
                alert("✅ " + data.message);
                window.location.reload();
            } else {
                alert("Atenção: " + data.message);
            }
        } catch (e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro ao comunicar com o servidor para transcrição de áudio.");
        }
    }

    async function autoDetectWithAI(customStartCode = null, customOnlyUnreviewed = null) {
        const startCodeInput = document.getElementById("global-start-code");
        const startCode = customStartCode !== null 
            ? customStartCode 
            : (startCodeInput && startCodeInput.value.trim() ? parseInt(startCodeInput.value.trim()) : null);
        const onlyUnreviewed = customOnlyUnreviewed !== null 
            ? customOnlyUnreviewed 
            : (startCode ? false : true);

        if (customStartCode === null && customOnlyUnreviewed === null) {
            let confirmMsg = "Deseja que o Severino IA analise a transcrição e detecte automaticamente os cortes de todas as peças?";
            if (startCode) {
                confirmMsg = `Deseja que o Severino IA analise e detecte os cortes a partir da peça #${startCode} em diante? (Os cortes anteriores serão preservados)`;
            }
            if (!confirm(confirmMsg)) return;
        }

        const btns = [
            document.getElementById("btn-auto-detect-header"),
            document.getElementById("btn-auto-detect"),
            document.getElementById("btn-step3-header"),
            document.getElementById("btn-execute-step3")
        ].filter(Boolean);

        btns.forEach(b => {
            b.disabled = true;
            b.innerHTML = `<i class="fas fa-spinner fa-spin mr-1"></i> Iniciando Severino...`;
        });

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/auto-detect`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    start_code: startCode,
                    only_unreviewed: onlyUnreviewed
                })
            });

            let data = null;
            try {
                data = await res.json();
            } catch (jsonErr) {
                throw new Error(`Servidor retornou resposta inesperada (${res.status} ${res.statusText})`);
            }

            if (data.is_async) {
                startTranscriptionPolling();
            } else if (data.success) {
                btns.forEach(b => {
                    b.disabled = false;
                    b.innerHTML = `<i class="fas fa-wand-magic-sparkles"></i> Auto-Detectar com IA`;
                });
                alert("✅ " + data.message);
                window.location.reload();
            } else {
                btns.forEach(b => {
                    b.disabled = false;
                    b.innerHTML = `<i class="fas fa-wand-magic-sparkles"></i> Auto-Detectar com IA`;
                });
                alert("Atenção: " + data.message);
            }
        } catch (e) {
            btns.forEach(b => {
                b.disabled = false;
                b.innerHTML = `<i class="fas fa-wand-magic-sparkles"></i> Auto-Detectar com IA`;
            });
            alert("Erro ao disparar detecção automática: " + e.message);
        }
    }



    function getSelectedAudioOffset() {
        const el = document.getElementById('header-audio-offset');
        if (!el) return 0.0;
        return parseFloat(el.value) || 0.0;
    }

    async function handleAudioOffsetChange(newOffset) {
        document.querySelectorAll('.audio-offset-select').forEach(sel => {
            sel.value = newOffset;
        });

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/save-audio-offset`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    audio_offset_sec: parseFloat(newOffset) || 0.0
                })
            });
            const data = await res.json();
            if (data.success) {
                console.log("Audio offset salvo:", data.audio_offset_sec);
            }
        } catch(e) {
            console.error("Erro ao salvar audio offset:", e);
        }
    }

    async function repairLiveRecording() {
        if (!confirm("Deseja escanear e normalizar a gravação da live para 30 FPS constantes? O FFmpeg preencherá eventuais congelamentos da transmissão para garantir sincronia 1:1 absoluta.")) return;
        const btn = document.getElementById("btn-repair-recording");
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin text-[10px]"></i> <span class="text-[11px] font-extrabold">Reparando...</span>`;
        }
        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/repair-recording`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();
            alert(data.message || 'Processo de reparo iniciado em segundo plano!');
        } catch (e) {
            alert('Erro ao iniciar reparo: ' + e.message);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = `<i class="fas fa-wrench text-indigo-600 text-[10px]"></i> <span class="text-[11px] font-extrabold">Reparar Sinal</span>`;
            }
        }
    }

    async function generateSingleClip(itemId) {
        const btn = document.getElementById(`btn-cut-${itemId}`);
        const oldHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i>`;

        // Pega automaticamente os valores dos inputs caso o operador tenha editado sem clicar no disquete
        const startInput = document.getElementById(`input-start-${itemId}`);
        const endInput = document.getElementById(`input-end-${itemId}`);
        const startVal = startInput ? startInput.value.trim() : null;
        const endVal = endInput ? endInput.value.trim() : null;
        const applyOverlays = document.getElementById('toggle-apply-overlays') ? document.getElementById('toggle-apply-overlays').checked : true;

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/generate-single/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    cut_start_sec: startVal,
                    cut_end_sec: endVal,
                    apply_overlays: applyOverlays,
                    audio_offset_sec: getSelectedAudioOffset(),
                    force_cut: true,
                    smart_mode: false
                })
            });
            const data = await res.json();
            btn.disabled = false;
            btn.innerHTML = oldHtml;

            if (data.success) {
                alert("✅ Corte gerado e minutagem salva com sucesso!");
                window.location.reload();
            } else {
                alert("Erro ao cortar: " + data.message);
            }
        } catch (e) {
            btn.disabled = false;
            btn.innerHTML = oldHtml;
            alert("Erro ao comunicar com o servidor para fatiamento de vídeo.");
        }
    }

    // 1. Seleciona uma miniatura candidata e define como capa oficial instantaneamente
    async function selectItemCandidateThumbnail(itemId, thumbPath, thumbUrl, btnElement) {
        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/select-thumbnail/${itemId}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ thumbnail_path: thumbPath })
            });
            const data = await resp.json();
            if (data.success) {
                // Atualiza o avatar principal do produto no card
                const avatar = document.getElementById(`item-avatar-${itemId}`);
                if (avatar) {
                    avatar.src = data.thumbnail_url || thumbUrl;
                }

                // Atualiza visualmente o highlight de borda e checkmark no container
                const container = document.getElementById(`candidates-container-${itemId}`);
                if (container) {
                    container.querySelectorAll('.candidate-thumb-btn').forEach(btn => {
                        btn.classList.remove('border-green-500', 'ring-2', 'ring-green-400/50', 'opacity-100');
                        btn.classList.add('border-gray-200', 'opacity-75');
                        const badge = btn.querySelector('.cand-badge-active');
                        if (badge) badge.classList.add('hidden');
                    });
                }

                if (btnElement) {
                    btnElement.classList.remove('border-gray-200', 'opacity-75');
                    btnElement.classList.add('border-green-500', 'ring-2', 'ring-green-400/50', 'opacity-100');
                    const badge = btnElement.querySelector('.cand-badge-active');
                    if (badge) badge.classList.remove('hidden');
                }
            } else {
                alert("Erro ao selecionar miniatura: " + (data.message || 'Falha na requisição.'));
            }
        } catch (e) {
            console.error("Erro ao selecionar miniatura:", e);
            alert("Erro de conexão ao definir capa.");
        }
    }

    // 2. Extrai sob demanda 3 miniaturas inteligentes de alta nitidez com IA/FFmpeg
    async function generateSmartThumbnails(itemId) {
        const btn = document.getElementById(`btn-gen-thumbs-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin text-indigo-600"></i> <span class="text-[10px]">Gerando...</span>`;
        }

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/generate-thumbnails/${itemId}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                }
            });
            const data = await resp.json();
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.success && data.candidates) {
                renderCandidateButtons(itemId, data.candidates, data.primary_url);
                const avatar = document.getElementById(`item-avatar-${itemId}`);
                if (avatar && data.primary_url) {
                    avatar.src = data.primary_url;
                }
            } else {
                alert("Atenção: " + (data.message || 'Não foi possível gerar as 3 miniaturas.'));
            }
        } catch (e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro ao comunicar com o servidor para geração de miniaturas.");
        }
    }

    // 3. Renderiza os botões das miniaturas candidatas no DOM
    function renderCandidateButtons(itemId, candidates, activeUrlOrPath) {
        const container = document.getElementById(`candidates-container-${itemId}`);
        if (!container) return;

        let html = `
            <span class="text-[10px] font-bold text-gray-400 uppercase mr-1 flex items-center gap-1">
                <i class="fas fa-images text-indigo-500"></i> Capa:
            </span>
        `;

        candidates.forEach((cand, idx) => {
            const isActive = activeUrlOrPath && (cand.url === activeUrlOrPath || cand.path === activeUrlOrPath || (cand.path && activeUrlOrPath.includes(cand.path.split('/').pop())));
            html += `
                <button type="button" 
                        onclick="selectItemCandidateThumbnail(${itemId}, '${cand.path}', '${cand.url}', this)"
                        title="Clique para definir como capa oficial (${cand.label || 'Opção ' + (idx + 1)})"
                        class="candidate-thumb-btn relative rounded-lg overflow-hidden border-2 transition active:scale-95 cursor-pointer shadow-2xs group/thumb ${isActive ? 'border-green-500 ring-2 ring-green-400/50 opacity-100' : 'border-gray-200 hover:border-indigo-400 opacity-75 hover:opacity-100'}"
                        style="width: 52px; height: 52px;">
                    <img src="${cand.url}" class="w-full h-full object-cover" />
                    <span class="absolute bottom-0 inset-x-0 bg-black/75 text-[8px] font-black text-white text-center py-0.5 truncate px-0.5">
                        ${cand.label || ('Opção ' + (idx + 1))}
                    </span>
                    <span class="cand-badge-active ${isActive ? '' : 'hidden'} absolute top-0.5 right-0.5 bg-green-600 text-white rounded-full w-3.5 h-3.5 flex items-center justify-center text-[8px] font-bold shadow-xs">
                        <i class="fas fa-check"></i>
                    </span>
                </button>
            `;
        });

        container.innerHTML = html;
    }

    // 4. Captura manual de frame do player (com atalho C ou botão da câmera)
    async function captureThumbnailFromPlayer(itemId) {
        const player = document.getElementById('live-main-player');
        const currentTime = player ? player.currentTime : null;
        const btn = document.getElementById(`btn-thumb-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '<i class="fas fa-camera"></i>';
        
        let targetTime = currentTime;
        if (!targetTime || targetTime <= 0) {
            const startInput = document.getElementById(`input-start-${itemId}`);
            targetTime = startInput ? startInput.value : 0;
        }

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        }

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/capture-frame/${itemId}`, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ timestamp: targetTime, set_as_cover: true })
            });
            const data = await resp.json();
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.success) {
                // Atualiza avatar do item
                const avatar = document.getElementById(`item-avatar-${itemId}`);
                if (avatar && data.thumbnail_url) {
                    avatar.src = data.thumbnail_url;
                }

                // Atualiza a galeria de candidatas adicionando a nova captura
                if (data.candidates && data.candidates.length > 0) {
                    renderCandidateButtons(itemId, data.candidates, data.thumbnail_url);
                }

                // Feedback sonoro/visual discreto
                alert(`📸 Foto de capa capturada e definida com sucesso no segundo ${data.timestamp_formatted || targetTime}!`);
            } else {
                alert("Erro ao capturar frame: " + data.message);
            }
        } catch (e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Falha na conexão ao capturar frame do vídeo.");
        }
    }

    let batchRenderCancelled = false;

    function cancelBatchRender() {
        batchRenderCancelled = true;
        const btn = document.getElementById("btn-cancel-batch-render");
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin mr-1"></i> Finalizando corte atual...`;
        }
        const spinner = document.getElementById("batch-render-item-spinner");
        if (spinner) {
            spinner.innerHTML = `<span class="text-amber-800 font-bold"><i class="fas fa-pause-circle"></i> Cancelamento solicitado...</span>`;
        }
    }

    function closeBatchRenderModalAndReload() {
        const modal = document.getElementById("modal-batch-render-progress");
        if (modal) {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
        window.location.reload();
    }

    async function generateAllClips(forceAll = false) {
        const startCodeInput = document.getElementById("global-start-code");
        const startCode = startCodeInput && startCodeInput.value.trim() ? parseInt(startCodeInput.value.trim()) : null;

        const itemCards = document.querySelectorAll('.item-card');
        const allMinuted = [];
        const pendingOnly = [];

        const smartToggleEl = document.getElementById("toggle-smart-cut-mode");
        const useSmartMode = !forceAll && (smartToggleEl ? smartToggleEl.checked : true);

        itemCards.forEach(card => {
            const idMatch = card.id ? card.id.match(/^item-card-(\d+)$/) : null;
            if (!idMatch) return;
            const itemId = idMatch[1];
            const startInput = document.getElementById(`input-start-${itemId}`);
            const endInput = document.getElementById(`input-end-${itemId}`);
            const isRendered = card.getAttribute('data-is-rendered') === '1';
            const isResolved = card.getAttribute('data-is-resolved') === '1';
            const codeBadge = card.querySelector('.bg-indigo-600')?.textContent?.trim() || (`#${itemId}`);
            const rawCode = parseInt(codeBadge.replace(/[^0-9]/g, '')) || 0;
            const titleEl = card.querySelector('h4');
            const itemName = titleEl ? titleEl.textContent.trim() : `Item ${codeBadge}`;

            if (startCode && rawCode > 0 && rawCode < startCode) {
                return; // Pula os anteriores ao startCode
            }

            if (startInput && endInput && startInput.value.trim() !== '' && endInput.value.trim() !== '') {
                const itemObj = { 
                    id: itemId, 
                    code: codeBadge, 
                    name: itemName,
                    start: startInput.value.trim(),
                    end: endInput.value.trim(),
                    isRendered: isRendered,
                    isResolved: isResolved
                };
                allMinuted.push(itemObj);
                if (useSmartMode ? !isResolved : !isRendered) {
                    pendingOnly.push(itemObj);
                }
            }
        });

        if (allMinuted.length === 0) {
            alert(startCode ? `Nenhum item a partir da peça #${startCode} com minutagem definida para cortar.` : "Nenhum item com minutagem definida para cortar.");
            return;
        }

        let itemsToProcess = [];
        if (forceAll) {
            itemsToProcess = allMinuted;
        } else if (pendingOnly.length > 0) {
            itemsToProcess = pendingOnly;
        } else {
            itemsToProcess = allMinuted;
        }

        if (itemsToProcess.length === 0) {
            alert("Nenhum item pendente para fatiar.");
            return;
        }

        // Abre modal de progresso em tempo real
        const modal = document.getElementById("modal-batch-render-progress");
        if (modal) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        }

        // Reseta estados do modal
        batchRenderCancelled = false;
        const failedItems = [];
        window.lastBatchFailedItems = failedItems;

        const modalTitle = document.getElementById("batch-render-modal-title");
        const modalSubtitle = document.getElementById("batch-render-modal-subtitle");
        const pctBadge = document.getElementById("batch-render-pct-badge");
        const pctText = document.getElementById("batch-render-pct-text");
        const progressBar = document.getElementById("batch-render-progress-bar");
        const successCountEl = document.getElementById("batch-render-success-count");
        const pendingCountEl = document.getElementById("batch-render-pending-count");
        const failedCountEl = document.getElementById("batch-render-failed-count");
        const actionsContainer = document.getElementById("batch-render-actions");
        const itemSpinner = document.getElementById("batch-render-item-spinner");
        const itemCodeEl = document.getElementById("batch-render-item-code");
        const itemNameEl = document.getElementById("batch-render-item-name");
        const timeRangeEl = document.getElementById("batch-render-time-range");
        const counterEl = document.getElementById("batch-render-counter");

        const failuresBox = document.getElementById("batch-render-failures-box");
        const failuresList = document.getElementById("batch-render-failures-list");
        const failuresBadge = document.getElementById("batch-render-failures-badge");
        if (failuresBox) failuresBox.classList.add("hidden");
        if (failuresList) failuresList.innerHTML = "";

        if (modalTitle) modalTitle.textContent = "Fatiando Vídeos com FFmpeg";
        if (modalSubtitle) modalSubtitle.textContent = `Passo 4 de 4 • Processando ${itemsToProcess.length} cortes individuais`;
        if (pctBadge) {
            pctBadge.textContent = "0%";
            pctBadge.style.backgroundColor = "#4f46e5";
        }
        if (pctText) pctText.textContent = `0 de ${itemsToProcess.length} concluídos (0%)`;
        if (progressBar) {
            progressBar.style.width = "0%";
            progressBar.style.backgroundColor = "#4f46e5";
        }
        if (successCountEl) successCountEl.textContent = "0";
        if (pendingCountEl) pendingCountEl.textContent = String(itemsToProcess.length);
        if (failedCountEl) failedCountEl.textContent = "0";
        if (actionsContainer) {
            actionsContainer.innerHTML = `
                <button type="button" id="btn-cancel-batch-render" onclick="cancelBatchRender()" class="px-4 py-2 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-300 transition cursor-pointer shadow-xs">
                    Parar Fatiamento
                </button>
            `;
        }

        // Atualiza Stepper 4 no topo
        const stepperBadge4 = document.getElementById("stepper-badge-4");
        const stepperStatus4 = document.getElementById("stepper-status-4");
        if (stepperBadge4) stepperBadge4.innerHTML = `<i class="fas fa-spinner fa-spin"></i>`;
        if (stepperStatus4) {
            stepperStatus4.innerHTML = `⚡ 0/${itemsToProcess.length} (0%)`;
            stepperStatus4.style.color = '#4338ca';
        }

        let successCount = 0;
        let reusedCount = 0;
        let skippedPedidoCount = 0;
        let failCount = 0;

        for (let i = 0; i < itemsToProcess.length; i++) {
            if (batchRenderCancelled) {
                break;
            }

            const item = itemsToProcess[i];
            const currentIdx = i + 1;
            const pct = Math.round(((i) / itemsToProcess.length) * 100);

            // Atualiza Card do Item Atual
            if (counterEl) counterEl.textContent = `${currentIdx} / ${itemsToProcess.length}`;
            if (itemCodeEl) itemCodeEl.textContent = item.code;
            if (itemNameEl) itemNameEl.textContent = item.name;
            if (timeRangeEl) timeRangeEl.textContent = `${item.start} ➔ ${item.end}`;
            if (itemSpinner) {
                itemSpinner.innerHTML = `<i class="fas fa-circle-notch fa-spin text-[10px]"></i> ${useSmartMode ? 'Verificando reaproveitamento / fatiando...' : 'Processando corte com FFmpeg...'}`;
            }

            try {
                const applyOverlays = document.getElementById('toggle-apply-overlays') ? document.getElementById('toggle-apply-overlays').checked : true;
                const res = await fetch(`/admin/lives/${liveId}/cortes/generate-single/${item.id}`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        apply_overlays: applyOverlays,
                        audio_offset_sec: getSelectedAudioOffset(),
                        smart_mode: useSmartMode,
                        force_cut: forceAll
                    })
                });
                const data = await res.json();
                
                if (data.success) {
                    successCount++;
                    if (data.skip_action === 'reuse') reusedCount++;
                    if (data.skip_action === 'skip_pedido') skippedPedidoCount++;
                    const card = document.getElementById(`item-card-${item.id}`);
                    if (card) {
                        card.setAttribute('data-is-resolved', '1');
                        if (!data.skipped) {
                            card.setAttribute('data-is-rendered', '1');
                            card.classList.remove('border-gray-200', 'border-indigo-300', 'border-rose-400', 'bg-rose-50/20');
                            card.classList.add('border-green-400', 'bg-green-50/20');
                        } else if (data.skip_action === 'reuse') {
                            card.classList.remove('border-gray-200', 'border-indigo-300', 'border-rose-400', 'bg-rose-50/20');
                            card.classList.add('border-blue-300', 'bg-blue-50/20');
                        }
                    }
                    if (modalSubtitle && (reusedCount > 0 || skippedPedidoCount > 0)) {
                        const cutNow = Math.max(0, successCount - reusedCount - skippedPedidoCount);
                        modalSubtitle.textContent = `Passo 4 • ${cutNow} fatiado(s), ${reusedCount} reaproveitado(s), ${skippedPedidoCount} pedido(s) pulado(s)`;
                    }
                } else {
                    failCount++;
                    const reason = data.message || 'Falha ao processar corte de vídeo via FFmpeg.';
                    failedItems.push({
                        id: item.id,
                        code: item.code,
                        name: item.name,
                        start: item.start,
                        end: item.end,
                        reason: reason
                    });
                    const card = document.getElementById(`item-card-${item.id}`);
                    if (card) {
                        card.classList.add('border-rose-400', 'bg-rose-50/20');
                    }
                    console.warn(`Falha ao fatiar item ${item.id}:`, reason);
                }
            } catch (e) {
                failCount++;
                const reason = 'Erro de comunicação ao conectar com o servidor.';
                failedItems.push({
                    id: item.id,
                    code: item.code,
                    name: item.name,
                    start: item.start,
                    end: item.end,
                    reason: reason
                });
                const card = document.getElementById(`item-card-${item.id}`);
                if (card) {
                    card.classList.add('border-rose-400', 'bg-rose-50/20');
                }
                console.error(`Erro de conexão ao fatiar item ${item.id}:`, e);
            }

            const completedPct = Math.round(((currentIdx) / itemsToProcess.length) * 100);
            const remainingCount = Math.max(0, itemsToProcess.length - (successCount + failCount));

            if (pctBadge) pctBadge.textContent = `${completedPct}%`;
            if (pctText) pctText.textContent = `${currentIdx} de ${itemsToProcess.length} concluídos (${completedPct}%)`;
            if (progressBar) progressBar.style.width = `${completedPct}%`;
            if (successCountEl) successCountEl.textContent = String(successCount);
            if (pendingCountEl) pendingCountEl.textContent = String(remainingCount);
            if (failedCountEl) failedCountEl.textContent = String(failCount);

            if (stepperStatus4) {
                stepperStatus4.innerHTML = `⚡ ${currentIdx}/${itemsToProcess.length} (${completedPct}%)`;
            }
        }

        // Finalização
        if (batchRenderCancelled) {
            if (modalTitle) modalTitle.textContent = "Fatiamento Pausado";
            if (modalSubtitle) modalSubtitle.textContent = `${successCount} vídeo(s) gerado(s) com sucesso antes da pausa.`;
            if (itemSpinner) {
                itemSpinner.innerHTML = `<span class="text-amber-800 font-bold"><i class="fas fa-pause-circle"></i> Fatiamento pausado</span>`;
            }
            if (actionsContainer) {
                actionsContainer.innerHTML = `
                    <button type="button" onclick="closeBatchRenderModalAndReload()" class="px-5 py-2.5 rounded-xl text-xs font-black bg-indigo-600 hover:bg-indigo-700 text-white shadow-md cursor-pointer flex items-center gap-1.5 transition active:scale-95" style="background-color: #4f46e5; color: #ffffff !important;">
                        <i class="fas fa-check text-white"></i>
                        <span>Fechar e Atualizar Lista</span>
                    </button>
                `;
            }
            if (stepperStatus4) {
                stepperStatus4.innerHTML = `Pausado (${successCount} prontos)`;
            }
        } else if (failCount > 0) {
            // Concluído mas com falhas reportadas
            if (modalTitle) modalTitle.textContent = "⚠️ Fatiamento Finalizado com Falhas";
            if (modalSubtitle) modalSubtitle.textContent = `${successCount} corte(s) gerado(s) com sucesso, mas ${failCount} item(ns) não puderam ser fatiados.`;
            if (progressBar) {
                progressBar.style.width = "100%";
                progressBar.style.backgroundColor = successCount > 0 ? "#f59e0b" : "#dc2626";
            }
            if (pctBadge) {
                pctBadge.textContent = "Atenção";
                pctBadge.style.backgroundColor = "#dc2626";
            }
            if (pctText) pctText.textContent = `${successCount} cortes prontos • ${failCount} falhas detectadas`;
            if (itemSpinner) {
                itemSpinner.innerHTML = `<span class="text-rose-700 font-black"><i class="fas fa-exclamation-triangle"></i> ${failCount} item(ns) precisam de correção</span>`;
            }

            // Popula lista de erros detalhados
            if (failuresBadge) failuresBadge.textContent = `${failCount} item(ns)`;
            if (failuresList) {
                failuresList.innerHTML = failedItems.map(f => `
                    <div class="p-2.5 bg-white rounded-xl border border-rose-200 flex flex-col gap-1 text-gray-900 shadow-2xs">
                        <div class="flex items-center justify-between text-xs font-bold">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="px-2 py-0.5 rounded-lg text-xs font-black bg-indigo-600 text-white shrink-0" style="background-color: #4f46e5; color: #ffffff !important;">${f.code}</span>
                                <span class="font-bold text-gray-900 truncate">${f.name}</span>
                            </div>
                            <span class="font-mono text-[10px] text-gray-500 shrink-0">${f.start} ➔ ${f.end}</span>
                        </div>
                        <div class="text-[11px] font-semibold text-rose-700 flex items-start gap-1 mt-0.5">
                            <i class="fas fa-times-circle text-rose-600 mt-0.5 shrink-0"></i>
                            <span>${f.reason}</span>
                        </div>
                    </div>
                `).join('');
            }
            if (failuresBox) failuresBox.classList.remove("hidden");

            if (actionsContainer) {
                actionsContainer.innerHTML = `
                    <button type="button" onclick="closeBatchRenderModalAndReload()" class="px-4 py-2.5 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-300 transition cursor-pointer shadow-xs">
                        Fechar e Atualizar
                    </button>
                    <button type="button" onclick="filterFailedBatchItems()" class="px-5 py-2.5 rounded-xl text-xs font-black bg-rose-600 hover:bg-rose-700 text-white shadow-md cursor-pointer flex items-center gap-1.5 transition active:scale-95" style="background-color: #dc2626; color: #ffffff !important;">
                        <i class="fas fa-filter text-white"></i>
                        <span>Ver os ${failCount} com Falha</span>
                    </button>
                `;
            }
            if (stepperBadge4) stepperBadge4.innerHTML = `<i class="fas fa-exclamation-triangle text-rose-600"></i>`;
            if (stepperStatus4) {
                stepperStatus4.innerHTML = `⚠️ ${successCount} prontos (${failCount} falhas)`;
                stepperStatus4.style.color = '#dc2626';
            }
        } else {
            // 100% Sucesso
            if (modalTitle) modalTitle.textContent = "🎉 Fatiamento Concluído!";
            if (modalSubtitle) modalSubtitle.textContent = `Todos os ${successCount} cortes foram gerados com sucesso!`;
            if (progressBar) {
                progressBar.style.width = "100%";
                progressBar.style.backgroundColor = "#059669";
            }
            if (pctBadge) {
                pctBadge.textContent = "100%";
                pctBadge.style.backgroundColor = "#059669";
            }
            if (pctText) pctText.textContent = `100% concluído (${successCount} vídeos prontos)`;
            if (itemSpinner) {
                itemSpinner.innerHTML = `<span class="text-emerald-700 font-black"><i class="fas fa-check-circle"></i> Concluído com sucesso</span>`;
            }
            if (actionsContainer) {
                actionsContainer.innerHTML = `
                    <button type="button" onclick="closeBatchRenderModalAndReload()" class="px-5 py-2.5 rounded-xl text-xs font-black bg-emerald-600 hover:bg-emerald-700 text-white shadow-md cursor-pointer flex items-center gap-1.5 transition active:scale-95" style="background-color: #059669; color: #ffffff !important;">
                        <i class="fas fa-check text-white"></i>
                        <span>Concluir e Ver Cortes</span>
                    </button>
                `;
            }
            if (stepperBadge4) stepperBadge4.innerHTML = `<i class="fas fa-check"></i>`;
            if (stepperStatus4) {
                stepperStatus4.innerHTML = `✓ ${successCount} prontos`;
                stepperStatus4.style.color = '#15803d';
            }
        }
    }

    window.filterFailedBatchItems = function() {
        const modal = document.getElementById("modal-batch-render-progress");
        if (modal) {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }

        const failedList = window.lastBatchFailedItems || [];
        if (failedList.length === 0) return;

        const failedIds = new Set(failedList.map(it => String(it.id)));
        const cards = document.querySelectorAll('.item-card');
        let firstCard = null;

        cards.forEach(card => {
            const idMatch = card.id ? card.id.match(/^item-card-(\d+)$/) : null;
            if (idMatch && failedIds.has(idMatch[1])) {
                card.classList.remove('hidden');
                if (!firstCard) firstCard = card;
            } else {
                card.classList.add('hidden');
            }
        });

        // Reseta estilo visual das abas
        document.querySelectorAll('.item-filter-tab').forEach(btn => {
            btn.style.backgroundColor = '#f3f4f6';
            btn.style.color = '#374151';
        });

        if (firstCard) {
            firstCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    };

    // ==========================================
    // CONTROLE DOS MODAIS DE CADA PASSO (1 A 4)
    // ==========================================
    function openStep1Modal() {
        toggleUploadModal(true);
    }

    function toggleUploadModal(show = null) {
        const modal = document.getElementById("modal-upload-video");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    async function pasteClipboardToManualPath() {
        try {
            const text = await navigator.clipboard.readText();
            if (text) {
                const input = document.getElementById("video-path-manual-input");
                if (input) {
                    input.value = sanitizeInstagramUrl(text);
                    input.focus();
                }
            }
        } catch (e) {
            console.warn("Clipboard access not available or denied:", e);
        }
    }

    function openStep2Modal() {
        toggleStep2Modal(true);
    }

    function toggleStep2Modal(show = null) {
        const modal = document.getElementById("modal-step2-transcription");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    async function executeStep2Transcription() {
        toggleStep2Modal(false);
        await transcribeAudioWithAI(true);
    }

    function openStep3Modal() {
        toggleStep3Modal(true);
    }

    function toggleStep3Modal(show = null) {
        const modal = document.getElementById("modal-step3-minutagem");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    async function executeStep3Minutagem() {
        const modeRadio = document.querySelector('input[name="step3_mode"]:checked');
        const mode = modeRadio ? modeRadio.value : 'unreviewed';
        let startCode = null;
        let onlyUnreviewed = true;

        if (mode === 'all') {
            onlyUnreviewed = false;
        } else if (mode === 'from_code') {
            const codeInput = document.getElementById("step3-start-code");
            startCode = codeInput && codeInput.value ? parseInt(codeInput.value) : null;
            onlyUnreviewed = false;
        }

        toggleStep3Modal(false);
        await autoDetectWithAI(startCode, onlyUnreviewed);
    }

    function openStep4Modal() {
        toggleStep4Modal(true);
    }

    function toggleStep4Modal(show = null) {
        const modal = document.getElementById("modal-step4-fatiamento");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    function openStep5Modal() {
        toggleStep5Modal(true);
    }

    function toggleStep5Modal(show = null) {
        const modal = document.getElementById("modal-step5-edicao");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    function openStep6Modal() {
        toggleStep6Modal(true);
    }

    function toggleStep6Modal(show = null) {
        const modal = document.getElementById("modal-step6-publicacao");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    function getSelectedEditionStyle() {
        const radio = document.querySelector('input[name="edition_style"]:checked');
        return radio ? radio.value : 'reel_canvas';
    }

    // Aplica edição em um corte individual (Passo 5)
    async function applyItemEdition(itemId) {
        const btn = document.getElementById(`btn-edition-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin text-xs"></i>`;
        }

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/apply-edition/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    edition_style: getSelectedEditionStyle()
                })
            });
            const data = await res.json();
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.success) {
                if (btn) {
                    btn.classList.remove('bg-purple-50', 'text-purple-700', 'border-purple-200');
                    btn.classList.add('bg-purple-600', 'text-white', 'font-black');
                    btn.style.backgroundColor = '#9333ea';
                    btn.style.color = '#ffffff';
                }
                const card = document.getElementById(`item-card-${itemId}`);
                if (card) {
                    card.setAttribute('data-is-edited', '1');
                    card.setAttribute('data-is-rendered', '1');
                    card.classList.remove('border-gray-200', 'border-indigo-300', 'border-green-400', 'bg-green-50/20');
                    card.classList.add('border-purple-400', 'bg-purple-50/20');

                    const statusBadge = document.getElementById(`badge-status-${itemId}`);
                    if (statusBadge) {
                        statusBadge.outerHTML = `
                            <span id="badge-status-${itemId}" class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-purple-600 text-white flex items-center gap-1 shadow-xs" style="background-color: #9333ea; color: #ffffff !important;" title="Selo de Estado e Logo da Marca aplicados no corte">
                                <i class="fas fa-wand-magic-sparkles"></i> Editado ✓
                            </span>
                        `;
                    }
                }
                alert("✅ " + data.message);
            } else {
                alert("Erro ao aplicar edição: " + (data.message || 'Falha no processamento.'));
            }
        } catch (e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro de comunicação ao aplicar edição visual.");
        }
    }

    // Executa edição em lote (Passo 5)
    async function executeBatchEdition(forceAll = false) {
        const selectedStyle = getSelectedEditionStyle();
        toggleStep5Modal(false);

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/batch-edition?force_all=${forceAll ? 1 : 0}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    force_all: forceAll ? 1 : 0
                })
            });
            if (!resp.ok) {
                throw new Error(`HTTP ${resp.status}`);
            }
            const data = await resp.json();
            if (!data.success || !data.items || data.items.length === 0) {
                alert("Nenhum vídeo fatiado disponível para aplicar a edição.");
                return;
            }

            const itemsToProcess = data.items;

            // Abre modal de progresso em tempo real
            const modal = document.getElementById("modal-batch-render-progress");
            if (modal) {
                modal.style.display = 'flex';
                modal.classList.remove("hidden");
            }

            batchRenderCancelled = false;
            const failedItems = [];

            const modalTitle = document.getElementById("batch-render-modal-title");
            const modalSubtitle = document.getElementById("batch-render-modal-subtitle");
            const pctBadge = document.getElementById("batch-render-pct-badge");
            const pctText = document.getElementById("batch-render-pct-text");
            const progressBar = document.getElementById("batch-render-progress-bar");
            const successCountEl = document.getElementById("batch-render-success-count");
            const pendingCountEl = document.getElementById("batch-render-pending-count");
            const failedCountEl = document.getElementById("batch-render-failed-count");
            const actionsContainer = document.getElementById("batch-render-actions");
            const itemSpinner = document.getElementById("batch-render-item-spinner");
            const itemCodeEl = document.getElementById("batch-render-item-code");
            const itemNameEl = document.getElementById("batch-render-item-name");
            const timeRangeEl = document.getElementById("batch-render-time-range");
            const counterEl = document.getElementById("batch-render-counter");

            const failuresBox = document.getElementById("batch-render-failures-box");
            const failuresList = document.getElementById("batch-render-failures-list");
            if (failuresBox) failuresBox.classList.add("hidden");
            if (failuresList) failuresList.innerHTML = "";

            if (modalTitle) modalTitle.textContent = "Aplicando Selos e Marcas nos Vídeos";
            if (modalSubtitle) modalSubtitle.textContent = `Passo 5 de 6 • Editando ${itemsToProcess.length} cortes com selo de estado e marca`;
            if (pctBadge) {
                pctBadge.textContent = "0%";
                pctBadge.style.backgroundColor = "#9333ea";
            }
            if (pctText) pctText.textContent = `0 de ${itemsToProcess.length} concluídos (0%)`;
            if (progressBar) {
                progressBar.style.width = "0%";
                progressBar.style.backgroundColor = "#9333ea";
            }
            if (successCountEl) successCountEl.textContent = "0";
            if (pendingCountEl) pendingCountEl.textContent = String(itemsToProcess.length);
            if (failedCountEl) failedCountEl.textContent = "0";
            if (actionsContainer) {
                actionsContainer.innerHTML = `
                    <button type="button" id="btn-cancel-batch-render" onclick="cancelBatchRender()" class="px-4 py-2 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-300 transition cursor-pointer shadow-xs">
                        Parar Edição
                    </button>
                `;
            }

            const stepperBadge5 = document.getElementById("stepper-badge-5");
            const stepperStatus5 = document.getElementById("stepper-status-5");
            if (stepperBadge5) stepperBadge5.innerHTML = `<i class="fas fa-spinner fa-spin"></i>`;
            if (stepperStatus5) {
                stepperStatus5.innerHTML = `⚡ 0/${itemsToProcess.length} (0%)`;
                stepperStatus5.style.color = '#7e22ce';
            }

            let successCount = 0;
            let failCount = 0;

            for (let i = 0; i < itemsToProcess.length; i++) {
                if (batchRenderCancelled) break;

                const item = itemsToProcess[i];
                const currentIdx = i + 1;

                if (counterEl) counterEl.textContent = `${currentIdx} / ${itemsToProcess.length}`;
                if (itemCodeEl) itemCodeEl.textContent = `#${item.code}`;
                if (itemNameEl) itemNameEl.textContent = `Item #${item.code}`;
                if (timeRangeEl) timeRangeEl.textContent = `Passo 5: Selo + Marca`;
                if (itemSpinner) {
                    itemSpinner.innerHTML = `<i class="fas fa-wand-magic-sparkles fa-spin text-[10px]"></i> Gravando selo e marca com FFmpeg...`;
                }

                try {
                    const res = await fetch(`/admin/lives/${liveId}/cortes/apply-edition/${item.id}`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            edition_style: selectedStyle
                        })
                    });
                    const resData = await res.json();
                    if (resData.success) {
                        successCount++;
                        const card = document.getElementById(`item-card-${item.id}`);
                        if (card) {
                            card.setAttribute('data-is-edited', '1');
                            card.classList.remove('border-gray-200', 'border-indigo-300', 'border-green-400', 'bg-green-50/20');
                            card.classList.add('border-purple-400', 'bg-purple-50/20');

                            const statusBadge = document.getElementById(`badge-status-${item.id}`);
                            if (statusBadge) {
                                statusBadge.outerHTML = `
                                    <span id="badge-status-${item.id}" class="px-2 py-0.5 rounded-lg text-[10px] font-black bg-purple-600 text-white flex items-center gap-1 shadow-xs" style="background-color: #9333ea; color: #ffffff !important;" title="Selo de Estado e Logo da Marca aplicados no corte">
                                        <i class="fas fa-wand-magic-sparkles"></i> Editado ✓
                                    </span>
                                `;
                            }
                            const btnEd = document.getElementById(`btn-edition-${item.id}`);
                            if (btnEd) {
                                btnEd.classList.remove('bg-purple-50', 'text-purple-700', 'border-purple-200');
                                btnEd.classList.add('bg-purple-600', 'text-white', 'font-black');
                                btnEd.style.backgroundColor = '#9333ea';
                                btnEd.style.color = '#ffffff';
                            }
                        }
                    } else {
                        failCount++;
                        failedItems.push({
                            id: item.id,
                            code: item.code,
                            reason: resData.message || 'Falha ao aplicar selo e marca.'
                        });
                    }
                } catch (e) {
                    failCount++;
                    failedItems.push({
                        id: item.id,
                        code: item.code,
                        reason: 'Erro de comunicação ao conectar com o servidor.'
                    });
                }

                const completedPct = Math.round(((currentIdx) / itemsToProcess.length) * 100);
                const remainingCount = Math.max(0, itemsToProcess.length - (successCount + failCount));

                if (pctBadge) pctBadge.textContent = `${completedPct}%`;
                if (pctText) pctText.textContent = `${currentIdx} de ${itemsToProcess.length} concluídos (${completedPct}%)`;
                if (progressBar) progressBar.style.width = `${completedPct}%`;
                if (successCountEl) successCountEl.textContent = String(successCount);
                if (pendingCountEl) pendingCountEl.textContent = String(remainingCount);
                if (failedCountEl) failedCountEl.textContent = String(failCount);

                if (stepperStatus5) {
                    stepperStatus5.innerHTML = `⚡ ${currentIdx}/${itemsToProcess.length} (${completedPct}%)`;
                }
            }

            // Finalização
            window.lastBatchFailedItems = failedItems;
            if (modalTitle) modalTitle.textContent = "Edição Visual Concluída!";
            if (modalSubtitle) {
                modalSubtitle.textContent = `${successCount} vídeo(s) editado(s) com selos e marcas.` + (failCount > 0 ? ` (${failCount} falha(s))` : '');
            }
            if (itemSpinner) {
                itemSpinner.innerHTML = `<span class="text-emerald-700 font-bold"><i class="fas fa-check-circle"></i> Concluído!</span>`;
            }
            if (failCount > 0 && failuresList && failuresBox) {
                failuresList.innerHTML = failedItems.map(f => `
                    <div class="p-2 bg-white border border-rose-200 rounded-xl text-xs flex flex-col gap-0.5 shadow-2xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-mono font-black text-rose-800 bg-rose-100 px-1.5 py-0.5 rounded">#${f.code}</span>
                        </div>
                        <div class="text-[11px] font-semibold text-rose-700 flex items-start gap-1 mt-0.5">
                            <i class="fas fa-times-circle text-rose-600 mt-0.5 shrink-0"></i>
                            <span>${f.reason}</span>
                        </div>
                    </div>
                `).join('');
                failuresBox.classList.remove("hidden");
            }
            if (stepperBadge5) {
                stepperBadge5.innerHTML = `<i class="fas fa-check"></i>`;
            }
            if (stepperStatus5) {
                stepperStatus5.innerHTML = `✓ ${successCount} editados`;
                stepperStatus5.style.color = '#7e22ce';
            }
            if (actionsContainer) {
                actionsContainer.innerHTML = `
                    <button type="button" onclick="closeBatchRenderModalAndReload()" class="px-5 py-2.5 rounded-xl text-xs font-black bg-purple-600 hover:bg-purple-700 text-white shadow-md cursor-pointer flex items-center gap-1.5 transition active:scale-95" style="background-color: #9333ea; color: #ffffff !important;">
                        <i class="fas fa-check text-white"></i>
                        <span>Fechar e Atualizar Lista</span>
                    </button>
                `;
            }
        } catch (err) {
            console.error("Erro na edição em lote:", err);
            alert("Erro ao buscar itens para edição em lote.");
        }
    }

    function toggleTranscriptionModal(show = null) {
        const modal = document.getElementById("modal-transcription");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
            const list = document.getElementById("transcription-sentences-list");
            if (list) list.scrollTop = 0;
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    // ==========================================
    // BUSCA INTELIGENTE NA TRANSCRIÇÃO POR ITEM
    // ==========================================
    let currentSearchItemId = null;
    let currentSearchItemCode = '';
    let currentSearchItemName = '';
    let currentSearchItemCodigo = '';
    let currentSearchActiveTab = 'all'; // 'all' | 'code' | 'product' | 'custom'
    let currentSearchCachedMatches = []; // Armazena os matches do item atual
    let currentCustomMatches = null; // Armazena matches de busca manual customizada
    let transcriptionSearchDebounce = null;
    let currentAppliedCutStart = null;
    let currentAppliedCutEnd = null;

    const PORTUGUESE_STOPWORDS = new Set([
        'de', 'da', 'do', 'das', 'dos', 'em', 'no', 'na', 'nos', 'nas',
        'com', 'sem', 'para', 'por', 'e', 'ou', 'um', 'uma', 'uns', 'umas',
        'tam', 'tamanho', 'tamanhos', 'cor', 'marca', 'novo', 'nova', 'seminovo', 'seminova',
        'usado', 'usada', 'peca', 'pecas', 'item', 'codigo', 'cod', 'ref',
        'live', 'unidade', 'pronta', 'entrega', 'frete', 'oferta', 'promocao',
        'lindo', 'linda', 'maravilhoso', 'maravilhosa', 'super', 'muito', 'mais',
        'original', 'estilo', 'colecao', 'modelo', 'tipo', 'sobre', 'esse', 'essa',
        'aqui', 'olha', 'gente', 'meninas', 'menina', 'bora', 'quem', 'quer'
    ]);

    function numberToPortugueseWords(val) {
        const num = parseInt(val, 10);
        if (isNaN(num) || num <= 0 || num > 999) return '';
        if (num === 100) return 'cem';

        const units = ['', 'um', 'dois', 'três', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove'];
        const teens = ['dez', 'onze', 'doze', 'treze', 'quatorze', 'quinze', 'dezesseis', 'dezessete', 'dezoito', 'dezenove'];
        const tens = ['', '', 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];
        const hundreds = ['', 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos', 'setecentos', 'oitocentos', 'novecentos'];

        const h = Math.floor(num / 100);
        const rem = num % 100;
        const t = Math.floor(rem / 10);
        const u = rem % 10;
        let parts = [];
        if (h > 0) parts.push(hundreds[h]);
        if (rem >= 10 && rem < 20) {
            parts.push(teens[rem - 10]);
        } else {
            if (t > 1) parts.push(tens[t]);
            if (u > 0) parts.push(units[u]);
        }
        return parts.join(' e ');
    }

    function normalizeSearchText(str) {
        if (!str) return '';
        return String(str)
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9\s]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function extractProductKeywords(name) {
        if (!name) return [];
        const normalized = normalizeSearchText(name);
        const words = normalized.split(/\s+/);
        const valid = [];
        for (const w of words) {
            if (w.length >= 3 && !/^\d+$/.test(w) && !PORTUGUESE_STOPWORDS.has(w)) {
                if (!valid.includes(w)) {
                    valid.push(w);
                }
            }
        }
        return valid;
    }

    function hasTokenMatch(normSentence, token) {
        if (!token) return false;
        const clean = normalizeSearchText(token);
        if (!clean) return false;
        const regex = new RegExp(`(?:^|\\s)${escapeRegex(clean)}(?:\\s|$)`);
        return regex.test(normSentence);
    }

    function openTranscriptionSearchModalFromButton(btn) {
        if (!btn) return;
        const itemId = btn.getAttribute('data-item-id');
        const liveCode = btn.getAttribute('data-live-code');
        const itemName = btn.getAttribute('data-item-name');
        const itemCodigo = btn.getAttribute('data-item-codigo');
        openTranscriptionSearchModal(itemId, liveCode, itemName, itemCodigo);
    }

    function openTranscriptionSearchModal(itemId, liveCode, itemName, itemCodigo) {
        currentSearchItemId = itemId;
        currentSearchItemCode = String(liveCode || '').trim();
        currentSearchItemName = String(itemName || '').trim();
        currentSearchItemCodigo = String(itemCodigo || '').trim();
        currentCustomMatches = null;

        // Atualiza cabeçalho
        const codeEl = document.getElementById("trans-modal-item-code");
        const nameEl = document.getElementById("trans-modal-item-name");
        const skuEl = document.getElementById("trans-modal-item-sku");
        if (codeEl) codeEl.textContent = currentSearchItemCode || '-';
        if (nameEl) nameEl.textContent = currentSearchItemName || 'Produto da Live';
        if (skuEl) skuEl.textContent = currentSearchItemCodigo ? `• Cód: ${currentSearchItemCodigo}` : '';

        // Esconde alerta anterior
        const alertBox = document.getElementById("trans-modal-applied-alert");
        if (alertBox) alertBox.classList.add("hidden");

        // Limpa campo de busca livre
        const searchInput = document.getElementById("trans-modal-search-input");
        if (searchInput) searchInput.value = '';

        // Calcula os trechos correspondentes ao item
        currentSearchCachedMatches = findItemMatchesInTranscription();

        // Se houver correspondência com o código da peça, prioriza a aba do código por padrão
        const codeMatchesCount = currentSearchCachedMatches.filter(m => m.categories.includes('code') || m.categories.includes('words')).length;
        currentSearchActiveTab = codeMatchesCount > 0 ? 'code' : 'all';

        // Renderiza pílulas de termos
        renderTranscriptionPills();

        // Renderiza abas de filtro
        renderTranscriptionTabs();

        // Renderiza lista filtrada de resultados
        renderTranscriptionResults();

        // Abre modal
        const modal = document.getElementById("modal-item-transcription-search");
        if (modal) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
        }
    }

    function findItemMatchesInTranscription() {
        if (!Array.isArray(transcriptionData) || transcriptionData.length === 0) {
            return [];
        }

        const code = currentSearchItemCode;
        const numberWords = code ? numberToPortugueseWords(code) : '';
        const normNumberWords = numberWords ? normalizeSearchText(numberWords) : '';
        const productKeywords = extractProductKeywords(currentSearchItemName);
        const sku = currentSearchItemCodigo;

        const matches = [];

        for (let i = 0; i < transcriptionData.length; i++) {
            const item = transcriptionData[i];
            const sentenceText = item.text || '';
            const normSentence = normalizeSearchText(sentenceText);

            const reasons = [];
            const categories = new Set();
            const highlightTerms = new Set();

            // 1. Código exato do item (token isolado)
            if (code && hasTokenMatch(normSentence, code)) {
                categories.add('code');
                reasons.push({ type: 'code', label: `🎯 Código #${code}`, term: code });
                highlightTerms.add(code);
            }

            // 2. Número por extenso (ex: "cento e trinta")
            if (normNumberWords && normSentence.includes(normNumberWords)) {
                categories.add('words');
                reasons.push({ type: 'words', label: `🗣️ Por Extenso: "${numberWords}"`, term: numberWords });
                highlightTerms.add(numberWords);
            }

            // 3. Palavras do produto/descrição (ex: "colar", "elos")
            productKeywords.forEach(kw => {
                if (hasTokenMatch(normSentence, kw)) {
                    categories.add('product');
                    reasons.push({ type: 'product', label: `🏷️ Peça: "${kw}"`, term: kw });
                    highlightTerms.add(kw);
                }
            });

            // 4. SKU se existir
            if (sku && sku !== code && normSentence.includes(normalizeSearchText(sku))) {
                categories.add('sku');
                reasons.push({ type: 'sku', label: `🔖 SKU: ${sku}`, term: sku });
                highlightTerms.add(sku);
            }

            if (categories.size > 0) {
                matches.push({
                    index: i,
                    start: parseFloat(item.start ?? item.start_sec ?? 0),
                    end: parseFloat(item.end ?? item.end_sec ?? 0),
                    text: sentenceText,
                    categories: Array.from(categories),
                    reasons: reasons,
                    highlightTerms: Array.from(highlightTerms),
                    hasDirectCode: categories.has('code') || categories.has('words'),
                    prevText: i > 0 ? transcriptionData[i - 1]?.text : null,
                    nextText: i < transcriptionData.length - 1 ? transcriptionData[i + 1]?.text : null
                });
            }
        }

        return matches;
    }

    function renderTranscriptionPills() {
        const pillsContainer = document.getElementById("trans-modal-pills-container");
        if (!pillsContainer) return;
        pillsContainer.innerHTML = '';

        const numberWords = currentSearchItemCode ? numberToPortugueseWords(currentSearchItemCode) : '';
        const productKeywords = extractProductKeywords(currentSearchItemName);

        const pills = [];
        if (currentSearchItemCode) {
            pills.push({ label: `#${currentSearchItemCode}`, query: currentSearchItemCode });
        }
        if (numberWords && numberWords !== currentSearchItemCode) {
            pills.push({ label: numberWords, query: numberWords });
        }
        productKeywords.forEach(kw => {
            pills.push({ label: kw, query: kw });
        });

        pills.forEach(p => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "px-2 py-0.5 rounded-md text-[11px] font-bold bg-white hover:bg-purple-50 text-purple-900 border border-purple-200 transition cursor-pointer active:scale-95 shadow-2xs";
            btn.textContent = p.label;
            btn.onclick = () => {
                const input = document.getElementById("trans-modal-search-input");
                if (input) input.value = p.query;
                executeCustomSearch(p.query);
            };
            pillsContainer.appendChild(btn);
        });

        const resetBtn = document.createElement("button");
        resetBtn.type = "button";
        resetBtn.className = "px-2 py-0.5 rounded-md text-[11px] font-bold bg-purple-50 hover:bg-purple-100 text-purple-950 border border-purple-300 transition cursor-pointer active:scale-95";
        resetBtn.innerHTML = '<i class="fas fa-rotate-left mr-0.5 text-[10px]"></i> Ver todas';
        resetBtn.onclick = () => {
            clearTranscriptionModalSearch();
        };
        pillsContainer.appendChild(resetBtn);
    }

    function renderTranscriptionTabs() {
        const wrapper = document.getElementById("trans-modal-tabs-wrapper");
        if (!wrapper) return;

        if (currentCustomMatches !== null) {
            wrapper.innerHTML = `
                <div class="flex items-center gap-1.5">
                    <span class="px-2.5 py-1 rounded-lg text-xs bg-purple-700 text-white font-black shadow-2xs" style="background-color: #6b21a8; color: #ffffff !important;">
                        🔍 Busca: "${escapeHtml(document.getElementById("trans-modal-search-input")?.value || '')}"
                    </span>
                    <button type="button" onclick="clearTranscriptionModalSearch()" class="px-2 py-1 rounded-lg text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 border border-gray-300 cursor-pointer">
                        ✕ Limpar
                    </button>
                </div>
            `;
            return;
        }

        const countAll = currentSearchCachedMatches.length;
        const countCode = currentSearchCachedMatches.filter(m => m.categories.includes('code') || m.categories.includes('words')).length;
        const countProduct = currentSearchCachedMatches.filter(m => m.categories.includes('product')).length;

        const tabs = [];
        if (countCode > 0) {
            tabs.push({ id: 'code', label: `🎯 Código #${currentSearchItemCode} (${countCode})`, show: true });
        }
        tabs.push({ id: 'all', label: `⭐ Todas (${countAll})`, show: true });
        if (countProduct > 0 && countProduct !== countAll) {
            tabs.push({ id: 'product', label: `🏷️ Descrição / Peça (${countProduct})`, show: true });
        }

        let html = '';
        tabs.forEach(tab => {
            const isActive = currentSearchActiveTab === tab.id;
            const activeClass = isActive 
                ? 'bg-purple-700 text-white shadow-2xs font-black' 
                : 'bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold border border-gray-200';
            const inlineStyle = isActive ? 'background-color: #6b21a8; color: #ffffff !important;' : '';

            html += `
                <button type="button" 
                        onclick="switchTranscriptionTab('${tab.id}')"
                        class="px-2.5 py-1 rounded-lg text-xs whitespace-nowrap transition cursor-pointer active:scale-95 ${activeClass}"
                        style="${inlineStyle}">
                    ${tab.label}
                </button>
            `;
        });

        wrapper.innerHTML = html;
    }

    function switchTranscriptionTab(tabId) {
        currentSearchActiveTab = tabId;
        currentCustomMatches = null;
        const searchInput = document.getElementById("trans-modal-search-input");
        if (searchInput) searchInput.value = '';
        renderTranscriptionTabs();
        renderTranscriptionResults();
    }

    function closeTranscriptionSearchModal() {
        const modal = document.getElementById("modal-item-transcription-search");
        if (modal) {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    function clearTranscriptionModalSearch() {
        const searchInput = document.getElementById("trans-modal-search-input");
        if (searchInput) {
            searchInput.value = '';
        }
        currentCustomMatches = null;
        currentSearchActiveTab = 'all';
        renderTranscriptionTabs();
        renderTranscriptionResults();
    }

    function handleTranscriptionModalSearchInput(val) {
        clearTimeout(transcriptionSearchDebounce);
        transcriptionSearchDebounce = setTimeout(() => {
            const raw = String(val || '').trim();
            if (!raw) {
                clearTranscriptionModalSearch();
            } else {
                executeCustomSearch(raw);
            }
        }, 180);
    }

    function executeCustomSearch(term) {
        const raw = String(term || '').trim();
        if (!raw) {
            clearTranscriptionModalSearch();
            return;
        }

        const normQuery = normalizeSearchText(raw);
        const queryTerms = normQuery.split(' ').filter(Boolean);
        const numberWords = numberToPortugueseWords(raw);
        const normNumberWords = numberWords ? normalizeSearchText(numberWords) : '';

        const matches = [];

        for (let i = 0; i < transcriptionData.length; i++) {
            const item = transcriptionData[i];
            const sentenceText = item.text || '';
            const normSentence = normalizeSearchText(sentenceText);

            let isMatch = false;
            let matchedTerm = raw;

            if (hasTokenMatch(normSentence, normQuery) || normSentence.includes(normQuery)) {
                isMatch = true;
                matchedTerm = raw;
            } else if (normNumberWords && normSentence.includes(normNumberWords)) {
                isMatch = true;
                matchedTerm = numberWords;
            } else if (queryTerms.length > 1 && queryTerms.every(t => normSentence.includes(t))) {
                isMatch = true;
                matchedTerm = queryTerms.join(' ');
            }

            if (isMatch) {
                matches.push({
                    index: i,
                    start: parseFloat(item.start ?? item.start_sec ?? 0),
                    end: parseFloat(item.end ?? item.end_sec ?? 0),
                    text: sentenceText,
                    categories: ['custom'],
                    reasons: [{ type: 'custom', label: `🔍 "${raw}"`, term: matchedTerm }],
                    highlightTerms: [matchedTerm, raw],
                    hasDirectCode: false,
                    prevText: i > 0 ? transcriptionData[i - 1]?.text : null,
                    nextText: i < transcriptionData.length - 1 ? transcriptionData[i + 1]?.text : null
                });
            }
        }

        currentCustomMatches = matches;
        currentSearchActiveTab = 'custom';
        renderTranscriptionTabs();
        renderTranscriptionResults();
    }

    function renderTranscriptionResults() {
        const resultsList = document.getElementById("trans-modal-results-list");
        const countEl = document.getElementById("trans-modal-results-count");
        if (!resultsList) return;
        resultsList.scrollTop = 0;

        if (!Array.isArray(transcriptionData) || transcriptionData.length === 0) {
            resultsList.innerHTML = `
                <div class="text-center py-8 text-gray-500">
                    <i class="fas fa-file-circle-exclamation text-3xl text-amber-500 mb-2"></i>
                    <p class="font-bold text-gray-800 text-sm">Nenhuma transcrição disponível para esta live.</p>
                    <p class="text-xs text-gray-500 mt-1">Transcreva o áudio primeiro para pesquisar os trechos.</p>
                </div>
            `;
            if (countEl) countEl.textContent = '0';
            return;
        }

        let displayMatches = [];
        if (currentCustomMatches !== null) {
            displayMatches = currentCustomMatches;
        } else if (currentSearchActiveTab === 'code') {
            displayMatches = currentSearchCachedMatches.filter(m => m.categories.includes('code') || m.categories.includes('words'));
        } else if (currentSearchActiveTab === 'product') {
            displayMatches = currentSearchCachedMatches.filter(m => m.categories.includes('product'));
        } else {
            displayMatches = currentSearchCachedMatches;
        }

        if (countEl) countEl.textContent = String(displayMatches.length);

        if (displayMatches.length === 0) {
            if (currentCustomMatches !== null) {
                resultsList.innerHTML = `
                    <div class="text-center py-8 text-gray-500 bg-white rounded-xl border border-dashed border-gray-300 p-6">
                        <i class="fas fa-comment-slash text-3xl mb-2 text-gray-400"></i>
                        <p class="text-xs font-bold text-gray-800">Nenhum trecho encontrado com a busca manual.</p>
                        <button type="button" onclick="clearTranscriptionModalSearch()" class="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold bg-purple-50 text-purple-900 border border-purple-200 hover:bg-purple-100 cursor-pointer">
                            <i class="fas fa-rotate-left"></i> Voltar às falas do item #${currentSearchItemCode}
                        </button>
                    </div>
                `;
            } else {
                resultsList.innerHTML = `
                    <div class="text-center py-8 bg-amber-50 rounded-xl border border-dashed border-amber-300 p-6">
                        <i class="fas fa-search text-3xl mb-2 text-amber-600"></i>
                        <p class="text-xs font-bold text-gray-900">Nenhuma fala identificada automaticamente com o código #${currentSearchItemCode} ou com os termos de "${escapeHtml(currentSearchItemName)}".</p>
                        <p class="text-xs text-gray-600 mt-1 max-w-md mx-auto">
                            Tente digitar palavras-chave no campo de busca acima (ex: tipo de peça, detalhes, cor) ou confira a transcrição completa.
                        </p>
                    </div>
                `;
            }
            return;
        }

        // Ordena priorizando correspondência de código e depois por ordem cronológica
        displayMatches.sort((a, b) => {
            if (a.hasDirectCode && !b.hasDirectCode) return -1;
            if (!a.hasDirectCode && b.hasDirectCode) return 1;
            return a.start - b.start;
        });

        // Renderiza cards compactos dos trechos correspondentes
        let html = '';
        displayMatches.forEach((m) => {
            const startFmt = formatTime(m.start);
            const durationSec = Math.max(1, Math.round(m.end - m.start));

            const hours = Math.floor(m.start / 3600);
            const mins = Math.floor((m.start % 3600) / 60);
            const relativeTimeStr = hours > 0 ? `${hours}h ${mins}m` : `${mins} min`;

            // Destaque de todos os termos encontrados
            let highlighted = escapeHtml(m.text);
            try {
                const allTerms = (m.highlightTerms || []).filter(Boolean);
                if (allTerms.length > 0) {
                    const sortedTerms = [...allTerms].sort((a, b) => b.length - a.length);
                    const regex = new RegExp(`(${sortedTerms.map(escapeRegex).join('|')})`, 'gi');
                    highlighted = highlighted.replace(regex, '<mark class="bg-amber-200 text-amber-950 font-black px-1 py-0.5 rounded shadow-xs">$1</mark>');
                }
            } catch(e) {}

            // Monta badges de motivo
            const badgesHtml = (m.reasons || []).map(r => {
                if (r.type === 'code') {
                    return `<span class="px-2 py-0.5 rounded text-xs font-black bg-purple-700 text-white shadow-xs" style="background-color: #6b21a8; color: #ffffff !important;">${escapeHtml(r.label)}</span>`;
                } else if (r.type === 'words') {
                    return `<span class="px-2 py-0.5 rounded text-xs font-bold bg-amber-100 text-amber-950 border border-amber-300 shadow-xs">${escapeHtml(r.label)}</span>`;
                } else if (r.type === 'product') {
                    return `<span class="px-2 py-0.5 rounded text-xs font-bold bg-indigo-100 text-indigo-900 border border-indigo-200 shadow-xs">${escapeHtml(r.label)}</span>`;
                } else {
                    return `<span class="px-2 py-0.5 rounded text-xs font-bold bg-gray-100 text-gray-800 border border-gray-300 shadow-xs">${escapeHtml(r.label)}</span>`;
                }
            }).join(' ');

            html += `
                <div class="bg-white border ${m.hasDirectCode ? 'border-purple-300 ring-1 ring-purple-200' : 'border-gray-200'} hover:border-purple-400 rounded-xl p-3 transition shadow-xs space-y-2">
                    <div class="flex items-center justify-between gap-2 flex-wrap">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="text-xs font-mono font-bold bg-purple-100 text-purple-950 border border-purple-200 px-2 py-0.5 rounded shadow-xs">
                                <i class="fas fa-clock text-purple-700 mr-1 text-xs"></i>${startFmt}
                            </span>
                            ${badgesHtml}
                            <span class="text-xs text-gray-500 font-medium">(${relativeTimeStr})</span>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button type="button" 
                                    onclick="seekPlayerFromModal(${m.start})" 
                                    class="bg-indigo-50 hover:bg-indigo-100 text-indigo-900 border border-indigo-200 px-3 py-1.5 rounded-lg text-xs font-bold flex items-center gap-1.5 transition cursor-pointer active:scale-95 shadow-xs" 
                                    title="Ouvir no player de vídeo">
                                <i class="fas fa-play text-xs text-indigo-700"></i>
                                <span>Ouvir</span>
                            </button>
                            <button type="button" 
                                    onclick="applySnippetCutTime(${currentSearchItemId}, ${m.start}, ${m.end}, 45)" 
                                    class="bg-teal-600 hover:bg-teal-700 text-white font-extrabold px-3.5 py-1.5 rounded-lg text-xs flex items-center gap-1.5 transition cursor-pointer shadow-xs active:scale-95" 
                                    style="background-color: #0d9488; color: #ffffff !important;" 
                                    title="Definir minutagem deste item a partir deste segundo">
                                <i class="fas fa-check text-xs"></i>
                                <span style="color: #ffffff !important; font-weight: 800;">Usar no Corte</span>
                            </button>
                        </div>
                    </div>

                    <!-- Frase Principal com Termo Destacado -->
                    <div class="text-xs font-semibold text-gray-900 leading-snug pl-2 border-l-2 ${m.hasDirectCode ? 'border-purple-500 bg-purple-50' : 'border-gray-300 bg-gray-50'} py-2 px-2.5 rounded-r-lg">
                        ${highlighted}
                    </div>

                    ${(m.prevText || m.nextText) ? `
                        <div class="text-xs text-gray-500 truncate italic pl-2 border-l-2 border-transparent">
                            <span class="font-bold text-gray-400 not-italic">Contexto:</span> 
                            ${m.prevText ? `"${escapeHtml(m.prevText)}" ` : ''}
                            ${m.nextText ? `&rarr; "${escapeHtml(m.nextText)}"` : ''}
                        </div>
                    ` : ''}
                </div>
            `;
        });

        resultsList.innerHTML = html;
    }

    function seekPlayerFromModal(sec) {
        if (!player) {
            alert("Vídeo da live ainda não carregado.");
            return;
        }
        player.currentTime = Math.max(0, parseFloat(sec) - 3);
        player.play().catch(() => {});
    }

    function setModalTimeField(itemId, field, sec) {
        if (!itemId) return;
        let adjustedSec = parseFloat(sec);
        if (field === 'start') {
            adjustedSec = Math.max(0, adjustedSec - 2);
        } else {
            adjustedSec = adjustedSec + 2;
        }

        const formatted = formatTime(adjustedSec);
        const input = document.getElementById(`input-${field}-${itemId}`);
        if (input) {
            input.value = formatted;
            saveItemCutTime(itemId);
            showTranscriptionAppliedAlert(`Campo "${field === 'start' ? 'Início' : 'Fim'}" atualizado para ${formatted} e salvo!`);
        }
    }

    async function applySnippetCutTime(itemId, startSec, endSec, duration = 45) {
        if (!itemId) return;
        const start = Math.max(0, Math.floor(parseFloat(startSec) - 5));
        const end = Math.floor(parseFloat(startSec) + duration);
        const startFormatted = formatTime(start);
        const endFormatted = formatTime(end);

        currentAppliedCutStart = start;
        currentAppliedCutEnd = end;

        const startInput = document.getElementById(`input-start-${itemId}`);
        const endInput = document.getElementById(`input-end-${itemId}`);
        if (startInput) startInput.value = startFormatted;
        if (endInput) endInput.value = endFormatted;

        // Seleciona card ativo
        selectActiveItem(itemId, startFormatted);

        // Salva timestamp no servidor
        await saveItemCutTime(itemId);

        // Posiciona o player no início
        if (player) {
            player.currentTime = start;
            player.pause();
        }

        showTranscriptionAppliedAlert(`Minutagem do item #${currentSearchItemCode} salva com sucesso! (${startFormatted} ➔ ${endFormatted})`);
    }

    function showTranscriptionAppliedAlert(msg) {
        const alertBox = document.getElementById("trans-modal-applied-alert");
        const alertText = document.getElementById("trans-modal-applied-text");
        if (alertBox && alertText) {
            alertText.innerHTML = `<i class="fas fa-check-circle text-green-600 text-sm"></i> ${msg}`;
            alertBox.classList.remove("hidden");
        }
    }

    function previewCurrentAppliedCut() {
        if (currentSearchItemId) {
            previewItemClip(currentSearchItemId);
        }
    }

    function escapeHtml(text) {
        if (!text) return '';
        const map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return String(text).replace(/[&<>"']/g, m => map[m]);
    }

    function escapeRegex(string) {
        if (!string) return '';
        return String(string).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    async function handleVideoUpload(e) {
        e.preventDefault();
        const fileInput = document.getElementById("video-file-input");
        const pathInput = document.getElementById("video-path-manual-input");
        const btn = document.getElementById("btn-submit-upload");

        const formData = new FormData();
        if (fileInput.files.length > 0) {
            formData.append('video_file', fileInput.files[0]);
        }
        if (pathInput.value.trim()) {
            formData.append('video_path_manual', pathInput.value.trim());
        }

        const isLink = /^https?:\/\//i.test(pathInput.value.trim());
        btn.disabled = true;
        btn.innerHTML = isLink 
            ? `<i class="fas fa-spinner fa-spin mr-1"></i> Baixando do link...`
            : `<i class="fas fa-spinner fa-spin mr-1"></i> Salvando...`;

        const progressBox = document.getElementById("upload-progress-box");
        const progressBar = document.getElementById("upload-progress-bar");
        const progressPct = document.getElementById("upload-progress-pct");
        const progressText = document.getElementById("upload-progress-text");
        if (progressBox) progressBox.classList.remove("hidden");
        if (progressText) {
            progressText.textContent = isLink 
                ? "Baixando e processando vídeo do Instagram/Link... (aguarde alguns instantes)"
                : "Enviando arquivo de vídeo...";
        }

        const xhr = new XMLHttpRequest();
        xhr.open('POST', `/admin/lives/${liveId}/cortes/upload-video`, true);
        xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken);
        xhr.setRequestHeader('Accept', 'application/json');

        xhr.upload.onprogress = function(event) {
            if (event.lengthComputable) {
                const percent = Math.round((event.loaded / event.total) * 100);
                if (progressBar) progressBar.style.width = percent + '%';
                if (progressPct) progressPct.textContent = percent + '%';
            }
        };

        xhr.onload = function() {
            try {
                const data = JSON.parse(xhr.responseText);
                if (data.is_async && data.status_url) {
                    // Download em segundo plano iniciado - monitorar progresso
                    pollVideoDownloadProgress(data.status_url);
                    return;
                }
                btn.disabled = false;
                btn.innerHTML = `<i class="fas fa-check mr-1"></i> Salvar Vídeo`;
                if (data.success) {
                    alert(data.message);
                    window.location.reload();
                } else {
                    alert("Erro: " + (data.message || 'Falha ao salvar vídeo'));
                }
            } catch (err) {
                btn.disabled = false;
                btn.innerHTML = `<i class="fas fa-check mr-1"></i> Salvar Vídeo`;
                alert("Resposta inválida do servidor.");
            }
        };

        xhr.onerror = function() {
            btn.disabled = false;
            btn.innerHTML = `<i class="fas fa-check mr-1"></i> Salvar Vídeo`;
            alert("Erro de conexão ao enviar vídeo.");
        };

        xhr.send(formData);
    }

    function pollVideoDownloadProgress(statusUrl) {
        const progressBox = document.getElementById("upload-progress-box");
        const progressBar = document.getElementById("upload-progress-bar");
        const progressPct = document.getElementById("upload-progress-pct");
        const progressText = document.getElementById("upload-progress-text");
        const btn = document.getElementById("btn-submit-upload");

        if (progressBox) progressBox.classList.remove("hidden");

        const timer = setInterval(async () => {
            try {
                const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();

                if (data.status === 'downloading') {
                    const pct = Math.min(99, Math.round(data.progress || 0));
                    if (progressBar) progressBar.style.width = Math.max(5, pct) + '%';
                    if (progressPct) progressPct.textContent = pct + '%';
                    if (progressText) progressText.textContent = data.message || "Baixando vídeo...";

                    // Atualiza Stepper 1 no topo
                    const b1 = document.getElementById("stepper-badge-1");
                    const s1 = document.getElementById("stepper-status-1");
                    if (b1) b1.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
                    if (s1) {
                        s1.innerHTML = `⚡ Baixando ${pct}%`;
                        s1.style.color = '#b45309';
                    }
                } else if (data.status === 'completed') {
                    clearInterval(timer);
                    if (progressBar) progressBar.style.width = '100%';
                    if (progressPct) progressPct.textContent = '100%';
                    if (progressText) progressText.textContent = 'Download concluído! Atualizando player...';
                    setTimeout(() => {
                        alert("✅ " + (data.message || "Vídeo baixado e vinculado com sucesso! Agora você pode avançar para o Passo 2: Transcrever Áudio."));
                        window.location.reload();
                    }, 1000);
                } else if (data.status === 'error') {
                    clearInterval(timer);
                    btn.disabled = false;
                    btn.innerHTML = `<i class="fas fa-check mr-1"></i> Salvar Vídeo`;
                    alert("Erro ao baixar vídeo: " + (data.message || 'Falha desconhecida.'));
                }
            } catch (e) {
                console.warn("Erro ao consultar progresso:", e);
            }
        }, 2500);
    }

    async function promptPasteTranscription() {
        const raw = prompt("Cole o JSON com o array de frases da transcrição:\nEx: [{\"start\": 10.5, \"end\": 15.0, \"text\": \"Olha essa peça...\"}]");
        if (!raw) return;

        try {
            const parsed = JSON.parse(raw);
            const res = await fetch(`/admin/lives/${liveId}/cortes/save-transcription`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ sentences: parsed })
            });
            const data = await res.json();
            if (data.success) {
                alert(data.message);
                window.location.reload();
            } else {
                alert("Erro: " + data.message);
            }
        } catch(e) {
            alert("JSON inválido: " + e.message);
        }
    }

    function toggleAutoProcessModal(show = null) {
        const modal = document.getElementById("modal-auto-process-instagram");
        if (!modal) return;
        const isHidden = modal.classList.contains("hidden") || modal.style.display === 'none';
        const willShow = (show === null) ? isHidden : Boolean(show);
        if (willShow) {
            modal.style.display = 'flex';
            modal.classList.remove("hidden");
            setTimeout(() => {
                const input = document.getElementById("auto-process-url-input");
                if (input) input.focus();
            }, 100);
        } else {
            modal.style.display = 'none';
            modal.classList.add("hidden");
        }
    }

    function sanitizeInstagramUrl(raw) {
        if (!raw) return '';
        let cleaned = String(raw).trim();
        const match = cleaned.match(/https?:\/\/(?:www\.)?instagram\.com\/(reel|p|tv)\/([a-zA-Z0-9_-]+)/i);
        if (match) {
            return `https://www.instagram.com/${match[1]}/${match[2]}/`;
        }
        return cleaned;
    }

    async function pasteClipboardToUrlInput() {
        try {
            const text = await navigator.clipboard.readText();
            if (text) {
                const input = document.getElementById("auto-process-url-input");
                if (input) {
                    input.value = sanitizeInstagramUrl(text);
                    input.focus();
                }
            }
        } catch (e) {
            console.warn("Clipboard access not available or denied:", e);
        }
    }

    function triggerAutoProcess() {
        toggleAutoProcessModal(true);
    }

    function startFullPipelineFromStep1() {
        const input = document.getElementById("video-path-manual-input");
        let videoUrl = input ? sanitizeInstagramUrl(input.value.trim()) : '';
        if (!videoUrl) {
            alert("Por favor, cole o link do vídeo do Instagram para iniciar o processamento completo das Fases 1 a 5.");
            input?.focus();
            return;
        }

        const forceCheck = document.getElementById("force-reprocess-check-step1");
        const force = forceCheck ? forceCheck.checked : true;

        // Fecha o modal do Passo 1
        toggleUploadModal(false);

        // Preenche também o campo do modal auto-process se existir
        const inputAuto = document.getElementById("auto-process-url-input");
        if (inputAuto) inputAuto.value = videoUrl;

        // Dispara a automação completa
        triggerFullAutoPipeline(videoUrl, force);
    }

    async function triggerFullAutoPipeline(videoUrl = null, force = false) {
        if (!videoUrl) {
            const inputUrl = document.getElementById("auto-process-url-input") || document.getElementById("video-path-manual-input");
            videoUrl = inputUrl ? sanitizeInstagramUrl(inputUrl.value.trim()) : '';
        }
        if (!force) {
            const forceCheck = document.getElementById("force-reprocess-check");
            if (forceCheck && forceCheck.checked) force = true;
        }

        const btnStep1 = document.getElementById("btn-auto-process-step1");
        const btnSubmit = document.getElementById("btn-submit-auto-process");
        const btnTop = document.getElementById("btn-auto-process");
        const oldStep1Html = btnStep1 ? btnStep1.innerHTML : '';
        const oldSubmitHtml = btnSubmit ? btnSubmit.innerHTML : '';
        const oldTopHtml = btnTop ? btnTop.innerHTML : '';

        if (btnStep1) {
            btnStep1.disabled = true;
            btnStep1.innerHTML = `<i class="fas fa-spinner fa-spin text-white mr-1"></i> Iniciando Fases 1 a 5...`;
        }
        if (btnSubmit) {
            btnSubmit.disabled = true;
            btnSubmit.innerHTML = `<i class="fas fa-spinner fa-spin text-white mr-1"></i> Iniciando...`;
        }
        if (btnTop) {
            btnTop.disabled = true;
            btnTop.innerHTML = `<i class="fas fa-spinner fa-spin text-white mr-1"></i> Iniciando...`;
        }

        // Exibir banner de progresso imediatamente
        const progressBox = document.getElementById("ai-process-progress-box");
        const progressText = document.getElementById("ai-process-text");
        const progressPct = document.getElementById("ai-process-pct");
        const progressBar = document.getElementById("ai-process-bar");
        if (progressBox) {
            progressBox.classList.remove("hidden");
            if (progressText) progressText.textContent = videoUrl ? "Baixando vídeo da gravação do Instagram (Passo 1)..." : "Iniciando processamento das Fases 1 a 5...";
            if (progressPct) progressPct.textContent = "5%";
            if (progressBar) progressBar.style.width = "5%";
        }

        // Atualiza Stepper 1 imediatamente
        const b1 = document.getElementById("stepper-badge-1");
        const s1 = document.getElementById("stepper-status-1");
        if (b1) { b1.innerHTML = '<i class="fas fa-spinner fa-spin"></i>'; b1.style.backgroundColor = '#d97706'; }
        if (s1) { s1.innerHTML = '⚡ Baixando...'; s1.style.color = '#b45309'; }

        // Fecha o modal auto-process se estiver aberto
        toggleAutoProcessModal(false);

        try {
            const res = await fetch(`/admin/lives/${liveId}/cortes/auto-process`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ 
                    username: 'de_minha_mania',
                    url: videoUrl || undefined,
                    force: force ? true : undefined
                })
            });
            const data = await res.json();
            
            if (btnStep1) {
                btnStep1.disabled = false;
                btnStep1.innerHTML = oldStep1Html;
            }
            if (btnSubmit) {
                btnSubmit.disabled = false;
                btnSubmit.innerHTML = oldSubmitHtml;
            }
            if (btnTop) {
                btnTop.disabled = false;
                btnTop.innerHTML = oldTopHtml;
            }

            if (data.already_completed) {
                if (progressBox) progressBox.classList.add("hidden");
                [1, 2, 3, 4, 5].forEach(step => {
                    const badge = document.getElementById(`stepper-badge-${step}`);
                    const status = document.getElementById(`stepper-status-${step}`);
                    if (badge) {
                        badge.innerHTML = '<i class="fas fa-check text-white"></i>';
                        badge.style.backgroundColor = '#059669';
                    }
                    if (status) {
                        status.innerHTML = '✓ Concluído';
                        status.style.color = '#047857';
                    }
                });

                if (window.Swal) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Tudo já está executado!',
                        html: `<div class="text-sm font-semibold text-gray-800">${data.message}</div>`,
                        confirmButtonText: 'Entendido',
                        confirmButtonColor: '#4f46e5'
                    });
                } else {
                    alert('✅ ' + data.message);
                }
                return;
            }

            if (data.is_async || data.success) {
                if (progressText && data.message) progressText.textContent = data.message;
                startTranscriptionPolling();
            } else {
                if (progressBox) progressBox.classList.add("hidden");
                alert("⚠️ " + (data.message || 'Falha no processamento automático.'));
            }
        } catch(e) {
            if (btnStep1) {
                btnStep1.disabled = false;
                btnStep1.innerHTML = oldStep1Html;
            }
            if (btnSubmit) {
                btnSubmit.disabled = false;
                btnSubmit.innerHTML = oldSubmitHtml;
            }
            if (btnTop) {
                btnTop.disabled = false;
                btnTop.innerHTML = oldTopHtml;
            }
            if (progressBox) progressBox.classList.add("hidden");
            alert("Erro de comunicação ao disparar o processamento: " + e.message);
        }
    }

    async function submitAutoProcess(event) {
        if (event) event.preventDefault();
        const inputUrl = document.getElementById("auto-process-url-input");
        let videoUrl = inputUrl ? sanitizeInstagramUrl(inputUrl.value.trim()) : '';
        triggerFullAutoPipeline(videoUrl);
    }

    // ===== INTEGRAÇÃO YOUTUBE SHORTS =====
    async function uploadCutToYouTube(itemId) {
        const btn = document.getElementById(`btn-yt-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin text-red-600"></i>';
        }

        try {
            const res = await fetch(`{{ url('admin/youtube/upload-cut') }}/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ privacy: 'public' })
            });
            const data = await res.json();

            if (data.success) {
                if (btn) {
                    btn.outerHTML = `
                        <a href="${data.url}" target="_blank" title="Assistir Short no YouTube" class="bg-red-600 hover:bg-red-700 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" style="background-color: #dc2626; color: #ffffff !important;">
                            <i class="fab fa-youtube text-white"></i>
                        </a>
                    `;
                }
                alert("✅ " + data.message + "\nLink: " + data.url);
            } else {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = oldHtml;
                }
                if (data.needs_reconnect || (data.message && (data.message.includes('não conectado') || data.message.includes('token inválido') || data.message.includes('expirou')))) {
                    if (confirm("⚠️ " + (data.message || 'Autorização do YouTube expirada.') + "\n\nDeseja reconectar o canal do YouTube agora?")) {
                        window.location.href = "{{ route('admin.youtube.connect') }}";
                        return;
                    }
                }
                alert("⚠️ " + (data.message || 'Falha no upload para o YouTube.'));
            }
        } catch(e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro ao enviar para o YouTube: " + e.message);
        }
    }

    async function batchUploadToYouTube() {
        const isConnected = {{ !empty($youtubeAccount) ? 'true' : 'false' }};
        if (!isConnected) {
            if (confirm("Você precisa conectar o Canal do YouTube primeiro. Deseja conectar agora?")) {
                window.location.href = "{{ route('admin.youtube.connect') }}";
            }
            return;
        }

        if (!confirm("Deseja publicar automaticamente todas as peças NÃO VENDIDAS no YouTube Shorts?")) {
            return;
        }

        const btn = document.getElementById('btn-youtube-batch');
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin text-white"></i> Publicando...';
        }

        try {
            const res = await fetch(`{{ url('admin/lives/' . $live->id . '/youtube/batch-upload') }}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();

            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.success) {
                alert("🚀 " + data.message);
            } else {
                if (data.needs_reconnect || (data.message && (data.message.includes('não conectado') || data.message.includes('token inválido') || data.message.includes('expirou')))) {
                    if (confirm("⚠️ " + (data.message || 'Autorização do YouTube expirada.') + "\n\nDeseja reconectar o canal do YouTube agora?")) {
                        window.location.href = "{{ route('admin.youtube.connect') }}";
                        return;
                    }
                }
                alert("⚠️ " + (data.message || 'Falha ao iniciar publicação em lote.'));
            }
        } catch(e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro de comunicação: " + e.message);
        }
    }

    function openTikTokWebUploader() {
        window.open('https://www.tiktok.com/creator-center/upload', '_blank');
    }

    async function uploadCutToTikTok(itemId) {
        const btn = document.getElementById(`btn-tiktok-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin text-slate-900"></i>';
        }

        try {
            const resp = await fetch(`/admin/tiktok/prepare-web-upload/${itemId}`);
            const data = await resp.json();

            if (!data.success) {
                alert(data.message || 'Erro ao preparar vídeo para o TikTok.');
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = oldHtml;
                }
                return;
            }

            // 1. Copia legenda automaticamente para a área de transferência
            let copied = false;
            try {
                await navigator.clipboard.writeText(data.caption);
                copied = true;
            } catch(e) {
                console.warn('Clipboard error:', e);
            }

            // 2. Dispara download do arquivo de vídeo local
            const downloadLink = document.createElement('a');
            downloadLink.href = data.video_url;
            downloadLink.download = data.filename || `corte_tiktok_${data.code || itemId}.mp4`;
            downloadLink.target = '_blank';
            document.body.appendChild(downloadLink);
            downloadLink.click();
            document.body.removeChild(downloadLink);

            // 3. Abre a página de upload do TikTok Web no navegador
            window.open(data.upload_url || 'https://www.tiktok.com/creator-center/upload', '_blank');

            // 4. Marca como publicado / enviado
            fetch(`/admin/tiktok/mark-published/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            }).catch(() => {});

            // 5. Atualiza o visual do botão
            if (btn) {
                btn.disabled = false;
                btn.outerHTML = `
                    <a href="https://www.tiktok.com" target="_blank" title="Corte Enviado ao TikTok (Abrir Perfil)" class="bg-slate-900 hover:bg-black text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" style="background-color: #0f172a; color: #ffffff !important;">
                        <i class="fab fa-tiktok text-white"></i>
                        <span class="text-[9px] bg-emerald-600 px-1 py-0.5 rounded font-black text-white">✓</span>
                    </a>
                `;
            }

            alert("🎬 Vídeo baixado e página do TikTok aberta no navegador!\n\n📋 A legenda já foi copiada para sua área de transferência!\n\n👉 Basta arrastar o vídeo para o TikTok e colar a legenda (Ctrl + V) para publicar para todo o público!");
        } catch(e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro ao preparar postagem do TikTok: " + e.message);
        }
    }

    async function batchUploadToTikTok() {
        openTikTokWebUploader();
        alert("🌐 Página do TikTok Creator Center aberta em nova aba!\n\nVocê pode arrastar múltiplos vídeos baixados de uma vez para publicar.");
    }

    async function uploadCutToInstagram(itemId) {
        const isConnected = {{ !empty($instagramAccount) ? 'true' : 'false' }};
        if (!isConnected) {
            if (confirm("Você precisa conectar a conta do Instagram primeiro. Deseja conectar agora?")) {
                window.location.href = "{{ route('admin.instagram.connect') }}";
            }
            return;
        }

        const btn = document.getElementById(`btn-instagram-${itemId}`);
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin text-pink-600"></i>';
        }

        try {
            const res = await fetch(`{{ url('admin/instagram/upload-cut') }}/${itemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();

            if (data.success) {
                if (btn) {
                    btn.outerHTML = `
                        <a href="${data.url || 'https://www.instagram.com'}" target="_blank" title="Reel Publicado no Instagram" class="hover:opacity-95 text-white font-bold p-2 rounded-xl text-xs transition shadow-sm cursor-pointer flex items-center gap-1" style="background: linear-gradient(45deg, #f09433 0%, #e6683c 25%, #dc2743 50%, #cc2366 75%, #bc1888 100%); color: #ffffff !important;">
                            <i class="fab fa-instagram text-white"></i>
                        </a>
                    `;
                }
                alert("🚀 " + data.message);
            } else {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = oldHtml;
                }
                alert("⚠️ " + (data.message || 'Falha no upload para o Instagram.'));
            }
        } catch(e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro ao enviar para o Instagram: " + e.message);
        }
    }

    async function batchUploadToInstagram() {
        const isConnected = {{ !empty($instagramAccount) ? 'true' : 'false' }};
        if (!isConnected) {
            if (confirm("Você precisa conectar a conta do Instagram primeiro. Deseja conectar agora?")) {
                window.location.href = "{{ route('admin.instagram.connect') }}";
            }
            return;
        }

        if (!confirm("Deseja publicar automaticamente todas as peças NÃO VENDIDAS no Instagram Reels?")) {
            return;
        }

        const btn = document.getElementById('btn-instagram-batch');
        const oldHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin text-white"></i> Publicando...';
        }

        try {
            const res = await fetch(`{{ url('admin/lives/' . $live->id . '/instagram/batch-upload') }}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            });
            const data = await res.json();

            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }

            if (data.success) {
                alert("🚀 " + data.message);
                window.location.reload();
            } else {
                alert("⚠️ " + (data.message || 'Falha ao iniciar publicação em lote no Instagram.'));
            }
        } catch(e) {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = oldHtml;
            }
            alert("Erro de comunicação: " + e.message);
        }
    }

    // ========================================================
    // AUTO-RECUPERAÇÃO DE ESTADO AO RECARREGAR A PÁGINA
    // ========================================================
    document.addEventListener("DOMContentLoaded", async () => {
        // 1. Verifica se há download de vídeo em andamento no Passo 1
        try {
            const dlRes = await fetch(`/admin/lives/${liveId}/cortes/video-download-status`, { headers: { 'Accept': 'application/json' } });
            if (dlRes.ok) {
                const dlData = await dlRes.json();
                if (dlData.status === 'downloading') {
                    const b1 = document.getElementById("stepper-badge-1");
                    const s1 = document.getElementById("stepper-status-1");
                    if (b1) b1.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
                    if (s1) {
                        s1.innerHTML = `⚡ Baixando ${Math.round(dlData.progress || 0)}%`;
                        s1.style.color = '#b45309';
                    }
                    pollVideoDownloadProgress(`/admin/lives/${liveId}/cortes/video-download-status`);
                }
            }
        } catch (e) {
            console.warn("Verificação de download falhou:", e);
        }

        // 2. Verifica se há transcrição (Passo 2) ou minutagem (Passo 3) rodando em background
        try {
            const transRes = await fetch(`/admin/lives/${liveId}/cortes/transcribe-status`, { headers: { 'Accept': 'application/json' } });
            if (transRes.ok) {
                const transData = await transRes.json();
                if (transData.status === 'processing') {
                    startTranscriptionPolling();
                }
            }
        } catch (e) {
            console.warn("Verificação de IA falhou:", e);
        }

        // 3. Atalho global de tecla Escape para fechar qualquer modal aberto
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeCutAuditModal();
                closeTranscriptionSearchModal();
                toggleTranscriptionModal(false);
                toggleUploadModal(false);
                toggleStep2Modal(false);
                toggleStep3Modal(false);
                toggleStep4Modal(false);
                toggleAutoProcessModal(false);
            }
        });
    });

    // =========================================================================
    // AUDITORIA CORTE x ITEM & CONFERÊNCIA VISUAL RÁPIDA
    // =========================================================================
    const auditItemsState = @json($liveItems->values());
    let auditGridFilter = 'all';
    let auditGridLimit = 48;

    function openCutAuditModal(initialFilter) {
        const modal = document.getElementById('cut-audit-modal');
        if (!modal) return;
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        const f = (initialFilter === 'issues') ? 'mismatch' : (initialFilter || 'all');
        setAuditGridFilter(f);
    }

    function closeCutAuditModal() {
        const modal = document.getElementById('cut-audit-modal');
        if (!modal) return;
        modal.style.display = 'none';
        document.body.style.overflow = '';
    }

    function setAuditGridFilter(filter) {
        auditGridFilter = (filter === 'issues') ? 'mismatch' : (filter || 'all');
        auditGridLimit = 48;
        document.querySelectorAll('.audit-grid-filter-btn').forEach(btn => {
            const f = btn.getAttribute('data-grid-filter');
            if (f === auditGridFilter) {
                btn.style.backgroundColor = '#111827';
                btn.style.color = '#ffffff';
            } else if (f === 'mismatch') {
                btn.style.backgroundColor = '#fee2e2';
                btn.style.color = '#991b1b';
            } else if (f === 'warning') {
                btn.style.backgroundColor = '#fef3c7';
                btn.style.color = '#92400e';
            } else if (f === 'ok') {
                btn.style.backgroundColor = '#dcfce7';
                btn.style.color = '#166534';
            } else {
                btn.style.backgroundColor = '#f3f4f6';
                btn.style.color = '#374151';
            }
        });
        renderAuditVisualGrid();
    }

    function loadMoreAuditCards() {
        auditGridLimit += 48;
        renderAuditVisualGrid();
    }

    function escapeHtmlAudit(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function renderAuditVisualGrid() {
        const grid = document.getElementById('audit-visual-grid');
        if (!grid) return;

        // Atualiza contadores das abas do modal
        let cAll = auditItemsState.length, cBad = 0, cWarn = 0, cOk = 0, cPend = 0;
        auditItemsState.forEach(it => {
            const st = it.audit_status || '';
            if (st === 'mismatch' || st === 'rejected') cBad++;
            else if (st === 'warning') cWarn++;
            else if (st === 'ok' || st === 'approved') cOk++;
            else cPend++;
        });
        const setTxt = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
        setTxt('grid-cnt-all', cAll);
        setTxt('grid-cnt-mismatch', cBad);
        setTxt('grid-cnt-warning', cWarn);
        setTxt('grid-cnt-ok', cOk);
        setTxt('grid-cnt-pending', cPend);

        const filtered = auditItemsState.filter(it => {
            const st = it.audit_status || '';
            if (auditGridFilter === 'mismatch') return st === 'mismatch' || st === 'rejected';
            if (auditGridFilter === 'warning') return st === 'warning';
            if (auditGridFilter === 'ok') return st === 'ok' || st === 'approved';
            if (auditGridFilter === 'pending') return !st;
            return true;
        });

        const loadMoreWrap = document.getElementById('audit-load-more-wrap');

        if (filtered.length === 0) {
            grid.innerHTML = '<div style="grid-column: 1 / -1; background-color: #ffffff; border-radius: 14px; border: 1px solid #e5e7eb; padding: 36px; text-align: center; font-size: 14px; font-weight: 700; color: #4b5563;">Nenhum item encontrado neste filtro.</div>';
            if (loadMoreWrap) loadMoreWrap.style.display = 'none';
            return;
        }

        const visible = filtered.slice(0, auditGridLimit);
        if (loadMoreWrap) {
            if (filtered.length > auditGridLimit) {
                loadMoreWrap.style.display = 'block';
                const rem = filtered.length - auditGridLimit;
                loadMoreWrap.querySelector('button').textContent = `Carregar mais itens (restam ${rem})`;
            } else {
                loadMoreWrap.style.display = 'none';
            }
        }

        grid.innerHTML = visible.map(it => {
            const st = it.audit_status || '';
            const isBad = st === 'mismatch' || st === 'rejected';
            const isWarn = st === 'warning';

            let borderColor = '#d1d5db';
            let statusBadge = '<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #e5e7eb; color: #1f2937;">Pendente</span>';
            if (st === 'approved') {
                borderColor = '#16a34a';
                statusBadge = '<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #15803d; color: #ffffff;">✅ Aprovado Loja</span>';
            } else if (st === 'ok') {
                borderColor = '#22c55e';
                statusBadge = `<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #16a34a; color: #ffffff;">✅ OK (${it.audit_score ?? 90}%)</span>`;
            } else if (isWarn) {
                borderColor = '#f59e0b';
                statusBadge = `<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #fef3c7; color: #92400e; border: 1px solid #f59e0b;">⚠️ Conferir (${it.audit_score ?? 50}%)</span>`;
            } else if (st === 'rejected') {
                borderColor = '#dc2626';
                statusBadge = '<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #dc2626; color: #ffffff;">🚫 Removido da Loja</span>';
            } else if (st === 'mismatch') {
                borderColor = '#dc2626';
                statusBadge = '<span style="padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #dc2626; color: #ffffff;">❌ Vídeo Errado!</span>';
            }

            const thumbUrl = (it.thumbnail_candidates && it.thumbnail_candidates.length > 0)
                ? (it.thumbnail_candidates[1]?.url || it.thumbnail_candidates[0]?.url || it.item_image)
                : it.item_image;

            const detailsLine = [
                it.item_tamanho ? ('Tam ' + it.item_tamanho) : '',
                it.item_marca || '',
                it.item_cor || '',
                'R$ ' + (it.item_price || '0,00')
            ].filter(Boolean).join(' • ');

            const snippetShort = it.transcription_snippet ? String(it.transcription_snippet).slice(0, 140) : 'Sem transcrição neste trecho.';
            const timeRangeLabel = (it.cut_start_formatted && it.cut_end_formatted)
                ? `<span style="padding: 3px 7px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: rgba(17,24,39,0.85); color: #ffffff; font-family: monospace;">⏱ ${escapeHtmlAudit(it.cut_start_formatted)} ➔ ${escapeHtmlAudit(it.cut_end_formatted)}</span>`
                : '';
            const videoLinkBtn = it.video_cut_url
                ? `<a href="${escapeHtmlAudit(it.video_cut_url)}" target="_blank" style="padding: 4px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; background-color: rgba(0,0,0,0.82); color: #ffffff !important; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;"><i class="fas fa-play"></i> Ver Vídeo</a>`
                : '';

            const reasonBoxStyle = isBad
                ? 'background-color: #fef2f2; color: #991b1b; border: 1px solid #fecaca;'
                : (isWarn
                    ? 'background-color: #fffbeb; color: #92400e; border: 1px solid #fde68a;'
                    : 'background-color: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0;');

            const showRecutRow = isBad || isWarn || !it.video_cut_url;

            return `
                <div style="background-color: #ffffff; border-radius: 14px; border: 2px solid ${borderColor}; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.06); display: flex; flex-direction: column;">
                    <div style="position: relative; width: 100%; height: 220px; background-color: #111827; overflow: hidden; flex-shrink: 0;">
                        <img src="${escapeHtmlAudit(thumbUrl)}" loading="lazy" alt="#${escapeHtmlAudit(it.codigo_live)}" style="width: 100%; height: 100%; object-fit: contain; display: block; background-color: #111827;" onerror="this.src='https://placehold.co/400x300?text=Sem+Thumbnail'">
                        <div style="position: absolute; top: 8px; left: 8px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <span style="padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 900; background-color: #4f46e5; color: #ffffff;">#${escapeHtmlAudit(it.codigo_live)}</span>
                            ${statusBadge}
                            ${!it.has_thumbnail && it.video_cut_status !== 'sold_cleaned' && st !== 'rejected' ? '<span style="padding: 3px 7px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #dc2626; color: #ffffff;">🖼️ Sem Capa</span>' : ''}
                            ${it.video_cut_status === 'pending' ? '<span style="padding: 3px 7px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #d97706; color: #ffffff;">✂️ Re-fatiar</span>' : ''}
                            ${it.audit_method === 'ai_vision' ? '<span style="padding: 3px 7px; border-radius: 6px; font-size: 10px; font-weight: 800; background-color: #312e81; color: #ffffff;">👁️ IA</span>' : ''}
                        </div>
                        <div style="position: absolute; bottom: 8px; left: 8px;">${timeRangeLabel}</div>
                        <div style="position: absolute; bottom: 8px; right: 8px;">${videoLinkBtn}</div>
                    </div>
                    <div style="padding: 12px 14px; flex: 1; display: flex; flex-direction: column; justify-content: space-between; gap: 10px;">
                        <div>
                            <div style="font-size: 10px; font-weight: 800; text-transform: uppercase; color: #6b7280; letter-spacing: 0.04em;">Item Cadastrado</div>
                            <h4 style="margin: 2px 0 0 0; font-size: 13px; font-weight: 800; color: #111827; line-height: 1.3;">${escapeHtmlAudit(it.item_name)}</h4>
                            <p style="margin: 3px 0 0 0; font-size: 12px; font-weight: 700; color: #374151;">${escapeHtmlAudit(detailsLine)}</p>
                            ${it.audit_reason ? `<div style="margin-top: 8px; padding: 7px 9px; border-radius: 8px; font-size: 11px; font-weight: 700; line-height: 1.35; ${reasonBoxStyle}">${escapeHtmlAudit(it.audit_reason)}</div>` : ''}
                            <div style="margin-top: 8px; font-size: 10px; font-weight: 800; text-transform: uppercase; color: #6b7280;">Fala no vídeo:</div>
                            <p style="margin: 2px 0 0 0; font-size: 11px; color: #4b5563; font-style: italic; line-height: 1.35;">"${escapeHtmlAudit(snippetShort)}"</p>
                        </div>
                        <div style="padding-top: 10px; border-top: 1px solid #f3f4f6;">
                            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px;">
                                <button type="button" onclick="saveCutAuditDecision(${it.live_item_id}, 'approve')" style="padding: 7px 6px; border-radius: 8px; font-size: 11px; font-weight: 800; cursor: pointer; border: none; background-color: #15803d; color: #ffffff !important;">
                                    ✓ Bateu
                                </button>
                                <button type="button" onclick="saveCutAuditDecision(${it.live_item_id}, 'reject')" title="Excluir este corte e deixar o item sem vídeo (remove da Loja)" style="padding: 7px 6px; border-radius: 8px; font-size: 11px; font-weight: 800; cursor: pointer; border: none; background-color: #dc2626; color: #ffffff !important;">
                                    ✕ Errado
                                </button>
                                <button type="button" onclick="runSingleVisionAudit(${it.live_item_id}, this)" style="padding: 7px 6px; border-radius: 8px; font-size: 11px; font-weight: 800; cursor: pointer; border: none; background-color: #4f46e5; color: #ffffff !important;">
                                    👁️ Foto IA
                                </button>
                            </div>
                            ${showRecutRow ? `
                            <div style="display: grid; grid-template-columns: 1fr auto; gap: 6px; margin-top: 6px;">
                                <button type="button" onclick="redoSingleCutFromAudit(${it.live_item_id}, this)"
                                        title="Localizar automaticamente o trecho certo do item #${escapeHtmlAudit(it.codigo_live)} na live, re-fatiar com FFmpeg e validar a foto com IA"
                                        style="padding: 7px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; cursor: pointer; border: none; background-color: #d97706; color: #ffffff !important; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                                    <i class="fas fa-scissors"></i> <span>Refazer Corte #${escapeHtmlAudit(it.codigo_live)}</span>
                                </button>
                                <button type="button" onclick="jumpToItemEditorFromAudit(${it.live_item_id})"
                                        title="Fechar modal e abrir busca na transcrição / ajuste manual deste item"
                                        style="padding: 7px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; cursor: pointer; border: 1px solid #d1d5db; background-color: #f9fafb; color: #1f2937; display: inline-flex; align-items: center; justify-content: center; gap: 4px;">
                                    <i class="fas fa-sliders-h"></i> <span>Manual</span>
                                </button>
                            </div>` : ''}
                        </div>
                    </div>
                </div>
            `;
        }).join('');
    }

    function applyAuditResultToCard(liveItemId, auditData) {
        const st = auditData.status || auditData.audit_status || '';
        const score = auditData.score ?? auditData.audit_score ?? null;
        const reason = auditData.reason || auditData.audit_reason || '';

        const stateItem = auditItemsState.find(i => Number(i.live_item_id) === Number(liveItemId));
        if (stateItem) {
            stateItem.audit_status = st;
            stateItem.audit_score = score;
            stateItem.audit_reason = reason;
            if (auditData.detected_code) stateItem.audit_detected_code = auditData.detected_code;
            if (auditData.method || auditData.audit_method) stateItem.audit_method = auditData.method || auditData.audit_method;
        }

        const card = document.getElementById(`item-card-${liveItemId}`);
        const badge = document.getElementById(`badge-audit-${liveItemId}`);
        const reasonBox = document.getElementById(`audit-reason-${liveItemId}`);
        const btnApprove = document.getElementById(`btn-audit-approve-${liveItemId}`);

        if (card) {
            card.setAttribute('data-audit-status', st);
            card.classList.remove('border-red-500', 'bg-red-50/40');
            if (st === 'mismatch' || st === 'rejected') {
                card.classList.add('border-red-500');
                card.style.backgroundColor = '#fef2f2';
            } else {
                card.style.backgroundColor = '';
            }
        }

        if (btnApprove) {
            if (st === 'approved') {
                btnApprove.style.cssText = 'background-color: #dcfce7; color: #14532d !important; border: 1px solid #86efac;';
                btnApprove.innerHTML = '<i class="fas fa-check-double"></i><span>Bateu</span>';
                btnApprove.title = 'Corte já aprovado para a Loja (clique para revalidar vínculo de vídeo/capa)';
            } else {
                btnApprove.style.cssText = 'background-color: #15803d; color: #ffffff !important; border: 1px solid #166534;';
                btnApprove.innerHTML = '<i class="fas fa-check"></i><span>Bateu</span>';
                btnApprove.title = 'Bateu — confirmar que o corte corresponde à peça e liberar na Loja Online';
            }
        }

        if (badge) {
            badge.classList.remove('hidden');
            if (st === 'approved') {
                badge.style.cssText = 'background-color: #15803d; color: #ffffff !important;';
                badge.innerHTML = '<i class="fas fa-check-double"></i> Aprovado Loja';
            } else if (st === 'ok') {
                badge.style.cssText = 'background-color: #15803d; color: #ffffff !important;';
                badge.innerHTML = `<i class="fas fa-check-circle"></i> Corte OK ${score !== null ? '(' + score + '%)' : ''}`;
            } else if (st === 'warning') {
                badge.style.cssText = 'background-color: #fef3c7; color: #92400e; border: 1px solid #f59e0b;';
                badge.innerHTML = `<i class="fas fa-exclamation-triangle"></i> Conferir ${score !== null ? '(' + score + '%)' : ''}`;
            } else if (st === 'rejected') {
                badge.style.cssText = 'background-color: #dc2626; color: #ffffff !important;';
                badge.innerHTML = '<i class="fas fa-ban"></i> Removido da Loja';
            } else if (st === 'mismatch') {
                badge.style.cssText = 'background-color: #dc2626; color: #ffffff !important;';
                badge.innerHTML = '<i class="fas fa-times-circle"></i> Incompatível!';
            }
        }

        if (reasonBox) {
            if ((st === 'mismatch' || st === 'rejected' || st === 'warning') && reason) {
                reasonBox.textContent = reason;
                reasonBox.classList.remove('hidden');
                reasonBox.style.cssText = 'font-size: 11px; font-weight: 700; ' + ((st === 'mismatch' || st === 'rejected')
                    ? 'background-color: #fee2e2; color: #991b1b; border: 1px solid #fecaca;'
                    : 'background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;');
            } else {
                reasonBox.classList.add('hidden');
            }
        }

        updateAuditCountersUI();
    }

    function updateAuditCountersUI() {
        let badCount = 0;
        let warnCount = 0;
        auditItemsState.forEach(it => {
            if (it.audit_status === 'mismatch' || it.audit_status === 'rejected') badCount++;
            else if (it.audit_status === 'warning') warnCount++;
        });
        const pill = document.getElementById('header-audit-mismatch-pill');
        if (pill) {
            pill.textContent = badCount;
            pill.classList.toggle('hidden', badCount === 0);
        }
        const tabCount = document.getElementById('tab-audit-issues-count');
        if (tabCount) tabCount.textContent = badCount + warnCount;
    }

    function updateCascadeDriftBanner(drift) {
        if (!drift) return;
        const banner = document.getElementById('cascade-drift-alert');
        if (!banner) return;

        if (drift.has_cascade_drift && drift.first_bad_code) {
            document.getElementById('cascade-drift-text').textContent = drift.summary;
            document.getElementById('cascade-code-label-1').textContent = drift.first_bad_code;
            document.getElementById('cascade-code-label-2').textContent = drift.first_bad_code;
            document.getElementById('btn-cascade-unlink').setAttribute('data-start-code', drift.first_bad_code);
            document.getElementById('btn-cascade-reminute').setAttribute('data-start-code', drift.first_bad_code);
            const inputCode = document.getElementById('audit-unlink-from-code');
            if (inputCode) inputCode.value = drift.first_bad_code;
            banner.classList.remove('hidden');
        } else {
            banner.classList.add('hidden');
        }
    }

    function setAuditModalFeedback(text, tone) {
        const fb = document.getElementById('audit-modal-feedback');
        if (!fb) return;
        fb.textContent = text || '';
        if (!text) {
            fb.style.cssText = 'font-size: 12px; font-weight: 700; color: #1f2937;';
            return;
        }
        if (tone === 'error') {
            fb.style.cssText = 'font-size: 12px; font-weight: 800; color: #991b1b; background-color: #fee2e2; border: 1px solid #fca5a5; padding: 5px 10px; border-radius: 8px;';
        } else if (tone === 'success') {
            fb.style.cssText = 'font-size: 12px; font-weight: 800; color: #166534; background-color: #dcfce7; border: 1px solid #86efac; padding: 5px 10px; border-radius: 8px;';
        } else if (tone === 'info') {
            fb.style.cssText = 'font-size: 12px; font-weight: 800; color: #1e3a8a; background-color: #dbeafe; border: 1px solid #93c5fd; padding: 5px 10px; border-radius: 8px;';
        } else {
            fb.style.cssText = 'font-size: 12px; font-weight: 700; color: #1f2937;';
        }
    }

    async function runBatchCutAudit(useVision) {
        const btn = document.getElementById(useVision ? 'btn-run-vision-audit' : 'btn-run-fast-audit');
        const prevHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Auditando...</span>';
        }
        setAuditModalFeedback(
            useVision ? '👁️ Enviando thumbnails em lotes para o Gemini Vision (aguarde ~20-40s)...' : '⚡ Auditando todos os cortes da live...',
            'info'
        );

        const startCode = document.getElementById('global-start-code')?.value || '';

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/audit-batch`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({
                    use_vision: !!useVision,
                    only_suspicious: !!useVision,
                    start_code: startCode || null
                })
            });
            const data = await resp.json();
            if (resp.ok && data.success) {
                if (data.results) {
                    Object.entries(data.results).forEach(([id, res]) => applyAuditResultToCard(id, res));
                }
                if (data.drift) {
                    updateCascadeDriftBanner(data.drift);
                }
                const tone = (data.vision_error && Number(data.vision_analyzed || 0) === 0)
                    ? 'error'
                    : (useVision && Number(data.vision_analyzed || 0) > 0 ? 'success' : 'neutral');
                setAuditModalFeedback(data.message || 'Auditoria concluída!', tone);
                renderAuditVisualGrid();
                applyItemCardFilters();
            } else {
                setAuditModalFeedback(data.message || 'Falha ao executar auditoria.', 'error');
            }
        } catch (err) {
            setAuditModalFeedback('Erro de conexão durante a auditoria.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = prevHtml;
            }
        }
    }

    async function batchGenerateMissingThumbnails(btnEl = null) {
        const startCode = document.getElementById('global-start-code')?.value || '';
        const scopeLabel = startCode ? `a partir do código #${startCode}` : 'de toda a live';
        if (!confirm(`Gerar e vincular automaticamente as 3 Miniaturas IA para todos os cortes sem capa ou com capa desatualizada (${scopeLabel})?\n\n(Obs.: isso corrige as capas em poucos segundos. Se houver vídeos marcados como "Re-fatiar (Passo 4)", rode também o Passo 4 para atualizar os arquivos MP4.)`)) {
            return;
        }

        const prevHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Gerando capas em lote...</span>';
        }
        setAuditModalFeedback('🖼️ Extraindo 3 Miniaturas IA e vinculando capas em lote (aguarde alguns segundos)...', 'info');

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/batch-thumbnails`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({
                    mode: 'missing_or_stale',
                    start_code: startCode || null
                })
            });
            const data = await resp.json();
            if (resp.ok && data.success) {
                setAuditModalFeedback(data.message || 'Capas geradas com sucesso!', 'success');
                alert(data.message || 'Capas geradas com sucesso!');
                if (Number(data.generated_count || 0) > 0) {
                    window.location.reload();
                }
            } else {
                setAuditModalFeedback(data.message || 'Falha ao gerar capas em lote.', 'error');
                alert(data.message || 'Falha ao gerar capas em lote.');
            }
        } catch (err) {
            setAuditModalFeedback('Erro de conexão ao gerar capas em lote.', 'error');
            alert('Erro de conexão ao gerar capas em lote.');
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = prevHtml;
            }
        }
    }

    async function runSingleVisionAudit(liveItemId, btnEl) {
        const prevHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        }
        setAuditModalFeedback('👁️ Analisando foto com Gemini Vision...', 'info');
        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/audit-item/${liveItemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ use_vision: true })
            });
            const data = await resp.json();
            if (resp.ok && data.success && data.audit) {
                applyAuditResultToCard(liveItemId, data.audit);
                renderAuditVisualGrid();
                setAuditModalFeedback(data.message || '👁️ Foto analisada com sucesso!', 'success');
            } else {
                setAuditModalFeedback(data.message || 'Não foi possível auditar este item.', 'error');
                alert(data.message || 'Não foi possível auditar este item.');
            }
        } catch (err) {
            setAuditModalFeedback('Erro de conexão ao chamar Visão IA.', 'error');
            alert('Erro de conexão ao chamar Visão IA.');
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = prevHtml;
            }
        }
    }

    function showCutAuditToast(message, tone = 'success') {
        let toast = document.getElementById('cut-audit-floating-toast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'cut-audit-floating-toast';
            toast.style.cssText = 'position: fixed; bottom: 20px; right: 20px; z-index: 10000; max-width: 380px; padding: 11px 16px; border-radius: 12px; font-size: 12px; font-weight: 800; box-shadow: 0 12px 30px rgba(0,0,0,0.22); transition: opacity 0.2s ease, transform 0.2s ease; pointer-events: none;';
            document.body.appendChild(toast);
        }
        if (tone === 'error') {
            toast.style.backgroundColor = '#b91c1c';
            toast.style.color = '#ffffff';
            toast.style.border = '1px solid #991b1b';
        } else {
            toast.style.backgroundColor = '#15803d';
            toast.style.color = '#ffffff';
            toast.style.border = '1px solid #166534';
        }
        toast.textContent = message;
        toast.style.opacity = '1';
        toast.style.transform = 'translateY(0)';
        clearTimeout(window.__cutAuditToastTimer);
        window.__cutAuditToastTimer = setTimeout(() => {
            if (toast) {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(8px)';
            }
        }, 3200);
    }

    async function saveCutAuditDecision(liveItemId, decision, btnEl = null) {
        const prevHtml = btnEl ? btnEl.innerHTML : '';
        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        }
        let succeeded = false;
        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/audit-decision/${liveItemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ decision })
            });
            const data = await resp.json();
            if (resp.ok && data.success) {
                succeeded = true;
                if (decision === 'reject' && data.cut_deleted) {
                    const stateItem = auditItemsState.find(i => Number(i.live_item_id) === Number(liveItemId));
                    if (stateItem) {
                        stateItem.video_cut_url = null;
                        stateItem.video_cut_status = 'none';
                        stateItem.thumbnail_candidates = [];
                        stateItem.cut_start_sec = null;
                        stateItem.cut_end_sec = null;
                        stateItem.cut_start_formatted = '';
                        stateItem.cut_end_formatted = '';
                        stateItem.transcription_snippet = '';
                        stateItem.item_image = data.item_image || 'https://placehold.co/400x300?text=Sem+Video';
                    }

                    const cardEl = document.getElementById(`item-card-${liveItemId}`);
                    if (cardEl) {
                        cardEl.setAttribute('data-has-cut', '0');
                        cardEl.setAttribute('data-is-rendered', '0');
                        cardEl.setAttribute('data-is-edited', '0');
                        const vidLink = cardEl.querySelector('a[title="Assistir / Baixar Vídeo Cortado"]');
                        if (vidLink) vidLink.remove();
                    }
                    const inpStart = document.getElementById(`input-start-${liveItemId}`);
                    const inpEnd = document.getElementById(`input-end-${liveItemId}`);
                    if (inpStart) inpStart.value = '';
                    if (inpEnd) inpEnd.value = '';
                }

                applyAuditResultToCard(liveItemId, {
                    status: data.audit_status,
                    score: data.audit_score,
                    reason: data.message,
                    method: 'human'
                });
                setAuditModalFeedback(data.message, decision === 'approve' ? 'success' : 'error');
                renderAuditVisualGrid();
                applyItemCardFilters();

                const auditModalEl = document.getElementById('cut-audit-modal');
                if (!auditModalEl || auditModalEl.style.display === 'none' || auditModalEl.style.display === '') {
                    showCutAuditToast(
                        decision === 'approve' ? `✓ ${data.message}` : data.message,
                        decision === 'approve' ? 'success' : 'error'
                    );
                }
            } else {
                alert(data.message || 'Falha ao salvar decisão.');
            }
        } catch (err) {
            alert('Erro de conexão ao salvar decisão.');
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                if (!succeeded || btnEl.id !== `btn-audit-approve-${liveItemId}`) {
                    btnEl.innerHTML = prevHtml;
                }
            }
        }
    }

    async function unlinkCutsFromStoreBatch(mode, startCode) {
        if (mode === 'from_code' && (!startCode || isNaN(parseInt(startCode, 10)))) {
            alert('Informe o número do código inicial (ex: 311).');
            return;
        }
        const msgConfirm = mode === 'from_code'
            ? `Remover vídeos e capas da live da Loja Online para TODOS os itens a partir do código #${startCode}?\n\n(Os cortes continuam salvos aqui para você corrigir e re-fatiar depois; fotos reais de estúdio NÃO são apagadas.)`
            : 'Remover da Loja Online os vídeos/capas de TODOS os cortes marcados como Incompatíveis ou Reprovados?';

        if (!confirm(msgConfirm)) return;

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/unlink-from-store`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({
                    mode: mode,
                    start_code: mode === 'from_code' ? parseInt(startCode, 10) : null
                })
            });
            const data = await resp.json();
            if (resp.ok && data.success) {
                alert(data.message);
                window.location.reload();
            } else {
                alert(data.message || 'Não foi possível desvincular.');
            }
        } catch (err) {
            alert('Erro de conexão ao desvincular da Loja.');
        }
    }

    async function redoSingleCutFromAudit(liveItemId, btnEl) {
        const stateItem = auditItemsState.find(i => Number(i.live_item_id) === Number(liveItemId));
        const codeLabel = stateItem ? `#${stateItem.codigo_live}` : `ID ${liveItemId}`;
        const prevHtml = btnEl ? btnEl.innerHTML : '';

        if (btnEl) {
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Refazendo...</span>';
        }
        setAuditModalFeedback(`✂️ Localizando ${codeLabel} na live, re-fatiando com FFmpeg e conferindo a nova foto com IA (~10-20s)...`, 'info');

        try {
            const resp = await fetch(`/admin/lives/${liveId}/cortes/redo-single/${liveItemId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({})
            });
            const data = await resp.json();

            if (resp.ok && data.success) {
                if (stateItem) {
                    if (data.video_cut_url) stateItem.video_cut_url = data.video_cut_url;
                    if (data.thumbnail_candidates && data.thumbnail_candidates.length > 0) {
                        stateItem.thumbnail_candidates = data.thumbnail_candidates;
                    }
                    if (typeof data.transcription_snippet === 'string') {
                        stateItem.transcription_snippet = data.transcription_snippet;
                    }
                    if (data.cut_start_formatted) stateItem.cut_start_formatted = data.cut_start_formatted;
                    if (data.cut_end_formatted) stateItem.cut_end_formatted = data.cut_end_formatted;
                }

                // Atualiza os inputs de Início e Fim no card principal da página também
                const inpStart = document.getElementById(`input-start-${liveItemId}`);
                const inpEnd = document.getElementById(`input-end-${liveItemId}`);
                if (inpStart && data.cut_start_formatted) inpStart.value = data.cut_start_formatted;
                if (inpEnd && data.cut_end_formatted) inpEnd.value = data.cut_end_formatted;

                if (data.audit) {
                    applyAuditResultToCard(liveItemId, data.audit);
                }
                const tone = (data.audit && data.audit.status === 'ok') ? 'success' : 'info';
                setAuditModalFeedback(data.message || `Corte ${codeLabel} refeito!`, tone);
                renderAuditVisualGrid();
                applyItemCardFilters();
                const auditModalEl = document.getElementById('cut-audit-modal');
                if (!auditModalEl || auditModalEl.style.display === 'none') {
                    alert(data.message || `Corte ${codeLabel} refeito!`);
                }
            } else if (data.not_found) {
                setAuditModalFeedback(data.message || `Item ${codeLabel} não localizado automaticamente.`, 'error');
                if (confirm(`${data.message}\n\nDeseja abrir a busca na transcrição / ajuste manual para o item ${codeLabel} agora?`)) {
                    jumpToItemEditorFromAudit(liveItemId);
                }
            } else {
                setAuditModalFeedback(data.message || `Falha ao refazer corte ${codeLabel}.`, 'error');
                alert(data.message || `Falha ao refazer corte ${codeLabel}.`);
            }
        } catch (err) {
            setAuditModalFeedback(`Erro de conexão ao refazer corte ${codeLabel}.`, 'error');
            alert(`Erro de conexão ao refazer corte ${codeLabel}.`);
        } finally {
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = prevHtml;
            }
        }
    }

    function jumpToItemEditorFromAudit(liveItemId) {
        const it = auditItemsState.find(i => Number(i.live_item_id) === Number(liveItemId));
        closeCutAuditModal();
        if (typeof setItemsFilter === 'function') {
            setItemsFilter('all');
        }
        const card = document.getElementById(`item-card-${liveItemId}`);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.outline = '3px solid #d97706';
            setTimeout(() => { card.style.outline = ''; }, 3000);
        }
        if (it && typeof openTranscriptionSearchModal === 'function') {
            openTranscriptionSearchModal(liveItemId, it.codigo_live, it.item_name, it.item_codigo || '');
        }
    }

    function jumpToCascadeFix(startCode) {
        const inp = document.getElementById('global-start-code');
        if (inp && startCode) {
            inp.value = startCode;
        }
        const step3Inp = document.getElementById('step3-start-code');
        if (step3Inp && startCode) {
            step3Inp.value = startCode;
        }
        const fromCodeRadio = document.querySelector('input[name="step3_mode"][value="from_code"]');
        if (fromCodeRadio && startCode) {
            fromCodeRadio.checked = true;
            fromCodeRadio.dispatchEvent(new Event('change'));
        }
        closeCutAuditModal();
        if (typeof openStep3Modal === 'function') {
            openStep3Modal();
        }
    }
</script>
@endpush
@endsection
