/**
 * Minha Mania - Service Worker (v2 - Modo Silencioso & Seguro)
 * Progressive Web App (PWA)
 *
 * Regras de segurança:
 * - NUNCA faz cache de HTML autenticado, /portal, /checkout, /p/, /api, /admin ou JSON/AJAX.
 * - Navegações HTML sempre vão direto para a rede; só exibe /offline.html se realmente estiver offline.
 * - Cache apenas para assets estáticos imutáveis (ícones, fontes, CSS/JS/imagens estáticas).
 */

const CACHE_NAME = 'minhamania-pwa-v2';
const OFFLINE_URL = '/offline.html';

const STATIC_PRECACHE = [
  OFFLINE_URL,
  '/manifest.json',
  '/favicon.ico',
  '/favicon-32x32.png',
  '/favicon-16x16.png',
  '/apple-touch-icon.png',
  '/android-chrome-192x192.png',
  '/android-chrome-512x512.png'
];

// Instalação do Service Worker e pré-cache apenas de recursos estáticos vitais
self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => cache.addAll(STATIC_PRECACHE))
      .then(() => self.skipWaiting())
  );
});

// Ativação e limpeza automática de versões antigas de cache (remove HTMLs cacheados da v1)
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((cacheNames) =>
        Promise.all(
          cacheNames.map((name) => (name !== CACHE_NAME ? caches.delete(name) : Promise.resolve()))
        )
      )
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;

  // Apenas requisições GET são avaliadas
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);

  // Ignora protocolos não-HTTP(S)
  if (url.protocol !== 'http:' && url.protocol !== 'https:') {
    return;
  }

  // NUNCA interceptar rotas autenticadas, financeiras, administrativas, autologin ou APIs
  const bypassPrefixes = [
    '/admin',
    '/live-admin',
    '/telescope',
    '/api',
    '/portal',
    '/checkout',
    '/p/',
    '/login',
    '/logout',
    '/register',
    '/password',
    '/mercadopago',
    '/sacolinha',
    '/loja/auth'
  ];

  if (bypassPrefixes.some((prefix) => url.pathname === prefix || url.pathname.startsWith(prefix))) {
    // Em navegação direta sem internet nessas rotas, cai na tela offline sem nunca servir cache velho
    if (request.mode === 'navigate') {
      event.respondWith(
        fetch(request).catch(async () => {
          const offlinePage = await caches.match(OFFLINE_URL);
          return offlinePage || new Response('Você está sem conexão com a internet.', {
            status: 503,
            headers: { 'Content-Type': 'text/plain; charset=utf-8' }
          });
        })
      );
    }
    return;
  }

  // 1. Navegações HTML gerais: SEMPRE rede direta (nunca grava HTML em cache para evitar dados/CSRF vencidos)
  if (request.mode === 'navigate' || (request.headers.get('accept') || '').includes('text/html')) {
    event.respondWith(
      fetch(request).catch(async () => {
        const offlinePage = await caches.match(OFFLINE_URL);
        return offlinePage || new Response('Você está sem conexão com a internet.', {
          status: 503,
          headers: { 'Content-Type': 'text/plain; charset=utf-8' }
        });
      })
    );
    return;
  }

  // 2. Apenas assets estáticos puros (CSS, JS, Fontes, Ícones, Imagens) -> Stale-While-Revalidate
  const isStaticAsset =
    /\.(css|js|woff2?|ttf|png|jpe?g|gif|svg|ico|webp)$/i.test(url.pathname) ||
    url.hostname.includes('cdn.jsdelivr.net') ||
    url.hostname.includes('cdnjs.cloudflare.com') ||
    url.hostname.includes('fonts.googleapis.com') ||
    url.hostname.includes('fonts.gstatic.com');

  if (isStaticAsset) {
    event.respondWith(
      caches.match(request).then((cachedResponse) => {
        const fetchPromise = fetch(request)
          .then((networkResponse) => {
            if (networkResponse && networkResponse.status === 200) {
              const responseToCache = networkResponse.clone();
              caches.open(CACHE_NAME).then((cache) => {
                cache.put(request, responseToCache);
              });
            }
            return networkResponse;
          })
          .catch(() => cachedResponse);

        return cachedResponse || fetchPromise;
      })
    );
    return;
  }

  // Demais requisições (JSON, XHR, etc.): sempre direto na rede, sem cache
});
