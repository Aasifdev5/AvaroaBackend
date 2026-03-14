<?php

namespace App\Services;
// try connect meta whatsapp api directly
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
    protected WhatChimpService $whatChimp;

    public function __construct(
        TripFlowService $tripFlow,
        DriverAssignmentService $driverService,
        WhatChimpService $whatChimp
    ) {
        $this->tripFlow = $tripFlow;
        $this->driverService = $driverService;
        $this->whatChimp = $whatChimp;
    }

    public function processMessage(array $payload): string
    {
        $chatId = $payload['chat_id'] ?? null;
        $firstName = $payload['first_name'] ?? 'Guest';
        $incomingText = $payload['user_message'] ?? '';

        if (!$chatId) {
            throw new \InvalidArgumentException('Missing chat_id');
        }

        Log::info('FULL PAYLOAD FROM WHATCHIMP', [
            'keys' => array_keys($payload),
            'payload' => $payload
        ]);

        // CRITICAL: Check for echo messages first
        if ($this->whatChimp->isEchoMessage($chatId, $incomingText)) {
            Log::info('Ignoring echo message', ['phone' => $chatId, 'text' => substr($incomingText, 0, 50)]);
            return json_encode(['status' => 'ignored', 'reason' => 'echo']);
        }

        // Check if this is a driver
        $driver = $this->getDriverByPhone($chatId);
        if ($driver) {
            Log::info('Processing driver message', ['driver_id' => $driver->id, 'phone' => $chatId]);
            $result = $this->driverService->processDriverMessage($driver, $payload);
            return json_encode($result);
        }

        // Parse message and get/create user
        $message = $this->parseIncomingMessage($payload);
        $user = $this->getOrCreateUser($chatId, $firstName);
        $session = $this->getActiveSession($user->id);

        // Log incoming message
        $this->logMessage($session->id, $session->trip_id, 'customer', $user->id, $message['raw']);

        // Handle reset command (before any other processing)
        if ($message['type'] === 'text' && strtolower(trim($message['text'])) === 'reset') {
            return $this->handleReset($session);
        }

        // Process through state machine
        $this->handleStateMachine($session, $user, $message);

        return json_encode(['status' => 'processed']);
    }

    protected function getDriverByPhone(string $phone): ?Driver
    {
        return Driver::whereHas('user', function ($q) use ($phone) {
            $q->where('whatsapp_number', $phone);
        })->first();
    }

    /**
     * Parse incoming message - handles ALL location formats
     * FIXED: Proper WhatsApp shared location handling
     */
    protected function parseIncomingMessage(array $payload): array
    {
        // PRIORITY 1: Check for coordinates injected by controller
        if (!empty($payload['latitude']) && !empty($payload['longitude'])) {
            $lat = (float) $payload['latitude'];
            $lng = (float) $payload['longitude'];
            $coords = "{$lat},{$lng}";

            return [
                'type' => 'location',
                'format' => 'coordinates',
                'text' => $payload['location_name'] ?? $payload['address'] ?? 'Shared location',
                'raw' => $coords,
                'coordinates' => $coords,
                'google_maps_url' => "https://www.google.com/maps?q={$lat},{$lng}",
                'latitude' => $lat,
                'longitude' => $lng,
            ];
        }

        $text = trim($payload['user_message'] ?? '');

        // PRIORITY 2: Handle WhatChimp attachment format
        if (str_starts_with($text, '#ATTACHMENT:location#')) {
            return $this->parseWhatChimpAttachment($text, $payload);
        }

        // PRIORITY 3: Check for Google Maps URLs
        if (preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $text)) {
            $coords = $this->extractCoordsFromGoogleMapsUrl($text);

            return [
                'type' => 'location',
                'format' => 'google_maps',
                'text' => $text,
                'raw' => $text,
                'coordinates' => $coords,
                'google_maps_url' => $text,
                'latitude' => $coords ? (float) explode(',', $coords)[0] : null,
                'longitude' => $coords ? (float) explode(',', $coords)[1] : null,
            ];
        }

        // DEFAULT: Plain text
        return [
            'type' => 'text',
            'format' => 'plain',
            'text' => strtolower($text),
            'raw' => $text,
            'coordinates' => null,
            'google_maps_url' => null,
        ];
    }

    /**
     * FIXED: Properly parse WhatChimp attachment with coordinates
     */
    protected function parseWhatChimpAttachment(string $text, array $payload): array
    {
        Log::info('Parsing WhatChimp attachment', ['text' => $text, 'payload' => $payload]);

        // Try to extract from payload first (newer WhatChimp versions)
        if (!empty($payload['latitude']) && !empty($payload['longitude'])) {
            $lat = (float) $payload['latitude'];
            $lng = (float) $payload['longitude'];
            $coords = "{$lat},{$lng}";

            return [
                'type' => 'location',
                'format' => 'whatsapp_shared',
                'text' => $payload['location_name'] ?? $payload['address'] ?? 'Shared location',
                'raw' => $coords,
                'coordinates' => $coords,
                'google_maps_url' => "https://www.google.com/maps?q={$lat},{$lng}",
                'latitude' => $lat,
                'longitude' => $lng,
            ];
        }

        // Parse format: #ATTACHMENT:location#<name>#<lat>#<lng>
        if (preg_match('/#ATTACHMENT:location#([^#]*)#?(-?\d+\.?\d*)?#?(-?\d+\.?\d*)?/', $text, $matches)) {
            $name = $matches[1] ?? 'Shared location';
            $lat = $matches[2] ?? null;
            $lng = $matches[3] ?? null;

            if ($lat && $lng) {
                $coords = "{$lat},{$lng}";
                return [
                    'type' => 'location',
                    'format' => 'whatsapp_shared',
                    'text' => $name,
                    'raw' => $coords,
                    'coordinates' => $coords,
                    'google_maps_url' => "https://www.google.com/maps?q={$lat},{$lng}",
                    'latitude' => (float)$lat,
                    'longitude' => (float)$lng,
                ];
            }
        }

        // If we can't parse coordinates, mark as invalid
        Log::warning('WhatChimp attachment missing coordinates', ['text' => $text]);

        return [
            'type' => 'text',
            'format' => 'invalid_location',
            'text' => 'invalid_location',
            'raw' => $text,
            'coordinates' => null,
            'google_maps_url' => null,
        ];
    }

    protected function extractCoordsFromGoogleMapsUrl(string $url): ?string
    {
        // Format: https://www.google.com/maps?q=40.7829,-73.9590
        if (preg_match('/q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Format: https://maps.google.com/?ll=40.7829,-73.9590
        if (preg_match('/ll=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Format: https://maps.app.goo.gl/xyz (short URL - can't extract coords)
        return null;
    }

    protected function handleStateMachine($session, $user, $message): void
    {
        $state = $session->state;

        Log::info('State machine transition', [
            'session_id' => $session->id,
            'current_state' => $state,
            'message_type' => $message['type'],
            'message_format' => $message['format'],
            'has_coordinates' => !empty($message['coordinates'])
        ]);

        match ($state) {
            'START' => $this->handleStart($session, $user),
            'ASK_SERVICE' => $this->handleAskService($session, $user, $message),
            'ASK_PICKUP' => $this->handleAskPickup($session, $user, $message),
            'ASK_DESTINATION' => $this->handleAskDestination($session, $user, $message),
            'CALCULATING_PRICE' => $this->handleCalculatingPrice($session, $user),
            'SHOW_PRICE' => $this->handleShowPrice($session, $user, $message),
            'ASK_INSTRUCTIONS' => $this->handleAskInstructions($session, $user, $message),
            'SEARCHING_DRIVER' => $this->handleSearchingDriver($session, $user, $message),
            'DRIVER_ASSIGNED' => $this->handleDriverAssigned($session, $user, $message),
            'DRIVER_EN_ROUTE' => $this->handleDriverEnRoute($session, $user, $message),
            'ARRIVED' => $this->handleArrived($session, $user, $message),
            'COMPLETED' => $this->handleCompleted($session, $user),
            default => $this->handleUnknownState($session, $user),
        };
    }

    /**
     * FIXED: Proper template fallback handling
     */
    protected function sendToUser(User $user, string $message, ?int $conversationId = null, ?int $tripId = null): bool
    {
        Log::info('sendToUser START', [
            'phone' => $user->whatsapp_number,
            'message' => $message,
            'conversation_id' => $conversationId
        ]);

        if ($conversationId) {
            $this->logMessage($conversationId, $tripId, 'system', 0, $message);
        }

        // Try 1: Regular session message
        $sent = $this->whatChimp->sendMessage($user->whatsapp_number, $message);
        $method = 'session';

        // Try 2: Template fallback
        if (!$sent) {
            Log::warning('Session message failed, trying template fallback', [
                'phone' => $user->whatsapp_number,
                'message' => substr($message, 0, 100)
            ]);

            $sent = $this->whatChimp->sendTemplateMessage(
                $user->whatsapp_number,
                'service_notification',
                [$message] // Pass as array for {{1}} variable
            );
            $method = 'template';

            // Try 3: Simple template
            if (!$sent) {
                Log::warning('Template failed, trying simple template');
                $sent = $this->whatChimp->sendSimpleTemplate(
                    $user->whatsapp_number,
                    'hello_world',
                    $message
                );
                $method = 'simple_template';
            }
        }

        Log::info('sendToUser RESULT', [
            'phone' => $user->whatsapp_number,
            'sent' => $sent,
            'method' => $method
        ]);

        if (!$sent) {
            Log::error('All send attempts failed', ['phone' => $user->whatsapp_number]);
        }

        return $sent;
    }

    protected function handleStart($session, $user): void
    {
        $session->update(['state' => 'ASK_SERVICE']);
        $this->sendToUser($user, "Do you need Taxi 🚗 or Delivery 🚚?", $session->id);
    }

    protected function handleAskService($session, $user, $message): void
    {
        if ($message['type'] !== 'text') {
            $this->sendToUser($user, "Do you need Taxi 🚗 or Delivery 🚚?", $session->id);
            return;
        }

        $service = $this->normalizeServiceType($message['text']);

        if (!$service) {
            $this->sendToUser($user, "Please choose: Taxi 🚗 or Delivery 🚚?", $session->id);
            return;
        }

        $trip = Trip::create([
            'customer_id' => $session->customer_id,
            'conversation_id' => $session->id,
            'service_type' => $service,
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);

        $session->update([
            'trip_id' => $trip->id,
            'flow_type' => $service,  // <-- ADD THIS LINE
            'state' => 'ASK_PICKUP'
        ]);

        Log::info('Trip created', ['trip_id' => $trip->id, 'service' => $service]);

        // Max 1 emoji per message
        $this->sendToUser($user, "Perfect! Where should we pick you up? 📍", $session->id, $trip->id);
    }

    /**
     * FIXED: Accept WhatsApp shared locations properly
     */
    protected function handleAskPickup($session, $user, $message): void
    {
        if (!$this->isValidLocation($message)) {
            $this->sendToUser(
                $user,
                "Please send your pickup location as a Google Maps link or WhatsApp location. 📍\n\n" .
                    "How to share:\n" .
                    "1. Open Google Maps\n" .
                    "2. Tap your location\n" .
                    "3. Tap Share\n" .
                    "4. Select WhatsApp",
                $session->id,
                $session->trip_id
            );
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found. Please type 'reset' to start over.", $session->id);
            return;
        }

        $locationUrl = $message['google_maps_url'] ?? $message['raw'];
        $originLat = $message['latitude'] ?? null;
        $originLng = $message['longitude'] ?? null;

        $trip->update([
            'origin_url' => $locationUrl,
            'origin_lat' => $originLat,
            'origin_lng' => $originLng,
            'status' => 'pickup_set'
        ]);

        Log::info('Pickup saved', [
            'trip_id' => $trip->id,
            'url' => $locationUrl,
            'coords' => $message['coordinates']
        ]);

        $session->update(['state' => 'ASK_DESTINATION']);

        // CORRECT: Ask for destination next (max 1 emoji)
        $this->sendToUser($user, "Great! Where are we going? 😄", $session->id, $trip->id);
    }

    protected function handleAskDestination($session, $user, $message): void
    {
        if (!$this->isValidLocation($message)) {
            $this->sendToUser(
                $user,
                "Please send your destination as a Google Maps link or WhatsApp location. 📍\n\n" .
                    "How to share:\n" .
                    "1. Open Google Maps\n" .
                    "2. Search destination\n" .
                    "3. Tap Share\n" .
                    "4. Select WhatsApp",
                $session->id,
                $session->trip_id
            );
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found. Please type 'reset' to start over.", $session->id);
            return;
        }

        $locationUrl = $message['google_maps_url'] ?? $message['raw'];
        $destLat = $message['latitude'] ?? null;
        $destLng = $message['longitude'] ?? null;

        $trip->update([
            'destination_url' => $locationUrl,
            'destination_lat' => $destLat,
            'destination_lng' => $destLng,
            'status' => 'destination_set'
        ]);

        Log::info('Destination saved', [
            'trip_id' => $trip->id,
            'url' => $locationUrl,
            'coords' => $message['coordinates']
        ]);

        $session->update(['state' => 'CALCULATING_PRICE']);

        try {
            $price = $this->tripFlow->calculateCost($trip);
            $session->update(['state' => 'SHOW_PRICE']);

            // Try to send template message first
            $templateSent = $this->whatChimp->sendTripCostConfirmation(
                $user->whatsapp_number,
                [
                    'price' => 'Bs ' . $price,
                    'pickup' => $trip->origin_url ?? 'Not specified',
                    'destination' => $trip->destination_url ?? 'Not specified',
                ]
            );

            // Fallback to regular message if template fails
            if (!$templateSent) {
                $this->sendToUser(
                    $user,
                    "The service costs Bs {$price}.\n\nWould you like us to assign a driver?",
                    $session->id,
                    $trip->id
                );
            } else {
                // Log the template message
                $this->logMessage($session->id, $trip->id, 'system', 0, "The service costs Bs {$price}. Would you like us to assign a driver?");
            }
        } catch (\Exception $e) {
            Log::error('Price calculation failed', ['error' => $e->getMessage()]);

            $fallbackPrice = 50.00;
            $trip->update(['price' => $fallbackPrice, 'status' => 'priced']);
            $session->update(['state' => 'SHOW_PRICE']);

            $this->sendToUser(
                $user,
                "The service costs Bs {$fallbackPrice}.\n\nWould you like us to assign a driver?",
                $session->id,
                $trip->id
            );
        }
    }

    protected function handleCalculatingPrice($session, $user): void
    {
        $this->sendToUser($user, "Please wait while we calculate the cost.", $session->id, $session->trip_id);
    }

    protected function handleShowPrice($session, $user, $message): void
    {
        if ($message['type'] !== 'text') {
            $trip = Trip::find($session->trip_id);
            $price = $trip->price ?? 50;
            $this->sendToUser($user, "The service costs Bs {$price}.\n\nWould you like us to assign a driver? (Yes/No)", $session->id, $trip->id);
            return;
        }

        $response = strtolower(trim($message['text']));

        if (in_array($response, ['yes', 'si', 'sí', 'ok', 'sure', 'ya', 'yep', 'yeah'])) {
            $session->update(['state' => 'ASK_INSTRUCTIONS']);
            $this->sendToUser($user, "Would you like to send any instructions to the driver? (Type instructions or 'No')", $session->id, $session->trip_id);
            return;
        }

        if (in_array($response, ['no', 'nope', 'cancel', 'no thanks', 'nah'])) {
            $this->cancelTrip($session);
            $this->sendToUser($user, "No problem. Your request has been cancelled. Send 'reset' to start over.", $session->id, $session->trip_id);
            return;
        }

        $this->sendToUser($user, "Please reply Yes to book a driver or No to cancel.", $session->id, $session->trip_id);
    }

    protected function handleAskInstructions($session, $user, $message): void
    {
        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found. Please type 'reset' to start over.", $session->id);
            return;
        }

        if ($message['type'] === 'text') {
            $text = strtolower(trim($message['text']));

            if (in_array($text, ['no', 'nope', 'none', 'nothing', 'no instructions', 'na'])) {
                Log::info('No instructions provided', ['trip_id' => $trip->id]);
                $trip->update(['instructions' => null]);
            } elseif (in_array($text, ['yes', 'yeah', 'yep', 'ya', 'si', 'sí'])) {
                $this->sendToUser($user, "Please type your instructions for the driver, or type 'No' if you don't have any.", $session->id, $trip->id);
                return;
            } else {
                $trip->update(['instructions' => $message['text']]);
                Log::info('Instructions saved', ['trip_id' => $trip->id, 'instructions' => $message['text']]);
            }
        }

        $session->update(['state' => 'SEARCHING_DRIVER']);

        try {
            $this->driverService->broadcastToDrivers($trip);
            Log::info('Driver broadcast initiated', ['trip_id' => $trip->id]);
        } catch (\Exception $e) {
            Log::error('Driver broadcast failed', ['error' => $e->getMessage()]);
        }

        $this->sendToUser($user, "Searching for a driver... Please hold on a moment. 🚗", $session->id, $trip->id);
    }

    protected function handleSearchingDriver($session, $user, $message): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found.", $session->id);
            return;
        }

        if ($trip->driver_id && $trip->status === 'assigned') {
            $session->update(['state' => 'DRIVER_ASSIGNED']);

            // Get driver and vehicle details
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

            // ✅ SMART: Use service-type aware notification
            $templateSent = $this->whatChimp->sendAssignedNotification(
                $user->whatsapp_number,
                $session->flow_type ?? $trip->service_type, // Use flow_type from session
                [
                    'driver_name' => $driver?->user?->name ?? 'Driver',
                    'vehicle_type' => $vehicle?->type ?? 'Car',
                    'plate_number' => $vehicle?->plate_number ?? 'N/A',
                    'origin' => $trip->origin_url ?? 'Not specified',
                    'destination' => $trip->destination_url ?? 'Not specified',
                    'price' => 'Bs ' . ($trip->price ?? '0'),
                ]
            );

            // Fallback to formatted message if template fails
            if (!$templateSent) {
                $message = $this->formatDriverAssignedMessage($trip, $session->flow_type ?? $trip->service_type);
                $this->sendToUser($user, $message, $session->id, $trip->id);
            } else {
                $this->logMessage($session->id, $trip->id, 'system', 0, 'Driver assigned notification sent');
            }

            return;
        }

        if ($message['type'] === 'text') {
            $text = strtolower(trim($message['text']));

            if (in_array($text, ['cancel', 'stop', 'abort'])) {
                $this->cancelTrip($session);
                $this->sendToUser($user, "Search cancelled. Send 'reset' to start over.", $session->id, $trip->id);
                return;
            }
        }

        $this->sendToUser($user, "Still searching for available drivers... 🚗\n\n(Type 'cancel' to stop)", $session->id, $trip->id);
    }

    protected function handleDriverAssigned($session, $user, $message): void
    {
        if ($message['type'] === 'text' && strtolower(trim($message['text'])) === 'status') {
            $status = $this->getTripStatus($session->trip_id);
            $this->sendToUser($user, $status, $session->id, $session->trip_id);
            return;
        }

        // Try to send driver assign template
        $trip = Trip::find($session->trip_id);
        if ($trip) {
            $driver = Driver::with('user')->find($trip->driver_id);
            $vehicle = \App\Models\Vehicle::where('driver_id', $trip->driver_id)->first();

            // ✅ SMART: Use service-type aware notification
            $templateSent = $this->whatChimp->sendAssignedNotification(
                $user->whatsapp_number,
                $session->flow_type ?? $trip->service_type,
                [
                    'driver_name' => $driver?->user?->name ?? 'Driver',
                    'vehicle_type' => $vehicle?->type ?? 'Car',
                    'plate_number' => $vehicle?->plate_number ?? 'N/A',
                    'origin' => $trip->origin_url ?? 'Not specified',
                    'destination' => $trip->destination_url ?? 'Not specified',
                    'price' => 'Bs ' . ($trip->price ?? '0'),
                ]
            );

            if (!$templateSent) {
                $this->sendToUser($user, "Your driver is on the way! Send 'status' for updates. 📍", $session->id, $session->trip_id);
            }
        } else {
            $this->sendToUser($user, "Your driver is on the way! Send 'status' for updates. 📍", $session->id, $session->trip_id);
        }
    }

    protected function handleDriverEnRoute($session, $user, $message): void
    {
        if ($message['type'] === 'text' && strtolower(trim($message['text'])) === 'status') {
            $status = $this->getTripStatus($session->trip_id);
            $this->sendToUser($user, $status, $session->id, $session->trip_id);
            return;
        }

        $this->sendToUser($user, "Your driver is approaching. Send 'status' for updates. 📍", $session->id, $session->trip_id);
    }

    protected function handleArrived($session, $user, $message): void
    {
        $this->sendToUser($user, "Your driver has arrived. Please meet at the pickup location. ✅", $session->id, $session->trip_id);
    }

    protected function handleCompleted($session, $user): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $this->sendToUser($user, "Trip completed. Thank you!", $session->id);
            return;
        }

        // Get driver details
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'Not assigned';

        // ✅ SMART: Use service-type aware notification
        $templateSent = $this->whatChimp->sendCompletedNotification(
            $user->whatsapp_number,
            $session->flow_type ?? $trip->service_type,
            [
                'pickup' => $trip->origin_url ?? 'N/A',
                'destination' => $trip->destination_url ?? 'N/A',
                'price' => $trip->price ?? '0',
                'drivername' => $driverName,
            ]
        );

        // Fallback to formatted message if template fails
        if (!$templateSent) {
            $message = $this->formatFinalSummary($trip, $session->flow_type ?? $trip->service_type);
            $this->sendToUser($user, $message, $session->id, $trip->id);
        } else {
            $this->logMessage($session->id, $trip->id, 'system', 0, 'Service completed notification sent');
        }
    }

    protected function handleUnknownState($session, $user): void
    {
        Log::warning('Unknown state encountered', ['state' => $session->state, 'session_id' => $session->id]);
        $this->resetSession($session);
        $this->sendToUser($user, "Do you need Taxi 🚗 or Delivery 🚚?", $session->id);
    }

    protected function handleReset($session): string
    {
        Log::info('Resetting session', ['session_id' => $session->id]);
        $this->resetSession($session);
        $this->sendToUser($session->customer, "Do you need Taxi 🚗 or Delivery 🚚?", $session->id);
        return "Session reset";
    }

    // HELPER METHODS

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
                'flow_type' => null  // Will be set when service is chosen
            ]);
        }

        return $session;
    }

    protected function resetSession($session): void
    {
        if ($session->trip_id) {
            Trip::where('id', $session->trip_id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->update(['status' => 'cancelled']);
        }

        $session->update([
            'state' => 'ASK_SERVICE',
            'trip_id' => null
        ]);
    }

    protected function cancelTrip($session): void
    {
        if ($session->trip_id) {
            Trip::where('id', $session->trip_id)->update(['status' => 'cancelled']);
        }
        $session->update(['state' => 'COMPLETED']);
    }

    /**
     * FIXED: Accept all valid location formats including WhatsApp shared
     */
    protected function isValidLocation(array $message): bool
    {
        if ($message['type'] !== 'location') {
            return false;
        }

        // Reject only explicitly invalid formats
        if ($message['format'] === 'invalid_location') {
            return false;
        }

        // Must have either coordinates or Google Maps URL
        return !empty($message['google_maps_url']) || !empty($message['coordinates']);
    }

    protected function normalizeServiceType(string $text): ?string
    {
        $text = strtolower($text);

        $taxiKeywords = ['taxi', 'car', 'auto', 'cab', 'taksi'];
        $deliveryKeywords = ['delivery', 'cargo', 'envío', 'envio', 'paquete', 'package', 'mudanza'];

        foreach ($taxiKeywords as $keyword) {
            if (str_contains($text, $keyword)) return 'taxi';
        }

        foreach ($deliveryKeywords as $keyword) {
            if (str_contains($text, $keyword)) return 'delivery';
        }

        return null;
    }

    protected function formatDriverAssignedMessage(Trip $trip, ?string $serviceType = null): string
    {
        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

        if (!$driver) {
            Log::error('Driver not found for trip', ['trip_id' => $trip->id, 'driver_id' => $trip->driver_id]);
            return $isCargo ? "Courier assigned. On the way! ✅" : "Driver assigned. On the way! ✅";
        }

        $vehicle = \App\Models\Vehicle::where('driver_id', $driver->id)->first();

        // Use appropriate terminology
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

    protected function getTripStatus(int $tripId, ?string $serviceType = null): string
    {
        $trip = Trip::find($tripId);

        if (!$trip) return "Trip not found.";

        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);
        $driverName = $driver?->user?->name ?? ($isCargo ? 'Courier' : 'Driver');

        return match ($trip->status) {
            'assigned' => "{$driverName} assigned and preparing to leave 🚗",
            'en_route' => "{$driverName} is on the way to pickup 📍",
            'arrived' => "{$driverName} has arrived at pickup ✅",
            'in_progress' => "Trip in progress to destination 🚗",
            default => "Status: {$trip->status}"
        };
    }

    protected function formatFinalSummary(Trip $trip, ?string $serviceType = null): string
    {
        if (!$trip) return "Trip completed. Thank you!";

        $driver = Driver::with('user')->find($trip->driver_id);
        $isCargo = in_array(strtolower($serviceType ?? 'taxi'), ['delivery', 'cargo', 'logistics']);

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
}
