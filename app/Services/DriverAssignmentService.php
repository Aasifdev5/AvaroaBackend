<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\Driver;
use App\Models\DriverRequest;
use App\Models\ConversationSession;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DriverAssignmentService
{
    protected WhatChimpService $whatChimp;

    public function __construct(WhatChimpService $whatChimp)
    {
        $this->whatChimp = $whatChimp;
    }

    /**
     * Process incoming driver message (YES/NO responses)
     */
    public function processDriverMessage(Driver $driver, array $payload): array
    {
        $text = strtolower(trim($payload['user_message'] ?? ''));

        Log::info('Processing driver message', [
            'driver_id' => $driver->id,
            'user_id' => $driver->user_id,
            'message' => $text
        ]);

        if ($text === 'yes') {
            return $this->handleDriverAcceptance($driver, $payload);
        }

        if (in_array($text, ['no', 'reject', 'busy', 'nope'])) {
            return $this->handleDriverRejection($driver, $payload);
        }

        // Handle status updates from driver
        if ($text === 'arrived') {
            return $this->handleDriverArrived($driver, $payload);
        }

        return ['status' => 'ignored', 'message' => 'Response not recognized: ' . $text];
    }

    public function broadcastToDrivers(Trip $trip): void
    {
        $trip->update(['status' => 'searching']);

        Log::info('Starting driver broadcast', ['trip_id' => $trip->id]);

        $drivers = Driver::where('status', 'available')
            ->where(function ($q) {
                $q->where('is_online', true)->orWhereNull('is_online');
            })
            ->whereNull('cooldown_end')
            ->whereDoesntHave('trips', function ($q) {
                $q->whereIn('status', ['assigned', 'en_route', 'in_progress']);
            })
            ->with('user')
            ->get();

        Log::info('Found drivers', [
            'trip_id' => $trip->id,
            'count' => $drivers->count(),
            'driver_ids' => $drivers->pluck('id')->toArray(),
            'user_ids' => $drivers->pluck('user_id')->toArray()
        ]);

        if ($drivers->isEmpty()) {
            $this->notifyNoDriversAvailable($trip);
            return;
        }

        foreach ($drivers as $driver) {
            $this->sendRequestToDriver($driver, $trip);
        }
    }

    /**
     * FIXED: Use approved driver_latest_request template with correct WhatChimp API format
     * Endpoint: /whatsapp/send/template
     * Template ID: 322728
     */
    protected function sendRequestToDriver(Driver $driver, Trip $trip): void
    {
        try {
            $driverRequest = DriverRequest::create([
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'status' => 'pending',
                'sent_at' => now()
            ]);

            $customer = $trip->customer;

            // Check if driver has valid WhatsApp number
            if (empty($driver->user->whatsapp_number)) {
                Log::error('Driver has no WhatsApp number', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);
                $driverRequest->update(['status' => 'failed', 'notes' => 'No WhatsApp number']);
                return;
            }

            $phone = $driver->user->whatsapp_number;

            // Prepare ride details for template
            // Variable names must match WhatChimp template: name, servicetype, pickup, destination, price, instructions
            $rideDetails = [
                'name' => $customer->name ?? 'Customer',
                'service_type' => ucfirst($trip->service_type ?? 'Taxi'),
                'pickup' => $trip->origin_url ?? 'Not specified',
                'destination' => $trip->destination_url ?? 'Not specified',
                'price' => 'Bs ' . ($trip->price ?? '0'),
                'instructions' => $trip->instructions ?: 'None'
            ];

            Log::info('Sending driver request', [
                'driver_id' => $driver->id,
                'phone' => $phone,
                'template' => 'driver_latest_request',
                'template_id' => '322728',
                'details' => $rideDetails
            ]);

            // Try 1: Use approved template with correct WhatChimp API format
            $sent = $this->whatChimp->sendDriverRequestTemplate($phone, $rideDetails);

            // Try 2: Fallback to regular message if template fails (only works within 24h window)
            if (!$sent) {
                Log::warning('Template failed, trying regular message', ['driver_id' => $driver->id]);

                $message = $this->buildDriverMessage($trip, $customer);
                $sent = $this->whatChimp->sendMessage($phone, $message);
            }

            // Try 3: Last resort - simple template with single body variable
            if (!$sent) {
                Log::warning('Regular message failed, trying simple template', ['driver_id' => $driver->id]);

                $sent = $this->whatChimp->sendSimpleTemplate(
                    $phone,
                    'driver_notification',
                    "You have a new trip request. Open the driver app to view details."
                );
            }

            if (!$sent) {
                Log::error('All message attempts failed for driver', [
                    'driver_id' => $driver->id,
                    'phone' => $phone
                ]);
                $driverRequest->update(['status' => 'failed', 'notes' => 'All send attempts failed']);
            } else {
                Log::info('Driver message sent successfully', [
                    'driver_id' => $driver->id,
                    'phone' => $phone,
                    'trip_id' => $trip->id
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send driver request', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            if (isset($driverRequest)) {
                $driverRequest->update(['status' => 'failed', 'notes' => $e->getMessage()]);
            }
        }
    }

    /**
     * Build fallback message (for session messages within 24h window)
     */
    protected function buildDriverMessage(Trip $trip, $customer): string
    {
        $instructions = $trip->instructions ?: 'None';

        // Format pickup and destination - use Google Maps URLs
        $pickup = $trip->origin_url ?? 'Not specified';
        $destination = $trip->destination_url ?? 'Not specified';

        return "📢 NEW REQUEST\n" .
            "👤 Customer: " . ($customer->name ?? 'Customer') . "\n" .
            "🚖 Service: " . ucfirst($trip->service_type ?? 'Taxi') . "\n\n" .
            "📍 Pickup:\n" . $pickup . "\n\n" .
            "🏁 Destination:\n" . $destination . "\n\n" .
            "💰 Cost: Bs " . ($trip->price ?? '0') . "\n" .
            "📝 Instructions: {$instructions}\n\n" .
            "Reply YES to accept\n" .
            "Reply NO to reject";
    }

    public function handleDriverAcceptance(Driver $driver, array $payload): array
    {
        return DB::transaction(function () use ($driver, $payload) {
            // Find pending request for this driver
            $request = DriverRequest::where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if (!$request) {
                Log::error('No pending request for driver', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);

                $this->whatChimp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ No pending requests found. You may have already responded or the trip was assigned to another driver."
                );

                return ['status' => 'error', 'message' => 'No pending request'];
            }

            $trip = Trip::find($request->trip_id);

            if (!$trip || $trip->status !== 'searching') {
                $request->update(['status' => 'rejected']);

                $this->whatChimp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ Sorry, this trip has already been assigned to another driver."
                );

                return ['status' => 'error', 'message' => 'Trip no longer available'];
            }

            // Get vehicle for this driver
            $vehicle = Vehicle::where('driver_id', $driver->id)->first();

            // ✅ CRITICAL FIX: Store drivers.id (not user_id)
            $trip->update([
                'driver_id' => $driver->id,  // ✅ Store drivers.id (1)
                'vehicle_id' => $vehicle?->id,
                'status' => 'assigned'
            ]);

            $request->update([
                'status' => 'accepted',
                'responded_at' => now()
            ]);

            // Reject other pending requests
            DriverRequest::where('trip_id', $trip->id)
                ->where('id', '!=', $request->id)
                ->where('status', 'pending')
                ->update(['status' => 'rejected']);

            // Update conversation session
            ConversationSession::where('trip_id', $trip->id)
                ->update([
                    'state' => 'DRIVER_ASSIGNED',
                    'flow_type' => $trip->service_type  // <-- ADD THIS to ensure it's set
                ]);

            // Notify customer
            $this->notifyCustomerDriverAssigned($trip, $driver, $vehicle);

            // Notify driver
            $this->whatChimp->sendMessage(
                $driver->user->whatsapp_number,
                "✅ TRIP ASSIGNED!\n\n" .
                    "Customer: " . ($trip->customer->name ?? 'Customer') . "\n" .
                    "Phone: " . ($trip->customer->whatsapp_number ?? 'N/A') . "\n" .
                    "Pickup: " . ($trip->origin_url ?? 'Not specified') . "\n\n" .
                    "Reply ARRIVED when you reach pickup location."
            );

            Log::info('Driver assigned successfully', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'user_id' => $driver->user_id
            ]);

            return ['status' => 'success', 'message' => 'Trip assigned'];
        });
    }

    public function handleDriverRejection(Driver $driver, array $payload): array
    {
        $request = DriverRequest::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->latest()
            ->first();

        if ($request) {
            $request->update([
                'status' => 'rejected',
                'responded_at' => now()
            ]);

            Log::info('Driver rejected request', [
                'request_id' => $request->id,
                'driver_id' => $driver->id
            ]);
        }

        $this->whatChimp->sendMessage(
            $driver->user->whatsapp_number,
            "❌ Request rejected. Waiting for next opportunity..."
        );

        return ['status' => 'success', 'message' => 'Request rejected'];
    }

    protected function handleDriverArrived(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'en_route'])
            ->latest()
            ->first();

        if (!$trip) {
            return ['status' => 'error', 'message' => 'No active trip found'];
        }

        $this->updateTripStatus($trip->id, 'arrived');

        $this->whatChimp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Arrival confirmed. Waiting for customer..."
        );

        return ['status' => 'success', 'message' => 'Arrival confirmed'];
    }

    protected function notifyCustomerDriverAssigned(Trip $trip, Driver $driver, ?Vehicle $vehicle): void
    {
        $message = "✅ DRIVER ASSIGNED\n" .
            "👤 Name: " . ($driver->user->name ?? 'Driver') . "\n";

        if ($vehicle) {
            $message .= "🚗 Vehicle: " . ($vehicle->type ?? 'Car') . "\n" .
                "📌 Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
        }

        $message .= "📱 Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
            "On the way 😄\n\n" .
            "Send 'status' for updates";

        $this->whatChimp->sendMessage($trip->customer->whatsapp_number, $message);
    }

    protected function notifyNoDriversAvailable(Trip $trip): void
    {
        $this->whatChimp->sendMessage(
            $trip->customer->whatsapp_number,
            "Sorry, no drivers available right now. Please try again in a few minutes."
        );

        $trip->update(['status' => 'no_drivers']);
        ConversationSession::where('trip_id', $trip->id)
            ->update(['state' => 'COMPLETED']);
    }

    public function updateTripStatus(int $tripId, string $status): void
    {
        $trip = Trip::find($tripId);
        if (!$trip) return;

        $trip->update(['status' => $status]);

        $message = match ($status) {
            'en_route' => "🚗 Your driver has left and is on the way",
            'arrived' => "📍 Your driver has arrived at pickup location",
            'in_progress' => "✅ Trip started. Heading to destination.",
            'completed' => null,
            default => null
        };

        if ($message) {
            $this->whatChimp->sendMessage($trip->customer->whatsapp_number, $message);
        }

        $sessionState = match ($status) {
            'en_route' => 'DRIVER_EN_ROUTE',
            'arrived' => 'ARRIVED',
            'completed' => 'COMPLETED',
            default => null
        };

        if ($sessionState) {
            ConversationSession::where('trip_id', $tripId)
                ->update([
                    'state' => $sessionState,
                    'flow_type' => $trip->service_type  // <-- ADD THIS
                ]);
        }

        if ($status === 'completed') {
            $this->sendFinalSummary($trip);
        }
    }

    protected function sendFinalSummary(Trip $trip): void
    {
        // Get driver details
        $driver = Driver::find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'Not assigned';

        // Try to send service completed template
        $templateSent = $this->whatChimp->sendServiceCompletedNotification(
            $trip->customer->whatsapp_number,
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $trip->price ?? '0',
                'drivername' => $driverName,
            ]
        );

        // Fallback to regular message if template fails
        if (!$templateSent) {
            $message = "🚚 Service completed\n" .
                "📍 Pickup: " . ($trip->origin_url ?? 'N/A') . "\n" .
                "🏁 Destination: " . ($trip->destination_url ?? 'N/A') . "\n" .
                "💰 Cost: Bs " . ($trip->price ?? '0') . "\n" .
                "👤 Driver: {$driverName}\n\n" .
                "Thank you for trusting us!";

            $this->whatChimp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }
}
