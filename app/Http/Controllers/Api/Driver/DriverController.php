<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DriverController extends Controller
{
    protected $fileUploadService;

    public function __construct(FileUploadService $fileUploadService)
    {
        $this->fileUploadService = $fileUploadService;
    }
/**
 * Get dashboard stats for HomeScreen
 * GET /api/driver/dashboard
 */
public function dashboard()
{
    $driver = Auth::user()->driver;

    if (!$driver) {
        return response()->json(['error' => 'Driver not found'], 404);
    }

    // Today's earnings
    $todayEarnings = \App\Models\Trip::where('driver_id', $driver->id)
        ->where('status', 'completed')
        ->whereDate('completed_at', today())
        ->sum('price') ?? 0;

    // Today's trips
    $todayTrips = \App\Models\Trip::where('driver_id', $driver->id)
        ->where('status', 'completed')
        ->whereDate('completed_at', today())
        ->count();

    // Online time today
    $todayOnlineSeconds = \App\Models\DriverAvailability::where('driver_id', $driver->id)
        ->whereDate('went_online_at', today())
        ->sum('total_online_seconds') ?? 0;

    // Recent completed trips (last 5)
    $recentTrips = \App\Models\Trip::where('driver_id', $driver->id)
        ->where('status', 'completed')
        ->orderBy('completed_at', 'desc')
        ->take(5)
        ->get()
        ->map(function ($trip) {
            return [
                'id' => 'JOB_' . $trip->id,
                'createdAt' => $trip->created_at->toIso8601String(),
                'fareTotal' => round($trip->price ?? 0, 0),
                'distance' => $trip->distance ?? 0,
                'weight' => $trip->weight ?? 0,
            ];
        });

    // Active/Pending trip
    $activeTrip = \App\Models\Trip::where('driver_id', $driver->id)
        ->whereIn('status', ['accepted', 'picked_up', 'in_progress', 'driver_arrived'])
        ->first();

    return response()->([
        'success' => true,
        'data' => [
            'profile' => [
                'fullName' => Auth::user()->name,
                'photoUrl' => $driver->photo_url ?? 'https://i.pravatar.cc/300',
            ],
            'stats' => [
                'todayEarnings' => round($todayEarnings, 0),
                'todayTrips' => $todayTrips,
                'onlineHours' => round($todayOnlineSeconds / 3600, 1),
                'onlineMinutes' => round($todayOnlineSeconds / 60, 0),
            ],
            'wallet' => [
                'balance' => Auth::user()->wallet?->balance ?? 0,
                'isBlocked' => Auth::user()->wallet?->is_blocked ?? false,
            ],
            'activeJob' => $activeTrip ? [
                'id' => 'JOB_' . $activeTrip->id,
                'status' => $activeTrip->status,
                'pickupAddress' => $activeTrip->origin_address ?? $activeTrip->origin_url,
                'deliveryAddress' => $activeTrip->destination_address ?? $activeTrip->destination_url,
                'fareTotal' => round($activeTrip->price ?? 0, 0),
                'distance' => $activeTrip->distance ?? 0,
                'weight' => $activeTrip->weight ?? 0,
            ] : null,
            'recentActivity' => $recentTrips,
        ],
    ]);
}
    /**
     * Get driver profile
     */
    public function profile(Request $request)
    {
        $driver = $request->user()
            ->driver()
            ->with(['user', 'vehicles', 'documents']) // UPDATED
            ->firstOrFail();

        $vehicle = $driver->vehicles->first(); // UPDATED

        $documents = $driver->documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'type' => $doc->type,
                'name' => $this->getDocumentName($doc->type),
                'status' => $doc->status,
                'expiryDate' => $doc->expiry_date?->toIso8601String(),
                'url' => $doc->file_url,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => [
                    'fullName' => $driver->user->name,
                    'phone' => $driver->user->phone,
                    'email' => $driver->user->email,
                    'licenseNumber' => $driver->license_number,
                    'vehicleType' => $vehicle?->type,
                    'vehicleNumber' => $vehicle?->plate_number,
                    'rating' => (float) $driver->score,
                    'totalTrips' => 0,
                    'photoUrl' => $driver->user->profile_photo
                        ? asset($driver->user->profile_photo)
                        : null,
                ],
                'documents' => $documents,
                'status' => $this->mapAvailabilityStatus($driver),
                'isOnline' => $driver->is_online,
            ],
        ]);
    }

    /**
     * Update availability
     */
    public function setAvailability(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:offline,available,busy',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $driver = $request->user()->driver;

        $isOnline = $request->status !== 'offline';

        $updateData = [
            'status' => $request->status,
            'is_online' => $isOnline,
        ];

        if ($isOnline && !$driver->online_since) {
            $updateData['online_since'] = now();
        } elseif (!$isOnline) {
            $updateData['online_since'] = null;
        }

        $driver->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Estado actualizado',
            'data' => [
                'status' => $request->status,
                'isOnline' => $isOnline,
            ],
        ]);
    }

    /**
     * Update profile
     */
    public function updateProfile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'full_name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|string|max:20|unique:users,phone,' . $request->user()->id,
            'photo' => 'sometimes|image|mimes:jpg,jpeg,png|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $driver = $user->driver;

        if ($request->has('full_name')) {
            $user->update(['name' => $request->full_name]);
        }

        if ($request->has('phone')) {
            $user->update(['phone' => $request->phone]);
        }

        // 🔥 UPDATED FILE HANDLING
        if ($request->hasFile('photo')) {

            $path = $this->fileUploadService->update(
                $request->file('photo'),
                $user->profile_photo,
                "drivers/{$driver->id}/profile"
            );

            $user->update(['profile_photo' => $path]);
            $driver->update(['profile_photo' => $path]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Perfil actualizado',
            'data' => [
                'fullName' => $user->name,
                'phone' => $user->phone,
                'photoUrl' => $user->profile_photo
                    ? asset($user->profile_photo)
                    : null,
            ],
        ]);
    }

    /**
     * Update location
     */
    public function updateLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $driver = $request->user()->driver;

        $driver->update([
            'current_lat' => $request->latitude,
            'current_long' => $request->longitude,
            'last_location_update' => now(), // UPDATED
        ]);

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Stats
     */
    public function stats(Request $request)
    {
        $driver = $request->user()->driver;

        return response()->json([
            'success' => true,
            'data' => [
                'score' => (float) $driver->score,
                'acceptanceRate' => (float) $driver->acceptance_rate,
                'penalties' => $driver->penalties,
                'totalTrips' => 0,
                'onlineHoursToday' => $this->calculateOnlineHours($driver),
                'utilizationRate' => (float) $driver->utilization_rate,
            ],
        ]);
    }

    private function mapAvailabilityStatus($driver)
    {
        if (!$driver->is_online) return 'offline';
        return $driver->status;
    }

    private function getDocumentName($type)
    {
        return [
            'license_front' => 'Driver License Front',
            'license_back' => 'Driver License Back',
            'vehicle_registration' => 'Vehicle Registration',
            'insurance_certificate' => 'Insurance Certificate',
            'profile_photo' => 'Profile Photo',
        ][$type] ?? 'Document';
    }

    private function calculateOnlineHours($driver)
    {
        if (!$driver->online_since) return 0;
        return now()->diffInHours($driver->online_since);
    }
}
