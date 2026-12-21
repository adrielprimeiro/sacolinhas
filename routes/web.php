<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\SacolinhaController;
use App\Http\Controllers\Admin\AdminSacolinhaController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\ContaCorrenteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\ImportItemsController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\TwilioOutController;
use App\Http\Controllers\LiveWhatsAppController;
use App\Http\Controllers\Admin\AdminPedidoController;
use App\Http\Controllers\Admin\ChatController;
use App\Http\Controllers\PortalClienteController;
use App\Http\Controllers\SacolinhaVencidaController;
use App\Http\Controllers\Admin\ClubeMensalidadesController;
use App\Http\Controllers\ClassificacaoFinanceiraController;
use App\Http\Controllers\LojaController;
use App\Http\Controllers\OrphanPhotoController;
use App\Http\Controllers\ImageGroupController;
use App\Http\Controllers\ItemMediaController;
//use App\Http\Controllers\GeminiBatchImageEditController;
//use App\Http\Controllers\ImagemBatchController;
use App\Http\Controllers\PontuacoesController;
use App\Http\Controllers\Admin\GruposController;
use App\Http\Controllers\Admin\LiveMovimentacaoController;
use App\Http\Controllers\Admin\AdminNotaFiscalController;

// Webhook MercadoPago
Route::post('/mercadopago/webhook', [\App\Http\Controllers\MercadoPagoController::class, 'webhook'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

// Webhook Melhor Envio (URL /api/webhooks/melhorenvio configurada pelo usuário)
Route::post('/api/webhooks/melhorenvio', [\App\Http\Controllers\Api\MelhorEnvioWebhookController::class, 'handle'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

// Webhook Banco Inter Pix
Route::post('/api/webhooks/inter', [\App\Http\Controllers\Api\InterWebhookController::class, 'handle'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

// Webhook Evolution API
Route::post('/api/webhooks/evolution', [\App\Http\Controllers\Api\EvolutionWebhookController::class, 'handle'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

// Live Chat Webhook (recebe mensagens do browser)
Route::match(['POST', 'OPTIONS'], '/api/live-chat/message', [\App\Http\Controllers\Admin\LiveChatController::class, 'receiveMessage'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::get('/api/active-tiktok-lives', [\App\Http\Controllers\Admin\LiveChatController::class, 'getActiveTiktokLives']);
Route::match(['POST', 'OPTIONS'], '/api/live-chat/message-batch', [\App\Http\Controllers\Admin\LiveChatController::class, 'receiveMessageBatch'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::match(['GET', 'OPTIONS'], '/api/live-chat/outbound-queue', [\App\Http\Controllers\Admin\LiveChatController::class, 'getOutboundQueue'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::match(['POST', 'OPTIONS'], '/api/live-chat/outbound-ack', [\App\Http\Controllers\Admin\LiveChatController::class, 'ackOutboundQueue'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);



// Rota que vai disparar o envio das imagens
//Route::get('/teste-enviar-gemini', [App\Http\Controllers\ImagemBatchController::class, 'enviarParaEdicao']);


//Editar Imagem Batch
//Route::post('/image-edits/batch', [GeminiBatchImageEditController::class, 'submit']);
//Route::get('/image-edits/batch/{batchId}', [GeminiBatchImageEditController::class, 'show']);
//Route::get('/image-edits/batch/{batchId}/status', [GeminiBatchImageEditController::class, 'status']);



// ===== ROTAS DE AUTENTICAÇÃO =====
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

Route::get('/register', [\App\Http\Controllers\StoreQuickAuthController::class, 'showRegisterForm'])->name('register');
Route::post('/register', [\App\Http\Controllers\StoreQuickAuthController::class, 'registerClient'])
    ->middleware('throttle:10,10');

// Acesso rápido por WhatsApp (OTP) e login AJAX para a Loja Online
Route::post('/loja/auth/solicitar-codigo', [\App\Http\Controllers\StoreQuickAuthController::class, 'requestWhatsAppCode'])
    ->middleware('throttle:10,1')
    ->name('loja.auth.request-code');
Route::post('/loja/auth/verificar-codigo', [\App\Http\Controllers\StoreQuickAuthController::class, 'verifyWhatsAppCode'])
    ->middleware('throttle:15,1')
    ->name('loja.auth.verify-code');
Route::post('/loja/auth/email-login', [\App\Http\Controllers\StoreQuickAuthController::class, 'ajaxEmailLogin'])
    ->middleware('throttle:15,1')
    ->name('loja.auth.email-login');

// Sitemap XML para SEO
Route::get('/sitemap.xml', [LojaController::class, 'sitemap'])->name('sitemap');

Route::get('/password/reset', function () {
    return view('auth.forgot-password');
})->name('password.request');

// ===== ROTAS PÚBLICAS (SITE ÚNICO UNIFICADO) =====

Route::get('/', [LojaController::class, 'index'])->name('loja.index');
Route::get('/loja/reels-feed', [LojaController::class, 'reelsFeed'])->name('loja.reels_feed');

// Verificação automática de domínio para TikTok Developers
Route::get('/tiktok{hash}.txt', function ($hash) {
    return response("tiktok-developers-site-verification={$hash}\n{$hash}\ntiktok{$hash}", 200)
        ->header('Content-Type', 'text/plain');
});

// Rota pública de pagamento direto (sem login via Token)
Route::get('/checkout/pagamento/{token}', [App\Http\Controllers\Portal\CheckoutController::class, 'pagamentoToken'])->name('portal.checkout.pagamento');

// Rota pública de autologin seguro no portal do cliente (Signed URL + Link Curto /p/{code})
Route::get('/portal/autologin/{user}', [App\Http\Controllers\Portal\CheckoutController::class, 'autologin'])->name('portal.autologin')->middleware('signed');
Route::get('/p/{code}', [App\Http\Controllers\Portal\CheckoutController::class, 'shortAutologin'])
    ->where('code', '[A-Za-z0-9]{6,16}')
    ->name('portal.short_autologin');

// =====================================================================
// ===== MÓDULO FINANCEIRO (Regime de Competência + Caixa) =============
// =====================================================================
use App\Http\Controllers\Financeiro\FinanceiroDashboardController;

// Route para o dashboard financeiro acessível pelo link do menu principal
Route::get('admin/financeiro', [FinanceiroDashboardController::class, 'index'])->name('admin.financeiro.index')->middleware(['auth', 'check.admin']);
use App\Http\Controllers\Financeiro\LancamentoController;
use App\Http\Controllers\Financeiro\ContaBancariaController;
use App\Http\Controllers\Financeiro\OrcamentoController;
use App\Http\Controllers\Financeiro\ConciliacaoController;
use App\Http\Controllers\Financeiro\PessoaController;
use App\Http\Controllers\Financeiro\MovimentacaoController;

Route::middleware(['auth', 'check.admin'])->prefix('admin/financeiro')->name('financeiro.')->group(function () {
    // Dashboard
    Route::get('/', [FinanceiroDashboardController::class, 'index'])->name('dashboard');

    // Contas Bancárias
    Route::prefix('contas')->name('contas.')->group(function () {
        Route::get('/',                          [ContaBancariaController::class, 'index'])->name('index');
        Route::post('/',                         [ContaBancariaController::class, 'store'])->name('store');
        Route::put('/{contaBancaria}',           [ContaBancariaController::class, 'update'])->name('update');
        Route::delete('/{contaBancaria}',        [ContaBancariaController::class, 'destroy'])->name('destroy');
        Route::get('/{contaBancaria}/extrato',   [ContaBancariaController::class, 'extrato'])->name('extrato');
    });

    // Lançamentos
    Route::prefix('lancamentos')->name('lancamentos.')->group(function () {
        Route::get('/',                          [LancamentoController::class, 'index'])->name('index');
        Route::post('/',                         [LancamentoController::class, 'store'])->name('store');
        Route::get('/{lancamento}',              [LancamentoController::class, 'show'])->name('show');
        Route::put('/{lancamento}',              [LancamentoController::class, 'update'])->name('update');
        Route::delete('/{lancamento}',           [LancamentoController::class, 'destroy'])->name('destroy');
        Route::post('/{lancamento}/baixar',      [LancamentoController::class, 'baixar'])->name('baixar');
        Route::post('/{lancamento}/cancelar',    [LancamentoController::class, 'cancelar'])->name('cancelar');
    });

    // AJAX Selects
    Route::get('/search/pessoas',        [LancamentoController::class, 'searchPessoas'])->name('search.pessoas');
    Route::get('/search/classificacoes', [LancamentoController::class, 'searchClassificacoes'])->name('search.classificacoes');

    Route::get('/movimentacoes', [MovimentacaoController::class, 'index'])->name('movimentacoes.index');
    Route::post('/movimentacoes/transferir', [MovimentacaoController::class, 'transferir'])->name('movimentacoes.transferir');
    Route::put('/movimentacoes/{movimentacao}', [MovimentacaoController::class, 'update'])->name('movimentacoes.update');
    Route::delete('/movimentacoes/{movimentacao}', [MovimentacaoController::class, 'destroy'])->name('movimentacoes.destroy');

    Route::prefix('orcamento')->name('orcamento.')->group(function () {
        Route::get('/',    [OrcamentoController::class, 'index'])->name('index');
        Route::post('/',   [OrcamentoController::class, 'upsert'])->name('upsert');
        Route::post('/replicar', [OrcamentoController::class, 'replicar'])->name('replicar');
    });

    Route::get('/fluxo-de-caixa', [\App\Http\Controllers\Financeiro\FluxoCaixaController::class, 'index'])->name('fluxodecaixa');
    Route::get('/relatorio-gerencial', [\App\Http\Controllers\Financeiro\RelatorioGerencialController::class, 'index'])->name('relatoriogerencial');
    Route::get('/dre', [\App\Http\Controllers\Financeiro\DreController::class, 'index'])->name('dre');

    // Conciliação
    Route::prefix('conciliacao')->name('conciliacao.')->group(function () {
        Route::get('/',                [ConciliacaoController::class, 'index'])->name('index');
        Route::get('/auto-sync',       [ConciliacaoController::class, 'autoSync'])->name('auto-sync');
        Route::get('/auditoria',       [ConciliacaoController::class, 'auditoria'])->name('auditoria');
        Route::post('/auditoria/desvincular/{transacao}', [ConciliacaoController::class, 'desvincular'])->name('auditoria.desvincular');
        Route::post('/vincular',       [ConciliacaoController::class, 'vincular'])->name('vincular');
        Route::post('/vincular-multiplos', [ConciliacaoController::class, 'vincularMultiplos'])->name('vincular-multiplos');
        Route::post('/sincronizar-mp', [ConciliacaoController::class, 'sincronizarMp'])->name('sincronizar-mp');
        Route::post('/sincronizar-inter', [ConciliacaoController::class, 'sincronizarInter'])->name('sincronizar-inter');
        Route::post('/importar',       [ConciliacaoController::class, 'importarOfx'])->name('importar');
        Route::post('/criar-rapido',   [ConciliacaoController::class, 'criarRapido'])->name('criar-rapido');
        Route::post('/desmembrar-criar-rapido', [ConciliacaoController::class, 'desmembrarCriarRapido'])->name('desmembrar-criar-rapido');
        Route::get('/buscar-pessoas',  [ConciliacaoController::class, 'buscarPessoas'])->name('buscar-pessoas');
        Route::get('/buscar-lancamentos', [ConciliacaoController::class, 'buscarLancamentos'])->name('buscar-lancamentos');
        Route::get('/get-sugestao-pessoa/{transacao}', [ConciliacaoController::class, 'getSugestaoPessoa'])->name('get-sugestao-pessoa');
        Route::post('/{transacao}/ignorar', [ConciliacaoController::class, 'ignorar'])->name('ignorar');
        Route::post('/{transacao}/restaurar', [ConciliacaoController::class, 'restaurarTransacao'])->name('restaurar');
        Route::post('/transferencia', [ConciliacaoController::class, 'conciliarTransferencia'])->name('transferencia');
        Route::post('/auto-conciliar-transferencias', [ConciliacaoController::class, 'autoConciliarTransferencias'])->name('auto-conciliar-transferencias');
        Route::post('/sincronizar-comprovantes', [ConciliacaoController::class, 'sincronizarComprovantes'])->name('sincronizar-comprovantes');
        Route::post('/conciliar-comprovante', [ConciliacaoController::class, 'conciliarComComprovante'])->name('conciliar-comprovante');
        Route::post('/regras',         [ConciliacaoController::class, 'salvarRegra'])->name('regras.salvar');
        Route::delete('/regras/{id}',  [ConciliacaoController::class, 'excluirRegra'])->name('regras.excluir');
    });

    // Pessoas (Contatos)
    Route::prefix('pessoas')->name('pessoas.')->group(function () {
        Route::get('/',              [PessoaController::class, 'index'])->name('index');
        Route::post('/',             [PessoaController::class, 'store'])->name('store');
        Route::get('/{pessoa}',      [PessoaController::class, 'show'])->name('show');
        Route::put('/{pessoa}',      [PessoaController::class, 'update'])->name('update');
        Route::delete('/{pessoa}',   [PessoaController::class, 'destroy'])->name('destroy');
    });
});

// Rota para o Módulo de Conta Corrente (Antigo Financeiro)
Route::middleware(['auth', 'check.admin'])->prefix('admin/financeiro')->group(function () {
    Route::post('conta-corrente/gerar-recarga', [\App\Http\Controllers\ContaCorrenteController::class, 'gerarRecarga'])
        ->name('admin.conta_corrente.gerar_recarga');
});

Route::middleware(['auth', 'check.admin'])->prefix('admin/financeiro')->resource('conta-corrente', \App\Http\Controllers\ContaCorrenteController::class)->names([
    'index'   => 'admin.conta_corrente.index',
    'create'  => 'admin.conta_corrente.create',
    'store'   => 'admin.conta_corrente.store',
    'show'    => 'admin.conta_corrente.show',
    'edit'    => 'admin.conta_corrente.edit',
    'update'  => 'admin.conta_corrente.update',
    'destroy' => 'admin.conta_corrente.destroy',
])->parameters([
    'conta-corrente' => 'financeiro'
]);

// ===== ROTAS PROTEGIDAS ORIGINAIS =====
Route::middleware('auth')->group(function () {
    
    // Todas as rotas administrativas originais agora exigem check.admin
    Route::middleware('check.admin')->group(function () {
        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/home', function () {
        return redirect('/dashboard');
    })->name('home');

    // ===== CLIENTES =====
    Route::resource('clientes', ClienteController::class);
    
    // Ação específica para bloquear/desbloquear cliente
    Route::patch('clientes/{cliente}/toggle-block', [ClienteController::class, 'toggleBlock'])
         ->name('clientes.toggle_block');
    
    // Rota para exportar clientes (opcional)
    Route::get('clientes/export/{format?}', [ClienteController::class, 'export'])
         ->name('clientes.export');

    // ===== ITEMS =====
    Route::resource('items', ItemController::class);
	Route::get('/inventario', [ItemController::class, 'inventario'])->name('inventario');
	Route::get('/inventario/scanner', [ItemController::class, 'inventarioScanner'])->name('inventario.scanner');
	Route::get('/inventario/local/{localizacao}', [ItemController::class, 'inventarioLocalDetalhes'])->name('inventario.local');
	Route::get('/inventario/itens-local', [ItemController::class, 'inventarioItensLocal'])->name('inventario.itens-local');
	Route::get('/inventario/conferencias', [ItemController::class, 'inventarioConferenciasIndex'])->name('inventario.conferencias.index');
	Route::get('/inventario/conferencias/{id}', [ItemController::class, 'inventarioConferenciaShow'])->name('inventario.conferencias.show');
	Route::post('/inventario/processar', [ItemController::class, 'inventarioProcessar'])->name('inventario.processar');

    // ALOCAÇÃO (ENDEREÇAMENTO)
    Route::get('/alocacao/scanner', [ItemController::class, 'alocacaoScanner'])->name('alocacao.scanner');
    Route::post('/alocacao/processar', [ItemController::class, 'alocacaoProcessar'])->name('alocacao.processar');

    // SEVERINO AI
    Route::get('/severino', [\App\Http\Controllers\Admin\SeverinoController::class, 'index'])->name('severino.index');
    Route::post('/severino/ask', [\App\Http\Controllers\Admin\SeverinoController::class, 'ask'])->name('severino.ask');

    // Movimentação Live Scanner
    Route::get('/live/movimentacao/scanner', [LiveMovimentacaoController::class, 'scanner'])->name('live.scanner');
    Route::post('/live/movimentacao/scanner/ida', [LiveMovimentacaoController::class, 'processarIda'])->name('live.scanner.ida');
    Route::post('/live/movimentacao/scanner/volta', [LiveMovimentacaoController::class, 'processarVolta'])->name('live.scanner.volta');



    // Admin Items
    Route::prefix('admin')->group(function () {

        // ===== IMPORTADOR HÍBRIDO DE GRADE MELISSA (EXCLUSIVO MATRIZ) =====
        Route::prefix('melissa-grade')->name('admin.melissa-grade.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'index'])->name('index');
            Route::post('/sync-catalog', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'syncCatalog'])->name('sync-catalog');
            Route::post('/upload', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'uploadBatch'])->name('upload');
            Route::get('/catalog/search', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'searchCatalog'])->name('catalog.search');
            Route::get('/lote/{batch}', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'show'])->name('show');
            Route::delete('/lote/{batch}', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'destroyBatch'])->name('destroy');
            Route::post('/lote/{batch}/memorize', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'memorizeBatch'])->name('memorize');
            Route::get('/lote/{batch}/export/xlsx', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'exportXlsx'])->name('export.xlsx');
            Route::get('/lote/{batch}/export/csv', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'exportCsv'])->name('export.csv');
            Route::post('/lote/{batch}/export/sheets', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'exportGoogleSheets'])->name('export.sheets');
            Route::patch('/item/{item}', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'updateItem'])->name('item.update');
            Route::post('/item/{item}/lens', [\App\Http\Controllers\Admin\MelissaGradeController::class, 'searchLens'])->name('item.lens');
        });

        // ===== LIVE CHAT & DASHBOARD =====
        Route::get('live-dashboard', [\App\Http\Controllers\Admin\LiveDashboardController::class, 'index'])->name('admin.lives.dashboard');
        Route::get('live-chat', [\App\Http\Controllers\Admin\LiveChatController::class, 'dashboard'])->name('admin.live-chat.dashboard');
        Route::get('live-feed', [\App\Http\Controllers\Admin\LiveChatController::class, 'feed'])->name('admin.live-chat.feed');
        Route::get('live-chat/feed', [\App\Http\Controllers\Admin\LiveChatController::class, 'feed']); // Alias para compatibilidade
        Route::get('live-bipagem', [\App\Http\Controllers\Admin\LiveChatController::class, 'bipagem'])->name('admin.live-chat.bipagem');
        Route::get('live-contador', [\App\Http\Controllers\Admin\LiveChatController::class, 'contador'])->name('admin.live-chat.contador');
        Route::get('live-contador/data', [\App\Http\Controllers\Admin\LiveChatController::class, 'getContadorData'])->name('admin.live-chat.contador-data');
        Route::get('lives/{liveId}/chat-data', [\App\Http\Controllers\Admin\LiveChatController::class, 'getChatData'])->name('admin.live-chat.data');
        Route::get('lives/{liveId}/recent-items', [\App\Http\Controllers\Admin\LiveChatController::class, 'getRecentItems'])->name('admin.live-chat.recent-items');
        Route::post('live-chat/add-to-bag', [\App\Http\Controllers\Admin\LiveChatController::class, 'addToBag'])->name('admin.live-chat.add-to-bag');
        Route::post('live-chat/ignore', [\App\Http\Controllers\Admin\LiveChatController::class, 'ignoreRequest'])->name('admin.live-chat.ignore');
        Route::post('live-chat/link-user', [\App\Http\Controllers\Admin\LiveChatController::class, 'linkUser'])->name('admin.live-chat.link-user');
        Route::post('live-chat/create-quick-client', [\App\Http\Controllers\Admin\LiveChatController::class, 'createQuickClient'])->name('admin.live-chat.create-quick-client');
        Route::post('live-chat/pre-register-user', [\App\Http\Controllers\Admin\LiveChatController::class, 'preRegisterUser'])->name('admin.live-chat.pre-register-user');
        Route::post('live-chat/toggle-pause', [\App\Http\Controllers\Admin\LiveChatController::class, 'togglePause'])->name('admin.live-chat.toggle-pause');
        Route::post('live-chat/toggle-instagram', [\App\Http\Controllers\Admin\LiveChatController::class, 'toggleInstagram'])->name('admin.live-chat.toggle-instagram');
        Route::post('live-chat/toggle-tiktok', [\App\Http\Controllers\Admin\LiveChatController::class, 'toggleTiktok'])->name('admin.live-chat.toggle-tiktok');
        Route::post('live-chat/toggle-youtube', [\App\Http\Controllers\Admin\LiveChatController::class, 'toggleYoutube'])->name('admin.live-chat.toggle-youtube');
        Route::post('live-chat/send-outbound', [\App\Http\Controllers\Admin\LiveChatController::class, 'sendOutboundChatMessage'])->name('admin.live-chat.send-outbound');
        Route::post('live-chat/message', [\App\Http\Controllers\Admin\LiveChatController::class, 'receiveMessage'])->name('admin.live-chat.message');
        Route::post('live-chat/toggle-mark-message', [\App\Http\Controllers\Admin\LiveChatController::class, 'toggleMarkMessage'])->name('admin.live-chat.toggle-mark');
        Route::post('live-chat/update-user-phone', [\App\Http\Controllers\Admin\LiveChatController::class, 'updateUserPhone'])->name('admin.live-chat.update-phone');
        Route::post('live-chat/link-item', [\App\Http\Controllers\Admin\LiveChatController::class, 'linkItemLive'])->name('admin.live-chat.link-item');
        Route::post('live-chat/link-item-live', [\App\Http\Controllers\Admin\LiveChatController::class, 'linkItemLive'])->name('admin.live-chat.link-item-live');
        Route::post('live-chat/unlink-item-live', [\App\Http\Controllers\Admin\LiveChatController::class, 'unlinkItemLive'])->name('admin.live-chat.unlink-item-live');
        Route::post('live-chat/link-item-buyer', [\App\Http\Controllers\Admin\LiveChatController::class, 'linkItemBuyer'])->name('admin.live-chat.link-item-buyer');
        Route::post('live-chat/unlink-item-buyer', [\App\Http\Controllers\Admin\LiveChatController::class, 'unlinkItemBuyer'])->name('admin.live-chat.unlink-item-buyer');
        Route::post('live-chat/start-video-cut', [\App\Http\Controllers\Admin\LiveChatController::class, 'startVideoCut'])->name('admin.live-chat.start-video-cut');
        Route::post('live-chat/finish-video-cut', [\App\Http\Controllers\Admin\LiveChatController::class, 'finishVideoCut'])->name('admin.live-chat.finish-video-cut');
        Route::get('live-chat/video-cuts', [\App\Http\Controllers\Admin\LiveChatController::class, 'getVideoCuts'])->name('admin.live-chat.video-cuts');
        Route::post('live-chat/quick-store-client', [\App\Http\Controllers\Admin\LiveChatController::class, 'quickStoreClient'])->name('admin.live-chat.quick-store-client');
        Route::post('live-chat/quick-store-product', [\App\Http\Controllers\Admin\LiveChatController::class, 'quickStoreProduct'])->name('admin.live-chat.quick-store-product');
        Route::post('live-chat/quick-update-product', [\App\Http\Controllers\Admin\LiveChatController::class, 'quickUpdateProduct'])->name('admin.live-chat.quick-update-product');
        Route::post('live-chat/update-item-price', [\App\Http\Controllers\Admin\LiveChatController::class, 'updateItemPrice'])->name('admin.live-chat.update-item-price');
        Route::get('lives/{liveId}/relatorio-pdf', [\App\Http\Controllers\Admin\LiveChatController::class, 'generateLivePdfReport'])->name('admin.lives.relatorio-pdf');

        // ===== OBS RELAY — comunicação entre PC B (browser) e PC A (agente OBS) =====
        Route::get('obs-relay/health', [\App\Http\Controllers\Admin\ObsRelayController::class, 'health'])->name('admin.obs-relay.health');
        Route::post('obs-relay/command', [\App\Http\Controllers\Admin\ObsRelayController::class, 'queueCommand'])->name('admin.obs-relay.queue');
        Route::get('obs-relay/pending', [\App\Http\Controllers\Admin\ObsRelayController::class, 'pollPending'])->name('admin.obs-relay.pending');
        Route::post('obs-relay/{id}/done', [\App\Http\Controllers\Admin\ObsRelayController::class, 'markDone'])->name('admin.obs-relay.done');
        Route::get('obs-relay/{id}/status', [\App\Http\Controllers\Admin\ObsRelayController::class, 'getCommandStatus'])->name('admin.obs-relay.status');

        // ===== FATIADOR DE VÍDEOS & CORTES PÓS-LIVE =====
        Route::get('lives/cortes/social', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'socialIndex'])->name('admin.lives.cortes.social');
        Route::get('lives/{liveId}/cortes/social', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'socialIndex'])->name('admin.lives.cortes.social.live');
        Route::get('lives/cortes/comentarios', [\App\Http\Controllers\Admin\SocialCutsCommentsController::class, 'index'])->name('admin.lives.cortes.comentarios');
        Route::post('lives/cortes/comentarios/sync', [\App\Http\Controllers\Admin\SocialCutsCommentsController::class, 'syncComments'])->name('admin.lives.cortes.comentarios.sync');
        Route::post('lives/cortes/comentarios/{id}/reply', [\App\Http\Controllers\Admin\SocialCutsCommentsController::class, 'sendReply'])->name('admin.lives.cortes.comentarios.reply');
        Route::post('lives/cortes/comentarios/{id}/arrematar', [\App\Http\Controllers\Admin\SocialCutsCommentsController::class, 'linkItemBuyer'])->name('admin.lives.cortes.comentarios.arrematar');
        Route::post('lives/cortes/comentarios/{id}/link-item', [\App\Http\Controllers\Admin\SocialCutsCommentsController::class, 'attachLiveItem'])->name('admin.lives.cortes.comentarios.link-item');
        Route::get('lives/cortes/download/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'downloadCut'])->name('admin.lives.cortes.download');

        // ===== SEVERINO CLIPER (GESTOR AUTÔNOMO DE REDES SOCIAIS) =====
        Route::get('severino/cliper', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'index'])->name('admin.severino.cliper');
        Route::post('severino/cliper/campaign/start', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'startSequence'])->name('admin.severino.cliper.campaign.start');
        Route::post('severino/cliper/campaign/pause', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'pauseCampaign'])->name('admin.severino.cliper.campaign.pause');
        Route::post('severino/cliper/campaign/resume', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'resumeCampaign'])->name('admin.severino.cliper.campaign.resume');
        Route::post('severino/cliper/campaign/stop', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'stopCampaign'])->name('admin.severino.cliper.campaign.stop');
        Route::post('severino/cliper/campaign/finish', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'finishCampaign'])->name('admin.severino.cliper.campaign.finish');
        Route::post('severino/cliper/sync-metrics', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'syncMetrics'])->name('admin.severino.cliper.sync-metrics');
        Route::post('severino/cliper/toggle-autopilot', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'toggleAutopilot'])->name('admin.severino.cliper.toggle-autopilot');
        Route::post('severino/cliper/settings', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'updateSettings'])->name('admin.severino.cliper.settings');
        Route::post('severino/cliper/generate-queue', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'generateQueue'])->name('admin.severino.cliper.generate-queue');
        Route::post('severino/cliper/publish/{id}', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'publishNow'])->name('admin.severino.cliper.publish');
        Route::post('severino/cliper/post/{id}/retry', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'retryPost'])->name('admin.severino.cliper.post.retry');
        Route::post('severino/cliper/campaign/retry-all-failed', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'retryAllFailed'])->name('admin.severino.cliper.campaign.retry-all-failed');
        Route::post('severino/cliper/post/{id}/update', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'updatePost'])->name('admin.severino.cliper.update-post');
        Route::delete('severino/cliper/post/{id}', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'deletePost'])->name('admin.severino.cliper.delete-post');
        Route::post('severino/cliper/post/{id}/regenerate-copy', [\App\Http\Controllers\Admin\SeverinoCliperController::class, 'regenerateCopy'])->name('admin.severino.cliper.regenerate-copy');
        Route::get('lives/cortes', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'indexLatest'])->name('admin.lives.cortes.latest');
        Route::get('lives/{liveId}/cortes', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'index'])->name('admin.lives.cortes');
        Route::post('lives/{liveId}/cortes/upload-video', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'uploadVideo'])->name('admin.lives.cortes.upload-video');
        Route::get('lives/{liveId}/cortes/video-download-status', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'getVideoDownloadStatus'])->name('admin.lives.cortes.video-download-status');
        Route::post('lives/{liveId}/cortes/auto-process', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'autoProcessLive'])->name('admin.lives.cortes.auto-process');
        Route::post('lives/{liveId}/cortes/transcribe', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'transcribeAudio'])->name('admin.lives.cortes.transcribe');
        Route::get('lives/{liveId}/cortes/transcribe-status', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'getTranscriptionStatus'])->name('admin.lives.cortes.transcribe-status');
        Route::post('lives/{liveId}/cortes/save-transcription', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'saveTranscription'])->name('admin.lives.cortes.save-transcription');
        Route::post('lives/{liveId}/cortes/auto-detect', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'autoDetectTimestamps'])->name('admin.lives.cortes.auto-detect');
        Route::post('lives/{liveId}/cortes/save-timestamp/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'saveItemTimestamp'])->name('admin.lives.cortes.save-timestamp');
        Route::post('lives/{liveId}/cortes/save-audio-offset', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'saveAudioOffset'])->name('admin.lives.cortes.save-audio-offset');
        Route::post('lives/{liveId}/cortes/repair-recording', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'repairRecording'])->name('admin.lives.cortes.repair-recording');
        Route::post('lives/{liveId}/cortes/approve/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'approveItemCut'])->name('admin.lives.cortes.approve');
        Route::post('lives/{liveId}/cortes/generate-single/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'generateSingleClip'])->name('admin.lives.cortes.generate-single');
        Route::post('lives/{liveId}/cortes/generate-batch', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'generateBatchClips'])->name('admin.lives.cortes.generate-batch');
        Route::post('lives/{liveId}/cortes/capture-frame/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'captureFrame'])->name('admin.lives.cortes.capture-frame');
        Route::post('lives/{liveId}/cortes/select-thumbnail/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'selectThumbnail'])->name('admin.lives.cortes.select-thumbnail');
        Route::post('lives/{liveId}/cortes/generate-thumbnails/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'generateSmartThumbnailsAction'])->name('admin.lives.cortes.generate-thumbnails');
        Route::post('lives/{liveId}/cortes/batch-thumbnails', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'batchGenerateThumbnails'])->name('admin.lives.cortes.batch-thumbnails');
        Route::post('lives/{liveId}/cortes/apply-edition/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'applyEdition'])->name('admin.lives.cortes.apply-edition');
        Route::match(['get', 'post'], 'lives/{liveId}/cortes/batch-edition', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'batchApplyEdition'])->name('admin.lives.cortes.batch-edition');
        Route::post('lives/{liveId}/cortes/audit-batch', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'auditBatchCuts'])->name('admin.lives.cortes.audit-batch');
        Route::post('lives/{liveId}/cortes/audit-item/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'auditSingleCut'])->name('admin.lives.cortes.audit-item');
        Route::post('lives/{liveId}/cortes/audit-decision/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'saveAuditDecision'])->name('admin.lives.cortes.audit-decision');
        Route::post('lives/{liveId}/cortes/unlink-from-store', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'unlinkCutsFromStore'])->name('admin.lives.cortes.unlink-from-store');
        Route::post('lives/{liveId}/cortes/redo-single/{liveItemId}', [\App\Http\Controllers\Admin\LiveVideoCutsController::class, 'redoSingleCut'])->name('admin.lives.cortes.redo-single');

        // ===== INTEGRAÇÃO YOUTUBE SHORTS AUTOMÁTICO =====
        Route::get('youtube/connect', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'connect'])->name('admin.youtube.connect');
        Route::get('youtube/callback', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'callback'])->name('admin.youtube.callback');
        Route::match(['get', 'post'], 'youtube/disconnect', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'disconnect'])->name('admin.youtube.disconnect');
        Route::post('youtube/upload-cut/{liveItemId}', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'uploadCut'])->name('admin.youtube.upload-cut');
        Route::post('lives/{liveId}/youtube/batch-upload', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'batchUploadUnsold'])->name('admin.youtube.batch-upload');
        Route::get('youtube/status/{liveId?}', [\App\Http\Controllers\Admin\YouTubeIntegrationController::class, 'status'])->name('admin.youtube.status');

        // ===== INTEGRAÇÃO TIKTOK PUBLICAÇÃO AUTOMÁTICA =====
        Route::get('tiktok/connect', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'connect'])->name('admin.tiktok.connect');
        Route::get('tiktok/callback', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'callback'])->name('admin.tiktok.callback');
        Route::match(['get', 'post'], 'tiktok/disconnect', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'disconnect'])->name('admin.tiktok.disconnect');
        Route::post('tiktok/upload-cut/{liveItemId}', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'uploadCut'])->name('admin.tiktok.upload-cut');
        Route::post('lives/{liveId}/tiktok/batch-upload', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'batchUploadUnsold'])->name('admin.tiktok.batch-upload');
        Route::get('tiktok/status/{liveId?}', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'status'])->name('admin.tiktok.status');
        Route::get('tiktok/prepare-web-upload/{liveItemId}', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'prepareWebUpload'])->name('admin.tiktok.prepare-web-upload');
        Route::post('tiktok/mark-published/{liveItemId}', [\App\Http\Controllers\Admin\TikTokIntegrationController::class, 'markPublished'])->name('admin.tiktok.mark-published');

        // ===== INTEGRAÇÃO INSTAGRAM REELS PUBLICAÇÃO AUTOMÁTICA =====
        Route::get('instagram/connect', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'connect'])->name('admin.instagram.connect');
        Route::get('instagram/callback', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'callback'])->name('admin.instagram.callback');
        Route::match(['get', 'post'], 'instagram/disconnect', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'disconnect'])->name('admin.instagram.disconnect');
        Route::post('instagram/upload-cut/{liveItemId}', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'uploadCut'])->name('admin.instagram.upload-cut');
        Route::post('lives/{liveId}/instagram/batch-upload', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'batchUploadUnsold'])->name('admin.instagram.batch-upload');
        Route::get('instagram/status/{liveId?}', [\App\Http\Controllers\Admin\InstagramIntegrationController::class, 'status'])->name('admin.instagram.status');

        // ===== ADMIN - UPDATE STATUS (DEVE VIR ANTES DO RESOURCE!) =====
        Route::get("items/update-status", [ItemController::class, "updateStatusPage"])
             ->name("admin.items.update-status");
        Route::post("items/update-status", [ItemController::class, "updateStatusApi"])
             ->name("admin.items.update-status.api");

        // Rotas customizadas de Pedido
        Route::get('pedido/{pedido}/pdf', [AdminPedidoController::class, 'pdf'])->name('admin.pedido.pdf');
        // Rota customizada para etiqueta de sacolinha (ID=0) - inserir aqui**
        Route::get('items/etiqueta', [ItemController::class, 'etiqueta'])
            ->name('admin.items.etiqueta');		
 		Route::post('/items/{item}/media/reorder', [ItemMediaController::class, 'reorder'])
			->name('items.media.reorder');

        Route::resource('items', ItemController::class)->names([
            'index' => 'admin.items.index',
            'create' => 'admin.items.create',
            'store' => 'admin.items.store',
            'show' => 'admin.items.show',
            'edit' => 'admin.items.edit',
            'update' => 'admin.items.update',
            'destroy' => 'admin.items.destroy',
        ]);


        // ===== ADMIN AVALIAÇÕES (ENTRADA DE MERCADORIA) =====
        Route::get('avaliacoes/search-fornecedor-cliente', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'searchFornecedorCliente'])->name('admin.avaliacoes.search-fornecedor-cliente');
        Route::get('avaliacoes/import-item-qr', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'importItemByQrCode'])->name('admin.avaliacoes.import-item-qr');
        Route::resource('avaliacoes', \App\Http\Controllers\Admin\AvaliacaoController::class)->parameters([
            'avaliacoes' => 'avaliacao'
        ])->names([
            'index' => 'admin.avaliacoes.index',
            'create' => 'admin.avaliacoes.create',
            'store' => 'admin.avaliacoes.store',
            'show' => 'admin.avaliacoes.show',
            'edit' => 'admin.avaliacoes.edit',
            'update' => 'admin.avaliacoes.update',
            'destroy' => 'admin.avaliacoes.destroy',
        ]);
        Route::get('avaliacoes/{avaliacao}/pdf', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'pdf'])->name('admin.avaliacoes.pdf');
        Route::post('avaliacoes/{avaliacao}/finalizar', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'finalize'])->name('admin.avaliacoes.finalize');
        Route::post('avaliacoes/{avaliacao}/cancelar', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'cancel'])->name('admin.avaliacoes.cancel');
        Route::post('avaliacoes/{avaliacao}/devolver-sobras', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'devolverSobras'])->name('admin.avaliacoes.devolver-sobras');
        Route::post('avaliacoes/{avaliacao}/enviar-whatsapp', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'sendWhatsappNotification'])->name('admin.avaliacoes.send-whatsapp');
        Route::put('avaliacoes/item/{id}/quick-update', [\App\Http\Controllers\Admin\AvaliacaoController::class, 'quickUpdateItem'])->name('admin.avaliacoes.quick-update-item');
        Route::resource('marcas', \App\Http\Controllers\Admin\MarcaController::class)->names([
            'index' => 'admin.marcas.index',
            'create' => 'admin.marcas.create',
            'store' => 'admin.marcas.store',
            'show' => 'admin.marcas.show',
            'edit' => 'admin.marcas.edit',
            'update' => 'admin.marcas.update',
            'destroy' => 'admin.marcas.destroy',
        ]);



        // ===== ADMIN CLIENTES: VINCULAÇÃO MULTI-TENANT COM A MANIA =====
        Route::get('clientes/vincular-mania', [ClienteController::class, 'vincularMania'])
            ->name('admin.clientes.vincular_mania');
        Route::get('clientes/api/buscar-mania', [ClienteController::class, 'buscarMania'])
            ->name('admin.clientes.buscar_mania');
        Route::post('clientes/transferir-dados-mania', [ClienteController::class, 'transferirDadosMania'])
            ->name('admin.clientes.transferir_dados_mania');
        Route::post('clientes/importar-mania', [ClienteController::class, 'importarMania'])
            ->name('admin.clientes.importar_mania');

        // ===== ADMIN CLIENTES =====
        Route::post('clientes/{cliente}/social-handles', [ClienteController::class, 'attachSocialHandle'])
            ->name('admin.clientes.social_handles.store');
        Route::delete('clientes/{cliente}/social-handles/{handle}', [ClienteController::class, 'detachSocialHandle'])
            ->name('admin.clientes.social_handles.destroy');
        Route::patch('clientes/{cliente}/social-handles/{handle}/primary', [ClienteController::class, 'setPrimarySocialHandle'])
            ->name('admin.clientes.social_handles.primary');

        Route::resource('clientes', ClienteController::class)->names([
            'index' => 'admin.clientes.index',
            'create' => 'admin.clientes.create',
            'store' => 'admin.clientes.store',
            'show' => 'admin.clientes.show',
            'edit' => 'admin.clientes.edit',
            'update' => 'admin.clientes.update',
            'destroy' => 'admin.clientes.destroy',
        ]);
		
		//ROTAS DE financeiro
