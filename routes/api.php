<?php

use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;
use App\Services\WhatsAppService;


/*
|--------------------------------------------------------------------------
| Public Instrument APIs
|--------------------------------------------------------------------------
*/


Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'handle']);


