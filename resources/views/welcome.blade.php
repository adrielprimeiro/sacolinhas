<!DOCTYPE html>
<html lang="pt-BR" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Minha Mania Brechó — Loja Online &amp; Live Shopping</title>
    <meta name="description" content="Garimpe peças únicas selecionadas em vídeo e foto no Minha Mania Brechó. Filtre pelo seu tamanho, acompanhe as lives e junte tudo na sua sacolinha por até 30 dias pagando 1 frete só!">

    @php
        $ogImg = asset('android-chrome-512x512.png');
        if (!empty($featuredItems) && $featuredItems->isNotEmpty()) {
            $firstFeatured = $featuredItems->first();
            $firstImgMedia = $firstFeatured->medias?->where('media_type', 'image')->first();
            $firstVidMedia = $firstFeatured->medias?->where('media_type', 'video')->first();
            $rawPath = $firstImgMedia?->thumbnail_url ?: $firstImgMedia?->url ?: $firstVidMedia?->thumbnail_url ?: $firstFeatured->image;
            if ($rawPath) {
                $ogImg = str_starts_with($rawPath, 'http') ? $rawPath : url(\Illuminate\Support\Facades\Storage::url($rawPath));
            }
        }
        $isLoggedIn = auth()->check();
    @endphp

    <!-- Open Graph / WhatsApp / Redes Sociais -->
    <meta property="og:type" content="website">
    <meta property="og:locale" content="pt_BR">
    <meta property="og:site_name" content="Minha Mania Brechó">
    <meta property="og:title" content="Minha Mania Brechó — Peças Únicas em Vídeo &amp; Sacolinha de 30 Dias">
    <meta property="og:description" content="Garimpe roupas selecionadas em vídeo e foto pelo seu tamanho e junte na mesma sacolinha das lives por até 30 dias para pagar 1 frete só!">
    <meta property="og:url" content="{{ url('/') }}">
    <meta property="og:image" content="{{ $ogImg }}">

    <!-- PWA & Icons -->
    <link rel="manifest" href="{{ asset('manifest.json') }}">
    <meta name="theme-color" content="#F5148C">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Minha Mania">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16x16.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">

    <!-- Fonts & Icons -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

        /* Anel estilo Stories */
        .story-ring-default { background: linear-gradient(45deg, #f59e0b, #ec4899, #9333ea); }
        .story-ring-reels   { background: linear-gradient(45deg, #db2777, #7c3aed, #2563eb); }
        .story-ring-promo   { background: linear-gradient(45deg, #ef4444, #f97316, #eab308); }
        .story-ring-live    { background: linear-gradient(45deg, #dc2626, #f43f5e, #dc2626); animation: pulseLive 1.8s infinite; }

        @keyframes pulseLive {
            0%, 100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.55); }
            50%      { box-shadow: 0 0 0 6px rgba(220, 38, 38, 0); }
        }

        /* Player vertical estilo Reels/TikTok */
        #reelsTrack {
            scroll-snap-type: y mandatory;
            -webkit-overflow-scrolling: touch;
        }
        .reel-slide {
            scroll-snap-align: start;
            scroll-snap-stop: always;
            height: 100dvh;
            min-height: 100dvh;
        }
    </style>
    @include('partials.site-tracking')
</head>
<body class="bg-gray-50 text-gray-900 antialiased flex flex-col min-h-screen">

    <!-- Faixa superior (30 dias) -->
    <div class="bg-gradient-to-r from-pink-600 via-rose-600 to-purple-600 text-white text-xs font-bold py-2 px-4 text-center flex items-center justify-center gap-2">
        <i class="fas fa-shopping-bag"></i>
        <span>Monte sua sacolinha por até <strong>30 dias</strong> (Lives + Loja Online) e pague <strong>1 frete só</strong>!</span>
    </div>

    <!-- Cabeçalho -->
    <header class="sticky top-0 z-40 bg-white/95 backdrop-blur-md border-b border-gray-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-15 sm:h-18 py-2.5 flex items-center justify-between gap-3">
            <a href="/" class="flex items-center gap-2 shrink-0">
                <img src="{{ asset('favicon-32x32.png') }}" alt="Ícone Minha Mania" class="h-8 w-8 sm:h-9 sm:w-9 object-contain">
                <img src="{{ asset('images/Logo_Grande_Preto.png') }}" alt="Minha Mania Brechó" class="h-8 sm:h-10 w-auto object-contain">
            </a>

            <nav class="hidden md:flex items-center gap-6 text-sm font-bold text-gray-700">
                <a href="{{ route('loja.index') }}" class="text-pink-700 hover:text-pink-800 transition flex items-center gap-1.5">
                    <span>Loja Online</span>
                    @if(($totalAvailable ?? 0) > 0)
                        <span class="text-[10px] font-black px-2 py-0.5 rounded-full bg-pink-100 text-pink-800">{{ number_format($totalAvailable, 0, ',', '.') }}</span>
                    @endif
                </a>
                <a href="#reels" class="hover:text-pink-700 transition flex items-center gap-1">
                    <i class="fas fa-play-circle text-pink-600"></i>
                    <span>Em Vídeo</span>
                </a>
                <a href="#novidades" class="hover:text-pink-700 transition">Novidades</a>
                <a href="#como-funciona" class="hover:text-pink-700 transition">Como Funciona</a>
            </nav>

            <div class="flex items-center gap-2">
                <a href="{{ route('loja.index') }}"
                   class="px-3.5 py-2 rounded-xl bg-pink-600 hover:bg-pink-700 text-white text-xs sm:text-sm font-extrabold shadow-sm transition flex items-center gap-1.5">
                    <i class="fas fa-store"></i>
                    <span>Ver Loja</span>
                </a>

                @auth
                    @php
                        $isUserAdmin = in_array(auth()->user()->role, ['admin', 'admin_master', 'brecho_admin'], true) || !empty(auth()->user()->is_admin);
                    @endphp
                    @if($isUserAdmin)
                        <a href="{{ route('dashboard') }}"
                           class="px-3.5 py-2 rounded-xl bg-gray-900 hover:bg-black text-white text-xs sm:text-sm font-bold transition">
                            Painel
                        </a>
                    @else
                        <a href="{{ route('portal.sacolinha') }}"
                           class="px-3 py-2 rounded-xl bg-pink-50 border border-pink-200 hover:bg-pink-100 text-pink-900 text-xs sm:text-sm font-extrabold transition flex items-center gap-1.5">
                            <i class="fas fa-shopping-bag text-pink-600"></i>
                            <span class="hidden sm:inline">Sacolinha</span>
                            <span id="headerSacolinhaCount" class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-full bg-pink-600 px-1.5 text-[11px] font-extrabold text-white">
                                {{ $sacolinhaCount ?? 0 }}
                            </span>
                        </a>
                    @endif
                @else
                    <a href="{{ route('login') }}"
                       class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-900 text-xs sm:text-sm font-bold transition flex items-center gap-1.5">
                        <i class="fab fa-whatsapp text-emerald-600"></i>
                        <span>Entrar</span>
                    </a>
                @endauth
            </div>
        </div>
    </header>

    <main class="flex-grow">
        <!-- 1. BOLINHAS ESTILO STORIES (100% AUTOMÁTICAS DO ACERVO) -->
        @if(!empty($stories))
        <section aria-label="Atalhos rápidos" class="bg-white border-b border-gray-200 py-3.5">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="flex items-start gap-3.5 sm:gap-5 overflow-x-auto no-scrollbar snap-x py-0.5 justify-start md:justify-center">
                    @foreach($stories as $st)
                        @php
                            $ringClass = match($st['ring'] ?? 'default') {
                                'live'  => 'story-ring-live',
                                'reels' => 'story-ring-reels',
                                'promo' => 'story-ring-promo',
                                default => 'story-ring-default',
                            };
                            $isReelsTrigger = ($st['action'] ?? 'link') === 'open_reels';
                        @endphp
                        @if($isReelsTrigger)
                            <button type="button" onclick="openReelsModal(0)" class="snap-start flex flex-col items-center gap-1.5 shrink-0 w-[68px] sm:w-[76px] group cursor-pointer focus:outline-none">
                                <div class="relative p-[2.5px] rounded-full {{ $ringClass }} shadow-sm group-hover:scale-105 transition">
                                    <div class="w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-white p-[2px] overflow-hidden">
                                        <img src="{{ $st['thumb'] }}" alt="{{ $st['label'] }}" class="w-full h-full rounded-full object-cover">
                                    </div>
                                    @if(!empty($st['badge']))
                                        <span class="absolute -bottom-1 left-1/2 -translate-x-1/2 px-1.5 py-0.5 rounded-full bg-pink-600 text-white text-[9px] font-black leading-none shadow border border-white">
                                            {{ $st['badge'] }}
                                        </span>
                                    @endif
                                </div>
                                <span class="text-[11px] font-bold text-gray-800 group-hover:text-pink-700 leading-tight text-center truncate w-full">
                                    {{ $st['label'] }}
                                </span>
                            </button>
                        @else
                            <a href="{{ $st['url'] }}" @if(!empty($st['external'])) target="_blank" rel="noopener noreferrer" @endif
                               class="snap-start flex flex-col items-center gap-1.5 shrink-0 w-[68px] sm:w-[76px] group">
                                <div class="relative p-[2.5px] rounded-full {{ $ringClass }} shadow-sm group-hover:scale-105 transition">
                                    <div class="w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-white p-[2px] overflow-hidden">
                                        <img src="{{ $st['thumb'] }}" alt="{{ $st['label'] }}" class="w-full h-full rounded-full object-cover">
                                    </div>
                                    @if(!empty($st['badge']))
                                        <span class="absolute -bottom-1 left-1/2 -translate-x-1/2 px-1.5 py-0.5 rounded-full {{ ($st['ring'] ?? '') === 'live' ? 'bg-red-600' : 'bg-gray-900' }} text-white text-[9px] font-black leading-none shadow border border-white">
                                            {{ $st['badge'] }}
                                        </span>
                                    @endif
                                </div>
                                <span class="text-[11px] font-bold text-gray-800 group-hover:text-pink-700 leading-tight text-center truncate w-full">
                                    {{ $st['label'] }}
                                </span>
                            </a>
                        @endif
                    @endforeach
                </div>
            </div>
        </section>
        @endif

        <!-- 2. HERO COMPACTO (BUSCA + TAMANHOS SEM EMPURRAR A VITRINE PRA BAIXO) -->
        <section class="bg-gradient-to-b from-pink-50/70 to-white py-5 sm:py-7 border-b border-gray-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
                <h1 class="text-xl sm:text-3xl font-black text-gray-900 tracking-tight leading-snug">
                    Garimpe <span class="text-pink-600">{{ number_format($totalAvailable ?? 0, 0, ',', '.') }} peças únicas</span> no seu tamanho e pague <span class="text-pink-600">1 frete só</span>
                </h1>

                <form method="GET" action="{{ route('loja.index') }}" class="mt-3.5 max-w-xl mx-auto flex gap-2">
                    <input type="text" name="q" placeholder="Busque vestido, calça, Melissa, Farm, cor..."
                           class="flex-1 rounded-xl border border-gray-300 bg-white px-4 py-2.5 text-sm text-gray-900 placeholder:text-gray-500 shadow-xs focus:border-pink-500 focus:ring-2 focus:ring-pink-200 outline-none">
                    <button type="submit"
                            class="shrink-0 rounded-xl bg-pink-600 hover:bg-pink-700 px-4 sm:px-6 py-2.5 text-sm font-extrabold text-white shadow-sm transition cursor-pointer">
                        <i class="fas fa-search sm:mr-1.5"></i>
                        <span class="hidden sm:inline">Buscar</span>
                    </button>
                </form>

                @if(!empty($popularSizes))
                    <div class="mt-3.5 flex items-center justify-start sm:justify-center gap-1.5 overflow-x-auto no-scrollbar pb-0.5">
                        <span class="text-[11px] font-extrabold text-gray-600 shrink-0 mr-1">Tamanho:</span>
                        @foreach($popularSizes as $sz)
                            <a href="{{ route('loja.index', ['tamanho' => $sz['label'], 'tamanho_exato' => 1]) }}"
                               class="shrink-0 px-3 py-1.5 rounded-full bg-white hover:bg-pink-600 text-gray-900 hover:text-white border border-gray-300 hover:border-pink-600 text-xs font-extrabold transition">
                                {{ $sz['label'] }}
                                <span class="text-[10px] opacity-70">({{ $sz['total'] }})</span>
                            </a>
                        @endforeach
                        <a href="{{ route('loja.index') }}"
                           class="shrink-0 px-3 py-1.5 rounded-full bg-gray-900 hover:bg-black text-white text-xs font-extrabold transition">
                            Ver todos →
                        </a>
                    </div>
                @endif
            </div>
        </section>

        <!-- 3. FAIXA REELS DE GARIMPO (VÍDEOS REAIS DAS LIVES — CAPA LEVE, PLAYER AO TOCAR) -->
        @if(!empty($reelItems))
        <section id="reels" class="py-7 sm:py-10 bg-white border-b border-gray-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 mb-4">
                    <div>
                        <div class="inline-flex items-center gap-1.5 text-xs font-extrabold uppercase tracking-wider text-pink-700">
                            <i class="fas fa-film"></i>
                            <span>{{ number_format($videoCount ?? count($reelItems), 0, ',', '.') }} peças com vídeo real da live</span>
                        </div>
                        <h2 class="text-xl sm:text-2xl font-black text-gray-900 tracking-tight mt-0.5">
                            Garimpe em Vídeo — Estilo Reels
                        </h2>
                        <p class="text-xs text-gray-600 mt-0.5">
                            Toque em qualquer vídeo para assistir em tela cheia e colocar direto na sua sacolinha.
                        </p>
                    </div>
                    <a href="{{ route('loja.index', ['com_video' => 1]) }}"
                       class="inline-flex items-center gap-1.5 text-xs font-extrabold text-pink-700 hover:text-pink-800 shrink-0">
                        <span>Ver todos os vídeos</span>
                        <i class="fas fa-arrow-right text-[11px]"></i>
                    </a>
                </div>

                <!-- Filtro instantâneo de tamanho para o Reels -->
                <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar pb-3 mb-1" id="reelsSizeFilterBar">
                    <button type="button" data-size="TODOS" onclick="filterReelsBySize('TODOS', this)"
                            class="reel-size-chip shrink-0 px-3.5 py-1.5 rounded-full text-xs font-extrabold transition cursor-pointer bg-pink-600 text-white border border-pink-600 shadow-xs">
                        Todos os tamanhos
                    </button>
                    @foreach($popularSizes ?? [] as $sz)
                        <button type="button" data-size="{{ $sz['label'] }}" onclick="filterReelsBySize('{{ $sz['label'] }}', this)"
                                class="reel-size-chip shrink-0 px-3 py-1.5 rounded-full text-xs font-extrabold transition cursor-pointer bg-gray-100 hover:bg-pink-50 text-gray-800 border border-gray-200">
                            Tam {{ $sz['label'] }}
                        </button>
                    @endforeach
                </div>

                <!-- Carrossel horizontal leve de cards verticais 9:16 -->
                <div class="relative">
                    <button type="button" onclick="scrollReelsRail(-1)" aria-label="Vídeos anteriores"
                            class="hidden md:flex items-center justify-center w-10 h-10 rounded-full bg-white border border-gray-300 text-gray-900 shadow-md hover:bg-gray-100 absolute -left-3 top-1/2 -translate-y-1/2 z-10 cursor-pointer">
                        <i class="fas fa-chevron-left"></i>
                    </button>

                    <div id="reelsRail" class="flex gap-3 sm:gap-4 overflow-x-auto no-scrollbar snap-x scroll-smooth pb-2">
                        @foreach($reelItems as $idx => $r)
                            <button type="button" onclick="openReelsModal({{ $idx }})"
                                    class="snap-start shrink-0 w-[162px] sm:w-[196px] aspect-[9/16] rounded-2xl overflow-hidden relative bg-gray-900 shadow-sm hover:shadow-xl transition group text-left cursor-pointer focus:outline-none">
                                @if(!empty($r['thumb_url']))
                                    <img src="{{ $r['thumb_url'] }}" alt="{{ $r['nome'] }}" loading="lazy"
                                         class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                @endif
                                <div class="absolute inset-0 bg-gradient-to-t from-black/85 via-black/15 to-black/25"></div>

                                <!-- Topo: tamanho + play -->
                                <div class="absolute top-2.5 left-2.5 right-2.5 flex items-center justify-between gap-1">
                                    @if(!empty($r['tamanho']))
                                        <span class="px-2 py-0.5 rounded-md bg-gray-900/90 text-white text-[10px] font-extrabold uppercase">
                                            Tam {{ $r['tamanho'] }}
                                        </span>
                                    @else
                                        <span></span>
                                    @endif
                                    <span class="w-8 h-8 rounded-full bg-pink-600/95 text-white flex items-center justify-center shadow-md group-hover:scale-110 transition">
                                        <i class="fas fa-play text-[11px] ml-0.5"></i>
                                    </span>
                                </div>

                                <!-- Rodapé do card -->
                                <div class="absolute bottom-2.5 left-2.5 right-2.5 text-white">
                                    <p class="text-[10px] font-bold uppercase tracking-wider text-pink-300 truncate">{{ $r['marca'] }}</p>
                                    <p class="text-xs font-extrabold leading-snug line-clamp-2 mt-0.5">{{ $r['nome'] }}</p>
                                    <div class="mt-1.5 flex items-baseline gap-1.5">
                                        <span class="text-sm font-black text-white">{{ $r['final_price_fmt'] }}</span>
                                        @if(!empty($r['has_promo']))
                                            <span class="text-[10px] line-through text-gray-300">{{ $r['preco_fmt'] }}</span>
                                        @endif
                                    </div>
                                </div>
                            </button>
                        @endforeach
                    </div>

                    <button type="button" onclick="scrollReelsRail(1)" aria-label="Próximos vídeos"
                            class="hidden md:flex items-center justify-center w-10 h-10 rounded-full bg-white border border-gray-300 text-gray-900 shadow-md hover:bg-gray-100 absolute -right-3 top-1/2 -translate-y-1/2 z-10 cursor-pointer">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                </div>
            </div>
        </section>
        @endif

        <!-- 4. VITRINE DIRETA: ACABOU DE CHEGAR -->
        <section id="novidades" class="py-8 sm:py-12 bg-gray-50 border-b border-gray-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 mb-6">
                    <div>
                        <span class="text-xs font-extrabold uppercase tracking-wider text-pink-700">Acabou de sair da live</span>
                        <h2 class="text-xl sm:text-2xl font-black text-gray-900 tracking-tight mt-0.5">
                            Peças Disponíveis Agora
                        </h2>
                    </div>
                    <a href="{{ route('loja.index') }}"
                       class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white hover:bg-pink-50 text-gray-900 font-extrabold text-xs sm:text-sm border border-gray-300 hover:border-pink-400 transition self-start sm:self-auto">
                        <span>Explorar todas as {{ number_format($totalAvailable ?? 0, 0, ',', '.') }} peças</span>
                        <i class="fas fa-arrow-right text-xs text-pink-600"></i>
                    </a>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3.5 sm:gap-5">
                    @forelse($featuredItems ?? [] as $prod)
                        @php
                            $hasPromotion = $prod->final_price < $prod->preco;
                            $imageCover = $prod->medias ? $prod->medias->where('media_type', 'image')->first() : null;
                            $videoCover = $prod->medias ? $prod->medias->where('media_type', 'video')->first() : null;
                            $path = $imageCover?->thumbnail_url ?: $imageCover?->url ?: $videoCover?->thumbnail_url ?: $prod->image;
                            $prodImg = $path ? (str_starts_with($path, 'http') ? $path : \Illuminate\Support\Facades\Storage::url($path)) : null;
                            $hasVideo = $videoCover !== null;
                        @endphp
                        <article class="bg-white rounded-2xl border border-gray-200 overflow-hidden shadow-xs hover:shadow-lg transition flex flex-col group">
                            <a href="{{ route('loja.show', $prod) }}" class="block relative w-full aspect-[2/3] bg-gray-100 overflow-hidden">
                                @if($prodImg)
                                    <img src="{{ $prodImg }}" alt="{{ $prod->nome_do_produto }}" loading="lazy"
                                         class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                @else
                                    <div class="w-full h-full flex items-center justify-center text-xs font-semibold text-gray-600">Ver peça</div>
                                @endif

                                @if(!empty($prod->tamanho))
                                    <span class="absolute top-2.5 left-2.5 bg-gray-900/90 text-white text-[11px] font-extrabold px-2.5 py-1 rounded-lg uppercase">
                                        Tam {{ $prod->tamanho }}
                                    </span>
                                @endif

                                @if($hasVideo)
                                    <span class="absolute top-2.5 right-2.5 bg-black/80 text-white text-[10px] font-extrabold px-2 py-1 rounded-full inline-flex items-center gap-1">
                                        <i class="fas fa-play text-pink-400 text-[9px]"></i> Vídeo
                                    </span>
                                @endif

                                @if($hasPromotion)
                                    @php $percent = round(100 - ($prod->final_price / $prod->preco * 100)); @endphp
                                    <span class="absolute bottom-2.5 right-2.5 bg-red-600 text-white text-[10px] font-extrabold px-2.5 py-1 rounded-full shadow">
                                        -{{ $percent }}% OFF
                                    </span>
                                @endif
                            </a>

                            <div class="p-3 sm:p-4 flex-1 flex flex-col justify-between gap-2">
                                <div>
                                    <p class="text-[10px] uppercase tracking-wider font-extrabold text-pink-700 truncate">
                                        {{ $prod->marca ?: 'Curadoria Minha Mania' }}
                                    </p>
                                    <a href="{{ route('loja.show', $prod) }}" class="block mt-0.5">
                                        <h3 class="text-xs sm:text-sm font-bold text-gray-900 line-clamp-2 group-hover:text-pink-700 transition">
                                            {{ $prod->nome_do_produto }}
                                        </h3>
                                    </a>
                                </div>
                                <div class="pt-2 border-t border-gray-100 flex items-center justify-between gap-2">
                                    <div>
                                        @if($hasPromotion)
                                            <span class="block text-[10px] text-gray-500 line-through">R$ {{ number_format((float) $prod->preco, 2, ',', '.') }}</span>
                                            <span class="text-base font-extrabold text-red-600">{{ $prod->formatted_final_price }}</span>
                                        @else
                                            <span class="text-base font-extrabold text-gray-900">{{ $prod->formatted_final_price }}</span>
                                        @endif
                                    </div>
                                    <a href="{{ route('loja.show', $prod) }}"
                                       class="rounded-xl bg-pink-600 hover:bg-pink-700 px-3 py-1.5 text-xs font-extrabold text-white transition">
                                        Ver
                                    </a>
                                </div>
                            </div>
                        </article>
                    @empty
                        <div class="col-span-full py-10 text-center bg-white rounded-3xl border border-gray-200 p-8">
                            <p class="text-base font-bold text-gray-800">Explore nosso catálogo completo</p>
                            <a href="{{ route('loja.index') }}" class="mt-4 inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-pink-600 text-white font-bold text-sm">
                                Ir para a Loja Online
                            </a>
                        </div>
                    @endforelse
                </div>

                <div class="text-center mt-8">
                    <a href="{{ route('loja.index') }}"
                       class="inline-flex items-center gap-2 px-8 py-3.5 rounded-2xl bg-pink-600 hover:bg-pink-700 text-white font-extrabold text-sm shadow-md transition">
                        <span>Ver Toda a Loja Online</span>
                        <i class="fas fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
        </section>

        <!-- 5. COMO FUNCIONA (ATUALIZADO PARA 30 DIAS) -->
        <section id="como-funciona" class="py-10 sm:py-14 bg-white border-b border-gray-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="text-center max-w-2xl mx-auto mb-8">
                    <span class="text-xs font-extrabold uppercase tracking-wider text-pink-700">Simples e econômico</span>
                    <h2 class="text-xl sm:text-2xl font-black text-gray-900 mt-1">Como funciona a Sacolinha Inteligente?</h2>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-gray-50 rounded-2xl p-5 border border-gray-200">
                        <div class="w-9 h-9 rounded-xl bg-pink-600 text-white flex items-center justify-center font-black mb-3">1</div>
                        <h3 class="text-sm font-extrabold text-gray-900">Garimpe em Vídeo ou Live</h3>
                        <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">Assista aos vídeos das peças no seu tamanho aqui na loja ou participe das lives no Instagram e TikTok.</p>
                    </div>
                    <div class="bg-gray-50 rounded-2xl p-5 border border-gray-200">
                        <div class="w-9 h-9 rounded-xl bg-pink-600 text-white flex items-center justify-center font-black mb-3">2</div>
                        <h3 class="text-sm font-extrabold text-gray-900">Entre só com seu WhatsApp</h3>
                        <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">Sem senha complicada: identifique-se com um código rápido no WhatsApp e reserve sua peça única na hora.</p>
                    </div>
                    <div class="bg-gray-50 rounded-2xl p-5 border border-gray-200">
                        <div class="w-9 h-9 rounded-xl bg-pink-600 text-white flex items-center justify-center font-black mb-3">3</div>
                        <h3 class="text-sm font-extrabold text-gray-900">Junte por até 30 dias</h3>
                        <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">Suas compras da loja e das lives ficam juntas na mesma sacolinha para você pagar um frete só.</p>
                    </div>
                    <div class="bg-gray-50 rounded-2xl p-5 border border-gray-200">
                        <div class="w-9 h-9 rounded-xl bg-pink-600 text-white flex items-center justify-center font-black mb-3">4</div>
                        <h3 class="text-sm font-extrabold text-gray-900">Feche e receba em casa</h3>
                        <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">Finalize via PIX ou Cartão pelo WhatsApp ou Portal do Cliente com envio para todo o Brasil.</p>
                    </div>
                </div>
            </div>
        </section>

        <!-- 6. SOBRE NÓS (COMPACTO) -->
        <section id="sobre" class="py-10 sm:py-14 bg-gray-50 border-b border-gray-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 text-center space-y-4">
                <span class="text-xs font-extrabold uppercase tracking-wider text-pink-700">Moda Circular com Curadoria</span>
                <h2 class="text-xl sm:text-2xl font-black text-gray-900">Por que comprar no Minha Mania Brechó?</h2>
                <p class="text-sm text-gray-600 leading-relaxed max-w-3xl mx-auto">
                    Selecionamos cada peça com rigor de qualidade, higienização e transparência. Com mais de <strong>15.000 peças entregues</strong> em todo o Brasil, unimos a praticidade da loja online com a emoção do Live Shopping no Instagram, TikTok e YouTube.
                </p>
                <div class="pt-3 grid grid-cols-3 gap-3 max-w-xl mx-auto">
                    <div class="bg-white rounded-2xl p-3.5 border border-gray-200">
                        <p class="text-lg sm:text-2xl font-black text-gray-900">+15 mil</p>
                        <p class="text-xs text-gray-600 font-semibold">Peças entregues</p>
                    </div>
                    <div class="bg-white rounded-2xl p-3.5 border border-gray-200">
                        <p class="text-lg sm:text-2xl font-black text-pink-600">30 dias</p>
                        <p class="text-xs text-gray-600 font-semibold">Sacolinha aberta</p>
                    </div>
                    <div class="bg-white rounded-2xl p-3.5 border border-gray-200">
                        <p class="text-lg sm:text-2xl font-black text-gray-900">PIX / Cartão</p>
                        <p class="text-xs text-gray-600 font-semibold">Compra segura</p>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Rodapé -->
    <footer class="bg-white border-t border-gray-200 pt-10 pb-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-8">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-8">
                <div class="space-y-3">
                    <img src="{{ asset('images/Logo_Grande_Preto.png') }}" alt="Minha Mania" class="h-9 w-auto object-contain">
                    <p class="text-xs text-gray-600 leading-relaxed">
                        Minha Mania Brechó &bull; Moda sustentável, peças únicas selecionadas e Live Shopping para todo o Brasil.
                    </p>
                </div>

                <div class="space-y-2">
                    <h5 class="text-xs font-extrabold uppercase tracking-wider text-gray-900">Loja &amp; Conta</h5>
                    <ul class="text-xs text-gray-600 space-y-1.5 font-semibold">
                        <li><a href="{{ route('loja.index') }}" class="hover:text-pink-700 transition">Loja Online</a></li>
                        <li><a href="{{ route('loja.index', ['com_video' => 1]) }}" class="hover:text-pink-700 transition">Peças em Vídeo</a></li>
                        <li><a href="{{ route('login') }}" class="hover:text-pink-700 transition">Minha Sacolinha / Entrar</a></li>
                        <li><a href="{{ route('register') }}" class="hover:text-pink-700 transition">Criar Conta Grátis</a></li>
                    </ul>
                </div>

                <div class="space-y-2">
                    <h5 class="text-xs font-extrabold uppercase tracking-wider text-gray-900">Legal &amp; Privacidade</h5>
                    <ul class="text-xs text-gray-600 space-y-1.5 font-semibold">
                        <li><a href="{{ route('legal.privacidade') }}" class="hover:text-pink-700 transition">Política de Privacidade</a></li>
                        <li><a href="{{ route('legal.termos') }}" class="hover:text-pink-700 transition">Termos de Serviço</a></li>
                        <li><span class="text-gray-500">TikTok API Services Compliance</span></li>
                        <li><span class="text-gray-500">YouTube API Services Compliance</span></li>
                    </ul>
                </div>

                <div class="space-y-2">
                    <h5 class="text-xs font-extrabold uppercase tracking-wider text-gray-900">Equipe</h5>
                    <p class="text-xs text-gray-600">Área restrita para gestão interna.</p>
                    <a href="{{ route('login', ['tab' => 'email']) }}" class="inline-flex items-center gap-1.5 text-xs font-bold text-gray-700 hover:text-pink-700 underline">
                        <i class="fas fa-lock text-[10px]"></i> Acesso Administrativo
                    </a>
                </div>
            </div>

            <div class="pt-6 border-t border-gray-100 text-center text-xs text-gray-500">
                <p>&copy; {{ date('Y') }} Minha Mania Brechó &bull; Todos os direitos reservados.</p>
            </div>
        </div>
    </footer>

    <!-- PLAYER VERTICAL TELA CHEIA ESTILO REELS / TIKTOK -->
    <div id="reelsModal" class="fixed inset-0 z-50 bg-black hidden" role="dialog" aria-modal="true" aria-label="Reels de garimpo">
        <!-- Barra superior fixa -->
        <div class="fixed top-0 left-0 right-0 z-30 flex items-center justify-between px-4 pt-3 pb-6 bg-gradient-to-b from-black/80 to-transparent pointer-events-none">
            <div class="flex items-center gap-2 pointer-events-auto">
                <span id="reelsModalBadge" class="px-3 py-1 rounded-full bg-black/70 border border-white/25 text-white text-xs font-extrabold backdrop-blur-sm">
                    🎬 Reels • Todos
                </span>
            </div>
            <div class="flex items-center gap-2 pointer-events-auto">
                <button type="button" id="reelsMuteBtn" onclick="toggleReelsMute()"
                        class="px-3 py-2 rounded-full bg-black/70 border border-white/25 text-white text-xs font-bold hover:bg-black/90 transition cursor-pointer flex items-center gap-1.5">
                    <i class="fas fa-volume-up" id="reelsMuteIcon"></i>
                    <span id="reelsMuteLabel">Som</span>
                </button>
                <button type="button" onclick="closeReelsModal()" aria-label="Fechar vídeos"
                        class="w-10 h-10 rounded-full bg-black/70 border border-white/25 text-white hover:bg-black/90 flex items-center justify-center text-base font-bold transition cursor-pointer">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <!-- Setas de navegação no Desktop -->
        <div class="hidden md:flex flex-col gap-3 fixed right-6 top-1/2 -translate-y-1/2 z-30">
            <button type="button" onclick="stepReel(-1)" aria-label="Vídeo anterior"
                    class="w-11 h-11 rounded-full bg-white/15 hover:bg-white/30 border border-white/25 text-white flex items-center justify-center backdrop-blur-sm transition cursor-pointer">
                <i class="fas fa-chevron-up"></i>
            </button>
            <button type="button" onclick="stepReel(1)" aria-label="Próximo vídeo"
                    class="w-11 h-11 rounded-full bg-white/15 hover:bg-white/30 border border-white/25 text-white flex items-center justify-center backdrop-blur-sm transition cursor-pointer">
                <i class="fas fa-chevron-down"></i>
            </button>
        </div>

        <!-- Toast feedback -->
        <div id="reelsToast" class="hidden fixed top-16 left-1/2 -translate-x-1/2 z-40 px-4 py-2.5 rounded-xl bg-emerald-600 text-white text-xs font-extrabold shadow-xl text-center max-w-[90vw]"></div>

        <!-- Trilha vertical com scroll-snap -->
        <div id="reelsTrack" class="w-full h-full overflow-y-scroll no-scrollbar"></div>
    </div>

    <script>
        const IS_LOGGED_IN = @json($isLoggedIn);
        const REELS_FEED_URL = @json(route('loja.reels_feed'));
        const ADD_TO_BAG_URL = @json(route('loja.adicionar_item'));
        const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        let reelsState = {
            size: 'TODOS',
            page: 1,
            hasMore: true,
            loading: false,
            muted: false,
            activeIndex: 0,
            items: @json($reelItems ?? []),
            addedIds: new Set(),
        };

        let reelObserver = null;

        function escHtml(str) {
            return String(str ?? '')
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        function scrollReelsRail(dir) {
            const rail = document.getElementById('reelsRail');
            if (!rail) return;
            rail.scrollBy({ left: dir * 420, behavior: 'smooth' });
        }

        async function filterReelsBySize(size, btnEl) {
            document.querySelectorAll('.reel-size-chip').forEach(el => {
                el.classList.remove('bg-pink-600', 'text-white', 'border-pink-600', 'shadow-xs');
                el.classList.add('bg-gray-100', 'text-gray-800', 'border-gray-200');
            });
            if (btnEl) {
                btnEl.classList.remove('bg-gray-100', 'text-gray-800', 'border-gray-200');
                btnEl.classList.add('bg-pink-600', 'text-white', 'border-pink-600', 'shadow-xs');
            }

            reelsState.size = size;
            reelsState.page = 1;
            reelsState.hasMore = true;

            const rail = document.getElementById('reelsRail');
            if (rail) {
                rail.innerHTML = '<div class="py-12 px-4 text-xs font-bold text-gray-600">Carregando vídeos...</div>';
            }

            try {
                const url = `${REELS_FEED_URL}?tamanho=${encodeURIComponent(size)}&page=1&limit=14`;
                const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                reelsState.items = Array.isArray(data.items) ? data.items : [];
                reelsState.hasMore = !!data.has_more;
                renderReelsRail();
            } catch (e) {
                console.error(e);
            }
        }

        function renderReelsRail() {
            const rail = document.getElementById('reelsRail');
            if (!rail) return;

            if (!reelsState.items.length) {
                rail.innerHTML = `
                    <div class="w-full py-10 px-6 rounded-2xl bg-gray-50 border border-gray-200 text-center">
                        <p class="text-sm font-bold text-gray-800">Nenhuma peça em vídeo encontrada no tamanho ${escHtml(reelsState.size)} agora.</p>
                        <button type="button" onclick="filterReelsBySize('TODOS', document.querySelector('.reel-size-chip[data-size=TODOS]'))"
                                class="mt-3 px-4 py-2 rounded-xl bg-pink-600 text-white text-xs font-extrabold cursor-pointer">
                            Ver todos os vídeos
                        </button>
                    </div>`;
                return;
            }

            rail.innerHTML = reelsState.items.map((r, idx) => `
                <button type="button" onclick="openReelsModal(${idx})"
                        class="snap-start shrink-0 w-[162px] sm:w-[196px] aspect-[9/16] rounded-2xl overflow-hidden relative bg-gray-900 shadow-sm hover:shadow-xl transition group text-left cursor-pointer focus:outline-none">
                    ${r.thumb_url ? `<img src="${escHtml(r.thumb_url)}" alt="${escHtml(r.nome)}" loading="lazy" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">` : ''}
                    <div class="absolute inset-0 bg-gradient-to-t from-black/85 via-black/15 to-black/25"></div>
                    <div class="absolute top-2.5 left-2.5 right-2.5 flex items-center justify-between gap-1">
                        ${r.tamanho ? `<span class="px-2 py-0.5 rounded-md bg-gray-900/90 text-white text-[10px] font-extrabold uppercase">Tam ${escHtml(r.tamanho)}</span>` : '<span></span>'}
                        <span class="w-8 h-8 rounded-full bg-pink-600/95 text-white flex items-center justify-center shadow-md group-hover:scale-110 transition">
                            <i class="fas fa-play text-[11px] ml-0.5"></i>
                        </span>
                    </div>
                    <div class="absolute bottom-2.5 left-2.5 right-2.5 text-white">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-pink-300 truncate">${escHtml(r.marca)}</p>
                        <p class="text-xs font-extrabold leading-snug line-clamp-2 mt-0.5">${escHtml(r.nome)}</p>
                        <div class="mt-1.5 flex items-baseline gap-1.5">
                            <span class="text-sm font-black text-white">${escHtml(r.final_price_fmt)}</span>
                            ${r.has_promo ? `<span class="text-[10px] line-through text-gray-300">${escHtml(r.preco_fmt)}</span>` : ''}
                        </div>
                    </div>
                </button>
            `).join('');
            rail.scrollLeft = 0;
        }

        function buildReelSlideHtml(item, idx) {
            const isAdded = reelsState.addedIds.has(item.id);
            const btnClass = isAdded
                ? 'bg-emerald-600 hover:bg-emerald-700 text-white'
                : 'bg-pink-600 hover:bg-pink-700 text-white';
            const btnLabel = isAdded
                ? '<i class="fas fa-check mr-1.5"></i>Na sua Sacolinha!'
                : '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha';

            return `
                <div class="reel-slide relative w-full flex items-center justify-center bg-black overflow-hidden" data-reel-index="${idx}" data-item-id="${item.id}">
                    <div class="relative w-full h-full max-w-[460px] mx-auto bg-black flex items-center justify-center">
                        <video
                            class="reel-video w-full h-full object-cover cursor-pointer"
                            data-src="${escHtml(item.video_url)}"
                            poster="${escHtml(item.thumb_url || '')}"
                            playsinline
                            webkit-playsinline
                            loop
                            preload="none"
                            onclick="toggleVideoPlay(this)">
                        </video>

                        <!-- Indicador de pausa ao tocar -->
                        <div class="reel-pause-icon hidden pointer-events-none absolute inset-0 flex items-center justify-center">
                            <span class="w-16 h-16 rounded-full bg-black/60 text-white flex items-center justify-center text-2xl">
                                <i class="fas fa-play ml-1"></i>
                            </span>
                        </div>

                        <!-- Overlay inferior de compra (alto contraste sobre gradiente escuro) -->
                        <div class="absolute bottom-0 left-0 right-0 px-4 pt-16 pb-6 bg-gradient-to-t from-black/95 via-black/70 to-transparent text-white">
                            <div class="flex items-center gap-2 mb-1.5">
                                ${item.tamanho ? `<span class="px-2.5 py-0.5 rounded-md bg-white text-gray-900 text-xs font-black uppercase">Tam ${escHtml(item.tamanho)}</span>` : ''}
                                <span class="text-xs font-bold text-pink-300 truncate">${escHtml(item.marca)}</span>
                            </div>

                            <h3 class="text-base font-extrabold leading-snug text-white line-clamp-2">${escHtml(item.nome)}</h3>

                            <div class="mt-1.5 flex items-baseline gap-2">
                                <span class="text-2xl font-black text-white">${escHtml(item.final_price_fmt)}</span>
                                ${item.has_promo ? `<span class="text-xs line-through text-gray-300">${escHtml(item.preco_fmt)}</span><span class="px-2 py-0.5 rounded-full bg-red-600 text-white text-[10px] font-black">-${item.promo_percent}%</span>` : ''}
                            </div>

                            <div class="mt-3.5 flex items-center gap-2">
                                <button type="button" id="reelAddBtn_${item.id}" onclick="addReelItemToBag(${item.id}, '${escHtml(item.show_url)}')"
                                        class="flex-1 py-3 px-4 rounded-xl text-sm font-extrabold shadow-lg transition cursor-pointer ${btnClass}">
                                    ${btnLabel}
                                </button>
                                <a href="${escHtml(item.show_url)}"
                                   class="shrink-0 py-3 px-3.5 rounded-xl bg-white/20 hover:bg-white/30 border border-white/30 text-white text-xs font-extrabold backdrop-blur-sm transition">
                                    Detalhes
                                </a>
                            </div>

                            <p class="mt-2.5 text-[11px] text-gray-300 text-center flex items-center justify-center gap-1.5">
                                <i class="fas fa-chevron-up text-[10px]"></i>
                                <span>Deslize para cima para ver a próxima peça</span>
                            </p>
                        </div>
                    </div>
                </div>
            `;
        }

        function openReelsModal(startIndex = 0) {
            if (!reelsState.items.length) return;
            const modal = document.getElementById('reelsModal');
            const track = document.getElementById('reelsTrack');
            const badge = document.getElementById('reelsModalBadge');
            if (!modal || !track) return;

            badge.textContent = reelsState.size === 'TODOS'
                ? '🎬 Reels • Todos os tamanhos'
                : `🎬 Reels • Tam ${reelsState.size}`;

            track.innerHTML = reelsState.items.map((it, i) => buildReelSlideHtml(it, i)).join('');
            modal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';

            setupReelObserver();
            const targetSlide = track.querySelector(`[data-reel-index="${startIndex}"]`);
            if (targetSlide) {
                targetSlide.scrollIntoView({ behavior: 'instant' });
                activateSlideVideo(targetSlide);
            }
            updateMuteUI();
        }

        function closeReelsModal() {
            const modal = document.getElementById('reelsModal');
            const track = document.getElementById('reelsTrack');
            if (track) {
                track.querySelectorAll('video').forEach(v => {
                    v.pause();
                    v.removeAttribute('src');
                    v.load();
                });
                track.innerHTML = '';
            }
            if (reelObserver) {
                reelObserver.disconnect();
                reelObserver = null;
            }
            if (modal) modal.classList.add('hidden');
            document.body.style.overflow = '';
        }

        function setupReelObserver() {
            const track = document.getElementById('reelsTrack');
            if (!track) return;
            if (reelObserver) reelObserver.disconnect();

            reelObserver = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    const slide = entry.target;
                    const video = slide.querySelector('video');
                    if (!video) return;

                    if (entry.isIntersecting && entry.intersectionRatio >= 0.65) {
                        activateSlideVideo(slide);
                    } else {
                        video.pause();
                    }
                });
            }, { root: track, threshold: [0.65] });

            track.querySelectorAll('.reel-slide').forEach(s => reelObserver.observe(s));
        }

        function activateSlideVideo(slide) {
            const video = slide.querySelector('video');
            if (!video) return;
            const idx = parseInt(slide.dataset.reelIndex || '0', 10);
            reelsState.activeIndex = idx;

            if (!video.src && video.dataset.src) {
                video.src = video.dataset.src;
            }
            video.muted = reelsState.muted;

            const pauseIcon = slide.querySelector('.reel-pause-icon');
            if (pauseIcon) pauseIcon.classList.add('hidden');

            const playPromise = video.play();
            if (playPromise && typeof playPromise.catch === 'function') {
                playPromise.catch(() => {
                    // Fallback se o navegador exigir mudo no primeiro autoplay
                    video.muted = true;
                    reelsState.muted = true;
                    updateMuteUI();
                    video.play().catch(() => {});
                });
            }

            // Pré-carrega somente os metadados do próximo vídeo
            const nextSlide = document.querySelector(`#reelsTrack [data-reel-index="${idx + 1}"]`);
            if (nextSlide) {
                const nextVideo = nextSlide.querySelector('video');
                if (nextVideo && !nextVideo.src && nextVideo.dataset.src) {
                    nextVideo.preload = 'metadata';
                    nextVideo.src = nextVideo.dataset.src;
                }
            }

            // Paginação infinita quando faltar <= 3 vídeos
            if (reelsState.hasMore && !reelsState.loading && idx >= reelsState.items.length - 3) {
                loadMoreReels();
            }
        }

        async function loadMoreReels() {
            reelsState.loading = true;
            const nextPage = reelsState.page + 1;
            try {
                const url = `${REELS_FEED_URL}?tamanho=${encodeURIComponent(reelsState.size)}&page=${nextPage}&limit=12`;
                const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                const newItems = Array.isArray(data.items) ? data.items : [];
                reelsState.hasMore = !!data.has_more;
                reelsState.page = nextPage;

                if (newItems.length > 0) {
                    const track = document.getElementById('reelsTrack');
                    const startIdx = reelsState.items.length;
                    reelsState.items = reelsState.items.concat(newItems);
                    if (track) {
                        newItems.forEach((it, offset) => {
                            const wrap = document.createElement('div');
                            wrap.innerHTML = buildReelSlideHtml(it, startIdx + offset).trim();
                            const slideEl = wrap.firstElementChild;
                            track.appendChild(slideEl);
                            if (reelObserver) reelObserver.observe(slideEl);
                        });
                    }
                }
            } catch (e) {
                console.error(e);
            } finally {
                reelsState.loading = false;
            }
        }

        function toggleVideoPlay(videoEl) {
            const slide = videoEl.closest('.reel-slide');
            const pauseIcon = slide ? slide.querySelector('.reel-pause-icon') : null;
            if (videoEl.paused) {
                videoEl.play().catch(() => {});
                if (pauseIcon) pauseIcon.classList.add('hidden');
            } else {
                videoEl.pause();
                if (pauseIcon) pauseIcon.classList.remove('hidden');
            }
        }

        function toggleReelsMute() {
            reelsState.muted = !reelsState.muted;
            document.querySelectorAll('#reelsTrack video').forEach(v => { v.muted = reelsState.muted; });
            updateMuteUI();
        }

        function updateMuteUI() {
            const icon = document.getElementById('reelsMuteIcon');
            const label = document.getElementById('reelsMuteLabel');
            if (!icon || !label) return;
            if (reelsState.muted) {
                icon.className = 'fas fa-volume-mute';
                label.textContent = 'Mudo';
            } else {
                icon.className = 'fas fa-volume-up';
                label.textContent = 'Som';
            }
        }

        function stepReel(delta) {
            const nextIdx = Math.max(0, Math.min(reelsState.items.length - 1, reelsState.activeIndex + delta));
            const slide = document.querySelector(`#reelsTrack [data-reel-index="${nextIdx}"]`);
            if (slide) slide.scrollIntoView({ behavior: 'smooth' });
        }

        function showReelsToast(msg, isError = false) {
            const el = document.getElementById('reelsToast');
            if (!el) return;
            el.textContent = msg;
            el.className = `fixed top-16 left-1/2 -translate-x-1/2 z-40 px-4 py-2.5 rounded-xl text-white text-xs font-extrabold shadow-xl text-center max-w-[90vw] ${isError ? 'bg-red-600' : 'bg-emerald-600'}`;
            clearTimeout(el._timer);
            el._timer = setTimeout(() => el.classList.add('hidden'), 3200);
        }

        async function addReelItemToBag(itemId, showUrl) {
            if (!IS_LOGGED_IN) {
                window.location.href = showUrl;
                return;
            }
            if (reelsState.addedIds.has(itemId)) {
                showReelsToast('Esta peça já está reservada na sua sacolinha! 🛍️');
                return;
            }

            const btn = document.getElementById(`reelAddBtn_${itemId}`);
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1.5"></i>Reservando...';
            }

            try {
                const resp = await fetch(ADD_TO_BAG_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF_TOKEN,
                    },
                    body: JSON.stringify({ item_id: itemId, quantity: 1 }),
                });
                const data = await resp.json().catch(() => ({}));

                if (resp.status === 401 || data.needs_auth) {
                    window.location.href = showUrl;
                    return;
                }

                if (resp.ok && data.success) {
                    reelsState.addedIds.add(itemId);
                    if (btn) {
                        btn.className = 'flex-1 py-3 px-4 rounded-xl text-sm font-extrabold shadow-lg transition cursor-pointer bg-emerald-600 hover:bg-emerald-700 text-white';
                        btn.innerHTML = '<i class="fas fa-check mr-1.5"></i>Na sua Sacolinha!';
                    }
                    const badge = document.getElementById('headerSacolinhaCount');
                    if (badge) {
                        const current = parseInt(badge.textContent || '0', 10) || 0;
                        badge.textContent = String(data.sacolinha_count ?? (current + 1));
                    }
                    showReelsToast('✅ Peça reservada na sua sacolinha!');
                } else {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha';
                    }
                    showReelsToast(data.message || 'Esta peça não está mais disponível.', true);
                }
            } catch (e) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha';
                }
                showReelsToast('Erro de conexão ao reservar. Tente novamente.', true);
            }
        }

        document.addEventListener('keydown', function(e) {
            const modal = document.getElementById('reelsModal');
            if (!modal || modal.classList.contains('hidden')) return;
            if (e.key === 'Escape') closeReelsModal();
            else if (e.key === 'ArrowDown') { e.preventDefault(); stepReel(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); stepReel(-1); }
        });

        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register('/sw.js').catch(function () {});
            });
        }
    </script>
</body>
</html>
