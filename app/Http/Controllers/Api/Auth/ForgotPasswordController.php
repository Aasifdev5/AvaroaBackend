<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\MetaWhatsAppService; // Use your existing service
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ForgotPasswordController extends Controller
{
    protected MetaWhatsAppService $metaWhatsApp;

    public function __construct(MetaWhatsAppService $metaWhatsApp)
    {
        $this->metaWhatsApp = $metaWhatsApp;
    }

    /**
     * Step 1: Send OTP to WhatsApp (Primary) or Email (Fallback)
     */
    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ], [
            'email.required' => 'El correo electrónico es requerido',
            'email.email' => 'Ingrese un correo válido',
            'email.exists' => 'Este correo no está registrado',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Generate 6-digit OTP
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $token = Str::random(64);

            // Invalidate previous OTPs
            PasswordResetOtp::where('email', $request->email)
                ->where('is_used', false)
                ->update(['is_used' => true]);

            // Create new OTP
            $resetOtp = PasswordResetOtp::create([
                'email' => $request->email,
                'otp' => $otp,
                'token' => $token,
                'expires_at' => now()->addMinutes(10),
            ]);

            // Get user
            $user = User::where('email', $request->email)->first();

            // Send OTP via WhatsApp using your existing MetaWhatsAppService
            $sent = $this->sendOtpViaWhatsApp($user, $otp);

            if (!$sent) {
                // Fallback to email
                $sent = $this->sendOtpViaEmail($user, $otp);
            }

            if (!$sent) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al enviar el código. Intente nuevamente.',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Código enviado exitosamente',
                'data' => [
                    'email' => $request->email,
                    'mask' => $this->maskEmail($request->email),
                    'expires_in' => 600,
                    'countdown' => 60,
                    'channel' => $user->whatsapp_number ? 'whatsapp' : 'email',
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('OTP generation failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el código',
            ], 500);
        }
    }

    /**
     * Send OTP via WhatsApp using MetaWhatsAppService
     */
    protected function sendOtpViaWhatsApp(User $user, string $otp): bool
    {
        // Check if user has WhatsApp number
        $phone = $user->whatsapp_number ?? $user->phone;

        if (empty($phone)) {
            Log::info('No WhatsApp number for user', ['user_id' => $user->id]);
            return false;
        }

        try {
            $message = "🔐 *Recuperación de Contraseña - Delivery Avaroa*\n\n"
                     . "Hola {$user->name},\n\n"
                     . "Tu código de verificación es:\n"
                     . "*{$otp}*\n\n"
                     . "⏱️ Válido por 10 minutos\n\n"
                     . "Si no solicitaste esto, ignora este mensaje.";

            // Use your existing MetaWhatsAppService
            $sent = $this->metaWhatsApp->sendMessage($phone, $message);

            if ($sent) {
                Log::info('OTP sent via WhatsApp', [
                    'user_id' => $user->id,
                    'phone' => $phone
                ]);
                return true;
            }

            // Fallback to template if regular message fails (outside 24h window)
            $templateSent = $this->metaWhatsApp->sendTemplateMessage(
                $phone,
                'otp_verification_sp', // Spanish template
                [$user->name, $otp, '10 minutos']
            );

            if ($templateSent) {
                Log::info('OTP sent via WhatsApp template', [
                    'user_id' => $user->id,
                    'phone' => $phone
                ]);
                return true;
            }

            return false;

        } catch (\Exception $e) {
            Log::error('WhatsApp OTP failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
                'phone' => $phone
            ]);
            return false;
        }
    }

    /**
     * Fallback: Send OTP via Email
     */
    protected function sendOtpViaEmail(User $user, string $otp): bool
    {
        try {
            $subject = 'Código de Recuperación de Contraseña - Delivery Avaroa';

            $body = "Hola {$user->name},\n\n"
                  . "Tu código de verificación para recuperar tu contraseña es: {$otp}\n\n"
                  . "Este código es válido por 10 minutos.\n\n"
                  . "Si no solicitaste este código, por favor ignora este correo.\n\n"
                  . "Saludos,\nEquipo Delivery Avaroa";

            Mail::raw($body, function ($message) use ($user, $subject) {
                $message->to($user->email)
                        ->subject($subject);
            });

            Log::info('OTP sent via email', ['user_id' => $user->id, 'email' => $user->email]);
            return true;

        } catch (\Exception $e) {
            Log::error('Email OTP failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id
            ]);
            return false;
        }
    }

    /**
     * Step 2: Verify OTP
     */
    public function verifyOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'otp' => 'required|string|size:6',
        ], [
            'email.required' => 'El correo es requerido',
            'otp.required' => 'El código es requerido',
            'otp.size' => 'El código debe tener 6 dígitos',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $resetOtp = PasswordResetOtp::where('email', $request->email)
            ->where('otp', $request->otp)
            ->where('is_used', false)
            ->where('expires_at', '>', now())
            ->first();

        if (!$resetOtp) {
            return response()->json([
                'success' => false,
                'message' => 'Código inválido o expirado',
                'error' => 'invalid_otp',
            ], 400);
        }

        // Extend expiry for password reset step
        $resetOtp->update(['expires_at' => now()->addMinutes(15)]);

        return response()->json([
            'success' => true,
            'message' => 'Código verificado correctamente',
            'data' => [
                'reset_token' => $resetOtp->token,
                'email' => $request->email,
                'next_step' => 'new_password',
            ],
        ]);
    }

    /**
     * Step 3: Reset Password
     */
    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'reset_token' => 'required|string',
            'password' => 'required|string|min:6',
            'password_confirmation' => 'required|string|same:password',
        ], [
            'email.required' => 'El correo es requerido',
            'reset_token.required' => 'Token de reset requerido',
            'password.required' => 'La contraseña es requerida',
            'password.min' => 'Mínimo 6 caracteres',
            'password_confirmation.same' => 'Las contraseñas no coinciden',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $resetOtp = PasswordResetOtp::where('email', $request->email)
            ->where('token', $request->reset_token)
            ->where('is_used', false)
            ->where('expires_at', '>', now())
            ->first();

        if (!$resetOtp) {
            return response()->json([
                'success' => false,
                'message' => 'Token inválido o expirado. Solicite un nuevo código.',
                'error' => 'invalid_token',
            ], 400);
        }

        try {
            $user = User::where('email', $request->email)->first();

            // Update password
            $user->update([
                'password' => Hash::make($request->password),
            ]);

            // Mark OTP as used
            $resetOtp->markAsUsed();

            // Revoke all tokens
            $user->tokens()->delete();

            // Send confirmation via WhatsApp if available
            $this->sendPasswordResetConfirmation($user);

            // Create new auth token
            $newToken = $user->createToken('password_reset', ['driver:access'])->plainTextToken;

            return response()->json([
                'success' => true,
                'message' => 'Contraseña actualizada correctamente',
                'data' => [
                    'auth_token' => $newToken,
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                    ],
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Password reset failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar contraseña',
            ], 500);
        }
    }

    /**
     * Send password reset confirmation
     */
    protected function sendPasswordResetConfirmation(User $user): void
    {
        $phone = $user->whatsapp_number ?? $user->phone;

        if (empty($phone)) {
            return;
        }

        try {
            $message = "✅ *Contraseña Actualizada*\n\n"
                     . "Hola {$user->name},\n\n"
                     . "Tu contraseña ha sido cambiada exitosamente.\n\n"
                     . "Si no realizaste este cambio, contacta soporte inmediatamente.";

            $this->metaWhatsApp->sendMessage($phone, $message);

        } catch (\Exception $e) {
            Log::error('Failed to send reset confirmation', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Resend OTP with rate limiting
     */
    public function resendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        // Check cooldown (60 seconds)
        $recentOtp = PasswordResetOtp::where('email', $request->email)
            ->where('is_used', false)
            ->where('created_at', '>', now()->subSeconds(60))
            ->first();

        if ($recentOtp) {
            $remaining = 60 - now()->diffInSeconds($recentOtp->created_at);
            return response()->json([
                'success' => false,
                'message' => 'Espere antes de reenviar',
                'countdown' => (int) $remaining,
            ], 429);
        }

        return $this->sendOtp($request);
    }

    /**
     * Mask email for display
     */
    protected function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        $name = $parts[0];
        $domain = $parts[1] ?? '';

        $maskedName = substr($name, 0, 2) . str_repeat('*', max(0, strlen($name) - 2));

        return $maskedName . '@' . $domain;
    }
}