/*
		Route::resource('financeiro', ContaCorrenteController::class)->names([
			'index' => 'admin.financeiro.index',
			'create' => 'admin.financeiro.create',
			'store' => 'admin.financeiro.store',
			'show' => 'admin.financeiro.show',
			'edit' => 'admin.financeiro.edit',
			'update' => 'admin.financeiro.update',
			'destroy' => 'admin.financeiro.destroy',
		]);	
*/
		
		//classificacao financeira
		Route::resource('classificacao_financeira', ClassificacaoFinanceiraController::class)->names([
			'index' => 'classificacao_financeira.index',
			'create' => 'classificacao_financeira.create',
			'store' => 'classificacao_financeira.store',
			'show' => 'classificacao_financeira.show',
			'edit' => 'classificacao_financeira.edit',
			'update' => 'classificacao_financeira.update',
			'destroy' => 'classificacao_financeira.destroy',
		]);	
		
        // Busca de item para modal (sem filtro de status) — deve vir ANTES do resource para não conflitar com {pedido}
        Route::get('pedido/buscar-item', [AdminPedidoController::class, 'buscarItem'])->name('admin.pedido.buscarItem');
        
        // Melhor Envio (Saldo) - deve vir ANTES do resource para não conflitar com {pedido}
        Route::get('pedido/melhorenvio-saldo', [AdminPedidoController::class, 'saldoMelhorEnvio'])->name('admin.pedido.saldoMelhorEnvio');

        // Melhor Envio OAuth2
        Route::get('melhor-envio/auth', [\App\Http\Controllers\Admin\MelhorEnvioAuthController::class, 'redirect'])->name('admin.melhor-envio.auth');
        Route::get('melhor-envio/callback', [\App\Http\Controllers\Admin\MelhorEnvioAuthController::class, 'callback'])->name('admin.melhor-envio.callback');
        Route::post('melhor-envio/disconnect', [\App\Http\Controllers\Admin\MelhorEnvioAuthController::class, 'disconnect'])->name('admin.melhor-envio.disconnect');

        Route::resource('pedido', AdminPedidoController::class)->names([
			'index' => 'admin.pedido.index',
			'create' => 'admin.pedido.create',
			'store' => 'admin.pedido.store',
			'show' => 'admin.pedido.show',
			'edit' => 'admin.pedido.edit',
			'update' => 'admin.pedido.update',
			'destroy' => 'admin.pedido.destroy',
		]);

        // Melhor Envio
        Route::post('pedido/{pedido}/frete-opcoes', [AdminPedidoController::class, 'freteOpcoes'])->name('admin.pedido.freteOpcoes');
        Route::post('pedido/{pedido}/gerar-etiqueta', [AdminPedidoController::class, 'gerarEtiqueta'])->name('admin.pedido.gerarEtiqueta');
        Route::post('pedido/{pedido}/sincronizar-melhorenvio', [AdminPedidoController::class, 'sincronizarMelhorEnvio'])->name('admin.pedido.sincronizarMelhorEnvio');
        Route::post('pedido/{pedido}/enviar-rastreio-whatsapp', [AdminPedidoController::class, 'enviarRastreioWhatsapp'])->name('admin.pedido.enviarRastreioWhatsapp');

        // Itens do pedido (adicionar / remover)
        Route::post('pedido/{pedido}/adicionar-item', [AdminPedidoController::class, 'adicionarItem'])->name('admin.pedido.adicionarItem');
        Route::delete('pedido/{pedido}/remover-item/{itemId}', [AdminPedidoController::class, 'removerItem'])->name('admin.pedido.removerItem');
        Route::post('pedido/{pedido}/devolucao', [AdminPedidoController::class, 'devolucao'])->name('admin.pedido.devolucao');
        
        // Emissão e Ações de NF-e (NFePHP)
        Route::post('pedido/{pedido}/nfe/emitir', [AdminNotaFiscalController::class, 'emitir'])->name('admin.pedido.nfe.emitir');
        Route::get('nfe/{notaFiscal}/danfe', [AdminNotaFiscalController::class, 'danfe'])->name('admin.nfe.danfe');
        Route::get('nfe/{notaFiscal}/xml', [AdminNotaFiscalController::class, 'xml'])->name('admin.nfe.xml');
        Route::post('nfe/{notaFiscal}/cancelar', [AdminNotaFiscalController::class, 'cancelar'])->name('admin.nfe.cancelar');

        // Configurações Fiscais (Certificado A1, Série, Ambiente)
        Route::get('fiscal/configuracoes', [AdminNotaFiscalController::class, 'configuracoes'])->name('admin.fiscal.configuracoes');
        Route::post('fiscal/configuracoes', [AdminNotaFiscalController::class, 'salvarConfiguracoes'])->name('admin.fiscal.salvar');

        // ===== ADMIN CATEGORIAS =====
        Route::resource('categorias', \App\Http\Controllers\CategoriaController::class)->names([
            'index' => 'admin.categorias.index',
            'create' => 'admin.categorias.create',
            'store' => 'admin.categorias.store',
            'edit' => 'admin.categorias.edit',
            'update' => 'admin.categorias.update',
            'destroy' => 'admin.categorias.destroy',
        ]);
		
        // Admin - Toggle bloqueio de clientes
        Route::patch('clientes/{cliente}/toggle-block', [ClienteController::class, 'toggleBlock'])
             ->name('admin.clientes.toggle_block');
             
        // Admin - Relatórios de clientes
        Route::get('clientes/relatorios/dashboard', [ClienteController::class, 'relatorios'])
             ->name('admin.clientes.relatorios');
			 
			 
			// Rota para atribuição de chat
		Route::post('/chat/api/assign', [ChatController::class, 'assignConversation'])->name('admin.chat.api.assign');
		Route::get('/chat/api/admins', [ChatController::class, 'getAdmins'])->name('admin.chat.api.admins');
		Route::get('/chat/api/admins', [ChatController::class, 'getAdmins'])
		->name('admin.chat.api.admins');
		Route::post('chat/api/assign', [ChatController::class, 'assignConversation'])
		->name('admin.chat.api.assign');	 
    });

    // ===== ADMIN SACOLINHAS (NOVO) =====

    // ===== SACOLINHAS (BAGS) =====
    // Página principal das sacolinhas
    Route::get('/sacolinhas', [SacolinhaController::class, 'index'])->name('sacolinhas.index');
    Route::get('/bags', [SacolinhaController::class, 'index'])->name('bags.index'); // Alias para compatibilidade
    
    // Operações das sacolinhas
    Route::post('/sacolinhas', [SacolinhaController::class, 'store'])->name('sacolinhas.store');
	// Em routes/web.php
    Route::post('/sacolinhas/adicionar-item', [SacolinhaController::class, 'adicionarItemSacola'])->name('sacolinhas.adicionar_item');

    // ===== LIVES =====
    // API para Lives (AJAX)
    Route::get('/lives', [LiveController::class, 'index'])->name('lives.api.index');
    Route::post('/lives', [LiveController::class, 'store'])->name('lives.api.store');
    //Route::delete('/lives/{id}', [LiveController::class, 'destroy'])->name('lives.api.destroy');
	

    // ===== API ROUTES =====

    Route::prefix('api')->group(function () {
		// Busca de usuários e itens
		Route::get('/users/search', [ClienteController::class, 'search'])->name('api.users.search');
		Route::get('/items/search', [ItemController::class, 'search'])->name('api.items.search');
        // ===== API CLIENTES =====
        Route::get('/clientes/search', [ClienteController::class, 'search'])->name('api.clientes.search');
        Route::get('/clientes/buscar-por-cpf/{cpf}', [ClienteController::class, 'buscarPorCpf'])->name('api.clientes.buscar_cpf');
        Route::get('/clientes/estatisticas', [ClienteController::class, 'estatisticas'])->name('api.clientes.estatisticas');
        Route::get('/clientes/{cliente}/historico', [ClienteController::class, 'historico'])->name('api.clientes.historico');
        
        // API das Sacolinhas
        Route::get('/sacolinhas/live/{liveId?}', [SacolinhaController::class, 'getBagsByLive'])->name('api.sacolinhas.live');
        Route::delete('/sacolinhas/remove', [SacolinhaController::class, 'removeItems'])->name('api.sacolinhas.remove');
	});	
	


    // ===== ROTAS DE PEDIDOS =====
    Route::get('/pedidos', [PedidoController::class, 'index'])->name('pedidos.index');
    Route::post('/pedidos/criar-pedido', [PedidoController::class, 'criarPedido'])->name('pedidos.criar');
    Route::post('/pedidos/atualizar-status', [PedidoController::class, 'atualizarStatusPedido'])->name('pedidos.atualizar-status');

    // Rotas para itens de sacolinha/pedido (AJAX)
    Route::post('/pedidos/itens-sacolinha', [PedidoController::class, 'itensSacolinha']); // POST para carregar sacolinha
    Route::post('/pedidos/itens-pedido', [PedidoController::class, 'itensPedido']); // POST para carregar pedido

    // Rotas de Movimentação de Itens
    Route::post('/pedidos/mover-para-pedido', [PedidoController::class, 'moverParaPedido']);
    Route::post('/pedidos/devolver-para-sacolinha', [PedidoController::class, 'devolverParaSacolinha']);

    // Rota para registrar débito (se for parte do fluxo de pedido)
    Route::post('/pedidos/registrar-debito-conclusao', [ContaCorrenteController::class, 'registrarDebitoConclusao']);

    // ROTAS DE IMPRESSÃO (estas já estavam aqui, apenas confirmando)
    Route::post('/pedidos/imprimir-sacolinha', [PedidoController::class, 'imprimirSacolinha'])->name('pedidos.imprimir.sacolinha');
    Route::post('/pedidos/imprimir-pedido', [PedidoController::class, 'imprimirPedido'])->name('pedidos.imprimir.pedido');

        // Rotas de busca Pedido cliente
        Route::get('/pedidos/buscar-clientes', [PedidoController::class, 'buscarClientes']); 
    });

    // ===== FLUXO DE CHECKOUT (FECHAR SACOLINHA) =====
    Route::post('/checkout/iniciar', [App\Http\Controllers\Portal\CheckoutController::class, 'iniciar'])->name('portal.checkout.iniciar');
    Route::get('/checkout/{pedido}', [App\Http\Controllers\Portal\CheckoutController::class, 'show'])->name('portal.checkout.show');
    Route::post('/checkout/{pedido}/cancelar', [App\Http\Controllers\Portal\CheckoutController::class, 'cancelar'])->name('portal.checkout.cancelar');
    Route::post('/checkout/{pedido}/confirmar', [App\Http\Controllers\Portal\CheckoutController::class, 'finalizarRevision'])->name('portal.checkout.confirmar');

});

