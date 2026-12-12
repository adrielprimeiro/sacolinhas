<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        $filterLiveId = request()->filled('live_id') && is_numeric(request('live_id')) ? (int) request('live_id') : null;
        $pageTitle = $categoriaAtiva
            ? ($categoriaAtiva->name . ' | Minha Mania Brechó')
            : ($filterLiveId
                ? "Live #{$filterLiveId} | Minha Mania Brechó"
                : (request('sobras') == '1'
                    ? 'Sobras das Lives | Minha Mania Brechó'
                    : 'Minha Mania Brechó — Loja Online & Live Shopping'));
        $pageDescription = 'Garimpe peças únicas em vídeo e foto no Minha Mania Brechó. Filtre pelo seu tamanho e junte tudo na sua sacolinha por até 30 dias pagando 1 frete só!';

        $ogImage = asset('android-chrome-512x512.png');
        if ($items->count() > 0) {
            $firstItem = $items->first();
            $firstImg = $firstItem->medias->where('media_type', 'image')->first();
            $firstVid = $firstItem->medias->where('media_type', 'video')->first();
            $rawOg = $firstImg?->thumbnail_url ?: $firstImg?->url ?: $firstVid?->thumbnail_url ?: $firstItem->image;
            if ($rawOg) {
                $ogImage = str_starts_with($rawOg, 'http') ? $rawOg : url(\Illuminate\Support\Facades\Storage::url($rawOg));
            }
        }
        $isLoggedIn = auth()->check();
        $activeSize = strtoupper(trim((string) request('tamanho', '')));
    @endphp
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $pageDescription }}">

    <!-- Open Graph / WhatsApp / Redes Sociais -->
    <meta property="og:type" content="website">
    <meta property="og:locale" content="pt_BR">
    <meta property="og:site_name" content="Minha Mania Brechó">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDescription }}">
    <meta property="og:url" content="{{ url()->full() }}">
    <meta property="og:image" content="{{ $ogImage }}">

    <!-- PWA & Icons -->
    <link rel="manifest" href="{{ asset('manifest.json') }}">
    <meta name="theme-color" content="#F5148C">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Minha Mania">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon-16x16.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

        .story-ring-default { background: linear-gradient(45deg, #f59e0b, #ec4899, #9333ea); }
        .story-ring-reels   { background: linear-gradient(45deg, #db2777, #7c3aed, #2563eb); }
        .story-ring-promo   { background: linear-gradient(45deg, #ef4444, #f97316, #eab308); }
        .story-ring-live    { background: linear-gradient(45deg, #dc2626, #f43f5e, #dc2626); animation: pulseLive 1.8s infinite; }

        @keyframes pulseLive {
            0%, 100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.55); }
            50%      { box-shadow: 0 0 0 6px rgba(220, 38, 38, 0); }
        }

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
<body class="bg-zinc-50 text-zinc-900 antialiased">
    <div class="min-h-screen flex flex-col">
        <!-- Faixa superior curta (30 dias) -->
        <div class="bg-gradient-to-r from-pink-600 via-rose-600 to-purple-600 text-white text-xs font-bold py-1.5 px-4 text-center">
            <i class="fas fa-shopping-bag mr-1"></i>
            Sacolinha por até <strong>30 dias</strong> &bull; Pague <strong>1 frete só</strong>
        </div>

        <!-- Cabeçalho fixo com busca integrada -->
        <header class="sticky top-0 z-40 border-b border-zinc-200 bg-white/95 backdrop-blur">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex items-center justify-between gap-3 py-2.5">
                    <a href="{{ route('loja.index') }}" class="flex items-center gap-2 shrink-0">
                        <img src="{{ asset('favicon-32x32.png') }}" alt="Minha Mania" class="h-8 w-8 object-contain">
                        <img src="{{ asset('images/Logo_Grande_Preto.png') }}" alt="Minha Mania Brechó" class="h-8 sm:h-9 w-auto object-contain" onerror="this.remove();">
                    </a>

                    <!-- Busca rápida desktop -->
                    <form method="GET" action="{{ route('loja.index') }}" class="hidden md:flex flex-1 max-w-md mx-4">
                        @if(request('tamanho'))<input type="hidden" name="tamanho" value="{{ request('tamanho') }}">@endif
                        @if(request('categoria'))<input type="hidden" name="categoria" value="{{ request('categoria') }}">@endif
                        @if(request('com_video'))<input type="hidden" name="com_video" value="{{ request('com_video') }}">@endif
                        @if(request('sobras'))<input type="hidden" name="sobras" value="{{ request('sobras') }}">@endif
                        <div class="relative w-full">
                            <input type="text" name="q" value="{{ request('q') }}"
                                   placeholder="Buscar peça, marca ou código..."
                                   class="w-full rounded-full border border-zinc-300 bg-zinc-50 pl-4 pr-11 py-2 text-sm text-zinc-900 placeholder:text-zinc-500 focus:bg-white focus:border-pink-500 focus:ring-2 focus:ring-pink-200 outline-none">
                            <button type="submit" aria-label="Buscar"
                                    class="absolute right-1.5 top-1/2 -translate-y-1/2 h-8 w-8 rounded-full bg-pink-600 hover:bg-pink-700 text-white flex items-center justify-center transition cursor-pointer">
                                <i class="fas fa-search text-xs"></i>
                            </button>
                        </div>
                    </form>

                    <div class="flex items-center gap-2">
                        @auth
                            @php
                                $isUserAdmin = in_array(auth()->user()->role, ['admin', 'admin_master', 'brecho_admin'], true) || !empty(auth()->user()->is_admin);
                                $firstName = explode(' ', trim(auth()->user()->apelido ?: auth()->user()->name))[0];
                            @endphp

                            @if($isUserAdmin)
                                <a href="{{ route('dashboard') }}"
                                   class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-zinc-900 hover:bg-black text-white text-xs font-bold shadow-sm transition">
                                    <i class="fas fa-layer-group"></i>
                                    <span>Painel</span>
                                </a>
                            @else
                                <a href="{{ route('portal.dashboard') }}"
                                   class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-zinc-100 hover:bg-zinc-200 text-zinc-800 text-xs font-bold transition">
                                    <i class="fas fa-user text-pink-600"></i>
                                    <span>{{ $firstName }}</span>
                                </a>
                                <a href="{{ route('portal.sacolinha') }}"
                                   class="relative inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-pink-50 border border-pink-200 hover:bg-pink-100 text-pink-900 text-xs sm:text-sm font-extrabold transition"
                                   title="Minha Sacolinha">
                                    <i class="fas fa-shopping-bag text-pink-600"></i>
                                    <span class="hidden sm:inline">Sacolinha</span>
                                    <span id="headerSacolinhaCount" class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-full bg-pink-600 px-1.5 text-[11px] font-extrabold text-white">
                                        {{ $sacolinhaCount ?? 0 }}
                                    </span>
                                </a>
                            @endif
                        @else
                            <a href="{{ route('login', ['redirect_to' => request()->getRequestUri()]) }}"
                               class="inline-flex items-center gap-1.5 rounded-xl bg-zinc-900 px-3.5 py-2 text-xs sm:text-sm font-bold text-white hover:bg-black transition">
                                <i class="fab fa-whatsapp text-emerald-400"></i>
                                <span>Entrar</span>
                            </a>
                        @endauth
                    </div>
                </div>

                <!-- Busca mobile -->
                <form method="GET" action="{{ route('loja.index') }}" class="md:hidden pb-2.5">
                    @if(request('tamanho'))<input type="hidden" name="tamanho" value="{{ request('tamanho') }}">@endif
                    @if(request('categoria'))<input type="hidden" name="categoria" value="{{ request('categoria') }}">@endif
                    @if(request('com_video'))<input type="hidden" name="com_video" value="{{ request('com_video') }}">@endif
                    @if(request('sobras'))<input type="hidden" name="sobras" value="{{ request('sobras') }}">@endif
                    <div class="relative w-full">
                        <input type="text" name="q" value="{{ request('q') }}"
                               placeholder="Buscar peça, marca ou código..."
                               class="w-full rounded-xl border border-zinc-300 bg-zinc-50 pl-3.5 pr-11 py-2 text-sm text-zinc-900 placeholder:text-zinc-500 focus:bg-white focus:border-pink-500 focus:ring-2 focus:ring-pink-200 outline-none">
                        <button type="submit" aria-label="Buscar"
                                class="absolute right-1.5 top-1/2 -translate-y-1/2 h-7 w-7 rounded-lg bg-pink-600 text-white flex items-center justify-center cursor-pointer">
                            <i class="fas fa-search text-xs"></i>
                        </button>
                    </div>
                </form>
            </div>
        </header>

        <!-- Barra de Categorias -->
        @if($categorias->isNotEmpty())
        <nav class="border-b border-zinc-200 bg-white">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <div class="flex items-center gap-1 md:gap-5 overflow-x-auto md:overflow-visible no-scrollbar">
                    <a href="{{ route('loja.index', array_filter(request()->except('categoria', 'page'))) }}"
                       class="shrink-0 whitespace-nowrap px-3 py-2.5 text-xs sm:text-sm font-bold transition border-b-2
                           {{ is_null($categoriaAtiva) ? 'text-pink-700 border-pink-600' : 'text-zinc-600 border-transparent hover:text-pink-700 hover:border-pink-400' }}">
                        Tudo
                    </a>

                    @foreach($categorias as $cat)
                        @php
                            $isActive = $categoriaAtiva?->id === $cat->id;
                            $params = array_filter(request()->except('categoria', 'page'));
                            $params['categoria'] = $cat->slug;
                        @endphp
                        <div class="shrink-0 group/cat relative">
                            <a href="{{ route('loja.index', $params) }}"
                               class="flex items-center gap-1.5 whitespace-nowrap px-3 py-2.5 text-xs sm:text-sm font-bold transition border-b-2
                                   {{ $isActive ? 'text-pink-700 border-pink-600' : 'text-zinc-600 border-transparent hover:text-pink-700 hover:border-pink-400' }}">
                                {{ $cat->name }}
                                @if($cat->children->isNotEmpty())
                                    <i class="fas fa-chevron-down text-[10px] opacity-50 group-hover/cat:rotate-180 transition-transform hidden md:inline"></i>
                                @endif
                            </a>

                            @if($cat->children->isNotEmpty())
                                <div class="hidden md:group-hover/cat:block absolute left-0 top-full w-[520px] max-w-[90vw] bg-white border border-zinc-200 rounded-b-2xl shadow-2xl z-50 p-6">
                                    <div class="grid grid-cols-2 gap-6">
                                        @foreach($cat->children as $child)
                                            @php
                                                $childParams = array_filter(request()->except('categoria', 'page'));
                                                $childParams['categoria'] = $child->slug;
                                            @endphp
                                            <div class="flex flex-col gap-2">
                                                <a href="{{ route('loja.index', $childParams) }}"
                                                   class="text-xs font-extrabold text-zinc-900 hover:text-pink-700 uppercase tracking-wider">
                                                    {{ $child->name }}
                                                </a>
                                                @foreach($child->children as $subChild)
                                                    @php
                                                        $subChildParams = array_filter(request()->except('categoria', 'page'));
                                                        $subChildParams['categoria'] = $subChild->slug;
                                                    @endphp
                                                    <a href="{{ route('loja.index', $subChildParams) }}"
                                                       class="text-xs text-zinc-600 hover:text-pink-700">
                                                        {{ $subChild->name }}
                                                    </a>
                                                @endforeach
                                            </div>
                                        @endforeach
                                    </div>
                                    <div class="mt-4 pt-3 border-t border-zinc-100">
                                        <a href="{{ route('loja.index', $params) }}" class="text-xs font-extrabold text-pink-700 hover:underline">
                                            Ver tudo em {{ $cat->name }} →
                                        </a>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </nav>
        @endif

        <!-- BARRA ÚNICA DE TAMANHOS -->
        @if(!empty($popularSizes))
        <section class="bg-white border-b border-zinc-200">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar">
                    <span class="shrink-0 text-[11px] font-extrabold uppercase tracking-wider text-zinc-600 mr-1">
                        Tam:
                    </span>
                    <a href="{{ route('loja.index', array_filter(request()->except('tamanho', 'tamanho_exato', 'page'))) }}"
                       class="shrink-0 px-3 py-1 rounded-full text-xs font-bold border transition
                           {{ $activeSize === '' ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-zinc-50 text-zinc-800 border-zinc-300 hover:border-pink-400 hover:bg-pink-50' }}">
                        Todos
                    </a>
                    @foreach($popularSizes as $sz)
                        @php
                            $isSzActive = $activeSize === $sz['label'];
                            $szParams = array_filter(request()->except('page'));
                            if ($isSzActive) {
                                unset($szParams['tamanho'], $szParams['tamanho_exato']);
                            } else {
                                $szParams['tamanho'] = $sz['label'];
                                $szParams['tamanho_exato'] = '1';
                            }
                        @endphp
                        <a href="{{ route('loja.index', $szParams) }}"
                           class="shrink-0 px-3 py-1 rounded-full text-xs font-bold border transition inline-flex items-center gap-1
                               {{ $isSzActive ? 'bg-pink-600 text-white border-pink-600 shadow-xs' : 'bg-white text-zinc-800 border-zinc-300 hover:border-pink-400 hover:bg-pink-50' }}">
                            <span>{{ $sz['label'] }}</span>
                            <span class="text-[10px] {{ $isSzActive ? 'text-pink-100' : 'text-zinc-500' }}">({{ $sz['total'] }})</span>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
        @endif

        <!-- VITRINE INICIAL (RECOLHE AUTOMATICAMENTE AO FILTRAR OU IR P/ PÁGINA 2) -->
        @if(!$isFilteredView)
            <!-- 1. BOLINHAS ESTILO STORIES (100% AUTOMÁTICAS) -->
            @if(!empty($stories))
            <section aria-label="Atalhos rápidos" class="bg-white border-b border-zinc-200 py-3">
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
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
                                <button type="button" onclick="openReelsModal(0)" class="snap-start flex flex-col items-center gap-1 shrink-0 w-[64px] sm:w-[74px] group cursor-pointer focus:outline-none">
                                    <div class="relative p-[2.5px] rounded-full {{ $ringClass }} shadow-sm group-hover:scale-105 transition">
                                        <div class="w-[54px] h-[54px] sm:w-[62px] sm:h-[62px] rounded-full bg-white p-[2px] overflow-hidden">
                                            <img src="{{ $st['thumb'] }}" alt="{{ $st['label'] }}" class="w-full h-full rounded-full object-cover">
                                        </div>
                                        @if(!empty($st['badge']))
                                            <span class="absolute -bottom-1 left-1/2 -translate-x-1/2 px-1.5 py-0.5 rounded-full bg-pink-600 text-white text-[9px] font-black leading-none shadow border border-white">
                                                {{ $st['badge'] }}
                                            </span>
                                        @endif
                                    </div>
                                    <span class="text-[11px] font-bold text-zinc-800 group-hover:text-pink-700 leading-tight text-center truncate w-full">
                                        {{ $st['label'] }}
                                    </span>
                                </button>
                            @else
                                <a href="{{ $st['url'] }}" @if(!empty($st['external'])) target="_blank" rel="noopener noreferrer" @endif
                                   class="snap-start flex flex-col items-center gap-1 shrink-0 w-[64px] sm:w-[74px] group">
                                    <div class="relative p-[2.5px] rounded-full {{ $ringClass }} shadow-sm group-hover:scale-105 transition">
                                        <div class="w-[54px] h-[54px] sm:w-[62px] sm:h-[62px] rounded-full bg-white p-[2px] overflow-hidden">
                                            <img src="{{ $st['thumb'] }}" alt="{{ $st['label'] }}" class="w-full h-full rounded-full object-cover">
                                        </div>
                                        @if(!empty($st['badge']))
                                            <span class="absolute -bottom-1 left-1/2 -translate-x-1/2 px-1.5 py-0.5 rounded-full {{ ($st['ring'] ?? '') === 'live' ? 'bg-red-600' : 'bg-zinc-900' }} text-white text-[9px] font-black leading-none shadow border border-white">
                                                {{ $st['badge'] }}
                                            </span>
                                        @endif
                                    </div>
                                    <span class="text-[11px] font-bold text-zinc-800 group-hover:text-pink-700 leading-tight text-center truncate w-full">
                                        {{ $st['label'] }}
                                    </span>
                                </a>
                            @endif
                        @endforeach
                    </div>
                </div>
            </section>
            @endif

            <!-- 2. FAIXA ÚNICA REELS: ACABOU DE SAIR DA ÚLTIMA LIVE -->
            @if(!empty($reelItems))
            <section id="reels" class="bg-white border-b border-zinc-200 py-5">
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3.5">
                        <div class="flex items-center gap-2">
                            <span class="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-pink-600 text-white text-xs">
                                <i class="fas fa-play ml-0.5"></i>
                            </span>
                            <h2 id="reelsSectionTitle" class="text-base sm:text-lg font-black text-zinc-900 tracking-tight">
                                @if(!empty($latestLive))
                                    Acabou de sair da Live #{{ $latestLive['id'] }}
                                @else
                                    Em Vídeo
                                @endif
                            </h2>
                            @if(!empty($latestLive))
                                <span id="reelsSectionCount" class="px-2 py-0.5 rounded-full bg-pink-100 text-pink-800 text-[11px] font-extrabold">
                                    {{ $latestLive['count'] }} vídeos
                                </span>
                            @endif
                        </div>

                        <div class="flex items-center gap-1.5">
                            @if(!empty($latestLive))
                                <button type="button" id="scopeBtnLatest" onclick="switchReelsScope('latest_live')"
                                        class="px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-900 text-white">
                                    Live #{{ $latestLive['id'] }}
                                </button>
                                <button type="button" id="scopeBtnAll" onclick="switchReelsScope('all')"
                                        class="px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-100 hover:bg-zinc-200 text-zinc-800">
                                    Todos os vídeos
                                </button>
                            @endif
                        </div>
                    </div>

                    <div class="relative">
                        <button type="button" onclick="scrollReelsRail(-1)" aria-label="Vídeos anteriores"
                                class="hidden md:flex items-center justify-center w-9 h-9 rounded-full bg-white border border-zinc-300 text-zinc-900 shadow-md hover:bg-zinc-100 absolute -left-3 top-1/2 -translate-y-1/2 z-10 cursor-pointer">
                            <i class="fas fa-chevron-left text-xs"></i>
                        </button>

                        <div id="reelsRail" class="flex gap-3 sm:gap-3.5 overflow-x-auto no-scrollbar snap-x scroll-smooth pb-1">
                            @foreach($reelItems as $idx => $r)
                                <button type="button" onclick="openReelsModal({{ $idx }})"
                                        class="snap-start shrink-0 w-[150px] sm:w-[184px] aspect-[9/16] rounded-2xl overflow-hidden relative bg-zinc-900 shadow-sm hover:shadow-lg transition group text-left cursor-pointer focus:outline-none">
                                    @if(!empty($r['thumb_url']))
                                        <img src="{{ $r['thumb_url'] }}" alt="{{ $r['nome'] }}" loading="lazy"
                                             class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                    @endif
                                    <div class="absolute inset-0 bg-gradient-to-t from-black/85 via-black/10 to-black/25"></div>

                                    <div class="absolute top-2 left-2 right-2 flex items-center justify-between gap-1">
                                        @if(!empty($r['tamanho']))
                                            <span class="px-2 py-0.5 rounded-md bg-zinc-900/90 text-white text-[10px] font-extrabold uppercase">
                                                Tam {{ $r['tamanho'] }}
                                            </span>
                                        @else
                                            <span></span>
                                        @endif
                                        <span class="w-7 h-7 rounded-full bg-pink-600/95 text-white flex items-center justify-center shadow group-hover:scale-110 transition">
                                            <i class="fas fa-play text-[10px] ml-0.5"></i>
                                        </span>
                                    </div>

                                    <div class="absolute bottom-2 left-2.5 right-2.5 text-white">
                                        <p class="text-[11px] font-bold leading-snug line-clamp-2">{{ $r['nome'] }}</p>
                                        <div class="mt-1 flex items-baseline gap-1.5">
                                            <span class="text-sm font-black text-white">{{ $r['final_price_fmt'] }}</span>
                                            @if(!empty($r['has_promo']))
                                                <span class="text-[10px] line-through text-zinc-300">{{ $r['preco_fmt'] }}</span>
                                            @endif
                                        </div>
                                    </div>
                                </button>
                            @endforeach
                        </div>

                        <button type="button" onclick="scrollReelsRail(1)" aria-label="Próximos vídeos"
                                class="hidden md:flex items-center justify-center w-9 h-9 rounded-full bg-white border border-zinc-300 text-zinc-900 shadow-md hover:bg-zinc-100 absolute -right-3 top-1/2 -translate-y-1/2 z-10 cursor-pointer">
                            <i class="fas fa-chevron-right text-xs"></i>
                        </button>
                    </div>
                </div>
            </section>
            @endif
        @endif

        <!-- Overlay do menu de filtros avançados -->
        <div id="filterOverlay" class="fixed inset-0 z-40 hidden bg-black/50" onclick="closeFilterMenu()"></div>

        <!-- Drawer de filtros avançados -->
        <aside id="filterDrawer"
               class="fixed left-0 top-0 z-50 h-full w-[88%] max-w-sm -translate-x-full overflow-y-auto border-r border-zinc-200 bg-white shadow-2xl transition-transform duration-300">
            <div class="sticky top-0 flex items-center justify-between border-b border-zinc-200 bg-white px-4 py-4">
                <h2 class="text-base font-extrabold text-zinc-900">Filtros</h2>
                <button type="button" onclick="closeFilterMenu()" aria-label="Fechar filtros"
                        class="flex h-9 w-9 items-center justify-center rounded-xl border border-zinc-300 bg-white text-zinc-800 hover:bg-zinc-100 cursor-pointer">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <form method="GET" action="{{ route('loja.index') }}" class="space-y-4 p-4">
                @if(request('categoria'))<input type="hidden" name="categoria" value="{{ request('categoria') }}">@endif
                @if(request('ordem'))<input type="hidden" name="ordem" value="{{ request('ordem') }}">@endif

                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Buscar</label>
                    <input type="text" name="q" value="{{ request('q') }}" placeholder="Nome, código, marca..."
                           class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500 focus:ring-2 focus:ring-pink-200">
                </div>

                <div class="space-y-2">
                    <label class="flex items-center gap-3 cursor-pointer rounded-xl border border-pink-200 bg-pink-50 p-3 select-none">
                        <input type="checkbox" name="com_video" value="1" {{ request('com_video') == '1' ? 'checked' : '' }}
                               class="h-4 w-4 rounded border-zinc-300 text-pink-600 focus:ring-pink-500">
                        <span class="text-sm font-bold text-pink-900 flex items-center gap-2">
                            <i class="fas fa-video text-pink-600"></i> Apenas peças com vídeo
                        </span>
                    </label>

                    @if(($quickStats['sobras_count'] ?? 0) > 0)
                    <label class="flex items-center gap-3 cursor-pointer rounded-xl border border-amber-200 bg-amber-50 p-3 select-none">
                        <input type="checkbox" name="sobras" value="1" {{ request('sobras') == '1' ? 'checked' : '' }}
                               class="h-4 w-4 rounded border-zinc-300 text-amber-600 focus:ring-amber-500">
                        <span class="text-sm font-bold text-amber-900 flex items-center gap-2">
                            <i class="fas fa-fire text-amber-600"></i> Sobras das Lives
                        </span>
                    </label>
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Tamanho</label>
                        <input type="text" name="tamanho" value="{{ request('tamanho') }}" placeholder="Ex: M, G, 40"
                               class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Cor</label>
                        <input type="text" name="cor" value="{{ request('cor') }}" placeholder="Ex: Preto"
                               class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Marca</label>
                        <input type="text" name="marca" value="{{ request('marca') }}" placeholder="Ex: Zara, Farm"
                               class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Estado</label>
                        <select name="estado"
                                class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                            <option value="">Todos</option>
                            <option value="novo" {{ request('estado') === 'novo' ? 'selected' : '' }}>Novo</option>
                            <option value="seminovo" {{ request('estado') === 'seminovo' ? 'selected' : '' }}>Seminovo</option>
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Preço mín.</label>
                        <input type="number" step="0.01" name="preco_min" value="{{ request('preco_min') }}" placeholder="0,00"
                               class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-bold uppercase tracking-wide text-zinc-700">Preço máx.</label>
                        <input type="number" step="0.01" name="preco_max" value="{{ request('preco_max') }}" placeholder="999,99"
                               class="w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm text-zinc-900 outline-none focus:border-pink-500">
                    </div>
                </div>

                <div class="flex gap-3 pt-2">
                    <button type="submit"
                            class="flex-1 rounded-xl bg-pink-600 hover:bg-pink-700 px-4 py-3 text-sm font-extrabold text-white transition cursor-pointer">
                        Aplicar
                    </button>
                    <a href="{{ route('loja.index') }}"
                       class="flex-1 rounded-xl border border-zinc-300 bg-white px-4 py-3 text-center text-sm font-bold text-zinc-800 hover:bg-zinc-100 transition">
                        Limpar
                    </a>
                </div>
            </form>
        </aside>

        <!-- 3. CATÁLOGO COMPLETO DA LOJA -->
        <main class="flex-grow mx-auto w-full max-w-7xl px-4 py-5 sm:px-6 lg:px-8">
            @if(request()->filled('success') || session('success'))
                <div class="mb-4 rounded-2xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-900 flex flex-wrap items-center justify-between gap-2">
                    <span><i class="fas fa-check-circle text-emerald-600 mr-1.5"></i> {{ request('success') ?: session('success') }}</span>
                    @auth
                        <a href="{{ route('portal.sacolinha') }}" class="text-xs font-extrabold underline text-emerald-800">
                            Ver Minha Sacolinha →
                        </a>
                    @endauth
                </div>
            @endif

            @if(request()->filled('error') || session('error'))
                <div class="mb-4 rounded-2xl border border-red-300 bg-red-50 px-4 py-3 text-sm font-semibold text-red-900">
                    <i class="fas fa-exclamation-circle text-red-600 mr-1.5"></i> {{ request('error') ?: session('error') }}
                </div>
            @endif

            <!-- Cabeçalho enxuto do catálogo + Atalhos + Ordenação -->
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                <div class="flex items-baseline gap-2.5">
                    <h1 class="text-lg sm:text-xl font-black tracking-tight text-zinc-900">
                        @if($filterLiveId)
                            Live #{{ $filterLiveId }}
                        @elseif(request('sobras') == '1')
                            Sobras das Lives
                        @elseif($categoriaAtiva)
                            {{ $categoriaAtiva->name }}
                        @else
                            Todas as Peças
                        @endif
                    </h1>
                    <span class="text-xs font-bold text-zinc-500">
                        {{ number_format($items->total(), 0, ',', '.') }} disponíveis
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    @if($isFilteredView && ($quickStats['video_count'] ?? 0) > 0)
                        <button type="button" onclick="openFilteredReels('{{ $activeSize ?: 'TODOS' }}')"
                                class="inline-flex items-center gap-1.5 rounded-xl bg-pink-600 hover:bg-pink-700 px-3 py-1.5 text-xs font-extrabold text-white transition cursor-pointer">
                            <i class="fas fa-play text-[10px]"></i>
                            <span>{{ $activeSize ? "Reels Tam {$activeSize}" : 'Ver em Reels' }}</span>
                        </button>
                    @endif

                    @if(($quickStats['sobras_count'] ?? 0) > 0)
                        @php
                            $sobrasParams = request()->except('page', 'live_id');
                            $hasSobrasFilter = request('sobras') == '1';
                            if ($hasSobrasFilter) { unset($sobrasParams['sobras']); } else { $sobrasParams['sobras'] = '1'; }
                        @endphp
                        <a href="{{ route('loja.index', $sobrasParams) }}"
                           class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-xs font-extrabold transition
                               {{ $hasSobrasFilter ? 'bg-amber-600 text-white border-amber-600' : 'bg-white text-zinc-800 border-zinc-300 hover:bg-amber-50 hover:border-amber-400' }}">
                            <i class="fas fa-fire {{ $hasSobrasFilter ? 'text-white' : 'text-amber-600' }}"></i>
                            <span>Sobras</span>
                        </a>
                    @endif

                    @if(($quickStats['video_count'] ?? 0) > 0 || request('com_video') == '1')
                        @php
                            $videoParams = request()->except('page');
                            $hasVideoFilter = request('com_video') == '1';
                            if ($hasVideoFilter) { unset($videoParams['com_video']); } else { $videoParams['com_video'] = '1'; }
                        @endphp
                        <a href="{{ route('loja.index', $videoParams) }}"
                           class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-xs font-extrabold transition
                               {{ $hasVideoFilter ? 'bg-pink-600 text-white border-pink-600' : 'bg-white text-zinc-800 border-zinc-300 hover:bg-pink-50 hover:border-pink-400' }}">
                            <i class="fas fa-video {{ $hasVideoFilter ? 'text-white' : 'text-pink-600' }}"></i>
                            <span>Vídeo</span>
                        </a>
                    @endif

                    <form method="GET" action="{{ route('loja.index') }}" class="inline">
                        @foreach(request()->except('ordem', 'page') as $k => $v)
                            @if(is_scalar($v))
                                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
                            @endif
                        @endforeach
                        <select name="ordem" onchange="this.form.submit()" aria-label="Ordenar por"
                                class="rounded-xl border border-zinc-300 bg-white px-2.5 py-1.5 text-xs font-bold text-zinc-800 outline-none focus:border-pink-500">
                            <option value="recentes" {{ ($ordem ?? 'recentes') === 'recentes' ? 'selected' : '' }}>Recentes</option>
                            <option value="menor_preco" {{ ($ordem ?? '') === 'menor_preco' ? 'selected' : '' }}>Menor preço</option>
                            <option value="maior_preco" {{ ($ordem ?? '') === 'maior_preco' ? 'selected' : '' }}>Maior preço</option>
                        </select>
                    </form>

                    <button type="button" onclick="openFilterMenu()"
                            class="inline-flex items-center gap-1.5 rounded-xl border border-zinc-300 bg-white px-3 py-1.5 text-xs font-extrabold text-zinc-800 hover:bg-zinc-100 transition cursor-pointer">
                        <i class="fas fa-sliders-h text-pink-600"></i>
                        <span>Filtros</span>
                    </button>
                </div>
            </div>

            <!-- Chips de filtros ativos -->
            @if(
                request()->filled('q') ||
                request()->filled('categoria') ||
                request()->filled('com_video') ||
                request()->filled('sobras') ||
                request()->filled('live_id') ||
                request()->filled('marca') ||
                request()->filled('cor') ||
                request()->filled('tamanho') ||
                request()->filled('estado') ||
                request()->filled('preco_min') ||
                request()->filled('preco_max')
            )
                <div class="mb-4 flex flex-wrap items-center gap-1.5">
                    @if(request('q'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">"{{ request('q') }}"</span>
                    @endif
                    @if($filterLiveId)
                        <span class="rounded-full bg-pink-600 px-3 py-1 text-xs font-bold text-white">Live #{{ $filterLiveId }}</span>
                    @endif
                    @if($categoriaAtiva)
                        <span class="rounded-full bg-zinc-900 px-3 py-1 text-xs font-bold text-white">{{ $categoriaAtiva->name }}</span>
                    @endif
                    @if(request('tamanho'))
                        <span class="rounded-full bg-pink-600 px-3 py-1 text-xs font-bold text-white">Tam {{ strtoupper(request('tamanho')) }}</span>
                    @endif
                    @if(request('marca'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">{{ request('marca') }}</span>
                    @endif
                    @if(request('cor'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">{{ request('cor') }}</span>
                    @endif
                    @if(request('estado'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">{{ ucfirst(request('estado')) }}</span>
                    @endif
                    @if(request('preco_min'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">Min R$ {{ request('preco_min') }}</span>
                    @endif
                    @if(request('preco_max'))
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-zinc-800 border border-zinc-300">Máx R$ {{ request('preco_max') }}</span>
                    @endif
                    <a href="{{ route('loja.index') }}"
                       class="rounded-full bg-zinc-200 hover:bg-zinc-300 px-3 py-1 text-xs font-extrabold text-zinc-900 transition">
                        ✕ Limpar
                    </a>
                </div>
            @endif

            @if($items->count() === 0)
                <div class="rounded-3xl border border-zinc-200 bg-white p-10 text-center shadow-xs">
                    <h2 class="text-base font-extrabold text-zinc-900">Nenhuma peça encontrada com esses filtros</h2>
                    <a href="{{ route('loja.index') }}"
                       class="mt-4 inline-flex items-center gap-2 rounded-xl bg-pink-600 hover:bg-pink-700 px-5 py-2.5 text-sm font-extrabold text-white transition">
                        Ver todas as peças
                    </a>
                </div>
            @else
                <div class="grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-4">
                    @foreach($items as $item)
                        @php
                            $hasPromotion = $item->final_price < $item->preco;
                            $imageCover = $item->medias
                                ->where('media_type', 'image')
                                ->sortBy([['is_cover', 'desc'], ['position', 'asc'], ['id', 'asc']])
                                ->first();
                            $videoCover = $item->medias->firstWhere('media_type', 'video');
                            $hasVideo = (bool) $videoCover;

                            $path = $imageCover?->thumbnail_url ?: $imageCover?->url ?: $videoCover?->thumbnail_url ?: $item->image;
                            $publicUrl = $path ? (str_starts_with($path, 'http') ? $path : \Illuminate\Support\Facades\Storage::url($path)) : null;
                            $alt = $imageCover?->alt_text ?: $item->nome_do_produto;
                            $firstCatName = $item->categorias->first()?->name;
                        @endphp

                        <article class="group overflow-hidden rounded-2xl border bg-white shadow-xs hover:shadow-lg transition flex flex-col {{ $hasPromotion ? 'border-pink-300 ring-1 ring-pink-200' : 'border-zinc-200' }}">
                            <a href="{{ route('loja.show', $item) }}" class="block relative aspect-[2/3] w-full overflow-hidden bg-zinc-100">
                                @if($publicUrl)
                                    <img src="{{ $publicUrl }}" alt="{{ $alt }}" loading="lazy"
                                         class="h-full w-full object-cover object-center transition duration-300 group-hover:scale-105" />
                                @else
                                    <div class="flex h-full w-full items-center justify-center text-xs font-semibold text-zinc-500">
                                        Ver peça
                                    </div>
                                @endif

                                @if(!empty($item->tamanho))
                                    <span class="absolute left-2 top-2 rounded-lg bg-zinc-900/90 px-2 py-0.5 text-[11px] font-extrabold uppercase text-white shadow-sm">
                                        Tam {{ $item->tamanho }}
                                    </span>
                                @endif

                                @if($hasVideo)
                                    <span class="absolute right-2 top-2 inline-flex items-center gap-1 rounded-full bg-black/80 px-2 py-0.5 text-[10px] font-extrabold text-white">
                                        <i class="fas fa-play text-pink-400 text-[9px]"></i> Vídeo
                                    </span>
                                @endif

                                @if($hasPromotion)
                                    @php $percent = round(100 - ($item->final_price / $item->preco * 100)); @endphp
                                    <span class="absolute right-2 bottom-2 rounded-full bg-red-600 px-2 py-0.5 text-[10px] font-extrabold text-white shadow-md">
                                        -{{ $percent }}%
                                    </span>
                                @endif
                            </a>

                            <div class="p-3 flex-1 flex flex-col justify-between gap-2">
                                <div>
                                    <div class="flex items-center justify-between gap-2 text-[10px] font-extrabold uppercase tracking-wider text-pink-700">
                                        <span class="truncate">{{ $item->marca ?: ($firstCatName ?: 'Minha Mania') }}</span>
                                        @if(!empty($item->estado))
                                            <span class="shrink-0 text-zinc-500 font-bold">{{ $item->estado }}</span>
                                        @endif
                                    </div>
                                    <a href="{{ route('loja.show', $item) }}" class="block mt-0.5">
                                        <h2 class="line-clamp-2 text-xs sm:text-sm font-bold leading-snug text-zinc-900 group-hover:text-pink-700 transition">
                                            {{ $item->nome_do_produto }}
                                        </h2>
                                    </a>
                                </div>

                                <div class="pt-2 border-t border-zinc-100 flex items-end justify-between gap-2">
                                    <div class="flex flex-col">
                                        @if($hasPromotion)
                                            <span class="text-[10px] font-semibold text-zinc-500 line-through">
                                                R$ {{ number_format((float) $item->preco, 2, ',', '.') }}
                                            </span>
                                            <span class="text-base font-extrabold text-red-600 tabular-nums leading-tight">
                                                {{ $item->formatted_final_price }}
                                            </span>
                                        @else
                                            <span class="text-base font-extrabold text-zinc-900 tabular-nums leading-tight">
                                                {{ $item->formatted_final_price }}
                                            </span>
                                        @endif
                                    </div>
                                    <a href="{{ route('loja.show', $item) }}"
                                       class="shrink-0 rounded-xl bg-pink-600 hover:bg-pink-700 px-3 py-1.5 text-xs font-extrabold text-white transition">
                                        Ver
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                <div class="mt-8">
                    {{ $items->appends(request()->query())->links() }}
                </div>
            @endif
        </main>

        <!-- Rodapé minimalista (3 selos + links legais) -->
        <footer class="border-t border-zinc-200 bg-white mt-8">
            <div class="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8 border-b border-zinc-100">
                <div class="flex flex-wrap items-center justify-center gap-x-8 gap-y-2 text-xs font-bold text-zinc-700">
                    <span class="inline-flex items-center gap-1.5"><i class="fas fa-shopping-bag text-pink-600"></i> Sacolinha aberta por 30 dias</span>
                    <span class="inline-flex items-center gap-1.5"><i class="fas fa-truck text-pink-600"></i> Junte tudo e pague 1 frete só</span>
                    <span class="inline-flex items-center gap-1.5"><i class="fab fa-whatsapp text-emerald-600"></i> Atendimento direto no WhatsApp</span>
                </div>
            </div>
            <div class="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-zinc-600">
                <div>&copy; {{ date('Y') }} <strong>Minha Mania Brechó</strong></div>
                <div class="flex flex-wrap items-center justify-center gap-4 font-semibold">
                    <a href="{{ route('legal.privacidade') }}" class="hover:text-pink-700">Privacidade</a>
                    <a href="{{ route('legal.termos') }}" class="hover:text-pink-700">Termos</a>
                    <a href="{{ route('login', ['tab' => 'email']) }}" class="text-zinc-500 hover:text-pink-700">
                        <i class="fas fa-lock text-[10px] mr-0.5"></i> Admin
                    </a>
                </div>
            </div>
        </footer>
    </div>

    <!-- PLAYER VERTICAL TELA CHEIA ESTILO REELS / TIKTOK -->
    <div id="reelsModal" class="fixed inset-0 z-50 bg-black hidden" role="dialog" aria-modal="true" aria-label="Vídeos das peças">
        <div class="fixed top-0 left-0 right-0 z-30 flex items-center justify-between px-4 pt-3 pb-6 bg-gradient-to-b from-black/80 to-transparent pointer-events-none">
            <div class="flex items-center gap-2 pointer-events-auto">
                <span id="reelsModalBadge" class="px-3 py-1 rounded-full bg-black/70 border border-white/25 text-white text-xs font-extrabold backdrop-blur-sm">
                    🎬 Reels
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

        <div id="reelsToast" class="hidden fixed top-16 left-1/2 -translate-x-1/2 z-40 px-4 py-2.5 rounded-xl bg-emerald-600 text-white text-xs font-extrabold shadow-xl text-center max-w-[90vw]"></div>
        <div id="reelsTrack" class="w-full h-full overflow-y-scroll no-scrollbar"></div>
    </div>

    <script>
        const filterDrawer = document.getElementById('filterDrawer');
        const filterOverlay = document.getElementById('filterOverlay');

        function openFilterMenu() {
            filterDrawer.classList.remove('-translate-x-full');
            filterOverlay.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
        }

        function closeFilterMenu() {
            filterDrawer.classList.add('-translate-x-full');
            filterOverlay.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
        }

        const IS_LOGGED_IN = @json($isLoggedIn);
        const REELS_FEED_URL = @json(route('loja.reels_feed'));
        const ADD_TO_BAG_URL = @json(route('loja.adicionar_item'));
        const LATEST_LIVE_INFO = @json($latestLive ?? null);
        const TOTAL_VIDEOS_COUNT = @json((int) ($quickStats['video_count'] ?? 0));
        const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        let reelsState = {
            scope: @json($reelsScope ?? 'all'),
            liveId: @json($latestLive['id'] ?? null),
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
            if (rail) rail.scrollBy({ left: dir * 400, behavior: 'smooth' });
        }

        function buildReelsFeedUrl(page = 1, limit = 14) {
            const params = new URLSearchParams({
                scope: reelsState.scope,
                tamanho: reelsState.size,
                page: String(page),
                limit: String(limit),
            });
            if (reelsState.scope === 'latest_live' && reelsState.liveId) {
                params.set('live_id', String(reelsState.liveId));
            }
            return `${REELS_FEED_URL}?${params.toString()}`;
        }

        async function switchReelsScope(scope) {
            reelsState.scope = scope;
            reelsState.size = 'TODOS';
            reelsState.page = 1;
            reelsState.hasMore = true;

            const btnLatest = document.getElementById('scopeBtnLatest');
            const btnAll = document.getElementById('scopeBtnAll');
            const titleEl = document.getElementById('reelsSectionTitle');
            const countEl = document.getElementById('reelsSectionCount');

            if (btnLatest && btnAll) {
                if (scope === 'latest_live') {
                    btnLatest.className = 'px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-900 text-white';
                    btnAll.className = 'px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-100 hover:bg-zinc-200 text-zinc-800';
                } else {
                    btnAll.className = 'px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-900 text-white';
                    btnLatest.className = 'px-3 py-1 rounded-full text-xs font-extrabold transition cursor-pointer bg-zinc-100 hover:bg-zinc-200 text-zinc-800';
                }
            }

            if (titleEl) {
                titleEl.textContent = (scope === 'latest_live' && LATEST_LIVE_INFO)
                    ? `Acabou de sair da Live #${LATEST_LIVE_INFO.id}`
                    : 'Todos os vídeos da loja';
            }
            if (countEl) {
                const n = (scope === 'latest_live' && LATEST_LIVE_INFO) ? LATEST_LIVE_INFO.count : TOTAL_VIDEOS_COUNT;
                countEl.textContent = `${n.toLocaleString('pt-BR')} vídeos`;
            }

            const rail = document.getElementById('reelsRail');
            if (rail) rail.innerHTML = '<div class="py-10 px-4 text-xs font-bold text-zinc-600">Carregando...</div>';

            try {
                const resp = await fetch(buildReelsFeedUrl(1, 14), { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                reelsState.items = Array.isArray(data.items) ? data.items : [];
                reelsState.hasMore = !!data.has_more;
                renderReelsRail();
            } catch (e) {
                console.error(e);
            }
        }

        async function openFilteredReels(size) {
            reelsState.scope = 'all';
            reelsState.size = size || 'TODOS';
            reelsState.page = 1;
            reelsState.hasMore = true;

            try {
                const resp = await fetch(buildReelsFeedUrl(1, 14), { headers: { 'Accept': 'application/json' } });
                const data = await resp.json();
                reelsState.items = Array.isArray(data.items) ? data.items : [];
                reelsState.hasMore = !!data.has_more;
                if (reelsState.items.length > 0) {
                    openReelsModal(0);
                } else {
                    alert('Nenhuma peça em vídeo encontrada nesse tamanho agora.');
                }
            } catch (e) {
                console.error(e);
            }
        }

        function renderReelsRail() {
            const rail = document.getElementById('reelsRail');
            if (!rail) return;
            rail.innerHTML = reelsState.items.map((r, idx) => `
                <button type="button" onclick="openReelsModal(${idx})"
                        class="snap-start shrink-0 w-[150px] sm:w-[184px] aspect-[9/16] rounded-2xl overflow-hidden relative bg-zinc-900 shadow-sm hover:shadow-lg transition group text-left cursor-pointer focus:outline-none">
                    ${r.thumb_url ? `<img src="${escHtml(r.thumb_url)}" alt="${escHtml(r.nome)}" loading="lazy" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">` : ''}
                    <div class="absolute inset-0 bg-gradient-to-t from-black/85 via-black/10 to-black/25"></div>
                    <div class="absolute top-2 left-2 right-2 flex items-center justify-between gap-1">
                        ${r.tamanho ? `<span class="px-2 py-0.5 rounded-md bg-zinc-900/90 text-white text-[10px] font-extrabold uppercase">Tam ${escHtml(r.tamanho)}</span>` : '<span></span>'}
                        <span class="w-7 h-7 rounded-full bg-pink-600/95 text-white flex items-center justify-center shadow group-hover:scale-110 transition">
                            <i class="fas fa-play text-[10px] ml-0.5"></i>
                        </span>
                    </div>
                    <div class="absolute bottom-2 left-2.5 right-2.5 text-white">
                        <p class="text-[11px] font-bold leading-snug line-clamp-2">${escHtml(r.nome)}</p>
                        <div class="mt-1 flex items-baseline gap-1.5">
                            <span class="text-sm font-black text-white">${escHtml(r.final_price_fmt)}</span>
                            ${r.has_promo ? `<span class="text-[10px] line-through text-zinc-300">${escHtml(r.preco_fmt)}</span>` : ''}
                        </div>
                    </div>
                </button>
            `).join('');
            rail.scrollLeft = 0;
        }

        function buildReelSlideHtml(item, idx) {
            const isAdded = reelsState.addedIds.has(item.id);
            const btnClass = isAdded ? 'bg-emerald-600 hover:bg-emerald-700 text-white' : 'bg-pink-600 hover:bg-pink-700 text-white';
            const btnLabel = isAdded ? '<i class="fas fa-check mr-1.5"></i>Na sua Sacolinha!' : '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha';

            return `
                <div class="reel-slide relative w-full flex items-center justify-center bg-black overflow-hidden" data-reel-index="${idx}" data-item-id="${item.id}">
                    <div class="relative w-full h-full max-w-[460px] mx-auto bg-black flex items-center justify-center">
                        <video class="reel-video w-full h-full object-cover cursor-pointer"
                               data-src="${escHtml(item.video_url)}"
                               poster="${escHtml(item.thumb_url || '')}"
                               playsinline webkit-playsinline loop preload="none"
                               onclick="toggleVideoPlay(this)"></video>

                        <div class="reel-pause-icon hidden pointer-events-none absolute inset-0 flex items-center justify-center">
                            <span class="w-16 h-16 rounded-full bg-black/60 text-white flex items-center justify-center text-2xl">
                                <i class="fas fa-play ml-1"></i>
                            </span>
                        </div>

                        <div class="absolute bottom-0 left-0 right-0 px-4 pt-16 pb-6 bg-gradient-to-t from-black/95 via-black/70 to-transparent text-white">
                            <div class="flex items-center gap-2 mb-1">
                                ${item.tamanho ? `<span class="px-2.5 py-0.5 rounded-md bg-white text-zinc-900 text-xs font-black uppercase">Tam ${escHtml(item.tamanho)}</span>` : ''}
                                <span class="text-xs font-bold text-pink-300 truncate">${escHtml(item.marca)}</span>
                            </div>
                            <h3 class="text-base font-extrabold leading-snug text-white line-clamp-2">${escHtml(item.nome)}</h3>
                            <div class="mt-1 flex items-baseline gap-2">
                                <span class="text-2xl font-black text-white">${escHtml(item.final_price_fmt)}</span>
                                ${item.has_promo ? `<span class="text-xs line-through text-zinc-300">${escHtml(item.preco_fmt)}</span><span class="px-2 py-0.5 rounded-full bg-red-600 text-white text-[10px] font-black">-${item.promo_percent}%</span>` : ''}
                            </div>
                            <div class="mt-3 flex items-center gap-2">
                                <button type="button" id="reelAddBtn_${item.id}" onclick="addReelItemToBag(${item.id}, '${escHtml(item.show_url)}')"
                                        class="flex-1 py-3 px-4 rounded-xl text-sm font-extrabold shadow-lg transition cursor-pointer ${btnClass}">
                                    ${btnLabel}
                                </button>
                                <a href="${escHtml(item.show_url)}"
                                   class="shrink-0 py-3 px-3.5 rounded-xl bg-white/20 hover:bg-white/30 border border-white/30 text-white text-xs font-extrabold backdrop-blur-sm transition">
                                    Detalhes
                                </a>
                            </div>
                            <p class="mt-2 text-[11px] text-zinc-300 text-center">
                                <i class="fas fa-chevron-up text-[10px] mr-1"></i>Deslize para o próximo vídeo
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

            if (reelsState.scope === 'latest_live' && LATEST_LIVE_INFO) {
                badge.textContent = `🎬 Live #${LATEST_LIVE_INFO.id}`;
            } else if (reelsState.size !== 'TODOS') {
                badge.textContent = `🎬 Reels • Tam ${reelsState.size}`;
            } else {
                badge.textContent = '🎬 Todos os vídeos';
            }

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
                track.querySelectorAll('video').forEach(v => { v.pause(); v.removeAttribute('src'); v.load(); });
                track.innerHTML = '';
            }
            if (reelObserver) { reelObserver.disconnect(); reelObserver = null; }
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

            if (!video.src && video.dataset.src) video.src = video.dataset.src;
            video.muted = reelsState.muted;

            const pauseIcon = slide.querySelector('.reel-pause-icon');
            if (pauseIcon) pauseIcon.classList.add('hidden');

            const p = video.play();
            if (p && typeof p.catch === 'function') {
                p.catch(() => {
                    video.muted = true;
                    reelsState.muted = true;
                    updateMuteUI();
                    video.play().catch(() => {});
                });
            }

            const nextSlide = document.querySelector(`#reelsTrack [data-reel-index="${idx + 1}"]`);
            if (nextSlide) {
                const nextVideo = nextSlide.querySelector('video');
                if (nextVideo && !nextVideo.src && nextVideo.dataset.src) {
                    nextVideo.preload = 'metadata';
                    nextVideo.src = nextVideo.dataset.src;
                }
            }

            if (reelsState.hasMore && !reelsState.loading && idx >= reelsState.items.length - 3) {
                loadMoreReels();
            }
        }

        async function loadMoreReels() {
            reelsState.loading = true;
            const nextPage = reelsState.page + 1;
            try {
                const resp = await fetch(buildReelsFeedUrl(nextPage, 12), { headers: { 'Accept': 'application/json' } });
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
            } catch (e) { console.error(e); } finally { reelsState.loading = false; }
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
            icon.className = reelsState.muted ? 'fas fa-volume-mute' : 'fas fa-volume-up';
            label.textContent = reelsState.muted ? 'Mudo' : 'Som';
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
            if (!IS_LOGGED_IN) { window.location.href = showUrl; return; }
            if (reelsState.addedIds.has(itemId)) { showReelsToast('Esta peça já está na sua sacolinha! 🛍️'); return; }

            const btn = document.getElementById(`reelAddBtn_${itemId}`);
            if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1.5"></i>Reservando...'; }

            try {
                const resp = await fetch(ADD_TO_BAG_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
                    body: JSON.stringify({ item_id: itemId, quantity: 1 }),
                });
                const data = await resp.json().catch(() => ({}));
                if (resp.status === 401 || data.needs_auth) { window.location.href = showUrl; return; }
                if (resp.ok && data.success) {
                    reelsState.addedIds.add(itemId);
                    if (btn) {
                        btn.className = 'flex-1 py-3 px-4 rounded-xl text-sm font-extrabold shadow-lg transition cursor-pointer bg-emerald-600 hover:bg-emerald-700 text-white';
                        btn.innerHTML = '<i class="fas fa-check mr-1.5"></i>Na sua Sacolinha!';
                    }
                    const badge = document.getElementById('headerSacolinhaCount');
                    if (badge) {
                        const cur = parseInt(badge.textContent || '0', 10) || 0;
                        badge.textContent = String(data.sacolinha_count ?? (cur + 1));
                    }
                    showReelsToast('✅ Peça reservada na sua sacolinha!');
                } else {
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha'; }
                    showReelsToast(data.message || 'Esta peça não está mais disponível.', true);
                }
            } catch (e) {
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-shopping-bag mr-1.5"></i>Colocar na Sacolinha'; }
                showReelsToast('Erro de conexão ao reservar.', true);
            }
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeFilterMenu();
                closeReelsModal();
            }
            const modal = document.getElementById('reelsModal');
            if (modal && !modal.classList.contains('hidden')) {
                if (event.key === 'ArrowDown') { event.preventDefault(); stepReel(1); }
                else if (event.key === 'ArrowUp') { event.preventDefault(); stepReel(-1); }
            }
        });

        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register('/sw.js').catch(function () {});
            });
        }
    </script>
</body>
</html>
