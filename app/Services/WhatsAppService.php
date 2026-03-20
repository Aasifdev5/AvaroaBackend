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
        $resetCommands = $language === 'es' ? ['reiniciar', 'reset', 'empezar', 'iniciar'] : ['reset', 'start', 'restart'];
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
     * State machine dispatcher with all driver flow states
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
            'language' => $language
        ]);

        match ($state) {
            'START' => $this->handleStart($session, $user, $language),
            'ASK_SERVICE' => $this->handleAskService($session, $user, $message, $language),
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
     * Handle START state - Initialize conversation
     */
    protected function handleStart($session, $user, string $language = 'en'): void
    {
        $session->update(['state' => 'ASK_SERVICE']);

        // Use AI for natural greeting with context
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "¡Hola! ¿Necesitas Taxi 🚗 o Delivery 🚚?" : "Hello! Do you need Taxi 🚗 or Delivery 🚚?");
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);

        // Log AI action if present
        if (!empty($aiResponse['action']) && $aiResponse['action'] !== 'none') {
            Log::info('AI action in START state', ['action' => $aiResponse['action']]);
        }
    }

    /**
     * Handle ASK_SERVICE state - Determine service type
     */
    protected function handleAskService($session, $user, string $message, string $language = 'en'): void
    {
        // First try AI to understand natural language
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        // Check if AI detected service type
        if (!empty($aiResponse['service_type'])) {
            $serviceType = $aiResponse['service_type'];
        } else {
            // Fallback to keyword matching
            $serviceType = $this->normalizeServiceType($message, $language);
        }

        if (!$serviceType) {
            $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "Por favor elige: Taxi 🚗 o Delivery 🚚?" : "Please choose: Taxi 🚗 or Delivery 🚚?");
            $this->sendToUser($user, $responseMessage, $session->id, null, $language);
            return;
        }

        // Create trip
        $trip = Trip::create([
            'customer_id' => $user->id,
            'conversation_id' => $session->id,
            'service_type' => $serviceType,
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);

        $session->update([
            'trip_id' => $trip->id,
            'flow_type' => $serviceType,
            'state' => 'ASK_PICKUP'
        ]);

        Log::info('Service type set', ['trip_id' => $trip->id, 'service' => $serviceType, 'ai_used' => !empty($aiResponse['service_type'])]);

        // Send AI-generated or fallback message
        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "¡Perfecto! ¿Dónde te recogemos? 📍" : "Perfect! Where should we pick you up? 📍");
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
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
                ? "Por favor envía tu ubicación de recogida como link de Google Maps o ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre Google Maps\n2. Toca tu ubicación\n3. Toca Compartir\n4. Selecciona WhatsApp"
                : "Please send your pickup location as a Google Maps link or WhatsApp location. 📍\n\nHow to share:\n1. Open Google Maps\n2. Tap your location\n3. Tap Share\n4. Select WhatsApp";

            $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Viaje no encontrado. Escribe 'reiniciar' para empezar de nuevo." : "Error: Trip not found. Please type 'reset' to start over.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // Save pickup location
        $trip->update([
            'origin_url' => $locationData['raw'],
            'origin_lat' => $locationData['latitude'] ?? null,
            'origin_lng' => $locationData['longitude'] ?? null,
            'status' => 'pickup_set'
        ]);

        $session->update(['state' => 'ASK_DESTINATION']);

        Log::info('Pickup saved', [
            'trip_id' => $trip->id,
            'location' => $locationData['raw'],
            'ai_extracted' => !empty($extracted)
        ]);

        // AI response for next step
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "¡Excelente! ¿A dónde vamos? 😄" : "Great! Where are we going? 😄");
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
                ? "Por favor envía tu destino como link de Google Maps o ubicación de WhatsApp. 📍\n\nCómo compartir:\n1. Abre Google Maps\n2. Busca el destino\n3. Toca Compartir\n4. Selecciona WhatsApp"
                : "Please send your destination as a Google Maps link or WhatsApp location. 📍\n\nHow to share:\n1. Open Google Maps\n2. Search destination\n3. Tap Share\n4. Select WhatsApp";

            $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Viaje no encontrado. Escribe 'reiniciar' para empezar de nuevo." : "Error: Trip not found. Please type 'reset' to start over.";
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
            $errorMsg = $language === 'es' ? "Error: Viaje no encontrado." : "Error: Trip not found.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        try {
            $price = $this->tripFlow->calculateCost($trip);
            $session->update(['state' => 'SHOW_PRICE']);

            // Determine template name based on language
            $templateName = $language === 'es' ? 'trip_cost_confirmation_sp' : 'trip_cost_confirmation';

            // Try template first
            $templateSent = $this->metaWhatsApp->sendTripCostConfirmation(
                $user->whatsapp_number,
                [
                    'price' => 'Bs ' . $price,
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

            $fallbackPrice = 50.00;
            $trip->update(['price' => $fallbackPrice, 'status' => 'priced']);
            $session->update(['state' => 'SHOW_PRICE']);

            $msg = $language === 'es'
                ? "El servicio cuesta Bs {$fallbackPrice}.\n\n¿Te gustaría que asignemos un conductor?"
                : "The service costs Bs {$fallbackPrice}.\n\nWould you like us to assign a driver?";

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
                    ($language === 'es' ? "¿Te gustaría enviar alguna instrucción al conductor? (Escribe instrucciones o 'No')" : "Would you like to send any instructions to the driver? (Type instructions or 'No')");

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
                ($language === 'es' ? "¿Te gustaría enviar alguna instrucción al conductor? (Escribe instrucciones o 'No')" : "Would you like to send any instructions to the driver? (Type instructions or 'No')");

            $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
            return;
        }

        if (in_array($response, $noKeywords) || $this->containsAny($response, $noKeywords)) {
            $this->handleCancel($session, $user, $language);
            return;
        }

        // Unclear response - ask again with AI
        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "Por favor responde Sí para reservar un conductor o No para cancelar." : "Please reply Yes to book a driver or No to cancel.");
        $this->sendToUser($user, $responseMessage, $session->id, $session->trip_id, $language);
    }

    /**
     * Handle ASK_INSTRUCTIONS state - Get optional instructions
     */
    protected function handleAskInstructions($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Viaje no encontrado. Escribe 'reiniciar' para empezar de nuevo." : "Error: Trip not found. Please type 'reset' to start over.";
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

        // Broadcast to drivers
        try {
            $this->driverService->broadcastToDrivers($trip, $language);
            Log::info('Driver broadcast initiated', ['trip_id' => $trip->id]);
        } catch (\Exception $e) {
            Log::error('Driver broadcast failed', ['error' => $e->getMessage()]);
        }

        // Use AI to inform user
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $responseMessage = $aiResponse['message'] ?? ($language === 'es' ? "Buscando un conductor... Por favor espera un momento. 🚗" : "Searching for a driver... Please hold on a moment. 🚗");
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle SEARCHING_DRIVER state - Wait for driver assignment
     */
    protected function handleSearchingDriver($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $errorMsg = $language === 'es' ? "Error: Viaje no encontrado." : "Error: Trip not found.";
            $this->sendToUser($user, $errorMsg, $session->id, null, $language);
            return;
        }

        // Check if driver has been assigned
        if ($trip->driver_id && in_array($trip->status, ['assigned', 'en_route', 'arrived', 'in_progress'])) {
            // Driver found! Transition to appropriate state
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
            $status = $this->getTripStatus($session->trip_id, $session->flow_type, $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        // Still searching - use AI to keep user informed
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Buscando conductores disponibles... 🚗\n\n(Escribe 'cancelar' para detener)"
            : "Still searching for available drivers... 🚗\n\n(Type 'cancel' to stop)";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle DRIVER_ASSIGNED state - Driver has been assigned
     */
    protected function handleDriverAssigned($session, $user, string $message, string $language = 'en'): void
    {
        $text = strtolower(trim($message));

        // Check for status request
        $statusKeywords = $language === 'es' ? ['estado', 'status', 'situación'] : ['status', 'estado'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, $session->flow_type, $language);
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

            // Send driver assigned notification
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

            $templateSent = $this->metaWhatsApp->sendAssignedNotification(
                $user->whatsapp_number,
                $session->flow_type ?? $trip->service_type,
                [
                    'driver_name' => $driver?->user?->name ?? ($language === 'es' ? 'Conductor' : 'Driver'),
                    'vehicle_type' => $vehicle?->type ?? ($language === 'es' ? 'Auto' : 'Car'),
                    'plate_number' => $vehicle?->plate_number ?? 'N/A',
                    'origin' => $trip->origin_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                    'destination' => $trip->destination_url ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
                    'price' => 'Bs ' . ($trip->price ?? '0'),
                ],
                $language
            );

            if (!$templateSent) {
                // Fallback to formatted message
                $msg = $this->formatDriverAssignedMessage($trip, $session->flow_type ?? $trip->service_type, $language);
                $this->sendToUser($user, $msg, $session->id, $trip->id, $language);
            } else {
                $this->logMessage($session->id, $trip->id, 'system', 0, 'Driver assigned notification sent');
            }
        }
    }

    /**
     * Handle DRIVER_EN_ROUTE state - Driver is on the way
     */
    protected function handleDriverEnRoute($session, $user, string $message, string $language = 'en'): void
    {
        $text = strtolower(trim($message));

        $statusKeywords = $language === 'es' ? ['estado', 'status', 'situación'] : ['status', 'estado'];
        if (in_array($text, $statusKeywords)) {
            $status = $this->getTripStatus($session->trip_id, $session->flow_type, $language);
            $this->sendToUser($user, $status, $session->id, $session->trip_id, $language);
            return;
        }

        $trip = Trip::find($session->trip_id);

        // Check if driver arrived
        if ($trip && $trip->status === 'arrived') {
            $session->update(['state' => 'ARRIVED']);
            $this->handleArrived($session, $user, $message, $language);
            return;
        }

        // Check if trip started (shouldn't happen but handle gracefully)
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
            ? "Tu conductor se está acercando. Envía 'estado' para actualizaciones. 📍"
            : "Your driver is approaching. Send 'status' for updates. 📍";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle ARRIVED state - Driver at pickup
     */
    protected function handleArrived($session, $user, string $message, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        // Check if trip has started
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
            ? "Tu conductor ha llegado. Por favor encuentra la ubicación de recogida. ✅"
            : "Your driver has arrived. Please meet at the pickup location. ✅";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, $trip->id, $language);
    }

    /**
     * Handle COMPLETED state - Trip finished
     */
    protected function handleCompleted($session, $user, string $language = 'en'): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $msg = $language === 'es' ? "Viaje completado. ¡Gracias!" : "Trip completed. Thank you!";
            $this->sendToUser($user, $msg, $session->id, null, $language);
            $session->update(['state' => 'COMPLETED']);
            return;
        }

        // Get driver details
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? ($language === 'es' ? 'No asignado' : 'Not assigned');

        // Send completion notification
        $templateSent = $this->metaWhatsApp->sendCompletedNotification(
            $trip->customer->whatsapp_number,
            $session->flow_type ?? $trip->service_type,
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $trip->price ?? '0',
                'drivername' => $driverName,
            ],
            $language
        );

        if (!$templateSent) {
            $message = $this->formatFinalSummary($trip, $session->flow_type ?? $trip->service_type, $language);
            $this->sendToUser($user, $message, $session->id, $trip->id, $language);
        } else {
            $this->logMessage($session->id, $trip->id, 'system', 0, 'Service completed notification sent');
        }

        // Close session
        $session->update(['state' => 'COMPLETED']);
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
     * Handle driver messages (YES/NO/ARRIVED)
     */
    protected function handleDriverMessage(Driver $driver, array $payload): string
    {
        $text = strtolower(trim($payload['user_message'] ?? ''));

        Log::info('Processing driver message', [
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
                'name' => $driver?->user?->name ?? ($language === 'es' ? 'Conductor' : 'Driver'),
                'vehicle' => $vehicle?->type ?? ($language === 'es' ? 'Auto' : 'Car'),
                'plate' => $vehicle?->plate_number ?? 'N/A'
            ];
        }

        return [
            'state' => $session->state,
            'service_type' => $trip?->service_type ?? $session->flow_type,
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
        $session->update(['state' => 'COMPLETED']);

        // Use AI for cancellation message
        $history = $this->getConversationHistory($session->id, $user->id);
        $context = $this->buildContext($session, $user, $language);
        $aiResponse = $this->openAI->generateResponse($history, $context);

        $fallbackMsg = $language === 'es'
            ? "Tu solicitud ha sido cancelada. Envía 'reiniciar' para empezar de nuevo."
            : "Your request has been cancelled. Send 'reset' to start over.";

        $responseMessage = $aiResponse['message'] ?? $fallbackMsg;
        $this->sendToUser($user, $responseMessage, $session->id, null, $language);
    }

    protected function handleReset($session, $user, string $language = 'en'): void
    {
        if ($session->trip_id) {
            Trip::where('id', $session->trip_id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->update(['status' => 'cancelled']);
        }

        $session->update([
            'state' => 'ASK_SERVICE',
            'trip_id' => null,
            'flow_type' => null
        ]);

        $msg = $language === 'es'
            ? "¿Necesitas Taxi 🚗 o Delivery 🚚?"
            : "Do you need Taxi 🚗 or Delivery 🚚?";

        $this->sendToUser($user, $msg, $session->id, null, $language);
        Log::info('Session reset', ['session_id' => $session->id]);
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
        $session = ConversationSession::where('customer_id', $userId)
            ->whereNotIn('state', ['COMPLETED', 'CANCELLED'])
            ->latest()
            ->first();

        if (!$session) {
            $session = ConversationSession::create([
                'customer_id' => $userId,
                'state' => 'START',
                'flow_type' => null,
                'language' => null
            ]);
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
            $templateName = $language === 'es' ? 'service_notification_sp' : 'service_notification';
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
        if (!$tripId) return $language === 'es' ? "No se encontró viaje activo." : "No active trip found.";

        $trip = Trip::find($tripId);
        if (!$trip) return $language === 'es' ? "Viaje no encontrado." : "Trip not found.";

        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

        if ($language === 'es') {
            $driverName = $driver?->user?->name ?? ($isCargo ? 'Mensajero' : 'Conductor');

            return match ($trip->status) {
                'assigned' => "{$driverName} asignado y preparándose 🚗",
                'en_route' => "{$driverName} está en camino a la recogida 📍",
                'arrived' => "{$driverName} ha llegado a la recogida ✅",
                'in_progress' => "Viaje en progreso hacia el destino 🚗",
                'priced' => "Esperando tu confirmación. Costo: Bs " . ($trip->price ?? '0'),
                'searching' => "Buscando conductores disponibles... 🚗",
                default => "Estado: {$trip->status}"
            };
        } else {
            $driverName = $driver?->user?->name ?? ($isCargo ? 'Courier' : 'Driver');

            return match ($trip->status) {
                'assigned' => "{$driverName} assigned and preparing 🚗",
                'en_route' => "{$driverName} is on the way to pickup 📍",
                'arrived' => "{$driverName} has arrived at pickup ✅",
                'in_progress' => "Trip in progress to destination 🚗",
                'priced' => "Waiting for your confirmation. Cost: Bs " . ($trip->price ?? '0'),
                'searching' => "Searching for available drivers... 🚗",
                default => "Status: {$trip->status}"
            };
        }
    }

    protected function normalizeServiceType(string $text, string $language = 'en'): ?string
    {
        $text = strtolower($text);

        $taxiKeywords = $language === 'es'
            ? ['taxi', 'carro', 'auto', 'automóvil', 'vehículo', 'taksi', 'coche']
            : ['taxi', 'car', 'auto', 'cab', 'taksi'];

        $deliveryKeywords = $language === 'es'
            ? ['delivery', 'envío', 'envio', 'paquete', 'mensajería', 'mensajeria', 'entrega', 'mudanza', 'carga']
            : ['delivery', 'cargo', 'envío', 'envio', 'paquete', 'package', 'mudanza'];

        foreach ($taxiKeywords as $keyword) {
            if (str_contains($text, $keyword)) return 'taxi';
        }

        foreach ($deliveryKeywords as $keyword) {
            if (str_contains($text, $keyword)) return 'delivery';
        }

        return null;
    }

    protected function formatDriverAssignedMessage(Trip $trip, ?string $serviceType = null, string $language = 'en'): string
    {
        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

        if (!$driver) {
            Log::error('Driver not found for trip', ['trip_id' => $trip->id, 'driver_id' => $trip->driver_id]);
            return $isCargo
                ? ($language === 'es' ? "Mensajero asignado. ¡En camino! ✅" : "Courier assigned. On the way! ✅")
                : ($language === 'es' ? "Conductor asignado. ¡En camino! ✅" : "Driver assigned. On the way! ✅");
        }

        $vehicle = \App\Models\Vehicle::where('driver_id', $driver->id)->first();

        if ($language === 'es') {
            $roleLabel = $isCargo ? 'Mensajero' : 'Conductor';
            $vehicleLabel = 'Vehículo';
            $message = "¡{$roleLabel} asignado! ✅\n" .
                "Nombre: " . ($driver->user->name ?? $roleLabel) . "\n";

            if ($vehicle) {
                $message .= "{$vehicleLabel}: " . ($vehicle->type ?? 'Auto') . "\n" .
                    "Placa: " . ($vehicle->plate_number ?? 'N/A') . "\n";
            }

            $message .= "Teléfono: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
                "¡En camino! 😄";

            return $message;
        } else {
            $roleLabel = $isCargo ? 'Courier' : 'Driver';
            $vehicleLabel = 'Vehicle';

            $message = "{$roleLabel} assigned! ✅\n" .
                "Name: " . ($driver->user->name ?? $roleLabel) . "\n";

            if ($vehicle) {
                $message .= "{$vehicleLabel}: " . ($vehicle->type ?? 'Car') . "\n" .
                    "Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
            }

            $message .= "Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
                "On the way! 😄";

            return $message;
        }
    }

    protected function formatFinalSummary(Trip $trip, ?string $serviceType = null, string $language = 'en'): string
    {
        if (!$trip) return $language === 'es' ? "Viaje completado. ¡Gracias!" : "Trip completed. Thank you!";

        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

        if ($language === 'es') {
            $roleLabel = $isCargo ? 'Mensajero' : 'Conductor';
            $serviceLabel = $isCargo ? 'entrega' : 'viaje';
            $driverName = $driver?->user?->name ?? 'No asignado';

            return "Tu {$serviceLabel} se ha completado exitosamente.\n\n" .
                "Ubicación de recogida:\n" . ($trip->origin_url ?? 'N/A') . "\n\n" .
                "Dirección de destino:\n" . ($trip->destination_url ?? 'N/A') . "\n\n" .
                "Monto total pagado:\nBs " . ($trip->price ?? '0') . "\n\n" .
                "Nombre del {$roleLabel}:\n" . $driverName . "\n\n" .
                "Gracias por elegir nuestro servicio.";
        } else {
            $roleLabel = $isCargo ? 'Courier' : 'Driver';
            $serviceLabel = $isCargo ? 'delivery' : 'trip';
            $driverName = $driver?->user?->name ?? 'Not assigned';

            return "Your {$serviceLabel} has been successfully completed.\n\n" .
                "Pickup location:\n" . ($trip->origin_url ?? 'N/A') . "\n\n" .
                "Destination address:\n" . ($trip->destination_url ?? 'N/A') . "\n\n" .
                "Total amount paid:\nBs " . ($trip->price ?? '0') . "\n\n" .
                "{$roleLabel} name:\n" . $driverName . "\n\n" .
                "Thank you for choosing our service.";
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