Route::post('/loja/adicionar-item', [LojaController::class, 'adicionarItemSacola'])->name('loja.adicionar_item');

Route::get('/api/lives/all', [App\Http\Controllers\LiveController::class, 'getAllLives'])->name('api.lives.all');
Route::get('/api/live-contador/data', [\App\Http\Controllers\Admin\LiveChatController::class, 'getContadorData'])->name('api.live-contador.data');

Route::get('admin/sacolinhas', [LiveController::class, 'showLiveBagsOverview'])->name('admin.sacolinhas.index')->middleware(['auth', 'check.admin']);


Route::get('/users/search', [App\Http\Controllers\LiveController::class, 'search']);
Route::post('/users/quick-create', [App\Http\Controllers\LiveController::class, 'quickCreate'])
    ->middleware(['auth', 'check.admin']);

Route::post('admin/clientes/check-email', [ClienteController::class, 'checkEmail'])
    ->name('admin.clientes.check-email')
    ->middleware(['auth', 'check.admin']);
	
Route::get('/sacolinhas/live/{liveId}', [SacolinhaController::class, 'getSacolinhasByLive']);
Route::put('/items/{itemId}/status', [SacolinhaController::class, 'updateItemStatus']);

// ROTA TEMPORÁRIA PARA TESTE - adicionar no final do web.php
Route::patch('/api/items/{itemId}/status', [SacolinhaController::class, 'updateItemStatus'])->name('api.items.update-status');

