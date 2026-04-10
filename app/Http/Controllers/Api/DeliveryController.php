<?php

namespace App\Http\Controllers\Api;

use App\Events\DeliveryAccepted;
use App\Events\TripStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\ConversationSession;
use App\Models\Driver;
use App\Models\DriverRequest;
use App\Models\ProofOfDelivery;
use App\Models\Trip;
use App\Services\DriverAssignmentService;
use App\Services\FileUploadService;
use App\Services\MetaWhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliveryController extends Controller
{
    protected DriverAssignmentService $assignmentService;
    protected FileUploadService $fileUploadService;
    protected MetaWhatsAppService $metaWhatsApp;

    public function __construct(
        DriverAssignmentService $assignmentService,
        FileUploadService $fileUploadService
    ) {
        $this->assignmentService = $assignmentService;
        $this->fileUploadService = $fileUploadService;
    }

    /**
     * Accept a delivery request - FIRST COME FIRST SERVED
     */
    public function accept(Request $request, int $tripId)
    {
        $driver = Auth::user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        return DB::transaction(function () use ($tripId, $driver, $request) {
            $trip = Trip::lockForUpdate()->findOrFail($tripId);

            if (!in_array($trip->status, ['searching', 'quoted', 'pending'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Delivery no longer available',
                    'status' => $trip->status,
                    'assigned_driver_id' => $trip->driver_id,
                ], 410);
            }

            $wallet = Auth::user()->wallet;
            $estimatedCommission = ceil(($trip->price ?? $trip->estimated_fare ?? 0) * 0.15);

            if (!$wallet || $wallet->balance < $estimatedCommission) {
                return response()->json([
                    'success' => false,
                    'message' => 'Saldo insuficiente para comisión',
                    'required' => $estimatedCommission,
                    'current' => $wallet?->balance ?? 0,
                ], 403);
            }

            $previousStatus = $trip->status;

            $trip->update([
                'driver_id' => $driver->id,
                'status' => 'accepted',
                'accepted_at' => now(),
            ]);

            $driver->update(['status' => 'busy']);
            \App\Models\DriverAvailability::where('driver_id', $driver->id)
                ->update(['status' => 'busy']);

            $otherDriverIds = DriverRequest::where('trip_id', $trip->id)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', 'pending')
                ->pluck('driver_id')
                ->toArray();

            DriverRequest::where('trip_id', $trip->id)
                ->where('driver_id', '!=', $driver->id)
                ->where('status', 'pending')
                ->update(['status' => 'rejected']);

            DriverRequest::where('trip_id', $trip->id)
                ->where('driver_id', $driver->id)
                ->update(['status' => 'accepted', 'responded_at' => now()]);

            ConversationSession::where('trip_id', $trip->id)->update([
                'state' => 'DRIVER_ASSIGNED',
            ]);

            broadcast(new DeliveryAccepted($trip, $driver, $otherDriverIds));
            broadcast(new TripStatusChanged($trip, $previousStatus, [
                'accepted_by' => $driver->id,
                'accepted_at' => now()->toIso8601String(),
            ]));

            $this->notifyCustomerAssigned($trip, $driver);

            foreach ($otherDriverIds as $loserId) {
                $loserDriver = Driver::find($loserId);
                if ($loserDriver && $loserDriver->user) {
                    $this->notifyDriverRejected($loserDriver, $trip);
                }
            }

            return response()->json([
                'success' => true,
                'trip' => $trip->fresh(),
                'estimated_commission' => $estimatedCommission,
                'message' => 'Delivery assigned successfully',
            ]);
        });
    }

   /**
 * Get available deliveries for driver
 */
public function available(Request $request)
{
    $driver = Auth::user()->driver;

    if (!$driver) {
        return response()->json([
            'success' => false,
            'message' => 'Driver profile not found'
        ], 404);
    }

  $requests = DriverRequest::where('driver_id', $driver->id)
    ->where('status', 'pending')
    ->whereNull('responded_at')
    ->whereHas('trip', function ($q) {
        $q->whereIn('status', ['pending', 'searching', 'quoted']);
    })
    ->with(['trip.customer', 'trip.vehicle'])
    ->latest()
    ->get();

    $deliveries = $requests->map(function ($request) {

        $trip = $request->trip;

        if (!$trip) return null;

        return [
            'id' => $trip->id,
            'request_id' => $request->id,
            'status' => $request->status,

           'expires_at' => optional($request->created_at)->addHour()->toIso8601String(),

            'pickup_address' => $trip->origin_address ?? $trip->origin_url,
            'pickup_lat' => (float) $trip->origin_lat,
            'pickup_lng' => (float) $trip->origin_lng,

            'delivery_address' => $trip->destination_address ?? $trip->destination_url,
            'delivery_lat' => (float) $trip->destination_lat,
            'delivery_lng' => (float) $trip->destination_lng,

            'customer_name' => optional($trip->customer)->name ?? 'Customer',
            'customer_phone' => optional($trip->customer)->whatsapp_number ?? '',

            'vehicle_type' => optional($trip->vehicle)->type ?? 'pickup',

            'weight' => $trip->weight,
            'cargo_type' => $trip->cargo_type,

            'estimated_duration' => $this->estimateDuration($trip->distance),
            'estimated_fare' => (float) $trip->price,
            'commission' => ceil(($trip->price ?? 0) * 0.15),
        ];

    })->filter()->values();

    return response()->json([
        'success' => true,
        'deliveries' => $deliveries,
        'driver_status' => $driver->status,
        'is_online' => (bool) $driver->is_online,
    ]);
}
/**
 * Estimate duration based on distance (rough calculation)
 */
private function estimateDuration(?float $distance): int
{
    if (!$distance) return 30;
    // Average speed ~30 km/h in city = 2 min per km + 10 min buffer
    return (int) ceil(($distance * 2) + 10);
}

    /**
     * Update delivery status (intermediate statuses)
     */
    public function updateStatus(Request $request, int $tripId)
    {
        $request->validate([
            'status' => 'required|in:driver_arrived,picked_up,in_progress,cancelled',
            'location' => 'sometimes|array:lat,lng',
            'reason' => 'sometimes|string|max:500',
        ]);

        $driver = Auth::user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $trip = Trip::where('driver_id', $driver->id)->findOrFail($tripId);
        $previousStatus = $trip->status;

        $updateData = ['status' => $request->status];

        switch ($request->status) {
            case 'driver_arrived':
                $updateData['driver_arrived_at'] = now();
                break;
            case 'picked_up':
                $updateData['picked_up_at'] = now();
                break;
            case 'in_progress':
                $updateData['started_at'] = now();
                break;
            case 'cancelled':
                $updateData['cancelled_at'] = now();
                $updateData['cancellation_reason'] = $request->reason ?? 'Driver cancelled';
                $updateData['cancelled_by'] = $driver->id;
                $driver->update(['status' => 'available']);
                \App\Models\DriverAvailability::where('driver_id', $driver->id)
                    ->update(['status' => 'online']);
                break;
        }

        $trip->update($updateData);
        broadcast(new TripStatusChanged($trip, $previousStatus, []));

        return response()->json([
            'success' => true,
            'trip' => $trip->fresh(),
        ]);
    }

    /**
     * COMPLETE DELIVERY WITH POD (Multipart Upload)
     * POST /api/deliveries/{trip}/complete
     */
    public function completeWithPod(Request $request, int $tripId)
    {
        $request->validate([
            'receiver_name' => 'required|string|max:255',
            'photos' => 'required|array|min:1|max:5',
            'photos.*' => 'required|file|image|max:5120',
            'signature' => 'required|file|image|max:2048',
            'notes' => 'nullable|string|max:500',
            'location' => 'sometimes|array:lat,lng',
        ]);

        $driver = Auth::user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $trip = Trip::where('driver_id', $driver->id)
            ->where('id', $tripId)
            ->first();

        if (!$trip) {
            return response()->json(['error' => 'Trip not found or not assigned to you'], 404);
        }

        if (!in_array($trip->status, ['accepted', 'picked_up', 'in_progress', 'driver_arrived'])) {
            return response()->json([
                'success' => false,
                'message' => 'Trip cannot be completed. Current status: ' . $trip->status
            ], 422);
        }

        DB::beginTransaction();

        try {
            $photoUrls = [];

            // Upload photos
            if ($request->hasFile('photos')) {
                foreach ($request->file('photos') as $photo) {
                    $path = $this->fileUploadService->upload(
                        $photo,
                        'deliveries/' . $trip->id . '/photos'
                    );
                    $photoUrls[] = $this->fileUploadService->getUrl($path);
                }
            }

            // Upload signature
            $signatureUrl = null;
            if ($request->hasFile('signature')) {
                $sigPath = $this->fileUploadService->upload(
                    $request->file('signature'),
                    'deliveries/' . $trip->id . '/signatures'
                );
                $signatureUrl = $this->fileUploadService->getUrl($sigPath);
            }

            // Create POD record
            $pod = ProofOfDelivery::create([
                'trip_id' => $trip->id,
                'photo_url' => $photoUrls[0] ?? null,
                'photo_urls' => $photoUrls,
                'signature' => $signatureUrl,
                'receiver_name' => $request->receiver_name,
                'timestamp' => now(),
                'geolocation_lat' => $request->input('location.lat'),
                'geolocation_long' => $request->input('location.lng'),
                'notes' => $request->notes,
            ]);

            $previousStatus = $trip->status;

            // Update trip
            $trip->update([
                'status' => 'completed',
                'pod_id' => $pod->id,
            ]);

            // Release driver
            $driver->update(['status' => 'available']);
            \App\Models\DriverAvailability::where('driver_id', $driver->id)
                ->update(['status' => 'online']);

            DB::commit();

            broadcast(new TripStatusChanged($trip, $previousStatus, [
                'completed' => true,
                'pod_id' => $pod->id,
            ]));

            $this->notifyCustomerDelivered($trip, $driver, $pod);

            return response()->json([
                'success' => true,
                'message' => 'Delivery completed successfully',
                'trip' => $trip->fresh(),
                'pod' => [
                    'id' => $pod->id,
                    'photos' => $photoUrls,
                    'signature' => $signatureUrl,
                    'receiver_name' => $request->receiver_name,
                    'timestamp' => $pod->timestamp->toIso8601String(),
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('POD completion failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to complete delivery: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get POD details
     */
    public function getPod(int $tripId)
    {
        $driver = Auth::user()->driver;

        $trip = Trip::where('driver_id', $driver->id)
            ->where('id', $tripId)
            ->with('proofOfDelivery')
            ->firstOrFail();

        if (!$trip->proofOfDelivery) {
            return response()->json(['error' => 'No POD found for this trip'], 404);
        }

        $pod = $trip->proofOfDelivery;

        return response()->json([
            'id' => $pod->id,
            'photos' => $pod->photo_urls ?? [$pod->photo_url],
            'signature' => $pod->signature,
            'receiver_name' => $pod->receiver_name,
            'timestamp' => $pod->timestamp?->toIso8601String(),
            'location' => [
                'lat' => $pod->geolocation_lat,
                'lng' => $pod->geolocation_long,
            ],
            'notes' => $pod->notes,
        ]);
    }

    /**
     * Get active delivery
     */
    public function active()
    {
        $driver = Auth::user()->driver;

        if (!$driver) {
            return response()->json(['error' => 'Driver profile not found'], 404);
        }

        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['accepted', 'driver_arrived', 'picked_up', 'in_progress'])
            ->with(['customer', 'pricingQuote'])
            ->first();

        return response()->json([
            'has_active_delivery' => (bool) $trip,
            'trip' => $trip,
        ]);
    }

    /**
     * Get delivery history
     */
  public function history(Request $request)
{
    $driver = Auth::user()->driver;

    if (!$driver) {
        return response()->json([
            'success' => false,
            'message' => 'Driver profile not found'
        ], 404);
    }

    $trips = Trip::where('driver_id', $driver->id)
        ->whereIn('status', ['completed', 'cancelled'])
        ->with(['customer'])
        ->orderBy('created_at', 'desc')
        ->get();

    // Format exactly as Flutter expects
    $history = $trips->map(function ($trip) {
        return [
            'id' => $trip->id,
            'driver_id' => $trip->driver_id,
            'status' => $trip->status,

            // Addresses - Flutter expects these exact keys
            'origin_address' => $trip->origin_address,
            'origin_url' => $trip->origin_url,
            'destination_address' => $trip->destination_address,
            'destination_url' => $trip->destination_url,

            // Coordinates
            'origin_lat' => (float) $trip->origin_lat,
            'origin_lng' => (float) $trip->origin_lng,
            'destination_lat' => (float) $trip->destination_lat,
            'destination_lng' => (float) $trip->destination_lng,

            // Price/Fare
            'price' => (float) $trip->price,
            'estimated_fare' => (float) $trip->estimated_fare,
            'fare_total' => (float) ($trip->price ?? $trip->estimated_fare ?? 0),

            // Customer
            'customer' => $trip->customer ? [
                'name' => $trip->customer->name,
                'phone' => $trip->customer->whatsapp_number ?? $trip->customer->phone ?? '',
            ] : null,
            'customer_name' => $trip->customer?->name ?? 'Customer',
            'customer_phone' => $trip->customer?->whatsapp_number ?? '',

            // Metadata
            'created_at' => $trip->created_at->toIso8601String(),
            'completed_at' => $trip->completed_at?->toIso8601String(),
            'distance' => (float) $trip->distance,
            'commission' => ceil(($trip->price ?? 0) * 0.15),
        ];
    });

    return response()->json([
        'success' => true,
        'data' => $history,
    ]);
}

    /**
     * Reject delivery request
     */
    public function reject(Request $request, int $tripId)
    {
        $driver = Auth::user()->driver;

        DriverRequest::where('trip_id', $tripId)
            ->where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'responded_at' => now(),
                'notes' => $request->reason,
            ]);

        return response()->json(['success' => true]);
    }

    protected function notifyDriverRejected(Driver $driver, Trip $trip): void
    {
        $message = "❌ La entrega #{$trip->id} fue asignada a otro mensajero.\n" .
            "Delivery #{$trip->id} was assigned to another driver.\n\n" .
            "Esperando nuevas oportunidades... / Waiting for new opportunities...";

        $this->metaWhatsApp->sendMessage($driver->user->whatsapp_number, $message);
    }

    protected function notifyCustomerAssigned(Trip $trip, Driver $driver): void
    {
        $whatsappService = app(\App\Services\MetaWhatsAppService::class);
        $language = ConversationSession::where('trip_id', $trip->id)->value('language') ?? 'es';

        $whatsappService->sendAssignedNotification(
            $trip->customer->whatsapp_number,
            'delivery',
            [
                'driver_name' => $driver->user->name,
                'vehicle_type' => $driver->vehicle_type ?? 'pickup',
                'plate_number' => $driver->vehicle?->plate_number ?? 'N/A',
                'origin' => $trip->origin_url,
                'destination' => $trip->destination_url,
                'price' => 'Bs ' . number_format($trip->price ?? 0, 2),
            ],
            $language
        );
    }

    protected function notifyCustomerDelivered(Trip $trip, Driver $driver, ProofOfDelivery $pod): void
    {
        try {
            $whatsappService = app(MetaWhatsAppService::class);
            $language = ConversationSession::where('trip_id', $trip->id)->value('language') ?? 'es';

            $message = $language === 'es'
                ? "✅ ¡Entrega completada!\\n\\n" .
                  "Pedido: #{$trip->id}\\n" .
                  "Recibido por: {$pod->receiver_name}\\n" .
                  "Fecha: " . now()->format('d/m/Y H:i') . "\\n\\n" .
                  "Gracias por usar nuestro servicio!"
                : "✅ Delivery completed!\\n\\n" .
                  "Order: #{$trip->id}\\n" .
                  "Received by: {$pod->receiver_name}\\n" .
                  "Date: " . now()->format('Y-m-d H:i') . "\\n\\n" .
                  "Thank you for using our service!";

            $whatsappService->sendMessage($trip->customer->whatsapp_number, $message);
        } catch (\Exception $e) {
            Log::error('Failed to send delivery notification: ' . $e->getMessage());
        }
    }
}
