<?php

namespace App\Services;

use App\Models\User;
use App\Models\Trip;
use App\Models\Driver;
use App\Models\ConversationSession;
use App\Models\Message;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    protected TripFlowService $tripFlow;
    protected DriverAssignmentService $driverService;
    protected MetaWhatsAppService $metaWhatsApp;
    protected OpenAIService $openAI;

    protected array $greetingKeywords = [
        'hola', 'hello', 'hi', 'hey', 'buenas', 'buenos días', 'buenas tardes', 'buenas noches',
        'buen día', 'saludos', 'que tal', 'como estas', 'cómo estás', 'que onda', 'qué onda',
        'buen dia', 'como va', 'cómo va', 'todo bien', 'hola buenas', 'hola buenos', 'inicio', 'empezar'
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

        Log::info('Processing message', [
            'phone' => $chatId,
            'message' => $incomingText,
            'has_latitude' => !empty($payload['latitude']),
            'has_longitude' => !empty($payload['longitude'])
        ]);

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

        // Check for reset commands first
        $resetCommands = ['reiniciar', 'reset', 'empezar', 'iniciar', 'nuevo', 'nueva', 'cancelar', 'cancel', 'terminar'];
        $lowerText = strtolower(trim($incomingText));

        if (in_array($lowerText, $resetCommands)) {
            $this->handleReset($session, $user);
            return json_encode(['status' => 'reset']);
        }

        // Check greeting - only reset if in COMPLETED state or no active trip
        $isGreeting = $this->isGreetingMessage($incomingText);
        $trip = $session->trip_id ? Trip::find($session->trip_id) : null;

        $hasActiveTrip = $trip && !in_array($trip->status, ['completed', 'cancelled', 'no_drivers']);

        if ($isGreeting && ($session->state === 'COMPLETED' || !$hasActiveTrip)) {
            $this->handleReset($session, $user);
            $session = $this->getActiveSession($user->id);
            $trip = null;
        }

        // Log the message
        $this->logMessage($session->id, $session->trip_id, 'customer', $user->id, $incomingText);

        // Parse location data if present
        $locationData = null;
        $isNativeLocation = $this->isNativeLocationPayload($payload);

        if ($isNativeLocation) {
            $locationData = $this->parseLocationFromPayload($payload);
        } elseif ($this->isGoogleMapsUrlWithCoords($incomingText)) {
            $locationData = $this->extractLocationFromText($incomingText);
        }

        // Handle state machine
        $this->handleStateMachine($session, $user, [
            'text' => $incomingText,
            'location' => $locationData,
            'is_native_location' => $isNativeLocation,
            'has_valid_coords' => $locationData !== null &&
                                  !empty($locationData['latitude']) &&
                                  !empty($locationData['longitude'])
        ], $language);

        return json_encode(['status' => 'processed']);
    }

    protected function isNativeLocationPayload(array $payload): bool
    {
        $hasLat = isset($payload['latitude']) &&
                  is_numeric($payload['latitude']) &&
                  $payload['latitude'] !== '' &&
                  $payload['latitude'] !== null &&
                  $payload['latitude'] != 0;

        $hasLng = isset($payload['longitude']) &&
                  is_numeric($payload['longitude']) &&
                  $payload['longitude'] !== '' &&
                  $payload['longitude'] !== null &&
                  $payload['longitude'] != 0;

        return $hasLat && $hasLng;
    }

    protected function isGoogleMapsUrlWithCoords(string $text): bool
    {
        $isMapsUrl = preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $text);
        if (!$isMapsUrl) return false;

        $hasCoords = preg_match('/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/', $text) ||
                     preg_match('/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/', $text) ||
                     preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $text);

        return $hasCoords;
    }

    protected function isGreetingMessage(string $message): bool
    {
        $lowerMessage = strtolower(trim($message));
        foreach ($this->greetingKeywords as $keyword) {
            if ($lowerMessage === $keyword || str_starts_with($lowerMessage, $keyword . ' ')) {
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
        $hasValidCoords = $messageData['has_valid_coords'] ?? false;

        Log::info('State machine transition', [
            'session_id' => $session->id,
            'current_state' => $state,
            'has_valid_coords' => $hasValidCoords
        ]);

        match ($state) {
            'START' => $this->handleStart($session, $user, $language),
            'ASK_PICKUP' => $this->handleAskPickup($session, $user, $message, $locationData, $hasValidCoords, $language),
            'ASK_DESTINATION' => $this->handleAskDestination($session, $user, $message, $locationData, $hasValidCoords, $language),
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

        $responseMessage = "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n" .
            "Te ayudaré a coordinar tu envío.\n\n" .
            "📍 *Paso 1 de 3:* Ubicación de recogida\n\n" .
            "Por favor envía la ubicación de recogida usando WhatsApp:\n\n" .
            "1. Toca el ícono de adjuntar (📎)\n" .
            "2. Selecciona *Ubicación*\n" .
            "3. Envía la ubicación en el mapa\n\n" .
            "⚠️ *Importante:* Debe ser una ubicación GPS real, no texto.";

        $this->sendToUser($user, $responseMessage, $session->id, null, $language);
    }

    protected function handleAskPickup($session, $user, string $message, ?array $locationData, bool $hasValidCoords, string $language = 'es'): void
    {
        if (!$hasValidCoords || !$locationData) {
            Log::warning('REJECTED invalid pickup location', [
                'session_id' => $session->id,
                'message' => $message
            ]);

            $responseMessage = "❌ *Ubicación no válida*\n\n" .
                "No puedo usar \"{$message}\" porque no es una ubicación GPS real.\n\n" .
                "Por favor envía la ubicación usando WhatsApp:\n\n" .
                "1. Toca el ícono de adjuntar (📎)\n" .
                "2. Selecciona *Ubicación* 📍\n" .
                "3. Selecciona el punto en el mapa\n\n" .
                "No escribas nombres de lugares, debe ser una ubicación GPS.";

            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $lat = $locationData['latitude'];
        $lng = $locationData['longitude'];

        if (!$this->isValidCoordinateRange($lat, $lng)) {
            $responseMessage = "❌ *Ubicación fuera de rango*\n\n" .
                "Las coordenadas parecen estar fuera del área de servicio (Santa Cruz, Bolivia).\n\n" .
                "Por favor envía una ubicación válida dentro del área de cobertura.";
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        // Create new trip
        $trip = Trip::create([
            'customer_id' => $user->id,
            'conversation_id' => $session->id,
            'service_type' => 'delivery',
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);

        $trip->update([
            'origin_url' => $locationData['raw'] ?? "https://maps.google.com/?q={$lat},{$lng}",
            'origin_lat' => $lat,
            'origin_lng' => $lng,
            'status' => 'pickup_set'
        ]);

        $session->update([
            'trip_id' => $trip->id,
            'flow_type' => 'delivery',
            'state' => 'ASK_DESTINATION'
        ]);

        Log::info('Pickup saved', ['trip_id' => $trip->id, 'lat' => $lat, 'lng' => $lng]);

        $responseMessage = "✅ *Recogida registrada*\n\n" .
            "📍 Coordenadas guardadas correctamente.\n\n" .
            "📦 *Paso 2 de 3:* Ubicación de destino\n\n" .
            "Ahora envía la ubicación de *DESTINO* usando el mismo método:\n\n" .
            "1. Toca el ícono de adjuntar (📎)\n" .
            "2. Selecciona *Ubicación* 📍\n" .
            "3. Envía la ubicación de entrega";

        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleAskDestination($session, $user, string $message, ?array $locationData, bool $hasValidCoords, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = "❌ Error: No se encontró la entrega. Escribe 'reiniciar' para comenzar de nuevo.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        if (!$hasValidCoords || !$locationData) {
            $responseMessage = "❌ *Destino no válido*\n\n" .
                "\"{$message}\" no es una ubicación GPS real.\n\n" .
                "Por favor envía la ubicación de destino usando WhatsApp:\n\n" .
                "1. Toca el ícono de adjuntar (📎)\n" .
                "2. Selecciona *Ubicación* 📍\n" .
                "3. Selecciona el punto en el mapa\n\n" .
                "El cálculo solo funciona con coordenadas GPS reales.";

            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $lat = $locationData['latitude'];
        $lng = $locationData['longitude'];

        // Check if destination is same as pickup
        if ($this->isSameLocation($trip, $locationData)) {
            $responseMessage = "❌ *Destino inválido*\n\n" .
                "La ubicación de destino es igual a la recogida. Por favor envía una ubicación diferente.";
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $trip->update([
            'destination_url' => $locationData['raw'] ?? "https://maps.google.com/?q={$lat},{$lng}",
            'destination_lat' => $lat,
            'destination_lng' => $lng,
            'status' => 'destination_set'
        ]);

        $session->update(['state' => 'CALCULATING_PRICE']);

        Log::info('Destination saved', ['trip_id' => $trip->id, 'lat' => $lat, 'lng' => $lng]);

        $this->handleCalculatingPrice($session, $user, $language);
    }

    protected function isValidCoordinateRange(float $lat, float $lng): bool
    {
        // Rough bounds for Bolivia/Santa Cruz area
        $validLat = $lat >= -25.0 && $lat <= -10.0;
        $validLng = $lng >= -70.0 && $lng <= -55.0;
        return $validLat && $validLng;
    }

    protected function isSameLocation(Trip $trip, array $locationData): bool
    {
        if ($trip->origin_lat !== null && $trip->origin_lng !== null) {
            $distance = $this->calculateDistanceBetweenPoints(
                $trip->origin_lat,
                $trip->origin_lng,
                $locationData['latitude'],
                $locationData['longitude']
            );
            if ($distance < 0.1) { // Less than 100 meters
                return true;
            }
        }
        return false;
    }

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
            $errorMsg = "❌ Error: Entrega no encontrada.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        try {
            $price = $this->tripFlow->calculateCost($trip);
            $trip->refresh();

            if ($price === null || $price <= 0) {
                throw new \Exception('Invalid price calculation');
            }

            $session->update(['state' => 'SHOW_PRICE']);

            $priceFormatted = number_format($price, 2);
            $distanceFormatted = $trip->distance ? number_format($trip->distance, 1) : '0';

            $msg = "💰 *Paso 3 de 3:* Confirmar envío\n\n" .
                "📍 Distancia: {$distanceFormatted} km\n" .
                "💵 Costo del servicio: *Bs {$priceFormatted}*\n\n" .
                "¿Deseas confirmar el envío?\n\n" .
                "Responde *SÍ* para buscar un mensajero\n" .
                "Responde *NO* para cancelar";

            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);

        } catch (\Exception $e) {
            Log::error('Price calculation failed', ['error' => $e->getMessage()]);

            $errorMsg = "❌ *Error de cálculo*\n\n" .
                "No se pudo calcular la ruta con las ubicaciones proporcionadas.\n\n" .
                "Escribe 'reiniciar' para intentar de nuevo.";

            $this->sendToUser($user, $errorMsg, $session->id, $trip->id, $language);

            $trip->update(['status' => 'cancelled']);
            $session->update(['state' => 'START', 'trip_id' => null]);
        }
    }

    protected function handleShowPrice($session, $user, string $message, string $language = 'es'): void
    {
        $response = strtolower(trim($message));
        $yesKeywords = ['sí', 'si', 'ok', 'claro', 'vale', 'ya', 's', 'yes', 'reservar', 'confirmar', 'tomar', 'dale', 'bueno', 'esta bien', 'está bien', 'confirmo'];
        $noKeywords = ['no', 'nope', 'cancelar', 'no gracias', 'nah', 'rechazar', 'n', 'nop', 'paso'];

        $confirmed = false;
        foreach ($yesKeywords as $keyword) {
            if ($response === $keyword || str_contains($response, $keyword)) {
                $confirmed = true;
                break;
            }
        }

        if ($confirmed) {
            $session->update(['state' => 'ASK_INSTRUCTIONS']);
            $responseMessage = "📝 *Instrucciones opcionales*\n\n" .
                "¿Deseas agregar alguna instrucción para el mensajero?\n\n" .
                "Ejemplos:\n" .
                "• Llamar antes de llegar\n" .
                "• Pedir factura\n" .
                "• Entregar a recepción\n\n" .
                "Escribe las instrucciones o responde *NO* para continuar sin instrucciones.";

            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $rejected = false;
        foreach ($noKeywords as $keyword) {
            if ($response === $keyword || str_contains($response, $keyword)) {
                $rejected = true;
                break;
            }
        }

        if ($rejected) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        $responseMessage = "Por favor responde:\n" .
            "✅ *SÍ* - Para confirmar el envío\n" .
            "❌ *NO* - Para cancelar";

        $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
    }

    protected function handleAskInstructions($session, $user, string $message, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = "❌ Error: Entrega no encontrada. Escribe 'reiniciar' para empezar de nuevo.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        $text = strtolower(trim($message));
        $declineKeywords = ['no', 'nada', 'ninguna', 'no hay', 'sin instrucciones', 'nop', 'ninguno', '0', '-', 'ningunas'];

        if (!in_array($text, $declineKeywords)) {
            $trip->update(['instructions' => $message]);
            Log::info('Instructions saved', ['trip_id' => $trip->id, 'instructions' => $message]);
        }

        // Update state to searching before broadcasting
        $session->update(['state' => 'SEARCHING_DRIVER']);

        // Ensure price is calculated
        if (!$trip->price || $trip->price <= 0) {
            $this->tripFlow->calculateCost($trip);
            $trip->refresh();
        }

        // CRITICAL FIX: Only send "searching" message if we actually have drivers to notify
        // broadcastToDrivers now returns false if no drivers available and handles the message
        $driversFound = $this->driverService->broadcastToDrivers($trip, $language);

        if ($driversFound) {
            // Drivers were notified, now send the searching message
            $responseMessage = "🔍 *Buscando mensajero...*\n\n" .
                "Se ha notificado a los mensajeros disponibles. Tienen *5 minutos* para aceptar tu solicitud.\n\n" .
                "⏳ Por favor espera un momento...\n\n" .
                "Puedes escribir *ESTADO* para verificar el estado o *CANCELAR* para anular.";

            $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
        } else {
            // No drivers available - broadcastToDrivers already sent the failure message
            // Just update our local session state
            $session->update(['state' => 'COMPLETED', 'trip_id' => null]);
        }
    }

    protected function handleSearchingDriver($session, $user, string $message, string $language = 'es'): void
    {
        $text = strtolower(trim($message));
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $errorMsg = "❌ No se encontró información del envío activo.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // Check current trip status
        if ($trip->status === 'assigned' && $trip->driver_id) {
            $session->update(['state' => 'DRIVER_ASSIGNED']);
            $this->handleDriverAssigned($session, $user, $message, $language);
            return;
        }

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

        if ($trip->status === 'in_progress') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        if ($trip->status === 'no_drivers') {
            $msg = "❌ *No hay mensajeros disponibles*\n\n" .
                "Lo sentimos, no hay mensajeros disponibles en este momento.\n\n" .
                "Escribe *REINICIAR* para intentar de nuevo en unos minutos.";

            $this->sendToUser($user, $msg, $session->id, null, $language);
            $session->update(['state' => 'COMPLETED', 'trip_id' => null]);
            return;
        }

        if ($trip->status === 'completed') {
            $this->handleCompleted($session, $user, $language);
            return;
        }

        // Handle user commands while searching
        if (in_array($text, ['cancelar', 'detener', 'abortar', 'terminar'])) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        if (in_array($text, ['estado', 'status', 'situación', 'situacion'])) {
            $msg = "⏳ *Buscando mensajero...*\n\n" .
                "Todavía estamos buscando un mensajero disponible.\n\n" .
                "Tiempo restante: aproximadamente 5 minutos desde que iniciaste la búsqueda.\n\n" .
                "Escribe *CANCELAR* si deseas detener la búsqueda.";

            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
            return;
        }

        // Still searching
        $responseMessage = "⏳ *Búsqueda en progreso...*\n\n" .
            "Todavía estamos buscando un mensajero para tu envío.\n\n" .
            "Por favor ten paciencia o escribe *CANCELAR* para detener la búsqueda.";

        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleDriverAssigned($session, $user, string $message, string $language = 'es'): void
    {
        $text = strtolower(trim($message));
        $trip = Trip::find($session->trip_id);

        if (!$trip || !$trip->driver_id) {
            $this->sendToUser($user, "❌ Error al obtener información del mensajero.", $session->id, null, $language);
            return;
        }

        // Check for status update request
        if (in_array($text, ['estado', 'status', 'situación', 'situacion', 'donde', 'dónde'])) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        // Check if status has progressed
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

        if ($trip->status === 'in_progress' || $trip->status === 'completed') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        // Show assigned driver info
        $driver = Driver::with('user')->find($trip->driver_id);
        $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2) : 'Bs 0';

        $msg = "✅ *Mensajero asignado*\n\n" .
            "👤 *Nombre:* " . ($driver?->user?->name ?? 'Mensajero') . "\n";

        if ($vehicle) {
            $msg .= "🚗 *Vehículo:* " . ($vehicle->type ?? 'Vehículo') . "\n" .
                   "🔢 *Placa:* " . ($vehicle->plate_number ?? 'N/A') . "\n";
        }

        $msg .= "📱 *Contacto:* " . ($driver?->user?->whatsapp_number ?? 'N/A') . "\n" .
            "💰 *Precio:* " . $priceFormatted . "\n\n" .
            "📍 *Estado:* Asignado, preparándose para la recogida\n\n" .
            "Envía *ESTADO* para actualizaciones.";

        $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
    }

    protected function handleDriverEnRoute($session, $user, string $message, string $language = 'es'): void
    {
        $text = strtolower(trim($message));
        $trip = Trip::find($session->trip_id);

        if (in_array($text, ['estado', 'status'])) {
            $msg = "🚚 *En camino a recogida*\n\n" .
                "Tu mensajero está en camino al punto de recogida.\n\n" .
                "Envía *ESTADO* para actualizaciones.";
            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
            return;
        }

        if ($trip && $trip->status === 'arrived') {
            $session->update(['state' => 'ARRIVED']);
            $this->handleArrived($session, $user, $message, $language);
            return;
        }

        if ($trip && ($trip->status === 'in_progress' || $trip->status === 'completed')) {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        $responseMessage = "🚚 *En camino*\n\n" .
            "Tu mensajero se está acercando al punto de recogida.\n\n" .
            "Envía *ESTADO* para verificar la ubicación actual.";

        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleArrived($session, $user, string $message, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);

        if ($trip && ($trip->status === 'in_progress' || $trip->status === 'completed')) {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        $responseMessage = "📍 *Mensajero en ubicación*\n\n" .
            "Tu mensajero ha llegado al punto de recogida.\n\n" .
            "Por favor entrega el paquete y confirma que todo esté correcto.";

        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    protected function handleCompleted($session, $user, string $language = 'es'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $msg = "✅ *Sesión completada*\n\n" .
                "No hay envíos activos.\n\n" .
                "Envía *HOLA* para realizar una nueva entrega.";

            $this->sendToUser($user, $msg, $session->id, null, $language);
            $session->update(['state' => 'COMPLETED', 'trip_id' => null]);
            return;
        }

        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'No asignado';
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2) : 'Bs 0';

        $message = "✅ *Entrega completada*\n\n" .
            "📍 Origen: " . ($trip->origin_url ?? 'N/A') . "\n" .
            "📦 Destino: " . ($trip->destination_url ?? 'N/A') . "\n" .
            "👤 Mensajero: {$driverName}\n" .
            "💰 Total: {$priceFormatted}\n\n" .
            "¡Gracias por usar Delivery Avaroa! 🚚\n\n" .
            "Envía *HOLA* para realizar otra entrega.";

        $this->sendToUser($user, $message, $session->id, $trip->id, $language);

        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null,
            'flow_type' => null
        ]);
    }

    protected function handleUnknownState($session, $user, string $language = 'es'): void
    {
        Log::warning('Unknown state encountered', ['state' => $session->state]);
        $this->handleReset($session, $user, $language);
    }

    protected function handleDriverMessage(Driver $driver, array $payload): string
    {
        $result = $this->driverService->processDriverMessage($driver, $payload);
        return json_encode($result);
    }

    protected function handleCancel($session, $user, string $language = 'es'): void
    {
        if ($session->trip_id) {
            $trip = Trip::find($session->trip_id);
            if ($trip && !in_array($trip->status, ['completed', 'no_drivers'])) {
                $trip->update(['status' => 'cancelled']);

                // Notify assigned driver if any
                if ($trip->driver_id) {
                    $driver = Driver::find($trip->driver_id);
                    if ($driver && $driver->user) {
                        $this->metaWhatsApp->sendMessage(
                            $driver->user->whatsapp_number,
                            "❌ *Envío cancelado*\n\n" .
                            "El cliente ha cancelado el envío. No es necesario continuar."
                        );
                    }
                }
            }
        }

        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null,
            'flow_type' => null
        ]);

        $responseMessage = "❌ *Solicitud cancelada*\n\n" .
            "Tu solicitud de entrega ha sido cancelada.\n\n" .
            "Envía *HOLA* para comenzar una nueva solicitud.";

        $this->sendToUser($user, $responseMessage, $session->id, null, $language);
    }

    protected function handleReset($session, $user, string $language = 'es'): void
    {
        // Cancel any active trip
        if ($session->trip_id) {
            $trip = Trip::find($session->trip_id);
            if ($trip && !in_array($trip->status, ['completed', 'cancelled', 'no_drivers'])) {
                $trip->update(['status' => 'cancelled']);
            }
        }

        $session->update([
            'state' => 'START',
            'trip_id' => null,
            'flow_type' => null,
            'language' => $language
        ]);

        $this->handleStart($session, $user, $language);
    }

    protected function parseLocationFromPayload(array $payload): ?array
    {
        if (!empty($payload['latitude']) && !empty($payload['longitude']) &&
            is_numeric($payload['latitude']) && is_numeric($payload['longitude'])) {

            $lat = (float) $payload['latitude'];
            $lng = (float) $payload['longitude'];

            if ($lat === 0.0 && $lng === 0.0) {
                return null;
            }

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

        return null;
    }

    protected function extractLocationFromText(string $text): ?array
    {
        $coords = $this->extractCoordsFromGoogleMapsUrl($text);

        if ($coords) {
            list($lat, $lng) = explode(',', $coords);
            if (!is_numeric($lat) || !is_numeric($lng)) {
                return null;
            }

            return [
                'type' => 'google_maps',
                'coordinates' => $coords,
                'latitude' => (float)$lat,
                'longitude' => (float)$lng,
                'raw' => $text
            ];
        }

        return null;
    }

    protected function extractCoordsFromGoogleMapsUrl(string $url): ?string
    {
        if (preg_match('/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        if (preg_match('/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        if (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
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

        // Reset completed sessions with no active trip
        if ($session->state === 'COMPLETED') {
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
            // Try template as fallback
            $sent = $this->metaWhatsApp->sendTemplateMessage(
                $user->whatsapp_number,
                'delivery_notification_sp',
                ['message' => $message]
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
                'content' => $content
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log message', ['error' => $e->getMessage()]);
        }
    }

    protected function getTripStatus(?int $tripId, string $serviceType, string $language = 'es'): string
    {
        if (!$tripId) {
            return "No hay un envío activo en este momento.";
        }

        $trip = Trip::with('driver.user')->find($tripId);

        if (!$trip) {
            return "No se encontró información del envío.";
        }

        $statusMessages = [
            'NEW' => '🆕 Envío registrado, esperando confirmación.',
            'pickup_set' => '📍 Ubicación de recogida establecida.',
            'destination_set' => '📦 Destino establecido, calculando precio...',
            'priced' => '💰 Precio calculado, esperando confirmación.',
            'searching' => '🔍 Buscando mensajero disponible...',
            'assigned' => '✅ Mensajero asignado, en camino a la recogida.',
            'en_route' => '🚚 Mensajero en camino al destino.',
            'arrived' => '📍 El mensajero ha llegado a la ubicación.',
            'in_progress' => '📦 Entrega en progreso.',
            'completed' => '✅ Envío completado.',
            'cancelled' => '❌ Envío cancelado.',
            'no_drivers' => '❌ No hay mensajeros disponibles.'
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
}
