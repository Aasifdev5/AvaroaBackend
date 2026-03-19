<?php

use App\Http\Controllers\WhatsAppWebhookController;

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

/*
|--------------------------------------------------------------------------
| Public Instrument APIs
|--------------------------------------------------------------------------
*/

// Meta WhatsApp Webhook Routes
Route::get('/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive']);

// Test endpoint (remove in production)
Route::post('/whatsapp/test-send', [WhatsAppWebhookController::class, 'testSend']);

