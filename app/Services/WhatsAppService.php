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
        $text = trim($payload['user_message'] ?? '');
        $firstName = $payload['first_name'] ?? 'Guest';

        if (!$chatId) {
            throw new \InvalidArgumentException('Missing chat_id');
        }

        // Check if this is a driver response first
        $driver = $this->getDriverByPhone($chatId);
        if ($driver) {
            Log::info('Processing driver message', ['driver_id' => $driver->id, 'phone' => $chatId]);
            $result = $this->driverService->processDriverMessage($driver, $payload);
            return json_encode($result);
        }

        // Process as customer message
        $message = $this->parseIncomingMessage($text);
        $user = $this->getOrCreateUser($chatId, $firstName);
        $session = $this->getActiveSession($user->id);

        $this->logMessage($session->id, $session->trip_id, 'customer', $user->id, $text);

        if ($message['type'] === 'text' && $message['text'] === 'reset') {
            return $this->handleReset($session);
        }

        $this->handleStateMachine($session, $user, $message);

        return "";
    }

    protected function getDriverByPhone(string $phone): ?Driver
    {
        return Driver::whereHas('user', function($q) use ($phone) {
            $q->where('whatsapp_number', $phone);
        })->first();
    }

    protected function handleStateMachine($session, $user, $message): void
    {
        $state = $session->state;

        Log::info('Processing state', [
            'session_id' => $session->id,
            'state' => $state,
            'trip_id' => $session->trip_id,
            'message' => $message['text'] ?? 'location'
        ]);

        match($state) {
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

    protected function sendToUser(User $user, string $message, ?int $conversationId = null, ?int $tripId = null): void
    {
        if ($conversationId) {
            $this->logMessage($conversationId, $tripId, 'system', 0, $message);
        }

        $this->whatChimp->sendMessage($user->whatsapp_number, $message);

        Log::info('Sent to user', ['phone' => $user->whatsapp_number, 'message' => $message]);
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
            'state' => 'ASK_PICKUP'
        ]);

        Log::info('Trip created', ['trip_id' => $trip->id, 'service' => $service]);

        $this->sendToUser($user, "Perfect ✅ Where should we pick you up?", $session->id, $trip->id);
    }

    protected function handleAskPickup($session, $user, $message): void
    {
        if (!$this->isValidLocation($message)) {
            $this->sendToUser($user, "Please share your pickup location (Google Maps link OR WhatsApp shared location).", $session->id, $session->trip_id);
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found. Please type 'reset' to start over.", $session->id);
            return;
        }

        $trip->update([
            'origin_url' => $message['raw'],
            'status' => 'pickup_set'
        ]);

        Log::info('Pickup saved', ['trip_id' => $trip->id]);

        $session->update(['state' => 'ASK_DESTINATION']);

        $this->sendToUser($user, "Great 😄 Where are we going?", $session->id, $trip->id);
    }

    protected function handleAskDestination($session, $user, $message): void
    {
        if (!$this->isValidLocation($message)) {
            $this->sendToUser($user, "Please share your destination (Google Maps link OR WhatsApp shared location).", $session->id, $session->trip_id);
            return;
        }

        $trip = Trip::find($session->trip_id);
        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found. Please type 'reset' to start over.", $session->id);
            return;
        }

        $trip->update([
            'destination_url' => $message['raw'],
            'status' => 'destination_set'
        ]);

        Log::info('Destination saved', ['trip_id' => $trip->id]);

        $session->update(['state' => 'CALCULATING_PRICE']);

        try {
            $price = $this->tripFlow->calculateCost($trip);
            $session->update(['state' => 'SHOW_PRICE']);

            $this->sendToUser(
                $user,
                "The service costs Bs {$price}.\n\nWould you like us to assign a driver?",
                $session->id,
                $trip->id
            );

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

            // Check if user is saying "no" to instructions
            if (in_array($text, ['no', 'nope', 'none', 'nothing', 'no instructions', 'na'])) {
                Log::info('No instructions provided', ['trip_id' => $trip->id]);
                $trip->update(['instructions' => null]);
            }
            // Check if user said "yes" without actual instructions
            elseif (in_array($text, ['yes', 'yeah', 'yep', 'ya', 'si', 'sí'])) {
                $this->sendToUser($user, "Please type your instructions for the driver, or type 'No' if you don't have any.", $session->id, $trip->id);
                return;
            }
            else {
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

        $this->sendToUser($user, "Searching for a driver 🚗… Please hold on a moment.", $session->id, $trip->id);
    }

    protected function handleSearchingDriver($session, $user, $message): void
    {
        $trip = Trip::find($session->trip_id);

        if (!$trip) {
            $this->sendToUser($user, "Error: Trip not found.", $session->id);
            return;
        }

        // Check if driver already assigned
        if ($trip->driver_id && $trip->status === 'assigned') {
            $session->update(['state' => 'DRIVER_ASSIGNED']);
            $message = $this->formatDriverAssignedMessage($trip);
            $this->sendToUser($user, $message, $session->id, $trip->id);
            return;
        }

        // Handle user commands during searching
        if ($message['type'] === 'text') {
            $text = strtolower(trim($message['text']));

            if (in_array($text, ['cancel', 'stop', 'abort'])) {
                $this->cancelTrip($session);
                $this->sendToUser($user, "Search cancelled. Send 'reset' to start over.", $session->id, $trip->id);
                return;
            }
        }

        // Still searching
        $this->sendToUser($user, "Still searching for available drivers… 🚗\n\n(Type 'cancel' to stop)", $session->id, $trip->id);
    }

    protected function handleDriverAssigned($session, $user, $message): void
    {
        if ($message['type'] === 'text' && strtolower(trim($message['text'])) === 'status') {
            $status = $this->getTripStatus($session->trip_id);
            $this->sendToUser($user, $status, $session->id, $session->trip_id);
            return;
        }

        $this->sendToUser($user, "Your driver is on the way! 📍 Send 'status' for updates.", $session->id, $session->trip_id);
    }

    protected function handleDriverEnRoute($session, $user, $message): void
    {
        if ($message['type'] === 'text' && strtolower(trim($message['text'])) === 'status') {
            $status = $this->getTripStatus($session->trip_id);
            $this->sendToUser($user, $status, $session->id, $session->trip_id);
            return;
        }

        $this->sendToUser($user, "Your driver is approaching 📍 Send 'status' for updates.", $session->id, $session->trip_id);
    }

    protected function handleArrived($session, $user, $message): void
    {
        $this->sendToUser($user, "Your driver has arrived ✅ Please meet at the pickup location.", $session->id, $session->trip_id);
    }

    protected function handleCompleted($session, $user): void
    {
        $trip = Trip::find($session->trip_id);
        $message = $this->formatFinalSummary($trip);
        $this->sendToUser($user, $message, $session->id, $trip?->id);
    }

    protected function handleUnknownState($session, $user): void
    {
        $this->resetSession($session);
        $this->sendToUser($user, "Do you need Taxi 🚗 or Delivery 🚚?", $session->id);
    }

    protected function handleReset($session): string
    {
        $this->resetSession($session);
        return "Do you need Taxi 🚗 or Delivery 🚚?";
    }

    // ───────────────────────────────────────────
    // HELPER METHODS
    // ───────────────────────────────────────────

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

    protected function parseIncomingMessage(string $text): array
    {
        if (str_starts_with($text, '#ATTACHMENT:location#')) {
            return [
                'type' => 'location',
                'format' => 'whatsapp_native',
                'text' => null,
                'raw' => $text
            ];
        }

        if (preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $text)) {
            return [
                'type' => 'location',
                'format' => 'google_maps',
                'text' => $text,
                'raw' => $text
            ];
        }

        return [
            'type' => 'text',
            'format' => 'plain',
            'text' => strtolower(trim($text)),
            'raw' => $text
        ];
    }

    protected function isValidLocation(array $message): bool
    {
        return $message['type'] === 'location';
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

    protected function formatDriverAssignedMessage(Trip $trip): string
    {
        // ✅ FIXED: Use drivers.id for lookup
        $driver = Driver::with('user')->find($trip->driver_id);

        if (!$driver) {
            Log::error('Driver not found for trip', ['trip_id' => $trip->id, 'driver_id' => $trip->driver_id]);
            return "✅ Driver assigned\nOn the way 😄";
        }

        $vehicle = \App\Models\Vehicle::where('driver_id', $driver->id)->first();

        $message = "✅ Driver assigned\n" .
                   "👤 Name: " . ($driver->user->name ?? 'Driver') . "\n";

        if ($vehicle) {
            $message .= "🚗 Vehicle: " . ($vehicle->type ?? 'Car') . "\n" .
                       "📌 Plate: " . ($vehicle->plate_number ?? 'N/A') . "\n";
        }

        $message .= "📱 Phone: " . ($driver->user->whatsapp_number ?? 'N/A') . "\n\n" .
                   "On the way 😄";

        return $message;
    }

    protected function getTripStatus(int $tripId): string
    {
        $trip = Trip::find($tripId);

        if (!$trip) return "Trip not found.";

        // ✅ FIXED: Use drivers.id for lookup
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'Driver';

        return match($trip->status) {
            'assigned' => "🚗 Driver {$driverName} assigned and preparing to leave",
            'en_route' => "📍 Driver {$driverName} is on the way to pickup location",
            'arrived' => "✅ Driver {$driverName} has arrived at pickup location",
            'in_progress' => "🚗 Trip in progress to destination",
            default => "Status: {$trip->status}"
        };
    }

    protected function formatFinalSummary(Trip $trip): string
    {
        if (!$trip) return "Trip completed. Thank you!";

        // ✅ FIXED: Use drivers.id for lookup
        $driver = Driver::with('user')->find($trip->driver_id);
        $driverName = $driver?->user?->name ?? 'Not assigned';

        return "🚚 Service completed\n" .
               "📍 Pickup: " . ($trip->origin_url ?? 'N/A') . "\n" .
               "🏁 Destination: " . ($trip->destination_url ?? 'N/A') . "\n" .
               "💰 Cost: Bs " . ($trip->price ?? '0') . "\n" .
               "👤 Driver: {$driverName}\n\n" .
               "Thank you for trusting us 😄";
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
