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

// Driver response webhook (can be same endpoint with different logic, or separate)
Route::post('/webhook/driver', [WhatsAppWebhookController::class, 'handleDriverResponse']);