// ADICIONAR ESTA LINHA - Rota GET para consultar status do item
Route::get('/api/items/{itemId}/status', [SacolinhaController::class, 'getItemStatus'])->name('api.items.get-status');

// ADICIONAR esta rota que usa o método correto
Route::get('/api/sacolinhas/by-live/{liveId}', [SacolinhaController::class, 'getSacolinhasByLive']);

//------------------------------------------------------------------------------------------------------------------------------------------------------
// ===== ROTAS DE BUSCA (SEM AUTH - públicas) =====
Route::prefix('api')->group(function () {
    Route::get('/users/search', [ClienteController::class, 'search'])->name('api.users.search');
    Route::get('/users/{id}', [\App\Http\Controllers\Api\UserSearchController::class, 'getUser']);
    Route::get('/items/search', [ItemController::class, 'search']);
});

// ===== ROTAS DE SACOLINHAS (COM AUTH) =====
Route::prefix('api')->middleware('auth')->group(function () {
	// Buscar limites do cliente
    Route::get('/sacolinhas/limites', [SacolinhaController::class, 'getLimites'])->name('sacolinhas.limites');		
	
    // Consultar sacolinha de um cliente específico
    Route::get('/sacolinhas/{userId}', [SacolinhaController::class, 'consultarSacolinhaCliente']);
    
    // Obter totais da sacolinha
    Route::get('/sacolinhas/{userId}/totais', [SacolinhaController::class, 'obterTotalSacola']);
    
    // Adicionar item à sacolinha
	Route::post('/sacolinhas/add', [SacolinhaController::class, 'adicionarItemSacola'])->name('sacolinhas.add');
    
    // Atualizar quantidade de item
    Route::put('/sacolinhas/{sacolinhaId}/update-quantity', [SacolinhaController::class, 'atualizarQuantidadeItem']);
    
    // Remover item da sacolinha
    Route::delete('/sacolinhas/{sacolinhaId}', [SacolinhaController::class, 'removerItemSacola']);

    // Simular Frete da Sacolinha
    Route::post('/frete/simular', [SacolinhaController::class, 'simularFrete'])->name('api.frete.simular');
	
    // Lista de Desejos (Wishes)
    Route::get('/wishes', [\App\Http\Controllers\Api\WishController::class, 'index'])->name('api.wishes.index');
    Route::post('/wishes', [\App\Http\Controllers\Api\WishController::class, 'store'])->name('api.wishes.store');
    Route::delete('/wishes/{id}', [\App\Http\Controllers\Api\WishController::class, 'destroy'])->name('api.wishes.destroy');
});

