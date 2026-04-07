<?php

use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\RegistrationController;

use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\Driver\DocumentController;
use App\Http\Controllers\Api\Driver\DriverController;
use App\Http\Controllers\Api\EarningsController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;




/*
|--------------------------------------------------------------------------
| Public APIs
|--------------------------------------------------------------------------
*/

// Meta WhatsApp Webhook
Route::get('/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive']);
Route::post('/whatsapp/test-send', [WhatsAppWebhookController::class, 'testSend']);

// Auth Routes
Route::prefix('auth')->group(function () {
    Route::post('/register/personal', [RegistrationController::class, 'registerPersonalInfo']);
    Route::post('/register/vehicle', [RegistrationController::class, 'registerVehicleInfo'])
        ->middleware('auth:sanctum');
    Route::post('/register/documents', [RegistrationController::class, 'uploadDocuments'])
        ->middleware('auth:sanctum');
    Route::get('/register/status/{driverId}', [RegistrationController::class, 'checkStatus']);

    Route::post('/login', [LoginController::class, 'login']);

    // Forgot Password
    Route::post('/forgot-password/send-otp', [ForgotPasswordController::class, 'sendOtp']);
    Route::post('/forgot-password/verify-otp', [ForgotPasswordController::class, 'verifyOtp']);
    Route::post('/forgot-password/reset', [ForgotPasswordController::class, 'resetPassword']);
    Route::post('/forgot-password/resend-otp', [ForgotPasswordController::class, 'resendOtp']);
});

/*
|--------------------------------------------------------------------------
| Protected Driver Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum'])->group(function () {

    // Auth
    Route::post('/auth/logout', [LoginController::class, 'logout']);
    Route::post('/auth/refresh', [LoginController::class, 'refreshToken']);

    // Driver Profile & Status
    Route::get('/driver/profile', [DriverController::class, 'profile']);
    Route::match(['put', 'post'], '/driver/profile', [DriverController::class, 'updateProfile']);
    // Availability & Status
    Route::post('/driver/availability', [DriverController::class, 'setAvailability']);
    Route::post('/driver/online', [DriverController::class, 'goOnline']);
    Route::post('/driver/offline', [DriverController::class, 'goOffline']);
    Route::get('/driver/status', [DriverController::class, 'status']);

    // Location & Stats
    Route::post('/driver/location', [DriverController::class, 'updateLocation']);
    Route::get('/driver/location', [DriverController::class, 'getLocation']); // ADD
    Route::get('/driver/stats', [DriverController::class, 'stats']);

    // Documents (DocumentsScreen)
    Route::get('/driver/documents', [DocumentController::class, 'index']);
    Route::post('/driver/documents', [DocumentController::class, 'upload']);
    Route::delete('/driver/documents/{id}', [DocumentController::class, 'destroy']);

    // Deliveries & POD (PodScreen)
    Route::get('/deliveries/available', [DeliveryController::class, 'available']);
    Route::get('/deliveries/active', [DeliveryController::class, 'active']);
    Route::get('/deliveries/history', [DeliveryController::class, 'history']);
    Route::post('/deliveries/{trip}/accept', [DeliveryController::class, 'accept']);
    Route::post('/deliveries/{trip}/reject', [DeliveryController::class, 'reject']);
    Route::post('/deliveries/{trip}/status', [DeliveryController::class, 'updateStatus']);
    Route::post('/deliveries/{trip}/complete', [DeliveryController::class, 'completeWithPod']);
    Route::get('/deliveries/{trip}/pod', [DeliveryController::class, 'getPod']);

    // ==================== WALLET & EARNINGS APIs ====================
    Route::get('/driver/wallet', [WalletController::class, 'show']);
    Route::get('/driver/wallet/transactions', [WalletController::class, 'transactions']);
    Route::post('/driver/wallet/topup-request', [WalletController::class, 'requestTopUp']);

    // Earnings APIs
    Route::get('/driver/earnings', [EarningsController::class, 'summary']);
    Route::get('/driver/earnings/daily', [EarningsController::class, 'dailyBreakdown']);
    Route::get('/driver/earnings/transactions', [EarningsController::class, 'transactions']);

    // Driver Stats (for HomeScreen)
    Route::get('/driver/dashboard', [DriverController::class, 'dashboard']);
    // Broadcasting
    Route::post('/broadcasting/auth', function (Request $request) {
        return Broadcast::auth($request);
    });
});
