<?php

use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\RegistrationController;
use App\Http\Controllers\Api\Driver\DocumentController;
use App\Http\Controllers\Api\Driver\DriverController;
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

// Public routes (Registration flow - no auth required initially)
Route::prefix('auth')->group(function () {
    // Step 1: Personal Info
    Route::post('/register/personal', [RegistrationController::class, 'registerPersonalInfo']);

    // Step 2: Vehicle Info (requires registration token from step 1)
    Route::post('/register/vehicle', [RegistrationController::class, 'registerVehicleInfo'])
        ->middleware('auth:sanctum');

    // Step 3: Documents (requires registration token)
    Route::post('/register/documents', [RegistrationController::class, 'uploadDocuments'])
        ->middleware('auth:sanctum');

    // Check registration status
    Route::get('/register/status/{driverId}', [RegistrationController::class, 'checkStatus']);

    // Login
    Route::post('/login', [LoginController::class, 'login']);
});

// Protected driver routes
Route::middleware(['auth:sanctum', 'driver.active'])->group(function () {

    // Auth
    Route::post('/auth/logout', [LoginController::class, 'logout']);
    Route::post('/auth/refresh', [LoginController::class, 'refreshToken']);

    // Driver Profile & Status (matches DriverNotifier in Flutter)
    Route::get('/driver/profile', [DriverController::class, 'profile']);
    Route::put('/driver/profile', [DriverController::class, 'updateProfile']);
    Route::post('/driver/availability', [DriverController::class, 'setAvailability']);
    Route::post('/driver/location', [DriverController::class, 'updateLocation']);
    Route::get('/driver/stats', [DriverController::class, 'stats']);

    // Documents (matches DriverNotifier updateDocumentStatus)
    Route::get('/driver/documents', [DocumentController::class, 'index']);
    Route::post('/driver/documents', [DocumentController::class, 'upload']);
    Route::delete('/driver/documents/{id}', [DocumentController::class, 'destroy']);
});

// Admin routes (for document verification)
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function () {
    Route::get('/drivers/pending', [RegistrationController::class, 'listPending']);
    Route::post('/drivers/{id}/verify', [RegistrationController::class, 'verifyDriver']);
    Route::post('/documents/{id}/verify', [RegistrationController::class, 'verifyDocument']);
});