// Rotas para exibir a página de consulta de sacolinhas
Route::middleware('auth')->group(function () {
    Route::get('/sacolinhas/consultar', [SacolinhaController::class, 'consultarView'])->name('sacolinhas.consultar');
});
//Rota para procurar a sacolinha pelo codigo do item
Route::get('/admin/sacolinhas/qrcode-scanner', [InventarioController::class, 'index'])
    ->name('admin.sacolinhas.qrcode.scanner')
    ->middleware(['auth', 'check.admin']);  



Route::post('/import-items/{brechoId?}', [ImportItemsController::class, 'import'])->withoutMiddleware(['web', 'csrf']);

Route::post('/twilio-in', [WhatsappController::class, 'in'])->withoutMiddleware([VerifyCsrfToken::class]);
Route::post('/twilio-out', [TwilioOutController::class, 'send'])->withoutMiddleware([VerifyCsrfToken::class]);
Route::post('/twilio-status', [ChatController::class, 'twilioStatus'])->withoutMiddleware([VerifyCsrfToken::class]);




Route::post('/admin/live/{liveId}/send-whatsapp', [LiveWhatsAppController::class, 'send'])
    ->withoutMiddleware([VerifyCsrfToken::class]);

Route::post('/admin/live/{liveId}/send-portal-notifications', [LiveWhatsAppController::class, 'sendPortalNotifications'])
    ->name('admin.live.send-portal-notifications')
    ->withoutMiddleware([VerifyCsrfToken::class]);
