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

    // Greeting keywords that should trigger reset (including variations)
    protected array $greetingKeywords = [
        'hola', 'hello', 'hi', 'hey', 'buenas', 'buenos días', 'buenas tardes', 'buenas noches',
        'buen día', 'saludos', 'que tal', 'como estas', 'cómo estás', 'que onda', 'qué onda'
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
        $firstName = $payload['first_name'] ?? 'Guest';
        $incomingText = $payload['user_message'] ?? '';

        if (!$chatId) {
            throw new \InvalidArgumentException('Missing chat_id');
        }

        Log::info('Processing message with AI', [
            'phone' => $chatId,
            'message' => $incomingText
        ]);

        // Check if this is a driver
        $driver = $this->getDriverByPhone($chatId);
        if ($driver) {
            return $this->handleDriverMessage($driver, $payload);
        }

        // Get or create user and session
        $user = $this->getOrCreateUser($chatId, $firstName);
        $session = $this->getActiveSession($user->id);

        // Check if user is sending a greeting message - should reset for new conversation
        $isGreeting = $this->isGreetingMessage($incomingText);

        // Get the trip if exists
        $trip = $session->trip_id ? Trip::find($session->trip_id) : null;

        // Check if we should reset based on various conditions
        $shouldReset = false;

        if ($isGreeting) {
            // Reset if:
            // 1. Session is in COMPLETED state
            // 2. Session has a completed or cancelled trip
            // 3. Session has a trip but it's completed/cancelled
            // 4. User is saying hi and we're not in the middle of an active delivery

            $hasActiveTrip = $trip && !in_array($trip->status, ['completed', 'cancelled', 'no_drivers']);

            if ($session->state === 'COMPLETED' ||
                ($trip && in_array($trip->status, ['completed', 'cancelled', 'no_drivers'])) ||
                (!$hasActiveTrip && $session->state !== 'START')) {
                $shouldReset = true;
                Log::info('Greeting detected - resetting session', [
                    'session_id' => $session->id,
                    'state' => $session->state,
                    'trip_status' => $trip?->status,
                    'message' => $incomingText
                ]);
            }
        }

        // Also check if user is trying to start a new conversation after completion
        if (!$isGreeting && $session->state === 'COMPLETED') {
            // If session is completed and user sends something that's not a greeting, still reset
            $shouldReset = true;
            Log::info('Completed session with non-greeting - resetting', [
                'session_id' => $session->id,
                'message' => $incomingText
            ]);
        }

        // Perform reset if needed
        if ($shouldReset) {
            $this->handleReset($session, $user);
            $session = $this->getActiveSession($user->id); // Refresh session after reset
            $trip = null; // Clear trip reference
        }

        // Detect language on first message or use stored language
        if (empty($session->language)) {
            $detectedLanguage = $this->openAI->detectLanguage($incomingText);
            $session->update(['language' => $detectedLanguage]);
            Log::info('Language detected', ['session_id' => $session->id, 'language' => $detectedLanguage]);
        }
        $language = $session->language ?? 'en';

        // Parse location if present
        $locationData = $this->parseLocationFromPayload($payload);

        // Log incoming message
        $this->logMessage($session->id, $session->trip_id, 'customer', $user->id, $incomingText);

        // Handle reset command immediately (before AI processing)
        $resetCommands = $language === 'es' ? ['reiniciar', 'reset', 'empezar', 'iniciar', 'nuevo', 'nueva'] : ['reset', 'start', 'restart', 'new'];
        if (in_array(strtolower(trim($incomingText)), $resetCommands)) {
            $this->handleReset($session, $user);
            return json_encode(['status' => 'reset']);
        }

        // Process through state machine with AI integration
        $this->handleStateMachine($session, $user, [
            'text' => $incomingText,
            'location' => $locationData
        ], $language);

        return json_encode(['status' => 'processed']);
    }

    /**
     * Check if message is a greeting that should trigger reset
     */
    protected function isGreetingMessage(string $message): bool
    {
        $lowerMessage = strtolower(trim($message));

        // Exact matches
        foreach ($this->greetingKeywords as $keyword) {
            if ($lowerMessage === $keyword) {
                return true;
            }
        }

        // Check if message starts with greeting (for "hola como estas", etc.)
        foreach ($this->greetingKeywords as $keyword) {
            if (str_starts_with($lowerMessage, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * State machine dispatcher with all delivery flow states
     */
    protected function handleStateMachine($session, $user, array $messageData, string $language = 'en'): void
    {
        $state = $session->state;
        $message = $messageData['text'];
        $locationData = $messageData['location'] ?? null;

        Log::info('State machine transition', [
            'session_id' => $session->id,
            'current_state' => $state,
            'has_location' => !empty($locationData),
            'language' => $language,
            'trip_id' => $session->trip_id
        ]);

        match ($state) {
            'START' => $this->handleStart($session, $user, $language),
            'ASK_PICKUP' => $this->handleAskPickup($session, $user, $message, $locationData, $language),
            'ASK_DESTINATION' => $this->handleAskDestination($session, $user, $message, $locationData, $language),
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

    /**
     * Handle START state - Initialize conversation (DELIVERY ONLY)
     */
    protected function handleStart($session, $user, string $language = 'en'): void
    {
        $session->update(['state' => 'ASK_PICKUP']);

        // Use AI for natural greeting with context
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        // DELIVERY ONLY - No service selection needed
        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? 📍" : "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍");
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);

        // Log AI action if present
        if (!empty($aiResponse['action']) && $aiResponse['action'] !== 'none') {
            Log::info('AI action in START state', ['action' => $aiResponse['action']]);
        }
    }

    /**
     * Handle ASK_PICKUP state - Capture pickup location
     */
    protected function handleAskPickup($session, $user, string $message, ?array $locationData, string $language = 'en'): void
    {
        // Try to extract location from message if not already parsed
        if (!$locationData) {
            $locationData = $this->extractLocationFromText($message);
        }

        // Also try AI location extraction for natural language addresses
        $extracted = null;
        if (!$locationData) {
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
            // Use AI to ask for location naturally
            $history = $this->getConversationHistory($session->id, $user->id);
            $context = $this->buildContext($session, $user, $language);
            $aiResponse = $this->openAI->generateResponse($history, $context);

            $fallbackMsg = $language === 'es'
                ? "Por favor envía la ubicación de recogida como link de Google Maps o ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre Google Maps\n2. Toca la ubicación\n3. Toca Compartir\n4. Selecciona WhatsApp"
                : "Please send the pickup location as a Google Maps link or WhatsApp location. 📍\n\nHow to share:\n1. Open Google Maps\n2. Tap the location\n3. Tap Share\n4. Select WhatsApp";

            $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        // Create trip with DELIVERY service type
        $trip = Trip::create([
            'customer_id' => $user->id,
            'conversation_id' => $session->id,
            'service_type' => 'delivery', // DELIVERY ONLY
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);

        $trip->update([
            'origin_url' => $locationData['raw'],
            'origin_lat' => $locationData['latitude'] ?? null,
            'origin_lng' => $locationData['longitude'] ?? null,
            'status' => 'pickup_set'
        ]);

        $session->update([
            'trip_id' => $trip->id,
            'flow_type' => 'delivery', // DELIVERY ONLY
            'state' => 'ASK_DESTINATION'
        ]);

        Log::info('Pickup saved (DELIVERY)', [
            'trip_id' => $trip->id,
            'location' => $locationData['raw'],
            'ai_extracted' => !empty($extracted)
        ]);

        // AI response for next step
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "¡Excelente! ¿A dónde entregamos tu paquete? 📦" : "Great! Where should we deliver your package? 📦");
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle ASK_DESTINATION state - Capture destination location
     */
    protected function handleAskDestination($session, $user, string $message, ?array $locationData, string $language = 'en'): void
    {
        if (!$locationData) {
            $locationData = $this->extractLocationFromText($message);
        }

        // AI location extraction fallback
        if (!$locationData) {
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
            $history = $this->getConversationHistory($session->id, $user->id);
            $context = $this->buildContext($session, $user, $language);
            $aiResponse = $this->openAI->generateResponse($history, $context);

            $fallbackMsg = $language === 'es'
                ? "Por favor envía el destino como link de Google Maps o ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre Google Maps\n2. Busca el destino\n3. Toca Compartir\n4. Selecciona WhatsApp"
                : "Please send the destination as a Google Maps link or WhatsApp location. 📍\n\nHow to share:\n1. Open Google Maps\n2. Search destination\n3. Tap Share\n4. Select WhatsApp";

            $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Entrega no encontrada. Escribe 'reiniciar' para empezar de nuevo." : "Error: Delivery not found. Please type 'reset' to start over.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // Save destination
        $trip->update([
            'destination_url' => $locationData['raw'],
            'destination_lat' => $locationData['latitude'] ?? null,
            'destination_lng' => $locationData['longitude'] ?? null,
            'status' => 'destination_set'
        ]);

        $session->update(['state' => 'CALCULATING_PRICE']);

        Log::info('Destination saved', [
            'trip_id' => $trip->id,
            'location' => $locationData['raw']
        ]);

        // Proceed to price calculation
        $this->handleCalculatingPrice($session, $user, $language);
    }

    /**
     * Handle CALCULATING_PRICE state - Calculate and show price
     */
    protected function handleCalculatingPrice($session, $user, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Entrega no encontrada." : "Error: Delivery not found.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        try {
            $price = $this->tripFlow->calculateCost($trip);

            // Ensure price is valid
            if ($price <= 0) {
                Log::warning('Price calculation returned zero, using fallback', ['trip_id' => $trip->id]);
                $price = 20.00; // Minimum fallback price
                $trip->update(['price' => $price]);
            }

            $session->update(['state' => 'SHOW_PRICE']);

            // Determine template name based on language (DELIVERY ONLY)
            $templateName = $language === 'es' ? 'trip_cost_confirmation_sp' : 'trip_cost_confirmation';

            // Try template first
            $templateSent = $this->metaWhatsApp->sendTripCostConfirmation(
                $user->whatsapp_number,
                [
                    'price' => 'Bs ' . number_format($price, 2, '.', ''),
                    'pickup' => $trip->origin_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                    'destination' => $trip->destination_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                ],
                $templateName
            );

            if (!$templateSent) {
                // Fallback to AI-generated message
                $history = $this->getConversationHistory($session->id, $user->id);
                $context = $this->buildContext($session, $user, $language);
                $aiResponse = $this->openAI->generateResponse($history, $context);

                $this->sendToUser($user, $aiResponse['message'], $session->id, $trip->id, $language);
            } else {
                $this->logMessage($session->id, $trip->id, 'system', 0, "Price shown: Bs {$price}");
            }
        } catch (\Exception $e) {
            Log::error('Price calculation failed', ['error' => $e->getMessage()]);

            $fallbackPrice = 25.00; // Increased fallback price
            $trip->update(['price' => $fallbackPrice, 'status' => 'priced']);
            $session->update(['state' => 'SHOW_PRICE']);

            $msg = $language === 'es'
                ? "El servicio de entrega cuesta Bs {$fallbackPrice}.\n\n¿Te gustaría que asignemos un mensajero?"
                : "The delivery service costs Bs {$fallbackPrice}.\n\nWould you like us to assign a courier?";

            $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
        }
    }

    /**
     * Handle SHOW_PRICE state - Get user confirmation
     */
    protected function handleShowPrice($session, $user, string $message, string $language = 'en'): void
    {
        // Use AI to understand confirmation
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        // Check AI action first
        if (!empty($aiResponse['action'])) {
            if (
                $aiResponse['action'] === 'confirm_booking' ||
                $aiResponse['action'] === 'set_service' ||
                (!empty($aiResponse['confirmed']) && $aiResponse['confirmed'] === true)
            ) {

                $session->update(['state' => 'ASK_INSTRUCTIONS']);

                $responseMessage = $aiResponse['message'] ??
                    ($language === 'es' ? "¿Te gustaría enviar alguna instrucción al mensajero? (Escribe instrucciones o 'No')" : "Would you like to send any instructions to the courier? (Type instructions or 'No')");

                $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
                return;
            }

            if ($aiResponse['action'] === 'cancel') {
                $this->handleCancel($session, $user, $language);
                return;
            }
        }

        // Fallback to keyword matching
        $response = strtolower(trim($message));
        $yesKeywords = $language === 'es'
            ? ['sí', 'si', 'ok', 'claro', 'vale', 'ya', 's', 'yes', 'reservar', 'confirmar', 'tomar']
            : ['yes', 'si', 'sí', 'ok', 'sure', 'ya', 'yep', 'yeah', 'book', 'confirm'];

        $noKeywords = $language === 'es'
            ? ['no', 'nope', 'cancelar', 'no gracias', 'nah', 'rechazar', 'n']
            : ['no', 'nope', 'cancel', 'no thanks', 'nah', 'reject'];

        if (in_array($response, $yesKeywords) || $this->containsAny($response, $yesKeywords)) {
            $session->update(['state' => 'ASK_INSTRUCTIONS']);

            $responseMessage = $aiResponse['message'] ??
                ($language === 'es' ? "¿Te gustaría enviar alguna instrucción al mensajero? (Escribe instrucciones o 'No')" : "Would you like to send any instructions to the courier? (Type instructions or 'No')");

            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        if (in_array($response, $noKeywords) || $this->containsAny($response, $noKeywords)) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        // Unclear response - ask again with AI
        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "Por favor responde Sí para reservar un mensajero o No para cancelar." : "Please reply Yes to book a courier or No to cancel.");
        $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
    }

    /**
     * Handle ASK_INSTRUCTIONS state - Get optional instructions
     */
    protected function handleAskInstructions($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Entrega no encontrada. Escribe 'reiniciar' para empezar de nuevo." : "Error: Delivery not found. Please type 'reset' to start over.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        $text = strtolower(trim($message));

        // Check if user provided actual instructions or declined
        $declineKeywords = $language === 'es'
            ? ['no', 'nada', 'ninguna', 'no hay', 'sin instrucciones', 'no instrucciones']
            : ['no', 'nope', 'none', 'nothing', 'na', 'no instructions'];

        if (!in_array($text, $declineKeywords)) {
            $trip->update(['instructions' => $message]);
            Log::info('Instructions saved', ['trip_id' => $trip->id, 'instructions' => $message]);
        }

        $session->update(['state' => 'SEARCHING_DRIVER']);

        // Broadcast to drivers (DELIVERY ONLY)
        try {
            $this->driverService->broadcastToDrivers($trip, $language);
            Log::info('Courier broadcast initiated', ['trip_id' => $trip->id]);
        } catch (\Exception $e) {
            Log::error('Courier broadcast failed', ['error' => $e->getMessage()]);
        }

        // Use AI to inform user
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "Buscando un mensajero... Por favor espera un momento. 🚚" : "Searching for a courier... Please hold on a moment. 🚚");
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle SEARCHING_DRIVER state - Wait for courier assignment
     */
    protected function handleSearchingDriver($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Entrega no encontrada." : "Error: Delivery not found.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // Check if courier has been assigned
        if ($trip->driver_id && in_array($trip->status, ['assigned', 'en_route', 'arrived', 'in_progress'])) {
            // Courier found! Transition to appropriate state
            if ($trip->status === 'assigned') {
                $session->update(['state' => 'DRIVER_ASSIGNED']);
            } elseif ($trip->status === 'en_route') {
                $session->update(['state' => 'DRIVER_EN_ROUTE']);
            } elseif ($trip->status === 'arrived') {
                $session->update(['state' => 'ARRIVED']);
            } elseif ($trip->status === 'in_progress') {
                $session->update(['state' => 'COMPLETED']);
            }

            // Re-process in new state
            $this->handleStateMachine($session, $user, ['text' => $message, 'location' => null], $language);
            return;
        }

        // Handle user cancel command
        $text = strtolower(trim($message));
        $cancelKeywords = $language === 'es' ? ['cancelar', 'detener', 'abortar', 'terminar', 'cancel'] : ['cancel', 'stop', 'abort', 'end'];

        if (in_array($text, $cancelKeywords)) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        // Check status command
        $statusKeywords = $language === 'es' ? ['estado', 'status', 'situación'] : ['status', 'estado'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language); // DELIVERY ONLY
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        // Still searching - use AI to keep user informed
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Buscando mensajeros disponibles... 🚚\n\n(Escribe 'cancelar' para detener)"
            : "Still searching for available couriers... 🚚\n\n(Type 'cancel' to stop)";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle DRIVER_ASSIGNED state - Courier has been assigned
     */
    protected function handleDriverAssigned($session, $user, string $message, string $language = 'en'): void
    {
        $text = strtolower(trim($message));

        // Check for status request
        $statusKeywords = $language === 'es' ? ['estado', 'status', 'situación'] : ['status', 'estado'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language); // DELIVERY ONLY
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);

        // Check if status changed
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

            // Send courier assigned notification (DELIVERY ONLY)
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

            $templateSent = $this->metaWhatsApp->sendAssignedNotification(
                $user->whatsapp_number,
                'delivery', // DELIVERY ONLY
                [
                    'driver_name' => $driver?->user?->name ?? ($language === 'es' ? 'Mensajero' : 'Courier'),
                    'vehicle_type' => $vehicle?->type ?? ($language === 'es' ? 'Vehículo' : 'Vehicle'),
                    'plate_number' => $vehicle?->plate_number ?? 'N/A',
                    'origin' => $trip->origin_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                    'destination' => $trip->destination_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                    'price' => 'Bs ' . ($trip->price ?? '0'),
                ],
                $language
            );

            if (!$templateSent) {
                // Fallback to formatted message (DELIVERY ONLY)
                $msg = $this->formatDriverAssignedMessage($trip, 'delivery', $language);
                $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
            } else {
                $this->logMessage($session->id, $trip->id, 'system', 0, 'Courier assigned notification sent');
            }
        }
    }

    /**
     * Handle DRIVER_EN_ROUTE state - Courier is on the way
     */
    protected function handleDriverEnRoute($session, $user, string $message, string $language = 'en'): void
    {
        $text = strtolower(trim($message));

        $statusKeywords = $language === 'es' ? ['estado', 'status', 'situación'] : ['status', 'estado'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, 'delivery', $language); // DELIVERY ONLY
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);

        // Check if courier arrived
        if ($trip && $trip->status === 'arrived') {
            $session->update(['state' => 'ARRIVED']);
            $this->handleArrived($session, $user, $message, $language);
            return;
        }

        // Check if delivery started (shouldn't happen but handle gracefully)
        if ($trip && $trip->status === 'in_progress') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        // Use AI for status update
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Tu mensajero se está acercando. Envía 'estado' para actualizaciones. 📍"
            : "Your courier is approaching. Send 'status' for updates. 📍";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle ARRIVED state - Courier at pickup
     */
    protected function handleArrived($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        // Check if delivery has started
        if ($trip && $trip->status === 'in_progress') {
            $session->update(['state' => 'COMPLETED']);
            $this->handleCompleted($session, $user, $language);
            return;
        }

        // Use AI to inform user
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Tu mensajero ha llegado a la recogida. Por favor entrega el paquete. ✅"
            : "Your courier has arrived at pickup. Please hand over the package. ✅";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle COMPLETED state - Delivery finished
     */
    protected function handleCompleted($session, $user, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $msg = $language === 'es' ? "Entrega completada. ¡Gracias!" : "Delivery completed. Thank you!";
            $this->sendToUser($user, $msg, $session->id, null, $language);
            $session->update(['state' => 'COMPLETED']);
            return;
        }

        // Get courier details
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'No asignado' : 'Not assigned');
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        // Send completion notification (DELIVERY ONLY)
        $templateSent = $this->metaWhatsApp->sendCompletedNotification(
            $trip->customer->whatsapp_number,
            'delivery', // DELIVERY ONLY
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $priceFormatted,
                'drivername' => $driverName,
            ],
            $language
        );

        if (!$templateSent) {
            $message = $this->formatFinalSummary($trip, 'delivery', $language); // DELIVERY ONLY
            $this->sendToUser($user, $message, $session->id, $trip->id, $language);
        } else {
            $this->logMessage($session->id, $trip->id, 'system', 0, 'Delivery completed notification sent');
        }

        // Close session - mark as COMPLETED and clear trip association for new conversations
        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null, // Clear trip_id so new conversation starts fresh
            'flow_type' => null
        ]);

        Log::info('Session completed and cleared', ['session_id' => $session->id]);
    }

    /**
     * Handle unknown state
     */
    protected function handleUnknownState($session, $user, string $language = 'en'): void
    {
        Log::warning('Unknown state encountered', ['state' => $session->state, 'session_id' => $session->id]);
        $this->handleReset($session, $user, $language);
    }

    /**
     * Handle driver messages (YES/NO/ARRIVED/START/COMPLETE/LEAVE responses) - NOW COURIER MESSAGES
     */
    protected function handleDriverMessage(Driver $driver, array $payload): string
    {
        $text = strtolower(trim($payload['user_message'] ?? ''));

        Log::info('Processing courier message', [
            'driver_id' => $driver->id,
            'message' => $text
        ]);

        $result = $this->driverService->processDriverMessage($driver, $payload);
        return json_encode($result);
    }

    // ============ HELPER METHODS ============

    protected function buildContext($session, $user, string $language = 'en'): array
    {
        $trip = $session->trip_id ? Trip::find($session->trip_id) : null;

        $driverInfo = null;
        if ($trip && $trip->driver_id) {
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();
            $driverInfo = [
                'name' => $driver?->user?->name ?? ($language === 'es' ? 'Mensajero' : 'Courier'),
                'vehicle' => $vehicle?->type ?? ($language === 'es' ? 'Vehículo' : 'Vehicle'),
                'plate' => $vehicle?->plate_number ?? 'N/A'
            ];
        }

        return [
            'state' => $session->state,
            'service_type' => 'delivery', // DELIVERY ONLY
            'pickup' => $trip?->origin_url,
            'destination' => $trip?->destination_url,
            'price' => $trip?->price,
            'driver' => $driverInfo ? implode(', ', $driverInfo) : null,
            'user_name' => $user->name,
            'language' => $language,
        ];
    }

    protected function handleCancel($session, $user, string $language = 'en'): void
    {
        if ($session->trip_id) {
            Trip::where('id', $session->trip_id)->update(['status' => 'cancelled']);
        }

        // Clear session and reset to START for new conversation
        $session->update([
            'state' => 'COMPLETED',
            'trip_id' => null,
            'flow_type' => null
        ]);

        // Use AI for cancellation message
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Tu solicitud de entrega ha sido cancelada. Envía 'reiniciar' para empezar de nuevo."
            : "Your delivery request has been cancelled. Send 'reset' to start over.";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);

        Log::info('Delivery cancelled and session cleared', ['session_id' => $session->id]);
    }

    protected function handleReset($session, $user, string $language = 'en'): void
    {
        // Cancel any active trip
        if ($session->trip_id) {
            $trip = Trip::find($session->trip_id);
            if ($trip && !in_array($trip->status, ['completed', 'cancelled'])) {
                $trip->update(['status' => 'cancelled']);
                Log::info('Cancelled active trip during reset', ['trip_id' => $trip->id]);
            }
        }

        // Reset session to START with clean state
        $session->update([
            'state' => 'START',
            'trip_id' => null,
            'flow_type' => null,
            'language' => $language // Keep the language
        ]);

        // DELIVERY ONLY - Skip service selection, go directly to pickup
        $msg = $language === 'es'
            ? "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? 📍"
            : "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍";

        $this->sendToUser($user, $msg, $session->id, null, $language);
        Log::info('Session reset (DELIVERY ONLY)', ['session_id' => $session->id]);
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
                'location_name' => $payload['location_name'] ?? 'Shared location',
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
        // Get the most recent session
        $session = ConversationSession::where('customer_id', $userId)
            ->latest()
            ->first();

        // If no session exists, create a new START session
        if (!$session) {
            $session = ConversationSession::create([
                'customer_id' => $userId,
                'state' => 'START',
                'flow_type' => null,
                'language' => null
            ]);
        }

        // If session is COMPLETED but has a trip_id, clear it for new conversations
        if ($session->state === 'COMPLETED' && $session->trip_id !== null) {
            $session->update(['trip_id' => null, 'flow_type' => null]);
            Log::info('Cleared trip_id from completed session', ['session_id' => $session->id]);
        }

        return $session;
    }

    protected function sendToUser(User $user, string $message, ?int $conversationId = null, ?int $tripId = null, string $language = 'en'): bool
    {
        if ($conversationId) {
            $this->logMessage($conversationId, $tripId, 'system', 0, $message);
        }

        // Try regular message first
        $sent = $this->metaWhatsApp->sendMessage($user->whatsapp_number, $message);

        // Fallback to template if needed
        if (!$sent) {
            $templateName = $language === 'es' ? 'delivery_notification_sp' : 'delivery_notification';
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
                'type' => 'text',
                'status' => 'sent'
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log message', ['error' => $e->getMessage()]);
        }
    }

    protected function getTripStatus(?int $tripId, ?string $serviceType, string $language = 'en'): string
    {
        if (!$tripId) return $language === 'es' ? "No se encontró entrega activa." : "No active delivery found.";

        $trip = Trip::find($tripId);
        if (!$trip) return $language === 'es' ? "Entrega no encontrada." : "Delivery not found.";

        $driver = Driver::with('user')->find($trip->driver_id);
        // DELIVERY ONLY - Always use courier terminology
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'Mensajero' : 'Courier');

        // Format price properly
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        if ($language === 'es') {
            return match ($trip->status) {
                'assigned' => "{$driverName} asignado y preparándose 🚚",
                'en_route' => "{$driverName} está en camino a la recogida 📍",
                'arrived' => "{$driverName} ha llegado a la recogida ✅",
                'in_progress' => "Entrega en progreso hacia el destino 🚚",
                'priced' => "Esperando tu confirmación. Costo: {$priceFormatted}",
                'searching' => "Buscando mensajeros disponibles... 🚚",
                default => "Estado: {$trip->status}"
            };
        } else {
            return match ($trip->status) {
                'assigned' => "{$driverName} assigned and preparing 🚚",
                'en_route' => "{$driverName} is on the way to pickup 📍",
                'arrived' => "{$driverName} has arrived at pickup ✅",
                'in_progress' => "Delivery in progress to destination 🚚",
                'priced' => "Waiting for your confirmation. Cost: {$priceFormatted}",
                'searching' => "Searching for available couriers... 🚚",
                default => "Status: {$trip->status}"
            };
        }
    }

    /**
     * Format courier assigned message (DELIVERY ONLY)
     */
    protected function formatDriverAssignedMessage(Trip $trip, ?string $serviceType = null, string $language = 'en'): string
    {
        $driver = Driver::with('user')->find($trip->driver_id);
        // DELIVERY ONLY
        $roleLabel = $language === 'es' ? 'Mensajero' : 'Courier';

        if (!$driver) {
            Log::error('Courier not found for delivery', ['trip_id' => $trip->id, 'driver_id' => $trip->driver_id]);
            return $language === 'es' ? "✅ Mensajero asignado. ¡En camino! 🚚" : "✅ Courier assigned. On the way! 🚚";
        }

        $vehicle = \App\Models\Vehicle::where('driver_id', $driver->id)->first();
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        if ($language === 'es') {
            $message = "¡{$roleLabel} asignado! ✅\n" .
                "Nombre: " . ($driver->user->name ?? $roleLabel) . "\n";

            if ($vehicle) {
                $message .= "Vehículo: " . ($vehicle->type ?? 'Vehículo') . "\n" .
                    "Placa: " . ($vehicle->plate_number ?? 'N/A') . "\n";
            }

            $message .= "Teléfono: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n" .
                "Precio: {$priceFormatted}\n\n" .
                "¡En camino! 🚚";

            return $message;
        } else {
            $message = "{$roleLabel} assigned! ✅\n" .
                "Name: " . ($driver->user->name ?? $roleLabel) . "\n";

            if ($vehicle) {
                $message .= "Vehicle: " . ($vehicle->type ?? 'Vehicle') . "\n" .
                    "Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
            }

            $message .= "Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n" .
                "Price: {$priceFormatted}\n\n" .
                "On the way! 🚚";

            return $message;
        }
    }

    /**
     * Format final summary (DELIVERY ONLY)
     */
    protected function formatFinalSummary(Trip $trip, ?string $serviceType = null, string $language = 'en'): string
    {
        if (!$trip) return $language === 'es' ? "Entrega completada. ¡Gracias!" : "Delivery completed. Thank you!";

        $driver = Driver::with('user')->find($trip->driver_id);
        // DELIVERY ONLY
        $roleLabel = $language === 'es' ? 'Mensajero' : 'Courier';
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'No asignado' : 'Not assigned');
        $priceFormatted = $trip->price ? 'Bs ' . number_format($trip->price, 2, '.', '') : 'Bs 0';

        if ($language === 'es') {
            return "Tu entrega se ha completado exitosamente.\n\n" .
                "📍 Recogida:\n" . ($trip->origin_url ?? 'N/A') . "\n\n" .
                "🏁 Destino:\n" . ($trip->destination_url ?? 'N/A') . "\n\n" .
                "💰 Monto total pagado:\n{$priceFormatted}\n\n" .
                "👤 {$roleLabel}:\n" . $driverName . "\n\n" .
                "¡Gracias por elegir nuestro servicio! 🚚";
        } else {
            return "Your delivery has been successfully completed.\n\n" .
                "📍 Pickup:\n" . ($trip->origin_url ?? 'N/A') . "\n\n" .
                "🏁 Destination:\n" . ($trip->destination_url ?? 'N/A') . "\n\n" .
                "💰 Total amount paid:\n{$priceFormatted}\n\n" .
                "👤 {$roleLabel}:\n" . $driverName . "\n\n" .
                "Thank you for choosing our service! 🚚";
        }
    }

    /**
     * Check if string contains any of the keywords
     */
    protected function containsAny(string $text, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($text, $keyword)) {
                return true;
            }
        }
        return false;
    }
}
