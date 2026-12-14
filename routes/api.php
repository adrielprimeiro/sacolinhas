<?php
    // routes/api.php

use App\Http\Controllers\ImportItemsController;
use Illuminate\Support\Facades\Route;

Route::post('/import-items/{brechoId?}', [ImportItemsController::class, 'import']);
Route::post('/webhooks/mercadopago', [\App\Http\Controllers\MercadoPagoController::class, 'webhook'])->name('api.mercadopago.webhook');
Route::post('/webhooks/melhorenvio', [\App\Http\Controllers\Api\MelhorEnvioWebhookController::class, 'handle'])->name('api.melhorenvio.webhook');
Route::get('/webhooks/whatsapp-cloud', [\App\Http\Controllers\Api\MetaWhatsappWebhookController::class, 'verify'])->name('api.whatsapp_cloud.verify');
Route::post('/webhooks/whatsapp-cloud', [\App\Http\Controllers\Api\MetaWhatsappWebhookController::class, 'handle'])->name('api.whatsapp_cloud.webhook');

Route::match(['POST', 'OPTIONS'], '/live-chat/message', [\App\Http\Controllers\Admin\LiveChatController::class, 'receiveMessage']);
Route::match(['POST', 'OPTIONS'], '/live-chat/message-batch', [\App\Http\Controllers\Admin\LiveChatController::class, 'receiveMessageBatch']);
Route::match(['GET', 'OPTIONS'], '/live-chat/outbound-queue', [\App\Http\Controllers\Admin\LiveChatController::class, 'getOutboundQueue']);
Route::match(['POST', 'OPTIONS'], '/live-chat/outbound-ack', [\App\Http\Controllers\Admin\LiveChatController::class, 'ackOutboundQueue']);
Route::match(['GET', 'OPTIONS'], '/active-tiktok-lives', [\App\Http\Controllers\Admin\LiveChatController::class, 'getActiveTiktokLives']);

// OBS Relay para o agente local Node.js
Route::match(['GET', 'OPTIONS'], '/obs-relay/pending', [\App\Http\Controllers\Admin\ObsRelayController::class, 'pollPending']);
Route::match(['POST', 'OPTIONS'], '/obs-relay/{id}/done', [\App\Http\Controllers\Admin\ObsRelayController::class, 'markDone']);
Route::match(['GET', 'OPTIONS'], '/obs-relay/health', [\App\Http\Controllers\Admin\ObsRelayController::class, 'health']);