//Encerrar live
Route::delete('lives/{id}', [LiveController::class, 'destroy'])->withoutMiddleware([VerifyCsrfToken::class]);	
//Msg para cliente individual de uma live
Route::post('/lives/{liveId}/sacolas/{userId}/whatsapp/first', [LiveController::class, 'sendFirstToClient']);	



// (Opcional) Agrupa rotas do admin para proteger com senha depois
/*Route::prefix('admin')->middleware(['auth'])->group(function () {
    
    // Página principal do chat
    Route::get('/chat', [ChatController::class, 'index'])->name('admin.chat.index');

    // API para o frontend
    Route::get('/chat/api/conversations', [ChatController::class, 'getConversations'])->name('admin.chat.api.conversations');
    Route::get('/chat/api/messages/{userId}', [ChatController::class, 'getMessages'])->name('admin.chat.api.messages');
    Route::get('/chat/api/client-orders/{userId}', [ChatController::class, 'getClientOrders'])->name('admin.chat.api.client-orders');
    Route::get('/chat/api/prepare-pdf/{userId}', [ChatController::class, 'preparePdfAttachment'])->name('admin.chat.api.prepare-pdf');
    Route::post('/chat/api/send', [ChatController::class, 'sendMessage'])->name('admin.chat.api.send');
    Route::get('/twilio-balance', [ChatController::class, 'getTwilioBalance'])->name('admin.twilio.balance');
});
*/
// (Opcional) Agrupa rotas do admin para proteger com senha depois
Route::prefix('admin')->middleware(['auth', 'check.admin'])->group(function () {
    
    // Página principal do chat
    Route::get('/chat', [ChatController::class, 'index'])->name('admin.chat.index');

    // API para o frontend (sem CSRF para evitar 419)
    Route::get('/chat/api/conversations', [ChatController::class, 'getConversations'])->name('admin.chat.api.conversations');
    Route::get('/chat/api/messages/{userId}', [ChatController::class, 'getMessages'])->name('admin.chat.api.messages');
    Route::get('/chat/api/client-orders/{userId}', [ChatController::class, 'getClientOrders'])->name('admin.chat.api.client-orders');
    Route::get('/chat/api/prepare-pdf/{userId}', [ChatController::class, 'preparePdfAttachment'])->name('admin.chat.api.prepare-pdf');
    Route::post('/chat/api/send', [ChatController::class, 'sendMessage'])->name('admin.chat.api.send');
    
    // NOVA ROTA: Download de mídia (anexos)
    Route::get('/chat/download/{id}', [ChatController::class, 'downloadMedia'])->name('admin.chat.download');
    Route::get('/chat/api/twilio-balance', [ChatController::class, 'getTwilioBalance'])->name('admin.chat.api.twilio-balance');

    // Assistente IA do Chat (exclusivo Minha Mania Matriz)
    Route::match(['get', 'post'], '/chat/api/ai-config', [ChatController::class, 'aiConfig'])->name('admin.chat.api.ai-config');
    Route::post('/chat/api/ai-suggest/{userId}', [ChatController::class, 'aiSuggest'])->name('admin.chat.api.ai-suggest');
    Route::post('/chat/api/ai-conversation/{userId}', [ChatController::class, 'aiConversationState'])->name('admin.chat.api.ai-conversation');

    // ============================================
    // CHAT EVOLUTION API (PARALELO E ISOLADO)
    // ============================================
    Route::get('/chat-evolution', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'index'])->name('admin.chat.evolution.index');
    Route::get('/chat-evolution/api/status', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'getStatusAndQr']);
    Route::get('/chat-evolution/api/refresh-qr', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'refreshQr']);
    Route::post('/chat-evolution/api/logout', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'logout']);
    Route::post('/chat-evolution/api/sync', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'syncMessages']);
    Route::get('/chat-evolution/api/conversations', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'getConversations']);
    Route::get('/chat-evolution/api/admins', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'getAdmins']);
    Route::post('/chat-evolution/api/assign', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'assignConversation']);
    Route::post('/chat-evolution/api/link-lid', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'linkLidToContact']);
    Route::get('/chat-evolution/api/messages/{userId?}', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'getMessages']);
    Route::post('/chat-evolution/api/send', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'sendMessage']);
    Route::post('/chat-evolution/api/supervision', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'toggleSupervision']);
    Route::match(['get', 'post'], '/chat-evolution/api/severino-config', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'severinoConfig']);
    Route::post('/chat-evolution/api/send-live-item-test', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'sendLiveItemTest']);
    Route::post('/chat-evolution/api/send-live-closing', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'sendLiveClosing']);
    Route::post('/chat-evolution/api/closing-queue/start', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'startClosingQueue']);
    Route::get('/chat-evolution/api/closing-queue/status/{liveId}', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'closingQueueStatus']);
    Route::post('/chat-evolution/api/closing-queue/pause', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'pauseClosingQueue']);
    Route::post('/chat-evolution/api/closing-queue/resume', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'resumeClosingQueue']);
    Route::post('/chat-evolution/api/closing-queue/cancel', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'cancelClosingQueue']);
    Route::post('/chat-evolution/api/simulate-client-reply', [\App\Http\Controllers\Admin\EvolutionChatController::class, 'simulateClientReply']);
})->withoutMiddleware([VerifyCsrfToken::class]);


Route::prefix('admin')->middleware(['auth', 'check.admin'])->group(function () {
    // ✅ NOVAS ROTAS LIVE FINALIZE
    Route::post('/live/{liveId}/finalize', [LiveController::class, 'finalize'])->name('admin.live.finalize');
    Route::get('/live/{liveId}/status', [LiveController::class, 'status'])->name('admin.live.status');
    Route::post('/live/{liveId}/retry', [LiveController::class, 'retryFailed'])->name('admin.live.retry');
    Route::post('/lives/{liveId}/twilio-closing', [LiveController::class, 'sendTwilioClosingBatch'])->name('admin.lives.twilio-closing');
    Route::post('/lives/{liveId}/meta-closing', [LiveController::class, 'sendMetaClosingBatch'])->name('admin.lives.meta-closing');
    Route::post('/lives/{liveId}/meta-closing-test', [LiveController::class, 'sendMetaClosingTest'])->name('admin.lives.meta-closing-test');
    Route::get('/lives/{liveId}/meta-closing-status', [LiveController::class, 'getMetaClosingStatus'])->name('admin.lives.meta-closing-status');
});


Route::prefix('admin/whatsapp-dashboard')->middleware(['auth', 'check.admin'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\ChatController::class, 'dashboard'])->name('admin.whatsapp.dashboard');
    Route::get('/api/stats', [\App\Http\Controllers\Admin\ChatController::class, 'getDashboardStats']);
    Route::post('/api/send-stage1', [\App\Http\Controllers\Admin\ChatController::class, 'sendStage1FromDashboard']);
});

