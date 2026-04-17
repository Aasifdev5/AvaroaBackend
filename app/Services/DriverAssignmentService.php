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

    protected array $yesKeywords = ['si', 'sí', 'yes', 'yep', 'yeah', 'sip', 'ok', 'vale', 'claro', 'acepto', 'aceptar', 'confirmo', 'confirmar', 'dale', 'bueno', 'listo'];
    protected array $noKeywords = ['no', 'nope', 'nah', 'reject', 'busy', 'ocupado', 'rechazar', 'rechazo', 'no gracias', 'paso', 'cancelar'];
    protected array $leaveKeywords = ['leave', 'left', 'on my way', 'omw', 'salgo', 'voy', 'camino', 'en camino', 'saliendo', 'ya voy'];
    protected array $arrivedKeywords = ['arrived', 'arrive', 'llegue', 'llegué', 'llegada', 'estoy aqui', 'estoy aquí', 'ya llegue', 'ya llegué', 'estoy en el lugar'];
    protected array $startKeywords = ['start', 'begin', 'go', 'started', 'comenzar', 'iniciar', 'empezar', 'comence', 'inicie', 'recogido', 'recogí', 'tengo el paquete', 'paquete recogido'];
    protected array $completeKeywords = ['complete', 'done', 'finished', 'end', 'completar', 'terminar', 'finalizar', 'completado', 'terminado', 'listo', 'entregado', 'entregar'];

    public function __construct(MetaWhatsAppService $metaWhatsApp)
    {
        $this->metaWhatsApp = $metaWhatsApp;
    }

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

        if ($this->matchesAnyKeyword($text, $this->yesKeywords)) {
            Log::info('Courier accepted delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverAcceptance($driver, $payload);
        }

        if ($this->matchesAnyKeyword($text, $this->noKeywords)) {
            Log::info('Courier rejected delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverRejection($driver, $payload);
        }

        if ($this->matchesAnyKeyword($text, $this->leaveKeywords)) {
            Log::info('Courier en route to pickup', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverEnRoute($driver, $payload);
        }

        if ($this->matchesAnyKeyword($text, $this->arrivedKeywords)) {
            Log::info('Courier arrived at pickup', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleDriverArrived($driver, $payload);
        }

        if ($this->matchesAnyKeyword($text, $this->startKeywords)) {
            Log::info('Courier started delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleTripStart($driver, $payload);
        }

        if ($this->matchesAnyKeyword($text, $this->completeKeywords)) {
            Log::info('Courier completed delivery', ['driver_id' => $driver->id, 'keyword' => $text]);
            return $this->handleTripComplete($driver, $payload);
        }

        $this->sendHelpMessage($driver);

        return ['status' => 'ignored', 'message' => 'Response not recognized: ' . $originalText];
    }

    protected function matchesAnyKeyword(string $text, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if ($text === $keyword || str_contains($text, $keyword)) {
                return true;
            }
        }
        return false;
    }

    protected function sendHelpMessage(Driver $driver): void
    {
        $message = "📢 *Comandos Disponibles*\n\n" .
                   "✅ *Aceptar:* SI, SÍ, OK, ACEPTO, CONFIRMO\n\n" .
                   "❌ *Rechazar:* NO, RECHAZAR, OCUPADO, CANCELAR\n\n" .
                   "🚚 *En Camino:* SALGO, VOY, EN CAMINO\n\n" .
                   "📍 *Llegué:* LLEGUE, LLEGUÉ, YA LLEGUE, ESTOY AQUI\n\n" .
                   "🚀 *Iniciar:* COMENZAR, INICIAR, RECOGIDO\n\n" .
                   "🏁 *Completar:* COMPLETAR, TERMINAR, ENTREGADO, LISTO";

        $this->metaWhatsApp->sendMessage($driver->user->whatsapp_number, $message);
    }

    /**
     * Broadcast delivery request to available drivers
     * Returns true if drivers were found and notified, false otherwise
     */
    public function broadcastToDrivers(Trip $trip, string $language = 'es'): bool
    {
        if ($trip->status === 'no_drivers') {
            DriverRequest::where('trip_id', $trip->id)->delete();
        }

        $trip->update(['status' => 'searching']);

        Log::info('Starting broadcast to online drivers', [
            'trip_id' => $trip->id,
            'language' => $language
        ]);

        // Get available drivers
        $drivers = Driver::where('status', 'available')
            ->where('is_online', true)
            ->whereNull('cooldown_end')
            ->whereDoesntHave('trips', function ($q) {
                $q->whereIn('status', ['assigned', 'en_route', 'in_progress']);
            })
            ->with('user')
            ->get();

        Log::info('Found online drivers', [
            'trip_id' => $trip->id,
            'count' => $drivers->count()
        ]);

        if ($drivers->isEmpty()) {
            Log::warning('No drivers available for broadcast', ['trip_id' => $trip->id]);

            // Update trip status immediately if no drivers available
            $trip->update(['status' => 'no_drivers']);

            // Notify customer immediately that no drivers are available
            $message = "Lo sentimos, no hay mensajeros disponibles en este momento. Por favor intenta de nuevo en unos minutos.";
            if ($trip->customer && $trip->customer->whatsapp_number) {
                $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
            }

            // Update session state
            ConversationSession::where('trip_id', $trip->id)
                ->update(['state' => 'COMPLETED', 'trip_id' => null]);

            return false;
        }

        $driverIds = [];

        foreach ($drivers as $driver) {
            DriverRequest::firstOrCreate(
                [
                    'trip_id' => $trip->id,
                    'driver_id' => $driver->id,
                ],
                [
                    'status' => 'pending',
                    'sent_at' => now()
                ]
            );

            $driverIds[] = $driver->id;
            $this->sendRequestToDriver($driver, $trip, $language);
        }

        // Broadcast to driver apps with 5 minute timeout (300 seconds)
        broadcast(new NewDeliveryRequest($trip, $driverIds, 300));

        // Schedule expiration check after 5 minutes
        dispatch(function () use ($trip, $driverIds) {
            $this->checkExpiration($trip->id, $driverIds);
        })->delay(now()->addMinutes(5));

        Log::info('Broadcast completed, expiration scheduled for 5 minutes', [
            'trip_id' => $trip->id,
            'driver_count' => count($driverIds)
        ]);

        return true;
    }

    protected function checkExpiration(int $tripId, array $notifiedDriverIds): void
    {
        $trip = Trip::find($tripId);

        // If trip is not in searching status, it was already handled (accepted or cancelled)
        if (!$trip || $trip->status !== 'searching') {
            Log::info('Trip expiration check skipped - not in searching state', [
                'trip_id' => $tripId,
                'current_status' => $trip?->status
            ]);
            return;
        }

        Log::info('Trip expired - no driver accepted within 5 minutes', [
            'trip_id' => $tripId
        ]);

        // Update all pending requests to expired
        DriverRequest::where('trip_id', $tripId)
            ->where('status', 'pending')
            ->update([
                'status' => 'expired',
                'responded_at' => now()
            ]);

        // Update trip status
        $trip->update(['status' => 'no_drivers']);

        // Broadcast expiration event
        broadcast(new DeliveryExpired($tripId));

        // Notify customer
        $language = ConversationSession::where('trip_id', $tripId)->value('language') ?? 'es';
        $message = "Lo sentimos, ningún mensajero aceptó tu solicitud en los últimos 5 minutos. Por favor intenta de nuevo.";

        if ($trip->customer && $trip->customer->whatsapp_number) {
            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }

        // Update session to allow new request
        ConversationSession::where('trip_id', $tripId)
            ->update(['state' => 'COMPLETED', 'trip_id' => null]);
    }

    protected function sendRequestToDriver(Driver $driver, Trip $trip, string $language = 'es'): void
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
            $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

            $rideDetails = [
                'name' => $customer->name ?? 'Cliente',
                'service_type' => 'Delivery',
                'pickup' => $trip->origin_url ?? 'No especificado',
                'destination' => $trip->destination_url ?? 'No especificado',
                'price' => $priceFormatted,
                'instructions' => $trip->instructions ?: 'Ninguna'
            ];

            Log::info('Sending courier request', [
                'driver_id' => $driver->id,
                'phone' => $phone,
                'trip_id' => $trip->id
            ]);

            $sent = $this->metaWhatsApp->sendDriverRequestTemplate($phone, $rideDetails);

            if (!$sent) {
                Log::warning('Template failed, trying regular message', ['driver_id' => $driver->id]);
                $message = $this->buildDriverMessage($trip, $customer);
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

    protected function buildDriverMessage(Trip $trip, $customer): string
    {
        $instructions = $trip->instructions ?: 'Ninguna';
        $pickup = $trip->origin_url ?? 'No especificado';
        $destination = $trip->destination_url ?? 'No especificado';
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        return "📢 NUEVA SOLICITUD DE ENTREGA\n" .
            "👤 Cliente: " . ($customer->name ?? 'Cliente') . "\n" .
            "🚚 Servicio: Delivery\n\n" .
            "📍 Recogida:\n" . $pickup . "\n\n" .
            "🏁 Destino:\n" . $destination . "\n\n" .
            "💰 Costo: " . $priceFormatted . "\n" .
            "📝 Instrucciones: {$instructions}\n\n" .
            "Responde SÍ para aceptar\n" .
            "Responde NO para rechazar";
    }

    public function handleDriverAcceptance(Driver $driver, array $payload): array
    {
        return DB::transaction(function () use ($driver, $payload) {
            // Find the most recent pending request for this driver
            $request = DriverRequest::where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if (!$request) {
                Log::warning('No pending request found for courier', [
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id
                ]);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ No se encontraron solicitudes pendientes activas.\n\n" .
                    "Es posible que la entrega ya fue asignada a otro mensajero o expiró (tienes 5 minutos para aceptar)."
                );

                return ['status' => 'error', 'message' => 'No pending request'];
            }

            // Lock the trip for update to prevent race conditions
            $trip = Trip::lockForUpdate()->find($request->trip_id);

            if (!$trip) {
                $request->update(['status' => 'expired']);
                return ['status' => 'error', 'message' => 'Trip not found'];
            }

            // Check if trip is still available
            if ($trip->status !== 'searching') {
                $request->update(['status' => 'rejected']);

                $this->metaWhatsApp->sendMessage(
                    $driver->user->whatsapp_number,
                    "❌ Esta entrega ya fue asignada a otro mensajero o fue cancelada."
                );

                return ['status' => 'error', 'message' => 'Delivery no longer available'];
            }

            // Check if driver still has a valid vehicle
            $vehicle = Vehicle::where('driver_id', $driver->id)->first();

            // Assign trip to driver
            $trip->update([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle?->id,
                'status' => 'assigned',
                'assigned_at' => now()
            ]);

            // Update this request to accepted
            $request->update([
                'status' => 'accepted',
                'responded_at' => now()
            ]);

            // Get other driver IDs before rejecting them
            $otherDriverIds = DriverRequest::where('trip_id', $trip->id)
                ->where('id', '!=', $request->id)
                ->where('status', 'pending')
                ->pluck('driver_id')
                ->toArray();

            // Reject other pending requests
            DriverRequest::where('trip_id', $trip->id)
                ->where('id', '!=', $request->id)
                ->where('status', 'pending')
                ->update(['status' => 'rejected']);

            // Update session state
            $session = ConversationSession::where('trip_id', $trip->id)->first();
            if ($session) {
                $session->update([
                    'state' => 'DRIVER_ASSIGNED',
                    'flow_type' => 'delivery'
                ]);
            }

            // Broadcast events
            broadcast(new DeliveryAccepted($trip, $driver, $otherDriverIds));
            broadcast(new TripStatusChanged($trip, 'searching', [
                'accepted_by' => $driver->id,
                'accepted_at' => now()->toIso8601String(),
            ]));

            // Notify customer
            $this->notifyCustomerDriverAssigned($trip, $driver, $vehicle);

            // Notify driver of successful assignment
            $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';
            $message = "✅ ¡ENTREGA ASIGNADA!\n\n" .
                "👤 Cliente: " . ($trip->customer->name ?? 'Cliente') . "\n" .
                "📞 Teléfono: " . ($trip->customer->whatsapp_number ?? 'N/A') . "\n" .
                "📍 Recogida: " . ($trip->origin_url ?? 'No especificado') . "\n" .
                "💰 Precio: " . $priceFormatted . "\n\n" .
                "📢 Comandos disponibles:\n" .
                "• SALGO - En camino a recogida\n" .
                "• LLEGUÉ - En ubicación de recogida\n" .
                "• RECOGIDO - Paquete recogido\n" .
                "• ENTREGADO - Entrega finalizada";

            $this->metaWhatsApp->sendMessage($driver->user->whatsapp_number, $message);

            Log::info('Courier assigned successfully', [
                'trip_id' => $trip->id,
                'driver_id' => $driver->id,
                'rejected_drivers' => $otherDriverIds
            ]);

            return ['status' => 'success', 'message' => 'Delivery assigned'];
        });
    }

    protected function handleDriverEnRoute(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'en_route'])
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No se encontró una entrega asignada activa.\n\n" .
                "Primero debes aceptar una entrega."
            );
            return ['status' => 'error', 'message' => 'No assigned delivery found'];
        }

        $this->updateTripStatus($trip->id, 'en_route');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Estado actualizado: En camino a la recogida 🚚\n\n" .
            "Responde LLEGUÉ cuando llegues a la ubicación de recogida."
        );

        return ['status' => 'success', 'message' => 'Courier en route'];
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

            Log::info('Courier rejected request', [
                'request_id' => $request->id,
                'driver_id' => $driver->id
            ]);
        }

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "❌ Solicitud rechazada.\n\n" .
            "Esperando la próxima oportunidad..."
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
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No se encontró una entrega activa."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        $this->updateTripStatus($trip->id, 'arrived');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ Llegada confirmada.\n\n" .
            "Esperando al cliente...\n\n" .
            "Responde RECOGIDO cuando tengas el paquete."
        );

        return ['status' => 'success', 'message' => 'Arrival confirmed'];
    }

    protected function handleTripStart(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->whereIn('status', ['assigned', 'en_route', 'arrived'])
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No se encontró una entrega activa para iniciar."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        $this->updateTripStatus($trip->id, 'in_progress');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ ¡Entrega iniciada!\n\n" .
            "Conduce con seguridad al destino.\n\n" .
            "Responde ENTREGADO cuando completes la entrega."
        );

        return ['status' => 'success', 'message' => 'Delivery started'];
    }

    protected function handleTripComplete(Driver $driver, array $payload): array
    {
        $trip = Trip::where('driver_id', $driver->id)
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$trip) {
            $this->metaWhatsApp->sendMessage(
                $driver->user->whatsapp_number,
                "❌ No se encontró una entrega activa para completar."
            );
            return ['status' => 'error', 'message' => 'No active delivery found'];
        }

        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        $this->updateTripStatus($trip->id, 'completed');

        $this->metaWhatsApp->sendMessage(
            $driver->user->whatsapp_number,
            "✅ ¡Entrega completada!\n" .
            "¡Buen trabajo!\n\n" .
            "💰 Pago pendiente: " . $priceFormatted . "\n\n" .
            "¡Gracias por tu servicio!"
        );

        return ['status' => 'success', 'message' => 'Delivery completed'];
    }

    protected function notifyCustomerDriverAssigned(Trip $trip, Driver $driver, ?Vehicle $vehicle): void
    {
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        $templateSent = $this->metaWhatsApp->sendAssignedNotification(
            $trip->customer->whatsapp_number,
            'delivery',
            [
                'driver_name' => $driver->user->name ?? 'Mensajero',
                'vehicle_type' => $vehicle?->type ?? 'Vehículo',
                'plate_number' => $vehicle?->plate_number ?? 'N/A',
                'origin' => $trip->origin_url ?? 'No especificado',
                'destination' => $trip->destination_url ?? 'No especificado',
                'price' => $priceFormatted,
            ],
            'es'
        );

        if (!$templateSent) {
            $message = "✅ MENSAJERO ASIGNADO\n" .
                "Nombre: " . ($driver->user->name ?? 'Mensajero') . "\n";

            if ($vehicle) {
                $message .= "🚗 Vehículo: " . ($vehicle->type ?? 'Vehículo') . "\n" .
                    "🔢 Placa: " . ($vehicle->plate_number ?? 'N/A') . "\n";
            }

            $message .= "📱 Contacto: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n" .
                "💰 Precio: " . $priceFormatted . "\n\n" .
                "¡Tu mensajero está en camino! 🚚\n\n" .
                "Envía ESTADO para actualizaciones";

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }

    public function updateTripStatus(int $tripId, string $status): void
    {
        $trip = Trip::find($tripId);
        if (!$trip) return;

        $previousStatus = $trip->status;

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

        $session = ConversationSession::where('trip_id', $tripId)->first();

        $customerMessage = match ($status) {
            'en_route' => "🚚 Tu mensajero está en camino a la recogida",
            'arrived' => "📍 Tu mensajero ha llegado a la recogida",
            'in_progress' => "✅ ¡Entrega iniciada! Yendo al destino.",
            'completed' => null,
            default => null
        };

        if ($customerMessage && $trip->customer && $trip->customer->whatsapp_number) {
            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $customerMessage);
        }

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
                $this->sendFinalSummary($trip, 'es');
            }
        }
    }

    protected function sendFinalSummary(Trip $trip, string $language = 'es'): void
    {
        $driver = Driver::find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'No asignado';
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
            $message = "🚚 Entrega completada\n" .
                "📍 Recogida: " . ($trip->origin_url ?? 'N/A') . "\n" .
                "🏁 Destino: " . ($trip->destination_url ?? 'N/A') . "\n" .
                "💰 Costo: " . $priceFormatted . "\n" .
                "👤 Mensajero: {$driverName}\n\n" .
                "¡Gracias por confiar en nosotros! 🚚\n" .
                "Envía HOLA para realizar otra entrega.";

            $this->metaWhatsApp->sendMessage($trip->customer->whatsapp_number, $message);
        }
    }
}
