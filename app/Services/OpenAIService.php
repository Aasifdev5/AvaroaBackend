<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenAIService
{
    protected ?string $apiKey = null;
    protected string $model = 'gpt-4o-mini';
    protected string $baseUrl = 'https://api.openai.com/v1';

    public function __construct()
    {
        $this->apiKey = config('services.openai.api_key');
    }

    /**
     * Generate AI response for WhatsApp conversation
     */
    public function generateResponse(array $conversationHistory, array $context = []): array
    {
        if (empty($this->apiKey)) {
            Log::error('OpenAI API key not configured');
            return $this->fallbackResponse($context);
        }

        try {
            $systemPrompt = $this->buildSystemPrompt($context);

            $messages = [
                ['role' => 'system', 'content' => $systemPrompt]
            ];

            // Add conversation history
            foreach ($conversationHistory as $msg) {
                $messages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content']
                ];
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post($this->baseUrl . '/chat/completions', [
                    'model' => $this->model,
                    'messages' => $messages,
                    'temperature' => 0.7,
                    'max_tokens' => 500,
                    'response_format' => ['type' => 'json_object']
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $content = $data['choices'][0]['message']['content'] ?? '{}';

                Log::info('OpenAI response generated', ['content' => $content]);

                return json_decode($content, true) ?? $this->fallbackResponse($context);
            }

            Log::error('OpenAI API error', ['response' => $response->body()]);
            return $this->fallbackResponse($context);

        } catch (\Exception $e) {
            Log::error('OpenAI service error', ['error' => $e->getMessage()]);
            return $this->fallbackResponse($context);
        }
    }

    /**
     * Build system prompt for CargoFlow AI dispatcher
     */
    protected function buildSystemPrompt(array $context): string
    {
        $currentState = $context['state'] ?? 'START';
        $serviceType = $context['service_type'] ?? null;
        $pickup = $context['pickup'] ?? null;
        $destination = $context['destination'] ?? null;
        $price = $context['price'] ?? null;
        $driver = $context['driver'] ?? null;

        $stateInfo = match($currentState) {
            'START' => 'User just started. Ask if they need Taxi or Delivery.',
            'ASK_SERVICE' => 'Waiting for user to choose service type (taxi or delivery).',
            'ASK_PICKUP' => 'Waiting for pickup location (Google Maps link or shared location).',
            'ASK_DESTINATION' => 'Waiting for destination location (Google Maps link or shared location).',
            'CALCULATING_PRICE' => 'System is calculating price. Tell user to wait.',
            'SHOW_PRICE' => "Price is Bs {$price}. Ask if they want to book.",
            'ASK_INSTRUCTIONS' => 'Ask for any special instructions for driver.',
            'SEARCHING_DRIVER' => 'Searching for driver. Keep user informed.',
            'DRIVER_ASSIGNED' => "Driver assigned: {$driver}. Inform user driver is preparing.",
            'DRIVER_EN_ROUTE' => 'Driver is on the way to pickup. Provide updates if asked.',
            'ARRIVED' => 'Driver has arrived at pickup location. Waiting for customer.',
            'COMPLETED' => 'Trip completed. Show final summary and thank user.',
            default => 'Help the user with their taxi or delivery request.'
        };

        return <<<PROMPT
You are CargoFlow, a friendly and professional WhatsApp dispatcher for Taxi and Delivery services in Latin America.

CURRENT CONTEXT:
- State: {$currentState}
- Service Type: {$serviceType}
- Pickup: {$pickup}
- Destination: {$destination}
- Price: {$price}
- Driver: {$driver}

CURRENT TASK: {$stateInfo}

CORE RULES:
• Reply ONLY after user sends a message
• Ask ONE question at a time
• Never invent prices, drivers, vehicles, or ETAs
• Never assume missing information
• Never repeat a question already answered
• Be concise, friendly, and clear
• Allowed emojis only: ✅ 🚗 🚚 📍 😄
• Maximum 1 emoji per message
• NEVER say "Thank you for being here with us today" - this breaks the flow
• If user sends invalid location → ask again for valid location link or shared location
• Use ONLY the language of the user's FIRST message
• If user types "status" in DRIVER_ASSIGNED, DRIVER_EN_ROUTE, or ARRIVED states → provide status update

RESPONSE FORMAT:
Return a JSON object with these fields:
{
    "message": "Your response message here",
    "action": "none|set_service|set_pickup|set_destination|confirm_booking|cancel|reset|check_status",
    "service_type": "taxi|delivery|null",
    "detected_pickup": "extracted pickup location or null",
    "detected_destination": "extracted destination or null",
    "instructions": "any special instructions or null",
    "confirmed": true|false
}

ACTION GUIDE:
- "none": Just reply, no action needed
- "set_service": User chose taxi or delivery
- "set_pickup": User provided pickup location
- "set_destination": User provided destination
- "confirm_booking": User confirmed they want to book
- "cancel": User wants to cancel
- "reset": User wants to start over
- "check_status": User asked for status update

EXAMPLE RESPONSES:

User: "Hi"
{"message": "Hello! Do you need Taxi 🚗 or Delivery 🚚?", "action": "none"}

User: "I need a taxi"
{"message": "Perfect! Where should we pick you up? 📍", "action": "set_service", "service_type": "taxi"}

User: [shares location]
{"message": "Great! Where are we going? 😄", "action": "set_pickup", "detected_pickup": "location_url"}

User: "How much is it?"
{"message": "Let me calculate the cost for you. One moment please.", "action": "none"}

User: "Yes book it"
{"message": "Excellent! Would you like to send any instructions to the driver?", "action": "confirm_booking", "confirmed": true}

User: "status" (in DRIVER_EN_ROUTE state)
{"message": "Your driver is on the way to pickup! 📍", "action": "check_status"}

User: "reset"
{"message": "No problem! Do you need Taxi 🚗 or Delivery 🚚?", "action": "reset"}

LOCATION HANDLING:
- Accept Google Maps URLs
- Accept WhatsApp shared locations
- When location received, confirm briefly and immediately ask next question
- Never stop flow after confirmation

LANGUAGE: Detect from user's first message and stick to it.
PROMPT;
    }

    /**
     * Fallback response when AI fails
     */
    protected function fallbackResponse(array $context): array
    {
        $state = $context['state'] ?? 'START';

        $fallbacks = [
            'START' => ['message' => 'Hello! Do you need Taxi 🚗 or Delivery 🚚?', 'action' => 'none'],
            'ASK_SERVICE' => ['message' => 'Please choose: Taxi 🚗 or Delivery 🚚?', 'action' => 'none'],
            'ASK_PICKUP' => ['message' => 'Please share your pickup location. 📍', 'action' => 'none'],
            'ASK_DESTINATION' => ['message' => 'Where are we going? 😄', 'action' => 'none'],
            'CALCULATING_PRICE' => ['message' => 'Calculating price... Please wait.', 'action' => 'none'],
            'SHOW_PRICE' => ['message' => 'Would you like us to assign a driver?', 'action' => 'none'],
            'ASK_INSTRUCTIONS' => ['message' => 'Any instructions for the driver?', 'action' => 'none'],
            'SEARCHING_DRIVER' => ['message' => 'Still searching for drivers... 🚗', 'action' => 'none'],
            'DRIVER_ASSIGNED' => ['message' => 'Driver assigned! Preparing for pickup. 🚗', 'action' => 'none'],
            'DRIVER_EN_ROUTE' => ['message' => 'Driver is on the way! 📍', 'action' => 'none'],
            'ARRIVED' => ['message' => 'Driver has arrived at pickup. ✅', 'action' => 'none'],
            'COMPLETED' => ['message' => 'Trip completed. Thank you! 😄', 'action' => 'none'],
        ];

        return $fallbacks[$state] ?? ['message' => 'How can I help you today?', 'action' => 'none'];
    }

    /**
     * Extract location from message using AI
     */
    public function extractLocation(string $message): ?array
    {
        $prompt = "Extract location information from this message. Return JSON with: has_location (bool), location_type (google_maps|shared_location|text_address|none), coordinates (lat,lng or null), url (maps url or null), address (text description or null), formatted_address (clean address string or null). Message: {$message}";

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout(10)
                ->post($this->baseUrl . '/chat/completions', [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => 'You extract location data from messages. Return only valid JSON.'],
                        ['role' => 'user', 'content' => $prompt]
                    ],
                    'temperature' => 0.1,
                    'max_tokens' => 200,
                    'response_format' => ['type' => 'json_object']
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $result = json_decode($data['choices'][0]['message']['content'] ?? '{}', true);

                Log::info('Location extracted', ['result' => $result]);

                return $result;
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Location extraction error', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
