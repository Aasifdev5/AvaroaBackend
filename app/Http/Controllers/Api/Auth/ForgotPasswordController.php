<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\MetaWhatsAppService;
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

    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ], [
            'email.required' => 'El correo electronico es requerido',
            'email.email' => 'Ingrese un correo electronico valido (ejemplo@dominio.com)',
            'email.exists' => 'Este correo no esta registrado en nuestro sistema',
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();

            return response()->json([
                'success' => false,
                'message' => $errors->first(),
                'errors' => $errors,
            ], 422);
        }

        try {
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $token = Str::random(64);

            PasswordResetOtp::where('email', $request->email)
                ->where('is_used', false)
                ->update(['is_used' => true]);

            PasswordResetOtp::create([
                'email' => $request->email,
                'otp' => $otp,
                'token' => $token,
                'expires_at' => now()->addMinutes(10),
            ]);

            $user = User::where('email', $request->email)->first();

            $whatsappSent = false;
            $emailSent = false;
            $errors = [];

            try {
                $whatsappSent = $this->sendOtpViaWhatsAppTemplate($user, $otp);
            } catch (\Exception $e) {
                $errors[] = 'WhatsApp: ' . $e->getMessage();
                Log::error('WhatsApp OTP exception', ['error' => $e->getMessage()]);
            }

            try {
                $emailSent = $this->sendOtpViaEmail($user, $otp);
            } catch (\Exception $e) {
                $errors[] = 'Email: ' . $e->getMessage();
                Log::error('Email OTP exception', ['error' => $e->getMessage()]);
            }

            Log::info('OTP delivery attempt', [
                'user_id' => $user->id,
                'whatsapp_sent' => $whatsappSent,
                'email_sent' => $emailSent,
                'errors' => $errors,
            ]);

            $channels = [];
            if ($whatsappSent) $channels[] = 'whatsapp';
            if ($emailSent) $channels[] = 'email';

            if (empty($channels)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al enviar el codigo por ambos canales. Intente nuevamente.',
                    'debug' => config('app.debug') ? $errors : null,
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Codigo enviado a ' . implode(' y ', $channels),
                'data' => [
                    'email' => $request->email,
                    'mask' => $this->maskEmail($request->email),
                    'expires_in' => 600,
                    'countdown' => 60,
                    'channels' => $channels,
                    'delivered_via' => $channels,
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('OTP generation failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el codigo. Intente nuevamente.',
            ], 500);
        }
    }

    protected function sendOtpViaWhatsAppTemplate(User $user, string $otp): bool
    {
        $phone = $user->whatsapp_number ?? $user->phone;

        if (empty($phone)) {
            Log::info('No phone number for WhatsApp', ['user_id' => $user->id]);
            return false;
        }

        try {
            $templateSent = $this->metaWhatsApp->sendTemplateMessage(
                $phone,
                'otp_verification_sp',
                [
                    $user->name ?? 'Usuario',
                    $otp,
                    '10 minutos'
                ]
            );

            if ($templateSent) {
                Log::info('OTP sent via WhatsApp Template', [
                    'user_id' => $user->id,
                    'phone' => $phone
                ]);
                return true;
            }

            return $this->sendOtpViaWhatsAppFreeForm($user, $otp);

        } catch (\Exception $e) {
            Log::error('WhatsApp Template failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
                'phone' => $phone
            ]);
            return $this->sendOtpViaWhatsAppFreeForm($user, $otp);
        }
    }

    protected function sendOtpViaWhatsAppFreeForm(User $user, string $otp): bool
    {
        $phone = $user->whatsapp_number ?? $user->phone;

        if (empty($phone)) return false;

        try {
            $message = "Recuperacion de Contrasena\n\n"
                     . "Hola {$user->name},\n\n"
                     . "Tu codigo es: {$otp}\n"
                     . "Valido por 10 minutos";

            $sent = $this->metaWhatsApp->sendMessage($phone, $message);

            if ($sent) {
                Log::info('OTP sent via WhatsApp Free-form', [
                    'user_id' => $user->id,
                    'phone' => $phone
                ]);
                return true;
            }

            return false;

        } catch (\Exception $e) {
            Log::error('WhatsApp Free-form failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id
            ]);
            return false;
        }
    }

    protected function sendOtpViaEmail(User $user, string $otp): bool
    {
        try {
            $subject = 'Codigo de Recuperacion - Delivery Avaroa';

            $body = "Hola {$user->name},\n\n"
                  . "Tu codigo de verificacion es: {$otp}\n\n"
                  . "Este codigo es valido por 10 minutos.\n\n"
                  . "Si no solicitaste este codigo, ignora este correo.\n\n"
                  . "Saludos,\nEquipo Delivery Avaroa";

            try {
                Mail::raw($body, function ($message) use ($user, $subject) {
                    $message->to($user->email)
                            ->subject($subject);
                });
            } catch (\Exception $e) {
                Log::error('Laravel mail failed, trying alternative', ['error' => $e->getMessage()]);
                throw $e;
            }

            Log::info('OTP sent via email', [
                'user_id' => $user->id,
                'email' => $user->email
            ]);
            return true;

        } catch (\Exception $e) {
            Log::error('Email OTP failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
                'email' => $user->email
            ]);
            return false;
        }
    }

    public function verifyOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'otp' => 'required|string|size:6',
        ], [
            'email.required' => 'El correo es requerido',
            'email.email' => 'Ingrese un correo valido',
            'otp.required' => 'El codigo es requerido',
            'otp.size' => 'El codigo debe tener 6 digitos',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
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
                'message' => 'Codigo invalido o expirado. Solicite uno nuevo.',
                'error' => 'invalid_otp',
            ], 400);
        }

        $resetOtp->update(['expires_at' => now()->addMinutes(15)]);

        return response()->json([
            'success' => true,
            'message' => 'Codigo verificado correctamente',
            'data' => [
                'reset_token' => $resetOtp->token,
                'email' => $request->email,
                'next_step' => 'new_password',
            ],
        ]);
    }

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
            'password.required' => 'La contrasena es requerida',
            'password.min' => 'La contrasena debe tener al menos 6 caracteres',
            'password_confirmation.same' => 'Las contrasenas no coinciden',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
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
                'message' => 'Token invalido o expirado. Solicite un nuevo codigo.',
                'error' => 'invalid_token',
            ], 400);
        }

        try {
            $user = User::where('email', $request->email)->first();

            $user->update(['password' => Hash::make($request->password)]);
            $resetOtp->markAsUsed();
            $user->tokens()->delete();

            $this->notifyPasswordChanged($user);

            $newToken = $user->createToken('password_reset', ['driver:access'])->plainTextToken;

            return response()->json([
                'success' => true,
                'message' => 'Contrasena actualizada correctamente',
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
                'message' => 'Error al actualizar contrasena. Intente nuevamente.',
            ], 500);
        }
    }

    protected function notifyPasswordChanged(User $user): void
    {
        $phone = $user->whatsapp_number ?? $user->phone;

        if (!empty($phone)) {
            try {
                $message = "Contrasena Actualizada\n\nHola {$user->name},\nTu contrasena fue cambiada exitosamente.";
                $sent = $this->metaWhatsApp->sendMessage($phone, $message);

                if (!$sent) {
                    $this->metaWhatsApp->sendTemplateMessage(
                        $phone,
                        'password_changed_notification',
                        [$user->name]
                    );
                }
            } catch (\Exception $e) {
                Log::error('Password change WhatsApp notify failed', ['error' => $e->getMessage()]);
            }
        }

        try {
            Mail::raw("Hola {$user->name},\n\nTu contrasena ha sido cambiada exitosamente.\n\nSi no fuiste tu, contacta soporte.",
                function ($message) use ($user) {
                    $message->to($user->email)
                            ->subject('Contrasena Actualizada - Delivery Avaroa');
                });
        } catch (\Exception $e) {
            Log::error('Password change email notify failed', ['error' => $e->getMessage()]);
        }
    }

    public function resendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ], [
            'email.required' => 'El correo es requerido',
            'email.email' => 'Ingrese un correo valido',
            'email.exists' => 'Este correo no esta registrado',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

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

    protected function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        $name = $parts[0];
        $domain = $parts[1] ?? '';
        $maskedName = substr($name, 0, 2) . str_repeat('*', max(0, strlen($name) - 2));
        return $maskedName . '@' . $domain;
    }
}