// Divulgação & Grupos (Exclusivo Matriz — Gerador Clube/Geral/Instagram + Avaliador Top 3 + Painel por Canal)
Route::prefix('admin/divulgacao-grupos')->middleware(['auth', 'check.admin'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\GroupBroadcastGeneratorController::class, 'index'])->name('admin.divulgacao.index');
    Route::post('/test-upsell', [\App\Http\Controllers\Admin\GroupBroadcastGeneratorController::class, 'sendTestUpsell'])->name('admin.divulgacao.test_upsell');
    Route::post('/ig/evaluate-top-cuts', [\App\Http\Controllers\Admin\GroupBroadcastGeneratorController::class, 'evaluateInstagramTopCuts'])->name('admin.divulgacao.ig_evaluate');
    Route::post('/ig/schedule-curated', [\App\Http\Controllers\Admin\GroupBroadcastGeneratorController::class, 'scheduleInstagramCurated'])->name('admin.divulgacao.ig_schedule');
    Route::post('/ig/run-comments-bot', [\App\Http\Controllers\Admin\GroupBroadcastGeneratorController::class, 'runInstagramCommentsBot'])->name('admin.divulgacao.ig_run_comments');
});

// Painel Operacional — Separação de Peças do Site & Envios de Pedidos (Exclusivo Matriz)
Route::prefix('admin/operacional')->middleware(['auth', 'check.admin'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\OperacionalSiteController::class, 'index'])->name('admin.operacional.index');
    Route::post('/sacolinha/{sacolinhaId}/toggle-separado', [\App\Http\Controllers\Admin\OperacionalSiteController::class, 'toggleSeparado'])->name('admin.operacional.toggle_separado');
    Route::post('/pedido/{pedidoId}/toggle-embalado', [\App\Http\Controllers\Admin\OperacionalSiteController::class, 'toggleEmbalado'])->name('admin.operacional.toggle_embalado');
});

Route::post('/admin/whatsapp-dashboard/api/conflicts/{id}/send-msg2', [ChatController::class, 'sendMsg2FromConflict'])
    ->middleware(['auth', 'check.admin'])
    ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);
	
Route::post('/admin/chat/api/mark-read/{userId}', [ChatController::class, 'markMessagesAsRead'])->middleware(['auth', 'check.admin']);


// ============================================
// PORTAL DO CLIENTE (NOVO)
// ============================================
// Boas-vindas inteligente / smart landing page (suporta cliente logado e teste via ?flow=...)
Route::get('/portal/boas-vindas', [PortalClienteController::class, 'welcomeLanding'])
    ->middleware('track.portal.access')
    ->name('portal.welcome');

Route::post('/portal/sacolinha/cancelar-itens', [PortalClienteController::class, 'cancelarItensLive'])
    ->name('portal.sacolinha.cancelar_itens');

Route::middleware(['auth', 'check.client', 'track.portal.access'])->prefix('portal')->name('portal.')->group(function () {

    // Dashboard do cliente
    Route::get('/dashboard', [PortalClienteController::class, 'dashboard'])->name('dashboard');
    
    // Curadoria (Lista de Desejos)
    Route::get('/curadoria', [PortalClienteController::class, 'curadoria'])->name('curadoria');
    
    // IA Stylist (Mani)
    Route::get('/mani', [PortalClienteController::class, 'mani'])->name('mani');

    // Perfil do cliente
    Route::get('/perfil', [PortalClienteController::class, 'perfil'])->name('perfil');
	Route::put('/perfil', [PortalClienteController::class, 'perfilAtualizar'])->name('perfil.atualizar');
    
    // Histórico de pedidos
    Route::get('/pedidos', [PortalClienteController::class, 'pedidos'])->name('pedidos');
    Route::get('/pedidos/{pedido}', [PortalClienteController::class, 'mostrarPedido'])->name('pedidos.show');
    
    // Sacolinha atual
    Route::get('/sacolinha', [PortalClienteController::class, 'sacolinha'])->name('sacolinha');
	
    //Saldo para dashboard
	Route::get('/movimentacao', [PortalClienteController::class, 'movimentacao'])->name('movimentacao');
	
    Route::delete('/sacolinha/{id}', [PortalClienteController::class, 'sacolinhaExcluir'])->name('sacolinha.excluir');
    Route::post('/sacolinha/desfazer', [PortalClienteController::class, 'desfazerSacolinha'])->name('sacolinha.desfazer');

    // Desafios do Clube
    Route::get('/desafios', [PortalClienteController::class, 'desafios'])->name('desafios');

    // Minhas Avaliações
    Route::get('/avaliacoes', [PortalClienteController::class, 'avaliacoes'])->name('avaliacoes');
    Route::get('/avaliacoes/{avaliacao}', [PortalClienteController::class, 'verAvaliacao'])->name('avaliacoes.ver');

    // Mercado Pago Checkout Transparente
    Route::get('/mercadopago/{pedido}/checkout', [\App\Http\Controllers\MercadoPagoController::class, 'checkout'])->name('mercadopago.checkout');
    Route::post('/mercadopago/{pedido}/process', [\App\Http\Controllers\MercadoPagoController::class, 'processPayment'])->name('mercadopago.process')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
    Route::get('/mercadopago/checkout-lancamento/{lancamento}', [\App\Http\Controllers\MercadoPagoController::class, 'checkoutLancamento'])->name('mercadopago.checkout_lancamento');
    Route::post('/mercadopago/checkout-lancamento/{lancamento}/process', [\App\Http\Controllers\MercadoPagoController::class, 'processPaymentLancamento'])->name('mercadopago.process_lancamento')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

    // Banco Inter Pix Checkout
    Route::get('/inter/{pedido}/checkout', [\App\Http\Controllers\Portal\CheckoutController::class, 'checkoutInter'])->name('inter.checkout');
    Route::get('/inter/{pedido}/status', [\App\Http\Controllers\Portal\CheckoutController::class, 'checkInterStatus'])->name('inter.checkout.status');
    Route::get('/inter/checkout-lancamento/{lancamento}', [\App\Http\Controllers\Portal\CheckoutController::class, 'checkoutInterLancamento'])->name('inter.checkout_lancamento');
    Route::get('/inter/checkout-lancamento/{lancamento}/status', [\App\Http\Controllers\Portal\CheckoutController::class, 'checkInterStatusLancamento'])->name('inter.checkout_lancamento.status');

    // Checkout de Lançamento (Seleção)
    Route::get('/checkout-lancamento/{lancamento}', [\App\Http\Controllers\Portal\CheckoutController::class, 'showLancamento'])->name('checkout_lancamento.show');
    Route::post('/checkout-lancamento/{lancamento}/confirmar', [\App\Http\Controllers\Portal\CheckoutController::class, 'confirmarLancamento'])->name('checkout_lancamento.confirmar');

});


//Sacolinhas Vencidas
Route::get('/admin/vencimentos', [SacolinhaVencidaController::class, 'index'])
    ->name('admin.vencimentos')
    ->middleware(['auth', 'check.admin']);

Route::get('/admin/vencimentos/cliente/{user}', [\App\Http\Controllers\Admin\RelatorioVencimentosController::class, 'show'])
    ->name('admin.vencimentos.cliente')
    ->middleware(['auth', 'check.admin']);
	
Route::post('/admin/vencimentos/cliente/{user}/whatsapp', [SacolinhaVencidaController::class, 'sendWhatsappVencidos'])
    ->name('admin.vencimentos.whatsapp.send')
    ->middleware(['auth', 'check.admin']);
	

use App\Http\Controllers\Admin\ClubeDashboardController;
use App\Http\Controllers\Admin\DesafiosController;

//Controle Clube
Route::prefix('admin')->middleware(['auth', 'check.admin'])->group(function () {
    Route::prefix('clube')->name('admin.clube.')->group(function () {
        Route::get('/', [ClubeDashboardController::class, 'index'])->name('dashboard');
        Route::post('/desafio', [ClubeDashboardController::class, 'lancarDesafio'])->name('desafio.lancar');
        Route::post('/pagamento', [ClubeDashboardController::class, 'registrarPagamento'])->name('pagamento.registrar');
        Route::post('/pagamento/desfazer', [ClubeDashboardController::class, 'desfazerPagamento'])->name('pagamento.desfazer');
        Route::post('/mudar-grupo', [ClubeDashboardController::class, 'mudarGrupo'])->name('mudar-grupo');

        Route::get('mensalidades/registrar', [ClubeMensalidadesController::class, 'create'])
            ->name('mensalidades.create');

        Route::post('mensalidades/registrar', [ClubeMensalidadesController::class, 'store'])
            ->name('mensalidades.store');

        // CRUD de Desafios
        Route::resource('desafios', DesafiosController::class)->names([
            'index'   => 'desafios.index',
            'create'  => 'desafios.create',
            'store'   => 'desafios.store',
            'edit'    => 'desafios.edit',
            'update'  => 'desafios.update',
            'destroy' => 'desafios.destroy',
        ]);
    });
});



//Game
Route::get('/dashboard-pontuacoes', [PontuacoesController::class, 'dashboard'])->middleware('auth')->name('portal.ranking');







//Devolução pedido
Route::post('/admin/pedido/{pedido}/devolucao', [\App\Http\Controllers\Admin\AdminPedidoController::class, 'devolucao'])
    ->name('admin.pedido.devolucao')
    ->middleware(['auth', 'check.admin']);

//Adicionar item ao pedido
Route::post('/admin/pedido/{pedido}/adicionar-item', [\App\Http\Controllers\Admin\AdminPedidoController::class, 'adicionarItem'])
    ->name('admin.pedido.adicionarItem')
    ->middleware(['auth', 'check.admin']);

//Remover item do pedido
Route::delete('/admin/pedido/{pedido}/remover-item/{itemId}', [\App\Http\Controllers\Admin\AdminPedidoController::class, 'removerItem'])
    ->name('admin.pedido.removerItem')
    ->middleware(['auth', 'check.admin']);
	
// rota para deletar uma mídia específica
Route::delete('/items/{item}/medias/{medias}', [App\Http\Controllers\ItemController::class, 'destroyMedia'])
    ->name('items.medias.destroy')
    ->middleware(['auth', 'check.admin']);	
Route::post('/items/{item}/media', [ItemController::class, 'uploadMedia'])
    ->name('items.media.upload')
    ->middleware(['auth', 'check.admin']);
	
//rotas de Loja
// Redireciona /loja antiga (301) para a raiz unificada preservando todos os filtros
Route::get('/loja', function (Request $request) {
    $qs = $request->getQueryString();
    return redirect('/' . ($qs ? '?' . $qs : ''), 301);
});
Route::get('/loja/produtos/{item}', [LojaController::class, 'show'])->name('loja.show');

