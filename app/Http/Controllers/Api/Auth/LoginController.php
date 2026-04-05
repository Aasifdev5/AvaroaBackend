<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class LoginController extends Controller
{
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
            'fcm_token' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $request->email)
                    ->where('account_type', 'driver')
                    ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Credenciales inv谩lidas',
            ], 401);
        }

        // Check if driver registration is approved
        $driver = Driver::where('user_id', $user->id)->first();

        if (!$driver) {
            return response()->json([
                'success' => false,
                'message' => 'Perfil de conductor no encontrado',
            ], 404);
        }

        // Check account status
        if ($driver->status === 'pending' || $driver->status === 'under_review') {
            return response()->json([
                'success' => false,
                'message' => 'Su cuenta est谩 en revisi贸n. Espere la aprobaci贸n.',
                'status' => $driver->status,
                'driver_id' => $driver->id,
            ], 403);
        }

        if ($driver->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'Su cuenta ha sido suspendida. Contacte soporte.',
                'status' => 'suspended',
            ], 403);
        }

        // Update FCM token if provided
        if ($request->fcm_token) {
            $user->update(['fcm_token' => $request->fcm_token]);
        }

        // Update last activity
        $user->update(['last_activity' => now()]);

        // Create token with appropriate abilities
        $abilities = ['driver:access'];
        if ($driver->status === 'available' || $driver->status === 'offline') {
            $abilities[] = 'driver:online';
        }

        $token = $user->createToken('driver_auth', $abilities)->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login exitoso',
            'data' => [
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'role' => $user->role,
                    'profile_photo' => $user->profile_photo,
                ],
                'driver' => [
                    'id' => $driver->id,
                    'status' => $driver->status,
                    'is_online' => $driver->is_online,
                    'score' => $driver->score,
                    'rating' => $driver->score, // Alias for Flutter provider
                    'license_number' => $driver->license_number,
                    'vehicle' => $driver->vehicle ? [
                        'type' => $driver->vehicle->vehicle_type_label,
                        'plate' => $driver->vehicle->plate_number,
                        'model' => $driver->vehicle->model,
                    ] : null,
                ],
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        // Set driver offline
        if ($request->user()->driver) {
            $request->user()->driver->update([
                'is_online' => false,
                'status' => 'offline',
                'online_since' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Logout exitoso',
        ]);
    }

    public function refreshToken(Request $request)
    {
        $user = $request->user();

        // Revoke current token
        $user->currentAccessToken()->delete();

        // Create new token
        $driver = $user->driver;
        $abilities = ['driver:access'];
        if ($driver && in_array($driver->status, ['available', 'offline'])) {
            $abilities[] = 'driver:online';
        }

        $token = $user->createToken('driver_auth', $abilities)->plainTextToken;

        return response()->json([
            'success' => true,
            'token' => $token,
        ]);
    }
}
