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
    protected MetaWhatsAppService $metaWhatsApp;

    public function __construct(MetaWhatsAppService $metaWhatsApp)
    {
        $this->metaWhatsApp = $metaWhatsApp;
    }

    /**
     * Process incoming driver message (YES/NO/ARRIVED/START/COMPLETE/LEAVE responses)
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

        if (in_array($text, ['leave', 'left', 'on my way', 'omw'])) {
            return $this->handleDriverEnRoute($driver, $payload);
        }

        if ($text === 'arrived') {
            return $this->handleDriverArrived($driver, $payload);
        }

        if (in_array($text, ['start', 'begin', 'go', 'started'])) {
            return $this->handleTripStart($driver, $payload);
        }

        if (in_array($text, ['complete', 'done', 'finished', 'end'])) {
            return $this->handleTripComplete($driver, $payload);
        }

        return ['status' => 'ignored', 'message' => 'Response not recognized: ' . $text];
    }

    /**
     * Broadcast trip request to available drivers
     */
    public function broadcastToDrivers(Trip $trip, string $language = 'en'): void
    {
        $trip->update(['status' => 'searching']);

        Log::info('Starting driver broadcast', ['trip_id' => $trip->id, 'language' => $language]);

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
            $this->notifyNoDriversAvailable($trip, $language);
            return;
        }

        foreach ($drivers as $driver) {
            $this->sendRequestToDriver($driver, $trip, $language);
        }
    }

    /**
     * Send driver request using Meta WhatsApp API template
     */
    protected function sendRequestToDriver(Driver $driver, Trip $trip, string $language = 'en'): void
    {
        try {
            $driverRequest = DriverRequest::create([
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'status' => 'pending',
                'sent_at' => now()
            ]);

            $customer = $trip->customer;

            if (empty($driver->user->whatsapp_number)) {
                Log::error('Driver has no WhatsApp number', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);
                $driverRequest->update(['status' => 'failed', 'notes' => 'No WhatsApp number']);
                return;
            }

            $phone = $driver->user->whatsapp_number;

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
                'details' => $rideDetails
            ]);

            // Try 1: Use Meta template
            $sent = $this->metaWhatsApp->sendDriverRequestTemplate($phone, $rideDetails);

            // Try 2: Fallback to regular message
            if (!$sent) {
                Log::warning('Template failed, trying regular message', ['driver_id' => $driver->id]);

                $message = $this->buildDriverMessage($trip, $customer, $language);
                $sent = $this->metaWhatsApp->sendMessage($phone, $message);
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
     * Build fallback message for drivers
     */
    protected function buildDriverMessage(Trip $trip, $customer, string $language = 'en'): string
    {
        $instructions = $trip->instructions ?: 'None';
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

    /**
     * Handle driver accepting a trip
     */
    public function handleDriverAcceptance(Driver $driver, array $payload): array
    {
        return DB::transaction(function () use ($driver, $payload) {
            $request = DriverRequest::where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if (!$request) {
                Log::error('No pending request for driver', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ No pending requests found. You may have already responded or the trip was assigned to another driver."
                );

                return ['status' => 'error', 'message' => 'No pending request'];
            }

            $trip = Trip::find($request->trip_id);

            if (!$trip || $trip->status !== 'searching') {
                $request->update(['status' => 'rejected']);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ Sorry, this trip has already been assigned to another driver."
                );

                return ['status' => 'error', 'message' => 'Trip no longer available'];
            }

            $vehicle = Vehicle::where('driver_id', $driver->id)->first();

            // Update trip status to assigned
            $trip->update([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle?->id,
                'status' => 'assigned'
            ]);

            $request->update([
                'status' => 'accepted',
                'responded_at' => now()
            ]);

            // Reject other pending requests for this trip
            DriverRequest::where('trip_id', $trip->id)
                ->where('id', '!=', $request->id)
                ->where('status', 'pending')
                ->update(['status' => 'rejected']);

            // Get language from session
            $session = ConversationSession::where('trip_id', $trip->id)->first();
            $language = $session?->language ?? 'en';

            // Update conversation session state
            if ($session) {
                $session->update([
                    'state' => 'DRIVER_ASSIGNED',
                    'flow_type' => $trip->service_type
                ]);
            }

            // Notify customer
            $this->notifyCustomerDriverAssigned($trip, $driver, $vehicle, $language);

            // Notify driver
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "✅ TRIP ASSIGNED!\n\n" .
                    "Customer: " . ($trip->customer->name ?? 'Customer') . "\n" .
                    "Phone: " . ($trip->customer->whatsapp_number ?? 'N/A') . "\n" .
                    "Pickup: " . ($trip->origin_url ?? 'Not specified') . "\n\n" .
                    "Reply LEAVE when you start heading to pickup.\n" .
                    "Reply ARRIVED when you reach pickup location.\n" .
                    "Reply START when customer is in vehicle."
            );

            Log::info('Driver assigned successfully', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'user_id' => $driver->user_id
            ]);

            return ['status' => 'success', 'message' => 'Trip assigned'];
        });
    }

    /**
     * Handle driver leaving for pickup (en_route status)
     */
    protected function handleDriverEnRoute(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->where('status', 'assigned')
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No assigned trip found. You may need to accept a trip first."
            );
            return ['status' => 'error', 'message' => 'No assigned trip found'];
        }

        // Update to en_route status
        $this->updateTripStatus($trip->id, 'en_route');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Status updated: On the way to pickup! 🚗\n\nReply ARRIVED when you reach the pickup location."
        );

        return ['status' => 'success', 'message' => 'Driver en route'];
    }

    /**
     * Handle driver rejecting a trip
     */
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

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "❌ Request rejected. Waiting for next opportunity..."
        );

        return ['status' => 'success', 'message' => 'Request rejected'];
    }

    /**
     * Handle driver arriving at pickup
     */
    protected function handleDriverArrived(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'en_route'])
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No active trip found."
            );
            return ['status' => 'error', 'message' => 'No active trip found'];
        }

        // Update to arrived status
        $this->updateTripStatus($trip->id, 'arrived');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Arrival confirmed. Waiting for customer...\n\nReply START when trip begins."
        );

        return ['status' => 'success', 'message' => 'Arrival confirmed'];
    }

    /**
     * Handle trip start (driver signals customer is in vehicle)
     */
    protected function handleTripStart(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'en_route', 'arrived'])
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No active trip found to start."
            );
            return ['status' => 'error', 'message' => 'No active trip found'];
        }

        // Update to in_progress status
        $this->updateTripStatus($trip->id, 'in_progress');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Trip started! Drive safely to destination.\n\nReply COMPLETE when you arrive."
        );

        return ['status' => 'success', 'message' => 'Trip started'];
    }

    /**
     * Handle trip completion
     */
    protected function handleTripComplete(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No active trip found to complete."
            );
            return ['status' => 'error', 'message' => 'No active trip found'];
        }

        // Update to completed status
        $this->updateTripStatus($trip->id, 'completed');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Trip completed! Great job.\n\nPayment due: Bs " . ($trip->price ?? '0')
        );

        return ['status' => 'success', 'message' => 'Trip completed'];
    }

    /**
     * Notify customer that driver has been assigned
     */
    protected function notifyCustomerDriverAssigned(Trip $trip, Driver $driver, ?Vehicle $vehicle, string $language = 'en'): void
    {
        $templateSent = $this->metaWhatsApp->sendAssignedNotification(
            $trip->customer->whatsapp_number,
            $trip->service_type,
            [
                'driver_name' => $driver->user->name ?? ($language === 'es' ? 'Conductor' : 'Driver'),
                'vehicle_type' => $vehicle?->type ?? ($language === 'es' ? 'Auto' : 'Car'),
                'plate_number' => $vehicle?->plate_number ?? 'N/A',
                'origin' => $trip->origin_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                'destination' => $trip->destination_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                'price' => 'Bs ' . ($trip->price ?? '0'),
            ],
            $language
        );

        // Fallback to formatted message
        if (!$templateSent) {
            $isCargo = in_array(strtolower($trip->service_type ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

            if ($language === 'es') {
                $roleLabel = $isCargo ? 'Mensajero' : 'Conductor';
                $message = "✅ {$roleLabel} ASIGNADO\n" .
                    "Nombre: " . ($driver->user->name ?? $roleLabel) . "\n";

                if ($vehicle) {
                    $message .= "Vehículo: " . ($vehicle->type ?? 'Auto') . "\n" .
                        "Placa: " . ($vehicle->plate_number ?? 'N/A') . "\n";
                }

                $message .= "Teléfono: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
                    "¡En camino! 😄\n\n" .
                    "Envía 'estado' para actualizaciones";
            } else {
                $roleLabel = $isCargo ? 'Courier' : 'Driver';
                $message = "✅ {$roleLabel} ASSIGNED\n" .
                    "Name: " . ($driver->user->name ?? $roleLabel) . "\n";

                if ($vehicle) {
                    $message .= "Vehicle: " . ($vehicle->type ?? 'Car') . "\n" .
                        "Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
                }

                $message .= "Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
                    "On the way! 😄\n\n" .
                    "Send 'status' for updates";
            }

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }

    /**
     * Notify customer no drivers available
     */
    protected function notifyNoDriversAvailable(Trip $trip, string $language = 'en'): void
    {
        $message = $language === 'es'
            ? "Lo sentimos, no hay conductores disponibles ahora. Por favor intenta de nuevo en unos minutos."
            : "Sorry, no drivers available right now. Please try again in a few minutes.";

        $this->metaWhatsApp->sendMessage(
            $trip->customer->whatsapp_number,
            $message
        );

        $trip->update(['status' => 'no_drivers']);
        ConversationSession::where('trip_id', $trip->id)
            ->update(['state' => 'COMPLETED']);
    }

    /**
     * Update trip status and notify customer
     */
    public function updateTripStatus(int $tripId, string $status): void
    {
        $trip = Trip::find($tripId);
        if (!$trip) return;

        $previousStatus = $trip->status;

        // Validate status transition
        $validTransitions = [
            'searching' => ['assigned', 'no_drivers'],
            'assigned' => ['en_route', 'arrived', 'cancelled'],
            'en_route' => ['arrived', 'cancelled'],
            'arrived' => ['in_progress', 'cancelled'],
            'in_progress' => ['completed', 'cancelled'],
        ];

        if (isset($validTransitions[$previousStatus]) &&
            !in_array($status, $validTransitions[$previousStatus])) {
            Log::warning('Invalid status transition', [
                'trip_id' => $tripId,
                'from' => $previousStatus,
                'to' => $status
            ]);
            return;
        }

        $trip->update(['status' => $status]);

        Log::info('Trip status updated', [
            'trip_id' => $tripId,
            'previous' => $previousStatus,
            'new' => $status
        ]);

        // Get language from session
        $session = ConversationSession::where('trip_id', $tripId)->first();
        $language = $session?->language ?? 'en';

        // Send appropriate message to customer
        $customerMessage = match ($status) {
            'en_route' => $language === 'es' ? "🚗 Tu conductor está en camino a la recogida" : "🚗 Your driver is on the way to pickup location",
            'arrived' => $language === 'es' ? "📍 Tu conductor ha llegado a la recogida" : "📍 Your driver has arrived at pickup location",
            'in_progress' => $language === 'es' ? "✅ ¡Viaje iniciado! Yendo al destino." : "✅ Trip started! Heading to destination.",
            'completed' => null, // Handled separately
            default => null
        };

        if ($customerMessage) {
            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $customerMessage);
        }

        // Update conversation session state
        $sessionState = match ($status) {
            'en_route' => 'DRIVER_EN_ROUTE',
            'arrived' => 'ARRIVED',
            'in_progress' => 'COMPLETED', // Customer sees this as active trip
            'completed' => 'COMPLETED',
            default => null
        };

        if ($sessionState && $session) {
            $session->update([
                'state' => $sessionState,
                'flow_type' => $trip->service_type
            ]);
        }

        // Send completion summary
        if ($status === 'completed') {
            $this->sendFinalSummary($trip, $language);
        }
    }

    /**
     * Send final trip summary to customer
     */
    protected function sendFinalSummary(Trip $trip, string $language = 'en'): void
    {
        $driver = Driver::find($trip->driver_id);
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'No asignado' : 'Not assigned');

        $templateSent = $this->metaWhatsApp->sendCompletedNotification(
            $trip->customer->whatsapp_number,
            $trip->service_type,
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $trip->price ?? '0',
                'drivername' => $driverName,
            ],
            $language
        );

        if (!$templateSent) {
            $isCargo = in_array(strtolower($trip->service_type ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

            if ($language === 'es') {
                $serviceLabel = $isCargo ? 'entrega' : 'viaje';
                $roleLabel = $isCargo ? 'Mensajero' : 'Conductor';

                $message = "🚚 {$serviceLabel} completada\n" .
                    "📍 Recogida: " . ($trip->origin_url ?? 'N/A') . "\n" .
                    "🏁 Destino: " . ($trip->destination_url ?? 'N/A') . "\n" .
                    "💰 Costo: Bs " . ($trip->price ?? '0') . "\n" .
                    "👤 {$roleLabel}: {$driverName}\n\n" .
                    "¡Gracias por confiar en nosotros!";
            } else {
                $serviceLabel = $isCargo ? 'delivery' : 'trip';
                $roleLabel = $isCargo ? 'Courier' : 'Driver';

                $message = "🚚 {$serviceLabel} completed\n" .
                    "📍 Pickup: " . ($trip->origin_url ?? 'N/A') . "\n" .
                    "🏁 Destination: " . ($trip->destination_url ?? 'N/A') . "\n" .
                    "💰 Cost: Bs " . ($trip->price ?? '0') . "\n" .
                    "👤 {$roleLabel}: {$driverName}\n\n" .
                    "Thank you for trusting us!";
            }

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }
}