//Edição de imagem do intem
Route::post('/items/{item}/media/ai-edit', [ItemController::class, 'aiEditMedia'])
  ->name('items.media.aiEdit')
  ->middleware(['auth', 'check.admin']);
  
//Edição de várias imagens 
Route::get('upload-batch', function () {
    return view('upload-batch');
})->middleware(['auth', 'check.admin'])->name('upload.batch.form');

Route::post('upload-batch', [App\Http\Controllers\BatchUploadController::class, 'upload'])
    ->middleware(['auth', 'check.admin'])
    ->name('upload.batch');  
	
//imagens sem Item_id	
Route::middleware(['auth', 'check.admin'])->group(function () {
    Route::get('/orphan-photos', [App\Http\Controllers\OrphanPhotoController::class, 'index'])->name('orphan.photos');
    Route::delete('/orphan-photos/{id}', [App\Http\Controllers\OrphanPhotoController::class, 'destroy']);


    //Agrupando imagens
    Route::get('/image-groups', [ImageGroupController::class, 'index'])->name('image-groups.index');
    Route::post('/image-groups/{id}/add-media', [ImageGroupController::class, 'addMedia']);
    Route::post('/image-groups/{id}/remove-media', [ImageGroupController::class, 'removeMedia']);
    Route::post('/image-groups/merge', [ImageGroupController::class, 'merge']);

    Route::post('/image-groups/group-orphans', [ImageGroupController::class, 'groupOrphans'])
        ->name('image-groups.group-orphans');
    Route::post('/image-groups/{group}/edit', [App\Http\Controllers\ImageGroupController::class, 'editGroup'])
        ->name('image-groups.edit');

    Route::post('/image-groups/{group}/transfer', [ImageGroupController::class, 'transferToItem'])
        ->name('image-groups.transfer');	
    Route::post('/image-groups/orphans/delete', [ImageGroupController::class, 'deleteOrphans'])
        ->name('image-groups.orphans.delete');
    Route::post('/image-groups/transfer-orphans', [ImageGroupController::class, 'transferSelectedOrphans'])
        ->name('image-groups.transfer-orphans');
        
    Route::post('/image-groups/buscar-codigo', [App\Http\Controllers\ImageGroupController::class, 'buscarCodigo'])
        ->name('image-groups.buscar-codigo');

    Route::post('/image-groups/orphans/delete-selected', [ImageGroupController::class, 'deleteSelectedOrphans'])
        ->name('image-groups.orphans.delete-selected');
});
	
	
// ===== ADMIN SACOLINHAS (NOVO) =====
Route::middleware(['auth', 'check.admin'])->prefix('admin/sacolinhas-admin')->group(function () {
    Route::get('/', [AdminSacolinhaController::class, 'index'])->name('admin.sacolinha.gestao');
    Route::get('/ver/{user}', [AdminSacolinhaController::class, 'show'])->name('admin.sacolinha.show');
    Route::get('/ver/{user}/pdf', [AdminSacolinhaController::class, 'pdf'])->name('admin.sacolinha.pdf');
    Route::post('/ver/{user}/enviar-fechamento-zap', [AdminSacolinhaController::class, 'enviarFechamentoZap'])->name('admin.sacolinha.enviar_fechamento_zap');
    Route::get('/search-item', [AdminSacolinhaController::class, 'searchItem'])->name('admin.sacolinha.searchItem');
    Route::post('/add-item', [AdminSacolinhaController::class, 'addItem'])->name('admin.sacolinha.addItem');
    Route::post('/fechar-sacolinha', [AdminSacolinhaController::class, 'fecharSacolinha'])->name('admin.sacolinha.fechar');
    Route::delete('/remove-item/{id}', [AdminSacolinhaController::class, 'removeItem'])->name('admin.sacolinha.removeItem');
    Route::post('/update-item-price', [AdminSacolinhaController::class, 'updateItemPrice'])->name('admin.sacolinha.updatePrice');
    Route::post('/ver/{user}/autorizar', [AdminSacolinhaController::class, 'autorizarFechamento'])->name('admin.sacolinha.autorizar');
    Route::post('/ver/{user}/revogar', [AdminSacolinhaController::class, 'revogarAutorizacao'])->name('admin.sacolinha.revogar');
});

//Item->Sacolinha
Route::prefix('admin/sacolinhas')->middleware(['auth', 'check.admin'])->group(function () {
    // Página principal do scanner
    Route::get('/qrcode-scanner', [ItemController::class, 'scannerSacolinha'])
        ->name('admin.sacolinhas.qrcode.scanner');

    // API para buscar o item pelo código
    Route::get('/buscar-item', [ItemController::class, 'buscarPorCodigo'])
        ->name('admin.sacolinhas.qrcode.buscar-item');

    // API para atualizar apenas o status
    Route::patch('/item/{item}/status', [ItemController::class, 'atualizarStatusRapido'])
        ->name('admin.sacolinhas.qrcode.atualizar-status');
});

Route::middleware(['auth', 'check.admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::resource('grupos', \App\Http\Controllers\Admin\GruposController::class)->middleware('can:admin');
    Route::post('grupos/{grupo}/membros', [\App\Http\Controllers\Admin\GruposController::class, 'addMembro'])->middleware('can:admin')->name('grupos.addMembro');
    Route::delete('grupos/{grupo}/membros/{user}', [\App\Http\Controllers\Admin\GruposController::class, 'removeMembro'])->middleware('can:admin')->name('grupos.removeMembro');
    
    // Rastreamento de Acessos do Portal do Cliente
    Route::get('portal-acessos', [\App\Http\Controllers\Admin\PortalAcessosController::class, 'index'])->name('portal-acessos.index');

    // Relatório ODS (Novos Clientes & Faturamento de Novos Clientes)
    Route::get('relatorios/ods', [\App\Http\Controllers\Admin\OdsReportController::class, 'index'])->name('relatorios.ods');
    
    // Gerenciamento de Equipe (Admins e Permissões Granulares)
    Route::get('equipe', [\App\Http\Controllers\Admin\AdminUserController::class, 'index'])->name('equipe.index');
    Route::post('equipe', [\App\Http\Controllers\Admin\AdminUserController::class, 'store'])->name('equipe.store');
    Route::post('equipe/{id}/role', [\App\Http\Controllers\Admin\AdminUserController::class, 'updateRole'])->name('equipe.updateRole');
    Route::post('equipe/{id}/permissions', [\App\Http\Controllers\Admin\AdminUserController::class, 'updatePermissions'])->name('equipe.updatePermissions');
    Route::put('equipe/{id}', [\App\Http\Controllers\Admin\AdminUserController::class, 'update'])->name('equipe.update');

    // Gestão de Brechós Parceiros & Consignação
    Route::get('brechos', [\App\Http\Controllers\Admin\BrechoController::class, 'index'])->name('brechos.index');
    Route::get('brechos/relatorio-pecas/pdf', [\App\Http\Controllers\Admin\BrechoController::class, 'relatorioPecasCadastradasPdf'])->name('brechos.relatorio_pecas_pdf');
    Route::post('brechos', [\App\Http\Controllers\Admin\BrechoController::class, 'store'])->name('brechos.store');
    Route::put('brechos/{brecho}', [\App\Http\Controllers\Admin\BrechoController::class, 'update'])->name('brechos.update');
    Route::post('brechos/{brecho}/operador', [\App\Http\Controllers\Admin\BrechoController::class, 'createOperator'])->name('brechos.createOperator');
    Route::get('brechos/{brecho}/prestacao-contas', [\App\Http\Controllers\Admin\BrechoController::class, 'prestacaoContas'])->name('brechos.prestacao_contas');
    Route::get('brechos/{brecho}/prestacao-contas/pdf', [\App\Http\Controllers\Admin\BrechoController::class, 'prestacaoContasPdf'])->name('brechos.prestacao_contas_pdf');
    Route::post('brechos/{brecho}/repasse', [\App\Http\Controllers\Admin\BrechoController::class, 'registrarRepasse'])->name('brechos.registrar_repasse');
    Route::post('brechos/{brecho}/sincronizar-vendas', [\App\Http\Controllers\Admin\BrechoController::class, 'sincronizarVendasCarteira'])->name('brechos.sincronizar_vendas');
    Route::post('brechos/{brecho}/devolver-sobras', [\App\Http\Controllers\Admin\BrechoController::class, 'devolverSobras'])->name('brechos.devolver_sobras');

    // Base de Conhecimento RAG (IA)
    Route::get('knowledge-base', [\App\Http\Controllers\AiAssistantController::class, 'adminKnowledgeBaseIndex'])->name('knowledge-base.index');
    Route::post('knowledge-base', [\App\Http\Controllers\AiAssistantController::class, 'adminKnowledgeBaseStore'])->name('knowledge-base.store');
    Route::post('knowledge-base/import-whatsapp', [\App\Http\Controllers\AiAssistantController::class, 'adminKnowledgeBaseImportWhatsApp'])->name('knowledge-base.import-whatsapp');
    Route::delete('knowledge-base/{id}', [\App\Http\Controllers\AiAssistantController::class, 'adminKnowledgeBaseDestroy'])->name('knowledge-base.destroy');
});


// ===== ROTAS DO ASSISTENTE VIRTUAL DE IA (RAG) =====
Route::post('/api/chat-ia/send', [\App\Http\Controllers\AiAssistantController::class, 'sendMessage'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::post('/api/chat-ia/greeting', [\App\Http\Controllers\AiAssistantController::class, 'getGreeting'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
Route::post('/api/chat-ia/prefetch-greeting', [\App\Http\Controllers\AiAssistantController::class, 'prefetchGreeting'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->name('chat-ia.prefetch-greeting');
Route::get('/api/chat-ia/history', [\App\Http\Controllers\AiAssistantController::class, 'getHistory']);
Route::get('/portal/ajuda', [\App\Http\Controllers\AiAssistantController::class, 'portalChat'])->middleware('auth')->name('portal.ajuda');

// ===== PÁGINAS LEGAIS / POLÍTICA DE PRIVACIDADE E TERMOS (COMPLIANCE GOOGLE/YOUTUBE API) =====
Route::view('/politica-de-privacidade', 'legal.politica_privacidade')->name('legal.privacidade');
Route::view('/termos-de-servico', 'legal.termos_servico')->name('legal.termos');
Route::view('/privacy', 'legal.politica_privacidade');
Route::view('/terms', 'legal.termos_servico');

