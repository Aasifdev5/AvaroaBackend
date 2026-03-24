<?php

namespace App\Services;

use App\Models\User;
use App\Models\Trip;
use App\Models\Driver;
use App\Models\ConversationSession;
use App\Models\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class WhatsAppService
{
    protected TripFlowService $tripFlow;
    protected DriverAssignmentService $driverService;
    protected MetaWhatsAppService $metaWhatsApp;
    protected OpenAIService $openAI;

    protected array $greetingKeywords = [
        'hola', 'hello', 'hi', 'hey', 'buenas', 'buenos días', 'buenas tardes', 'buenas noches',
        'buen día', 'saludos', 'que tal', 'como estas', 'cómo estás', 'que onda', 'qué onda',
        'buen dia', 'como va', 'cómo va', 'todo bien', 'hola buenas', 'hola buenos'
    ];

    public function __construct(
        TripFlowService $tripFlow,
        DriverAssignmentService $driverService,
        MetaWhatsAppService $metaWhatsApp,
        OpenAIService $openAI
    ) {
        $this->tripFlow = $tripFlow;
        $this->driverService = $driverService;
        $this->metaWhatsApp = $metaWhatsApp;
        $this->openAI = $openAI;
    }

    public function processMessage(array $payload): string
    {
        $chatId = $payload['chat_id'] ?? null;
        $firstName = $payload['first_name'] ?? 'Invitado';
        $incomingText = $payload['user_message'] ?? '';

        if (!$chatId) {
            throw new \InvalidArgumentException('Missing chat_id');
        }

        Log::info('Processing message', ['phone' => $chatId, 'message' => $incomingText, 'payload' => $payload]);

        // Check if this is a driver
        $driver = $this->getDriverByPhone($chatId);
        if ($driver) {
            return $this->handleDriverMessage($driver, $payload);
        }

        // Get or create user and session
        $user = $this->getOrCreateUser($chatId, $firstName);
        $session = $this->getActiveSession($user->id);

        // FORCE SPANISH ALWAYS
        $language = 'es';
        if (empty($session->language)) {
            $session->update(['language' => 'es']);
        }

        // Check greeting
        $isGreeting = $this->isGreetingMessage($incomingText);
        $trip = $session->trip_id ? Trip::find($session->trip_id) : null;

        $shouldReset = false;
        if ($isGreeting) {
            $hasActiveTrip = $trip && !in_array($trip->status, ['completed', 'cancelled', 'no_drivers']);
            if ($session->state === 'COMPLETED' ||
                ($trip && in_array($trip->status, ['completed', 'cancelled', 'no_drivers'])) ||
                (!$hasActiveTrip && $session->state !== 'START')) {
                $shouldReset = true;
            }
        }

        if (!$isGreeting && $session->state === 'COMPLETED') {
            $shouldReset = true;
        }

        if ($shouldReset) {
            $this->handleReset($session, $user);
            $session = $this->getActiveSession($user->id);
            $trip = null;
        }

        // ✅ CRITICAL FIX: Parse location FIRST before any AI processing
        // This ensures WhatsApp native locations are handled immediately without AI
        $locationData = null;
        $isNativeLocation = $this->isNativeLocationPayload($payload);

        if ($isNativeLocation) {
            // Native WhatsApp location - parse immediately, skip AI
            $locationData = $this->parseLocationFromPayload($payload);
            Log::info('Native WhatsApp location detected', ['coords' => $locationData['coordinates'] ?? 'none']);
        } elseif ($session->state === 'ASK_PICKUP' || $session->state === 'START') {
            $locationData = $this->parseLocationFromPayload($payload);
            if (!$locationData) {
                $locationData = $this->extractLocationFromText($incomingText);
            }
        } elseif ($session->state === 'ASK_DESTINATION') {
            // For destination, only parse if it's a new location message, not text
            if ($this->isLocationPayload($payload)) {
                $locationData = $this->parseLocationFromPayload($payload);
            } else {
                $locationData = $this->extractLocationFromText($incomingText);
            }
        }

        $this->logMessage($session->id, $session->trip_id, 'customer', $user->id, $incomingText);

        // Spanish only reset commands
        $resetCommands = ['reiniciar', 'reset', 'empezar', 'iniciar', 'nuevo', 'nueva', 'cancelar', 'cancel'];
        if (in_array(strtolower(trim($incomingText)), $resetCommands)) {
            $this->handleReset($session, $user);
            return json_encode(['status' => 'reset']);
        }

        $this->handleStateMachine($session, $user, [
            'text' => $incomingText,
            'location' => $locationData,
            'is_native_location' => $isNativeLocation // ✅ Pass this flag
        ], $language);

        return json_encode(['status' => 'processed']);
    }

    protected function isLocationPayload(array $payload): bool
    {
        return !empty($payload['latitude']) && !empty($payload['longitude']) ||
               preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $payload['user_message'] ?? '');
    }

    /**
     * ✅ NEW: Check if this is a native WhatsApp location share
     */
    protected function isNativeLocationPayload(array $payload): bool
    {
        return !empty($payload['latitude']) &&
               !empty($payload['longitude']) &&
               empty($payload['user_message']); // Native locations have empty or minimal text
    }

    protected function isGreetingMessage(string $message): bool
    {
        $lowerMessage = strtolower(trim($message));
        foreach ($this->greetingKeywords as $keyword) {
            if ($lowerMessage === $keyword || str_starts_with($lowerMessage, $keyword)) {
                return true;
            }
        }
        return false;
    }

    protected function handleStateMachine($session, $user, array $messageData, string $language = 'es'): void
    {
        $state = $session->state;
        $message = $messageData['text'];
        $locationData = $messageData['location'] ?? null;
        $isNativeLocation = $messageData['is_native_location'] ?? false;

        Log::info('State machine transition', [
            'session_id' => $session->id,
            'current_state' => $state,
            'has_location' => !empty($locationData),
            'is_native_location' => $isNativeLocation,
            'message' => $message
        ]);

        match ($state) {
            'START' => $this->handleStart($session, $user, $language),
            'ASK_PICKUP' => $this->handleAskPickup($session, $user, $message, $locationData, $language, $isNativeLocation),
            'ASK_DESTINATION' => $this->handleAskDestination($session, $user, $message, $locationData, $language, $isNativeLocation),
            'CALCULATING_PRICE' => $this->handleCalculatingPrice($session, $user, $language),
            'SHOW_PRICE' => $this->handleShowPrice($session, $user, $message, $language),
            'ASK_INSTRUCTIONS' => $this->handleAskInstructions($session, $user, $message, $language),
            'SEARCHING_DRIVER' => $this->handleSearchingDriver($session, $user, $message, $language),
            'DRIVER_ASSIGNED' => $this->handleDriverAssigned($session, $user, $message, $language),
            'DRIVER_EN_ROUTE' => $this->handleDriverEnRoute($session, $user, $message, $language),
            'ARRIVED' => $this->handleArrived($session, $user, $message, $language),
            'COMPLETED' => $this->handleCompleted($session, $user, $language),
            default => $this->handleUnknownState($session, $user, $language),
        };
    }

    protected function handleStart($session, $user, string $language = 'es'): void
    {
        $session->update(['state' => 'ASK_PICKUP']);

        // SPANISH ONLY - Hardcoded to avoid AI generating English
        $responseMessage = "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? 📍";
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);
    }

    /**
     * ✅ FIXED: Added $isNativeLocation parameter to skip AI
     */
    protected function handleAskPickup($session, $user, string $message, ?array $locationData, string $language = 'es', bool $isNativeLocation = false): void
    {
        // Try to extract from text if not from payload
        if (!$locationData) {
            $locationData = $this->extractLocationFromText($message);
        }

        // ✅ SKIP AI if native location - we already have coordinates
        if (!$locationData && !$isNativeLocation) {
            // Try AI extraction as last resort for text-only
            $extracted = $this->openAI->extractLocation($message, $language);
            if ($extracted && !empty($extracted['has_location'])) {
                $locationData = [
                    'type' => $extracted['location_type'] ?? 'text',
                    'raw' => $extracted['url'] ?? $extracted['address'] ?? $message,
                    'latitude' => $extracted['coordinates'] ? explode(',', $extracted['coordinates'])[0] : null,
                    'longitude' => $extracted['coordinates'] ? explode(',', $extracted['coordinates'])[1] : null,
                ];
            }
        }

        if (!$locationData) {
            $responseMessage = "Por favor envía la ubicación de recogida usando la ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre WhatsApp\n2. Toca el ícono de adjuntar (📎)\n3. Selecciona Ubicación\n4. Envía tu ubicación actual";
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        // Create trip with DELIVERY service type
        $trip = Trip::create([
            'customer_id' => $user->id,
            'conversation_id' => $session->id,
            'service_type' => 'delivery',
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);

        // ✅ Save coordinates properly
        $trip->update([
            'origin_url' => $locationData['raw'],
            'origin_lat' => $locationData['latitude'] ?? null,
            'origin_lng' => $locationData['longitude'] ?? null,
            'status' => 'pickup_set'
        ]);

        $session->update([
            'trip_id' => $trip->id,
            'flow_type' => 'delivery',
            'state' => 'ASK_DESTINATION'
        ]);

        Log::info('Pickup saved', [
            'trip_id' => $trip->id,
            'location' => $locationData['raw'],
            'lat' => $locationData['latitude'] ?? null,
            'lng' => $locationData['longitude'] ?? null
        ]);

        // ✅ HARDcoded Spanish response - NO AI CALL
        $responseMessage = "Por favor envía la ubicación de destino usando la ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre WhatsApp\n2. Toca el ícono de adjuntar (📎)\n3. Selecciona Ubicación\n4. Envía la ubicación de destino";
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * ✅ FIXED: Better duplicate detection and native location handling
     */
    protected function handleAskDestination($session, $user, string $message, ?array $locationData, string $language = 'es', bool $isNativeLocation = false): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = "Error: Entrega no encontrada. Escribe 'reiniciar' para empezar de nuevo.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // ✅ CRITICAL FIX: Check for duplicate location by coordinates, not just URL
        if ($locationData && $this->isSameLocation($trip, $locationData, 'origin')) {
            Log::warning('Ignoring duplicate pickup location in destination handler', [
                'trip_id' => $trip->id,
                'location' => $locationData['raw'],
                'coords' => ($locationData['latitude'] ?? 'null') . ',' . ($locationData['longitude'] ?? 'null')
            ]);
            $locationData = null;
        }

        // Try to extract from text
        if (!$locationData && !$isNativeLocation) {
            $locationData = $this->extractLocationFromText($message);
        }

        // ✅ SKIP AI if native location
        if (!$locationData && !$isNativeLocation) {
            $extracted = $this->openAI->extractLocation($message, $language);
            if ($extracted && !empty($extracted['has_location'])) {
                $locationData = [
                    'type' => $extracted['location_type'] ?? 'text',
                    'raw' => $extracted['url'] ?? $extracted['address'] ?? $message,
                    'latitude' => $extracted['coordinates'] ? explode(',', $extracted['coordinates'])[0] : null,
                    'longitude' => $extracted['coordinates'] ? explode(',', $extracted['coordinates'])[1] : null,
                ];
            }
        }

        if (!$locationData) {
            $responseMessage = "Por favor envía la ubicación de destino usando la ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre WhatsApp\n2. Toca el ícono de adjuntar (📎)\n3. Selecciona Ubicación\n4. Envía la ubicación de destino";
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        // ✅ Save destination coordinates
        $trip->update([
            'destination_url' => $locationData['raw'],
            'destination_lat' => $locationData['latitude'] ?? null,
            'destination_lng' => $locationData['longitude'] ?? null,
            'status' => 'destination_set'
        ]);

        $session->update(['state' => 'CALCULATING_PRICE']);

        Log::info('Destination saved', [
            'trip_id' => $trip->id,
            'location' => $locationData['raw'],
            'lat' => $locationData['latitude'] ?? null,
            'lng' => $locationData['longitude'] ?? null
        ]);

        // Proceed to price calculation
        $this->handleCalculatingPrice($session, $user, $language);
    }

    /**
     * ✅ NEW: Check if location is same as pickup by coordinates or URL
     */
    protected function isSameLocation(Trip $trip, array $locationData, string $compareTo = 'origin'): bool
    {
        // Compare by coordinates if available
        if ($compareTo === 'origin' && $trip->origin_lat !== null && $trip->origin_lng !== null) {
            if (isset($locationData['latitude']) && isset($locationData['longitude'])) {
                // Calculate distance between points (if less than 50m, consider same)
                $distance = $this->calculateDistanceBetweenPoints(
                    $trip->origin_lat,
                    $trip->origin_lng,
                    $locationData['latitude'],
                    $locationData['longitude']
                );
                if ($distance < 0.05) { // 50 meters
                    return true;
                }
            }
        }

        // Fallback to URL comparison
        if (isset($locationData['raw']) && $trip->origin_url === $locationData['raw']) {
            return true;
        }

        return false;
    }

    /**
     * ✅ NEW: Calculate distance between two coordinates in km
     */
    protected function calculateDistanceBetweenPoints(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
        return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
    }

    protected function handleCalculatingPrice($session, $user, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = "Error: Entrega no encontrada.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        try {
            // ✅ Ensure trip has coordinates before calculating
            $trip->refresh();

            Log::info('Starting price calculation', [
                'trip_id' => $trip->id,
                'origin_lat' => $trip->origin_lat,
                'origin_lng' => $trip->origin_lng,
                'dest_lat' => $trip->destination_lat,
                'dest_lng' => $trip->destination_lng,
            ]);

            $price = $this->tripFlow->calculateCost($trip);

            if ($price <= 0) {
                $price = 15.00;
                $trip->update(['price' => $price]);
            }

            $session->update(['state' => 'SHOW_PRICE']);

            // Show price to user and ask for confirmation
            $priceFormatted = number_format($price, 2);
            $distanceFormatted = $trip->distance ? number_format($trip->distance, 1) : '0';
            $msg = "📍 Distancia: {$distanceFormatted} km\n💰 Costo del servicio: Bs {$priceFormatted}\n\n¿Deseas confirmar el envío? (Responde Sí o No)";
            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);

        } catch (\Exception $e) {
            Log::error('Price calculation failed in handler', ['error' => $e->getMessage()]);
            $fallbackPrice = 15.00;
            $trip->update(['price' => $fallbackPrice, 'status' => 'priced']);
            $session->update(['state' => 'SHOW_PRICE']);

            $msg = "El servicio de entrega cuesta Bs {$fallbackPrice}.\n\n¿Te gustaría que asignemos un mensajero?";
            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
        }
    }

    protected function handleShowPrice($session, $user, string $message, string $language = 'es'): void
    {
        $response = strtolower(trim($message));
        $yesKeywords = ['sí', 'si', 'ok', 'claro', 'vale', 'ya', 's', 'yes', 'reservar', 'confirmar', 'tomar', 'dale', 'bueno', 'esta bien', 'está bien'];
        $noKeywords = ['no', 'nope', 'cancelar', 'no gracias', 'nah', 'rechazar', 'n', 'nop'];

        if (in_array($response, $yesKeywords) || $this->containsAny($response, $yesKeywords)) {
            $session->update(['state' => 'ASK_INSTRUCTIONS']);
            $responseMessage = "¿Te gustaría enviar alguna instrucción al mensajero? (Escribe instrucciones o 'No')";
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        if (in_array($response, $noKeywords) || $this->containsAny($response, $noKeywords)) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        $responseMessage = "Por favor responde Sí para reservar un mensajero o No para cancelar.";
        $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
    }

    protected function handleAskInstructions($session, $user, string $message, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = "Error: Entrega no encontrada. Escribe 'reiniciar' para empezar de nuevo.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        $text = strtolower(trim($message));
        $declineKeywords = ['no', 'nada', 'ninguna', 'no hay', 'sin instrucciones', 'no instrucciones', 'nop', 'ninguno'];

        if (!in_array($text, $declineKeywords)) {
            $trip->update(['instructions' => $message]);
        }

        $session->update(['state' => 'SEARCHING_DRIVER']);

        if (!$trip->price || $trip->price <= 0) {
            $price = $this->tripFlow->calculateCost($trip);
            $trip->refresh();
        }

        try {
            $this->driverService->broadcastToDrivers($trip, $language);
        } catch (\Exception $e) {
            Log::error('Courier broadcast failed', ['error' => $e->getMessage()]);
        }

        $responseMessage = "Buscando un mensajero... Por favor espera un momento. 🚚";
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleSearchingDriver($session, $user, string $message, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $errorMsg = "Error: Entrega no encontrada.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        if ($trip->driver_id && in_array($trip->status, ['assigned', 'en_route', 'arrived', 'in_progress'])) {
            if ($trip->status === 'assigned') {
                $session->update(['state' => 'DRIVER_ASSIGNED']);
            } elseif ($trip->status === 'en_route') {
                $session->update(['state' => 'DRIVER_EN_ROUTE']);
            } elseif ($trip->status === 'arrived') {
                $session->update(['state' => 'ARRIVED']);
            } elseif ($trip->status === 'in_progress') {
                $session->update(['state' => 'COMPLETED']);
            }

            $this->handleStateMachine($session, $user, ['text' => $message, 'location' => null], $language);
            return;
        }

        $text = strtolower(trim($message));
        $cancelKeywords = ['cancelar', 'detener', 'abortar', 'terminar', 'cancel', 'stop'];

        if (in_array($text, $cancelKeywords)) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        $statusKeywords = ['estado', 'status', 'situación', 'situacion'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $responseMessage = "Buscando mensajeros disponibles... 🚚\n\n(Escribe 'cancelar' para detener)";
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleDriverAssigned($session, $user, string $message, string $language = 'es'): void
    {
        $text = strtolower(trim($message));

        $statusKeywords = ['estado', 'status', 'situación', 'situacion'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);

        if ($trip) {
            if ($trip->status === 'en_route') {
                $session->update(['state' => 'DRIVER_EN_ROUTE']);
                $this->handleDriverEnRoute($session, $user, $message, $language);
                return;
            }

            if ($trip->status === 'arrived') {
                $session->update(['state' => 'ARRIVED']);
                $this->handleArrived($session, $user, $message, $language);
                return;
            }

            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

            $templateSent = $this->metaWhatsApp->sendAssignedNotification(
                $user->whatsapp_number,
                'delivery',
                [
                    'driver_name' => $driver?->user?->name ?? 'Mensajero',
                    'vehicle_type' => $vehicle?->type ?? 'Vehículo',
                    'plate_number' => $vehicle?->plate_number ?? 'N/A',
                    'origin' => $trip->origin_url ?? 'No especificado',
                    'destination' => $trip->destination_url ?? 'No especificado',
                    'price' => 'Bs ' . ($trip->price ?? '0'),
                ],
                $language
            );

            if (!$templateSent) {
                $msg = $this->formatDriverAssignedMessage($trip, 'delivery', $language);
                $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
            }
        }
    }

    protected function handleDriverEnRoute($session, $user, string $message, string $language = 'es'): void
    {
        $text = strtolower(trim($message));

        $statusKeywords = ['estado', 'status', 'situación', 'situacion'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);

        if ($trip && $trip->status === 'arrived') {
            $session->update(['state' => 'ARRIVED']);
            $this->handleArrived($session, $user, $message, $language);
            return;
        }

        if ($trip && $trip->status === 'in_progress') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        $responseMessage = "Tu mensajero se está acercando. Envía 'estado' para actualizaciones. 📍";
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleArrived($session, $user, string $message, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);

        if ($trip && $trip->status === 'in_progress') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        $responseMessage = "Tu mensajero ha llegado a la recogida. Por favor entrega el paquete. ✅";
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleCompleted($session, $user, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $msg = "Entrega completada. ¡Gracias!";
            $this->sendToUser($user, $msg, $session->id, null, $language);
            $session->update(['state' => 'COMPLETED']);
            return;
        }

        $driver = Driver::with('user')->find($trip->driver_id);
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
            $message = $this->formatFinalSummary($trip, 'delivery', $language);
            $this->sendToUser($user, $message, $session->id, $trip->id, $language);
        }

        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null,
            'flow_type' => null
        ]);
    }

    protected function handleUnknownState($session, $user, string $language = 'es'): void
    {
        Log::warning('Unknown state encountered', ['state' => $session->state, 'session_id' => $session->id]);
        $this->handleReset($session, $user, $language);
    }

    protected function handleDriverMessage(Driver $driver, array $payload): string
    {
        $text = strtolower(trim($payload['user_message'] ?? ''));
        $result = $this->driverService->processDriverMessage($driver, $payload);
        return json_encode($result);
    }

    protected function buildContext($session, $user, string $language = 'es'): array
    {
        $trip = $session->trip_id ? Trip::find($session->trip_id) : null;

        $driverInfo = null;
        if ($trip && $trip->driver_id) {
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();
            $driverInfo = [
                'name' => $driver?->user?->name ?? 'Mensajero',
                'vehicle' => $vehicle?->type ?? 'Vehículo',
                'plate' => $vehicle?->plate_number ?? 'N/A'
            ];
        }

        return [
            'state' => $session->state,
            'service_type' => 'delivery',
            'pickup' => $trip?->origin_url,
            'destination' => $trip?->destination_url,
            'price' => $trip?->price,
            'driver' => $driverInfo ? implode(', ', $driverInfo) : null,
            'user_name' => $user->name,
            'language' => $language,
        ];
    }

    protected function handleCancel($session, $user, string $language = 'es'): void
    {
        if ($session->trip_id) {
            Trip::where('id', $session->trip_id)->update(['status' => 'cancelled']);
        }

        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null,
            'flow_type' => null
        ]);

        $responseMessage = "Tu solicitud de entrega ha sido cancelada. Envía 'reiniciar' para empezar de nuevo.";
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);
    }

    protected function handleReset($session, $user, string $language = 'es'): void
    {
        if ($session->trip_id) {
            $trip = Trip::find($session->trip_id);
            if ($trip && !in_array($trip->status, ['completed', 'cancelled'])) {
                $trip->update(['status' => 'cancelled']);
            }
        }

        $session->update([
            'state' => 'START',
            'trip_id' => null,
            'flow_type' => null,
            'language' => $language
        ]);

        $msg = "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? 📍";
        $this->sendToUser($user, $msg, $session->id, null, $language);
    }

    protected function getConversationHistory(int $sessionId, int $userId): array
    {
        $messages = Message::where('conversation_id', $sessionId)
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get()
            ->reverse();

        $history = [];
        foreach ($messages as $msg) {
            $role = $msg->sender_type === 'customer' ? 'user' : 'assistant';
            $history[] = [
                'role' => $role,
                'content' => $msg->content
            ];
        }

        return $history;
    }

    protected function parseLocationFromPayload(array $payload): ?array
    {
        if (!empty($payload['latitude']) && !empty($payload['longitude'])) {
            $lat = (float) $payload['latitude'];
            $lng = (float) $payload['longitude'];

            return [
                'type' => 'coordinates',
                'coordinates' => "{$lat},{$lng}",
                'latitude' => $lat,
                'longitude' => $lng,
                'location_name' => $payload['location_name'] ?? 'Ubicación compartida',
                'address' => $payload['address'] ?? null,
                'raw' => "https://www.google.com/maps?q={$lat},{$lng}"
            ];
        }

        $text = $payload['user_message'] ?? '';
        return $this->extractLocationFromText($text);
    }

    protected function extractLocationFromText(string $text): ?array
    {
        if (preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $text)) {
            $coords = $this->extractCoordsFromGoogleMapsUrl($text);
            if ($coords) {
                list($lat, $lng) = explode(',', $coords);
                return [
                    'type' => 'google_maps',
                    'coordinates' => $coords,
                    'latitude' => (float)$lat,
                    'longitude' => (float)$lng,
                    'raw' => $text
                ];
            }
        }
        return null;
    }

    protected function extractCoordsFromGoogleMapsUrl(string $url): ?string
    {
        if (preg_match('/q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        if (preg_match('/ll=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        return null;
    }

    protected function getDriverByPhone(string $phone): ?Driver
    {
        return Driver::whereHas('user', function ($q) use ($phone) {
            $q->where('whatsapp_number', $phone);
        })->first();
    }

    protected function getOrCreateUser(string $phone, string $name): User
    {
        return User::firstOrCreate(
            ['whatsapp_number' => $phone],
            [
                'name' => $name,
                'role' => 'customer',
                'is_active' => true,
                'account_type' => 'customer'
            ]
        );
    }

    protected function getActiveSession(int $userId): ConversationSession
    {
        $session = ConversationSession::where('customer_id', $userId)
            ->latest()
            ->first();

        if (!$session) {
            $session = ConversationSession::create([
                'customer_id' => $userId,
                'state' => 'START',
                'flow_type' => null,
                'language' => 'es'
            ]);
        }

        if ($session->state === 'COMPLETED' && $session->trip_id !== null) {
            $session->update(['trip_id' => null, 'flow_type' => null]);
        }

        return $session;
    }

    protected function sendToUser(User $user, string $message, ?int $conversationId = null, ?int $tripId = null, string $language = 'es'): bool
    {
        if ($conversationId) {
            $this->logMessage($conversationId, $tripId, 'system', 0, $message);
        }

        $sent = $this->metaWhatsApp->sendMessage($user->whatsapp_number, $message);

        if (!$sent) {
            $templateName = 'delivery_notification_sp';
            $sent = $this->metaWhatsApp->sendTemplateMessage(
                $user->whatsapp_number,
                $templateName,
                [$message]
            );
        }

        return $sent;
    }

    protected function logMessage(?int $conversationId, ?int $tripId, string $senderType, int $senderId, string $content): void
    {
        try {
            Message::create([
                'conversation_id' => $conversationId,
                'trip_id' => $tripId,
                'sender_type' => $senderType,
                'sender_id' => $senderId,
                'content' => $content,
                'created_at' => now(),
                'updated_at' => now()
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log message', [
                'error' => $e->getMessage(),
                'conversation_id' => $conversationId,
                'trip_id' => $tripId
            ]);
        }
    }

    protected function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

    protected function getTripStatus(?int $tripId, string $serviceType, string $language = 'es'): string
    {
        if (!$tripId) {
            return "No hay un servicio activo en este momento.";
        }

        $trip = Trip::with('driver.user')->find($tripId);

        if (!$trip) {
            return "No se encontró información del servicio.";
        }

        $statusMessages = [
            'NEW' => 'Servicio registrado, esperando confirmación.',
            'pickup_set' => 'Ubicación de recogida establecida, esperando destino.',
            'destination_set' => 'Destino establecido, calculando precio...',
            'priced' => 'Precio calculado, esperando confirmación.',
            'searching_driver' => 'Buscando mensajero disponible...',
            'assigned' => 'Mensajero asignado, en camino a la recogida.',
            'en_route' => 'Mensajero en camino al destino.',
            'arrived' => 'El mensajero ha llegado a la ubicación.',
            'in_progress' => 'Entrega en progreso.',
            'completed' => 'Servicio completado.',
            'cancelled' => 'Servicio cancelado.',
            'no_drivers' => 'No hay mensajeros disponibles en este momento.'
        ];

        $status = $statusMessages[$trip->status] ?? 'Estado desconocido';

        if ($trip->driver_id && $trip->driver) {
            $driverName = $trip->driver->user->name ?? 'Mensajero';
            $status .= "\n👤 Mensajero: {$driverName}";

            if ($trip->driver->user && $trip->driver->user->whatsapp_number) {
                $status .= "\n📱 Contacto: {$trip->driver->user->whatsapp_number}";
            }
        }

        return $status;
    }

    protected function formatDriverAssignedMessage(Trip $trip, string $serviceType, string $language = 'es'): string
    {
        $driver = Driver::with('user')->find($trip->driver_id);
        $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

        $driverName = $driver?->user?->name ?? 'Mensajero';
        $vehicleType = $vehicle?->type ?? 'Vehículo';
        $plateNumber = $vehicle?->plate_number ?? 'N/A';
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2) : 'Por confirmar';

        return "✅ ¡Mensajero asignado!\n\n" .
               "👤 {$driverName}\n" .
               "🚗 {$vehicleType} - Placa: {$plateNumber}\n" .
               "💰 Costo: {$priceFormatted}\n\n" .
               "📍 Recogida: " . ($trip->origin_url ?? 'No especificado') . "\n" .
               "📦 Destino: " . ($trip->destination_url ?? 'No especificado') . "\n\n" .
               "Tu mensajero se comunicará contigo pronto.";
    }

    protected function formatFinalSummary(Trip $trip, string $serviceType, string $language = 'es'): string
    {
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'No asignado';
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2) : 'Bs 0';

        return "✅ ¡Entrega completada!\n\n" .
               "📍 Origen: " . ($trip->origin_url ?? 'N/A') . "\n" .
               "📦 Destino: " . ($trip->destination_url ?? 'N/A') . "\n" .
               "👤 Mensajero: {$driverName}\n" .
               "💰 Total pagado: {$priceFormatted}\n\n" .
               "¡Gracias por usar Delivery Avaroa! 🚚\n" .
               "Envía 'reiniciar' para realizar otra entrega.";
    }
}
