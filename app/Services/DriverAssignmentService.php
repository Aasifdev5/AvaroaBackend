<?php

namespace App\Services;

use App\Events\DeliveryAccepted;
use App\Events\DeliveryExpired;
use App\Events\NewDeliveryRequest;
use App\Events\TripStatusChanged;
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

    // Bilingual keywords for courier responses
    protected array $yesKeywords = ['yes', 'si', 'sí', 'yep', 'yeah', 'sip', 'ok', 'vale', 'claro', 'acepto', 'aceptar'];
    protected array $noKeywords = ['no', 'nope', 'nah', 'reject', 'busy', 'ocupado', 'rechazar', 'rechazo', 'no gracias'];
    protected array $leaveKeywords = ['leave', 'left', 'on my way', 'omw', 'salgo', 'voy', 'camino', 'en camino', 'saliendo'];
    protected array $arrivedKeywords = ['arrived', 'arrive', 'llegue', 'llegué', 'llegue', 'llegue', 'llegada', 'estoy', 'ya llegue'];
    protected array $startKeywords = ['start', 'begin', 'go', 'started', 'comenzar', 'iniciar', 'empezar', 'comence', 'inicie', 'recogido', 'recogí'];
    protected array $completeKeywords = ['complete', 'done', 'finished', 'end', 'completar', 'terminar', 'finalizar', 'completado', 'terminado', 'listo'];

    public function __construct(MetaWhatsAppService $metaWhatsApp)
    {
        $this->metaWhatsApp = $metaWhatsApp;
    }

    /**
     * Process incoming courier message (YES/NO/ARRIVED/START/COMPLETE/LEAVE responses)
     * Supports both English and Spanish keywords
     */
    public function processDriverMessage(Driver $driver, array $payload): array
    {
        $text = strtolower(trim($payload['user_message'] ?? ''));
        $originalText = $payload['user_message'] ?? '';

        Log::info('Processing courier message', [
            'driver_id' => $driver->id,
            'user_id' => $driver->user_id,
            'message' => $originalText,
            'normalized' => $text
        ]);

        // Check for YES responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->yesKeywords)) {
            Log::info('Courier accepted delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverAcceptance($driver, $payload);
        }

        // Check for NO responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->noKeywords)) {
            Log::info('Courier rejected delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverRejection($driver, $payload);
        }

        // Check for LEAVE/EN ROUTE responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->leaveKeywords)) {
            Log::info('Courier en route to pickup', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverEnRoute($driver, $payload);
        }

        // Check for ARRIVED responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->arrivedKeywords)) {
            Log::info('Courier arrived at pickup', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverArrived($driver, $payload);
        }

        // Check for START responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->startKeywords)) {
            Log::info('Courier started delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleTripStart($driver, $payload);
        }

        // Check for COMPLETE responses (English & Spanish)
        if ($this->matchesAnyKeyword($text, $this->completeKeywords)) {
            Log::info('Courier completed delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleTripComplete($driver, $payload);
        }

        // Unknown command - send help message in both languages
        $this->sendHelpMessage($driver);

        return ['status' => 'ignored', 'message' => 'Response not recognized: ' . $originalText];
    }

    /**
     * Check if text matches any keyword in the array
     */
    protected function matchesAnyKeyword(string $text, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if ($text === $keyword || str_contains($text, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Send help message with available commands in both languages
     */
    protected function sendHelpMessage(Driver $driver): void
    {
        $message = "📢 *Available Commands / Comandos Disponibles*\n\n" .
                   "✅ *Accept / Aceptar:*\n" .
                   "   YES, SI, SÍ, OK, ACEPTO\n\n" .
                   "❌ *Reject / Rechazar:*\n" .
                   "   NO, REJECT, BUSY, OCUPADO\n\n" .
                   "🚚 *En Route / En Camino:*\n" .
                   "   LEAVE, ON MY WAY, OMW, SALGO, VOY, EN CAMINO\n\n" .
                   "📍 *Arrived / Llegué:*\n" .
                   "   ARRIVED, ARRIVE, LLEGUE, LLEGUÉ, YA LLEGUE\n\n" .
                   "🚀 *Start Delivery / Iniciar Entrega:*\n" .
                   "   START, BEGIN, GO, STARTED, COMENZAR, INICIAR, RECOGIDO\n\n" .
                   "🏁 *Complete / Completar:*\n" .
                   "   COMPLETE, DONE, FINISHED, COMPLETAR, TERMINAR, LISTO";

        $this->metaWhatsApp->sendMessage($driver->user->whatsapp_number, $message);
    }

    /**
     * ✅ UPDATED: Broadcast delivery request to ALL online drivers (no nearby logic)
     */
    public function broadcastToDrivers(Trip $trip, string $language = 'en'): void
    {
        $trip->update(['status' => 'searching']);

        Log::info('Starting broadcast to ALL online drivers', ['trip_id' => $trip->id, 'language' => $language]);

        // ✅ Get ALL online drivers (no location filter)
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

        Log::info('Found online drivers', [
            'trip_id' => $trip->id,
            'count' => $drivers->count(),
            'driver_ids' => $drivers->pluck('id')->toArray()
        ]);

        if ($drivers->isEmpty()) {
            $this->notifyNoDriversAvailable($trip, $language);
            return;
        }

        $driverIds = [];

        // Create driver requests for ALL drivers
        foreach ($drivers as $driver) {
            DriverRequest::create([
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'status' => 'pending',
                'sent_at' => now()
            ]);

            $driverIds[] = $driver->id;

            // Send WhatsApp notification
            $this->sendRequestToDriver($driver, $trip, $language);
        }

        // ✅ Single WebSocket broadcast to ALL drivers
        broadcast(new NewDeliveryRequest($trip, $driverIds, 30));

        // Schedule expiration check after 30 seconds
        dispatch(function () use ($trip, $driverIds) {
            $this->checkExpiration($trip->id, $driverIds);
        })->delay(now()->addSeconds(30));
    }

    /**
     * ✅ NEW: Check if trip expired (no one accepted)
     */
    protected function checkExpiration(int $tripId, array $notifiedDriverIds): void
    {
        $trip = Trip::find($tripId);

        if (!$trip || $trip->status !== 'searching') {
            return; // Already assigned or cancelled
        }

        Log::info('Trip expired - no driver accepted', ['trip_id' => $tripId]);

        // Update all pending requests to expired
        DriverRequest::where('trip_id', $tripId)
            ->where('status', 'pending')
            ->update(['status' => 'expired']);

        $trip->update(['status' => 'no_drivers']);

        // Notify all drivers that it expired
        broadcast(new DeliveryExpired($tripId));

        // Notify customer
        $language = ConversationSession::where('trip_id', $tripId)->value('language') ?? 'es';
        $message = $language === 'es'
            ? "Lo sentimos, ningún mensajero aceptó tu solicitud. Intenta de nuevo."
            : "Sorry, no driver accepted your request. Please try again.";

        $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
    }

    /**
     * Send courier request using Meta WhatsApp API template
     */
    protected function sendRequestToDriver(Driver $driver, Trip $trip, string $language = 'en'): void
    {
        try {
            $customer = $trip->customer;

            if (empty($driver->user->whatsapp_number)) {
                Log::error('Courier has no WhatsApp number', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);
                return;
            }

            $phone = $driver->user->whatsapp_number;

            // Format price properly
            $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

            $rideDetails = [
                'name' => $customer->name ?? 'Customer',
                'service_type' => 'Delivery',
                'pickup' => $trip->origin_url ?? 'Not specified',
                'destination' => $trip->destination_url ?? 'Not specified',
                'price' => $priceFormatted,
                'instructions' => $trip->instructions ?: 'None'
            ];

            Log::info('Sending courier request', [
                'driver_id' => $driver->id,
                'phone' => $phone,
                'template' => 'driver_latest_request_sp',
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
                Log::error('All message attempts failed for courier', [
                    'driver_id' => $driver->id,
                    'phone' => $phone
                ]);
            } else {
                Log::info('Courier message sent successfully', [
                    'driver_id' => $driver->id,
                    'phone' => $phone,
                    'trip_id' => $trip->id
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to send courier request', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Build fallback message for couriers with bilingual support
     */
    protected function buildDriverMessage(Trip $trip, $customer, string $language = 'en'): string
    {
        $instructions = $trip->instructions ?: 'None';
        $pickup = $trip->origin_url ?? 'Not specified';
        $destination = $trip->destination_url ?? 'Not specified';
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        if ($language === 'es') {
            return "📢 NUEVA SOLICITUD DE ENTREGA\n" .
                "👤 Cliente: " . ($customer->name ?? 'Cliente') . "\n" .
                "🚚 Servicio: Delivery\n\n" .
                "📍 Recogida:\n" . $pickup . "\n\n" .
                "🏁 Destino:\n" . $destination . "\n\n" .
                "💰 Costo: " . $priceFormatted . "\n" .
                "📝 Instrucciones: {$instructions}\n\n" .
                "Responde SÍ para aceptar\n" .
                "Responde NO para rechazar";
        } else {
            return "📢 NEW DELIVERY REQUEST\n" .
                "👤 Customer: " . ($customer->name ?? 'Customer') . "\n" .
                "🚚 Service: Delivery\n\n" .
                "📍 Pickup:\n" . $pickup . "\n\n" .
                "🏁 Destination:\n" . $destination . "\n\n" .
                "💰 Cost: " . $priceFormatted . "\n" .
                "📝 Instructions: {$instructions}\n\n" .
                "Reply YES to accept\n" .
                "Reply NO to reject";
        }
    }

    /**
     * ✅ UPDATED: Handle courier accepting a delivery (FIRST COME FIRST SERVED)
     */
    public function handleDriverAcceptance(Driver $driver, array $payload): array
    {
        return DB::transaction(function () use ($driver, $payload) {
            // Find the pending request for this driver
            $request = DriverRequest::where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if (!$request) {
                Log::error('No pending request for courier', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ No pending requests found. / No se encontraron solicitudes pendientes.\n\n" .
                    "You may have already responded or the delivery was assigned to another courier.\n" .
                    "Ya respondiste o la entrega fue asignada a otro mensajero."
                );

                return ['status' => 'error', 'message' => 'No pending request'];
            }

            // ✅ CRITICAL: Lock trip row to prevent race conditions
            $trip = Trip::lockForUpdate()->find($request->trip_id);

            if (!$trip || $trip->status !== 'searching') {
                $request->update(['status' => 'rejected']);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ Sorry, this delivery has already been assigned to another courier.\n" .
                    "Lo siento, esta entrega ya fue asignada a otro mensajero."
                );

                return ['status' => 'error', 'message' => 'Delivery no longer available'];
            }

            $vehicle = Vehicle::where('driver_id', $driver->id)->first();

            // ✅ Assign driver (FIRST COME FIRST SERVED)
            $trip->update([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle?->id,
                'status' => 'assigned'
            ]);

            $request->update([
                'status' => 'accepted',
                'responded_at' => now()
            ]);

            // ✅ Get ALL other driver IDs who were notified
            $otherDriverIds = DriverRequest::where('trip_id', $trip->id)
                ->where('id', '!=', $request->id)
                ->where('status', 'pending')
                ->pluck('driver_id')
                ->toArray();

            // ✅ Reject all other pending requests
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
                    'flow_type' => 'delivery'
                ]);
            }

            // ✅ Broadcast to ALL drivers - winner and losers
            broadcast(new DeliveryAccepted($trip, $driver, $otherDriverIds));
            broadcast(new TripStatusChanged($trip, 'searching', [
                'accepted_by' => $driver->id,
                'accepted_at' => now()->toIso8601String(),
            ]));

            // Notify customer
            $this->notifyCustomerDriverAssigned($trip, $driver, $vehicle, $language);

            // Format price for display
            $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

            // Notify winner driver
            $message = "✅ DELIVERY ASSIGNED! / ¡ENTREGA ASIGNADA!\n\n" .
                "👤 Customer / Cliente: " . ($trip->customer->name ?? 'Customer') . "\n" .
                "📞 Phone / Teléfono: " . ($trip->customer->whatsapp_number ?? 'N/A') . "\n" .
                "📍 Pickup / Recogida: " . ($trip->origin_url ?? 'Not specified') . "\n" .
                "💰 Price / Precio: " . $priceFormatted . "\n\n" .
                "📢 Commands / Comandos:\n" .
                "• LEAVE / SALGO - En route to pickup / En camino a recogida\n" .
                "• ARRIVED / LLEGUÉ - At pickup location / En ubicación de recogida\n" .
                "• START / COMENZAR - Package picked up / Paquete recogido\n" .
                "• COMPLETE / COMPLETAR - Delivery finished / Entrega finalizada";

            $this->metaWhatsApp->sendMessage($driver->user->whatsapp_number, $message);

            Log::info('Courier assigned successfully', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'user_id' => $driver->user_id,
                'rejected_drivers' => $otherDriverIds
            ]);

            return ['status' => 'success', 'message' => 'Delivery assigned'];
        });
    }

    /**
     * Handle courier leaving for pickup (en_route status)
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
                "❌ No assigned delivery found.\n" .
                "No se encontró una entrega asignada.\n\n" .
                "You may need to accept a delivery first.\n" .
                "Primero debes aceptar una entrega."
            );
            return ['status' => 'error', 'message' => 'No assigned delivery found'];
        }

        // Update to en_route status
        $this->updateTripStatus($trip->id, 'en_route');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Status updated: On the way to pickup! 🚚\n" .
            "✅ Estado actualizado: En camino a la recogida! 🚚\n\n" .
            "Reply ARRIVED when you reach the pickup location.\n" .
            "Responde LLEGUÉ cuando llegues a la ubicación de recogida."
        );

        return ['status' => 'success', 'message' => 'Courier en route'];
    }

    /**
     * Handle courier rejecting a delivery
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

            Log::info('Courier rejected request', [
                'request_id' => $request->id,
                'driver_id' => $driver->id
            ]);
        }

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "❌ Request rejected. / Solicitud rechazada.\n\n" .
            "Waiting for next opportunity...\n" .
            "Esperando la próxima oportunidad..."
        );

        return ['status' => 'success', 'message' => 'Request rejected'];
    }

    /**
     * Handle courier arriving at pickup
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
                "❌ No active delivery found.\n" .
                "No se encontró una entrega activa."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        // Update to arrived status
        $this->updateTripStatus($trip->id, 'arrived');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Arrival confirmed. / Llegada confirmada.\n\n" .
            "Waiting for customer...\n" .
            "Esperando al cliente...\n\n" .
            "Reply START when package is picked up.\n" .
            "Responde COMENZAR cuando el paquete sea recogido."
        );

        return ['status' => 'success', 'message' => 'Arrival confirmed'];
    }

    /**
     * Handle delivery start (courier signals package is picked up)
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
                "❌ No active delivery found to start.\n" .
                "No se encontró una entrega activa para iniciar."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        // Update to in_progress status
        $this->updateTripStatus($trip->id, 'in_progress');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Delivery started! / ¡Entrega iniciada!\n\n" .
            "Drive safely to destination.\n" .
            "Conduce con seguridad al destino.\n\n" .
            "Reply COMPLETE when you arrive.\n" .
            "Responde COMPLETAR cuando llegues."
        );

        return ['status' => 'success', 'message' => 'Delivery started'];
    }

    /**
     * Handle delivery completion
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
                "❌ No active delivery found to complete.\n" .
                "No se encontró una entrega activa para completar."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        // Format price for display
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        // Update to completed status
        $this->updateTripStatus($trip->id, 'completed');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Delivery completed! / ¡Entrega completada!\n" .
            "Great job! / ¡Buen trabajo!\n\n" .
            "💰 Payment due / Pago pendiente: " . $priceFormatted . "\n\n" .
            "Thank you for your service! / ¡Gracias por tu servicio!"
        );

        return ['status' => 'success', 'message' => 'Delivery completed'];
    }

    /**
     * Notify customer that courier has been assigned (DELIVERY ONLY)
     */
    protected function notifyCustomerDriverAssigned(Trip $trip, Driver $driver, ?Vehicle $vehicle, string $language = 'en'): void
    {
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        $templateSent = $this->metaWhatsApp->sendAssignedNotification(
            $trip->customer->whatsapp_number,
            'delivery',
            [
                'driver_name' => $driver->user->name ?? ($language === 'es' ? 'Mensajero' : 'Courier'),
                'vehicle_type' => $vehicle?->type ?? ($language === 'es' ? 'Vehículo' : 'Vehicle'),
                'plate_number' => $vehicle?->plate_number ?? 'N/A',
                'origin' => $trip->origin_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                'destination' => $trip->destination_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                'price' => $priceFormatted,
            ],
            $language
        );

        // Fallback to formatted message
        if (!$templateSent) {
            $roleLabel = $language === 'es' ? 'Mensajero' : 'Courier';

            if ($language === 'es') {
                $message = "✅ {$roleLabel} ASIGNADO\n" .
                    "Nombre: " . ($driver->user->name ?? $roleLabel) . "\n";

                if ($vehicle) {
                    $message .= "Vehículo: " . ($vehicle->type ?? 'Vehículo') . "\n" .
                        "Placa: " . ($vehicle->plate_number ?? 'N/A') . "\n";
                }

                $message .= "Teléfono: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n" .
                    "Precio: " . $priceFormatted . "\n\n" .
                    "¡En camino! 🚚\n\n" .
                    "Envía 'estado' para actualizaciones";
            } else {
                $message = "✅ {$roleLabel} ASSIGNED\n" .
                    "Name: " . ($driver->user->name ?? $roleLabel) . "\n";

                if ($vehicle) {
                    $message .= "Vehicle: " . ($vehicle->type ?? 'Vehicle') . "\n" .
                        "Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
                }

                $message .= "Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n" .
                    "Price: " . $priceFormatted . "\n\n" .
                    "On the way! 🚚\n\n" .
                    "Send 'status' for updates";
            }

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }

    /**
     * Notify customer no couriers available (DELIVERY ONLY)
     */
    protected function notifyNoDriversAvailable(Trip $trip, string $language = 'en'): void
    {
        $message = $language === 'es'
            ? "Lo sentimos, no hay mensajeros disponibles ahora. Por favor intenta de nuevo en unos minutos."
            : "Sorry, no couriers available right now. Please try again in a few minutes.";

        $this->metaWhatsApp->sendMessage(
            $trip->customer->whatsapp_number,
            $message
        );

        $trip->update(['status' => 'no_drivers']);
        ConversationSession::where('trip_id', $trip->id)
            ->update(['state' => 'COMPLETED', 'trip_id' => null]);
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
            'en_route' => $language === 'es' ? "🚚 Tu mensajero está en camino a la recogida" : "🚚 Your courier is on the way to pickup location",
            'arrived' => $language === 'es' ? "📍 Tu mensajero ha llegado a la recogida" : "📍 Your courier has arrived at pickup location",
            'in_progress' => $language === 'es' ? "✅ ¡Entrega iniciada! Yendo al destino." : "✅ Delivery started! Heading to destination.",
            'completed' => null,
            default => null
        };

        if ($customerMessage) {
            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $customerMessage);
        }

        // Update conversation session state
        $sessionState = match ($status) {
            'en_route' => 'DRIVER_EN_ROUTE',
            'arrived' => 'ARRIVED',
            'in_progress' => 'COMPLETED',
            'completed' => 'COMPLETED',
            default => null
        };

        if ($sessionState && $session) {
            $session->update([
                'state' => $sessionState,
                'flow_type' => 'delivery'
            ]);

            if ($status === 'completed') {
                $session->update(['trip_id' => null]);
            }
        }

        // Send completion summary
        if ($status === 'completed') {
            $this->sendFinalSummary($trip, $language);
        }
    }

    /**
     * Send final delivery summary to customer
     */
    protected function sendFinalSummary(Trip $trip, string $language = 'en'): void
    {
        $driver = Driver::find($trip->driver_id);
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'No asignado' : 'Not assigned');
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        $templateSent = $this->metaWhatsApp->sendCompletedNotification(
            $trip->customer->whatsapp_number,
            'delivery',
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $priceFormatted,
                'drivername' => $driverName,
            ],
            $language
        );

        if (!$templateSent) {
            $roleLabel = $language === 'es' ? 'Mensajero' : 'Courier';

            if ($language === 'es') {
                $message = "🚚 Entrega completada\n" .
                    "📍 Recogida: " . ($trip->origin_url ?? 'N/A') . "\n" .
                    "🏁 Destino: " . ($trip->destination_url ?? 'N/A') . "\n" .
                    "💰 Costo: " . $priceFormatted . "\n" .
                    "👤 {$roleLabel}: {$driverName}\n\n" .
                    "¡Gracias por confiar en nosotros! 🚚";
            } else {
                $message = "🚚 Delivery completed\n" .
                    "📍 Pickup: " . ($trip->origin_url ?? 'N/A') . "\n" .
                    "🏁 Destination: " . ($trip->destination_url ?? 'N/A') . "\n" .
                    "💰 Cost: " . $priceFormatted . "\n" .
                    "👤 {$roleLabel}: {$driverName}\n\n" .
                    "Thank you for trusting us! 🚚";
            }

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }
}
