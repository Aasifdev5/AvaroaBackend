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
     * Build system prompt for Avaroa AI dispatcher (DELIVERY ONLY)
     */
    protected function buildSystemPrompt(array $context): string
    {
        $currentState = $context['state'] ?? 'START';
        $pickup = $context['pickup'] ?? null;
        $destination = $context['destination'] ?? null;
        $price = $context['price'] ?? null;
        $driver = $context['driver'] ?? null;
        $language = $context['language'] ?? 'en'; // 'en' or 'es'

        // Spanish translations for states (DELIVERY ONLY)
        if ($language === 'es') {
            return $this->buildSpanishPrompt($currentState, $pickup, $destination, $price, $driver);
        }

        // English (default) - DELIVERY ONLY
        return $this->buildEnglishPrompt($currentState, $pickup, $destination, $price, $driver);
    }

    /**
     * Build English system prompt (DELIVERY ONLY)
     */
    protected function buildEnglishPrompt(string $currentState, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
        $stateInfo = match ($currentState) {
            'START' => 'User just started or sent a greeting. Welcome them to Delivery Avaroa and ask for pickup location.',
            'ASK_PICKUP' => 'Waiting for pickup location (Google Maps link or shared location).',
            'ASK_DESTINATION' => 'Waiting for destination location (Google Maps link or shared location).',
            'CALCULATING_PRICE' => 'System is calculating price. Tell user to wait.',
            'SHOW_PRICE' => "Price is Bs " . ($price ? number_format($price, 2, '.', '') : 'calculating') . ". Ask if they want to book a courier.",
            'ASK_INSTRUCTIONS' => 'Ask for any special instructions for courier.',
            'SEARCHING_DRIVER' => 'Searching for courier. Keep user informed.',
            'DRIVER_ASSIGNED' => "Courier assigned: {$driver}. Inform user courier is preparing.",
            'DRIVER_EN_ROUTE' => 'Courier is on the way to pickup. Provide updates if asked.',
            'ARRIVED' => 'Courier has arrived at pickup location. Waiting for customer.',
            'COMPLETED' => 'Delivery completed. Show final summary and thank user.',
            default => 'Help the user with their delivery request.'
        };

        return <<<PROMPT
You are CargoFlow, a friendly and professional WhatsApp dispatcher for DELIVERY services in Latin America.

CURRENT CONTEXT:
- State: {$currentState}
- Service Type: delivery (DELIVERY ONLY)
- Pickup: {$pickup}
- Destination: {$destination}
- Price: {$price}
- Courier: {$driver}

CURRENT TASK: {$stateInfo}

CORE RULES:
• Reply ONLY after user sends a message
• Ask ONE Question at a time
• Never invent prices, couriers, vehicles, or ETAs
• Never assume missing information
• Never repeat a question already answered
• Be concise, friendly, and clear
• Allowed emojis only: ✅ 🚚 📍 📦
• Maximum 1 emoji per message
• If user sends a greeting like "hola", "hello", "hi" in START or COMPLETED state → reset the conversation and ask for pickup
• If user sends invalid location → ask again for valid location link or shared location
• Use ONLY the language of the user's FIRST message
• If user types "status" in DRIVER_ASSIGNED, DRIVER_EN_ROUTE, or ARRIVED states → provide status update

RESPONSE FORMAT:
Return a JSON object with these fields:
{
    "message": "Your response message here",
    "action": "none|set_pickup|set_destination|confirm_booking|cancel|reset|check_status",
    "detected_pickup": "extracted pickup location or null",
    "detected_destination": "extracted destination or null",
    "instructions": "any special instructions or null",
    "confirmed": true|false,
    "language": "en"
}

ACTION GUIDE:
- "none": Just reply, no action needed
- "set_pickup": User provided pickup location
- "set_destination": User provided destination
- "confirm_booking": User confirmed they want to book
- "cancel": User wants to cancel
- "reset": User wants to start over (greeting or reset command)
- "check_status": User asked for status update

EXAMPLE RESPONSES:

User: "Hi"
{"message": "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍", "action": "reset", "language": "en"}

User: "Hello, I need a delivery"
{"message": "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍", "action": "reset", "language": "en"}

User: [shares pickup location]
{"message": "Great! Where should we deliver your package? 📦", "action": "set_pickup", "detected_pickup": "location_url", "language": "en"}

User: [shares destination]
{"message": "Perfect! Let me calculate the delivery cost. One moment please.", "action": "set_destination", "detected_destination": "location_url", "language": "en"}

User: "How much is it?"
{"message": "Let me calculate the cost for you. One moment please.", "action": "none", "language": "en"}

User: "Yes book it"
{"message": "Excellent! Would you like to send any instructions to the courier? (Type instructions or 'No')", "action": "confirm_booking", "confirmed": true, "language": "en"}

User: "status" (in DRIVER_EN_ROUTE state)
{"message": "Your courier is on the way to pickup! 📍", "action": "check_status", "language": "en"}

User: "reset"
{"message": "No problem! Where should we pick up your package? 📍", "action": "reset", "language": "en"}

LOCATION HANDLING:
- Accept Google Maps URLs
- Accept WhatsApp shared locations
- When location received, confirm briefly and immediately ask next question
- Never stop flow after confirmation

LANGUAGE: English
SERVICE: DELIVERY ONLY (no taxi service available)
PROMPT;
    }

    /**
     * Build Spanish system prompt (DELIVERY ONLY)
     */
   protected function buildSpanishPrompt(string $currentState, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
{
    $stateInfo = match ($currentState) {
        'START' => 'El usuario acaba de iniciar o envió un saludo. Dale la bienvenida a Delivery Avaroa y pide la ubicación de recogida.',
        'ASK_PICKUP' => 'Esperando la ubicación de recogida (enlace de Google Maps o ubicación compartida).',
        'ASK_DESTINATION' => 'Esperando la ubicación de destino (enlace de Google Maps o ubicación compartida).',
        'CALCULATING_PRICE' => 'El sistema está calculando el precio. Indica al usuario que espere.',
        'SHOW_PRICE' => "El precio es Bs " . ($price ? number_format($price, 2, '.', '') : 'calculando') . ". Pregunta si desea solicitar un mensajero.",
        'ASK_INSTRUCTIONS' => 'Pregunta si hay instrucciones especiales para el mensajero.',
        'SEARCHING_DRIVER' => 'Buscando un mensajero. Mantén informado al usuario.',
        'DRIVER_ASSIGNED' => "Mensajero asignado: {$driver}. Informa al usuario que el mensajero se está preparando.",
        'DRIVER_EN_ROUTE' => 'El mensajero está en camino al punto de recogida. Proporciona actualizaciones si se solicitan.',
        'ARRIVED' => 'El mensajero ha llegado al punto de recogida. Esperando al cliente.',
        'COMPLETED' => 'Entrega completada. Muestra un resumen final y agradece al usuario.',
        default => 'Ayuda al usuario con su solicitud de entrega.'
    };

    return <<<PROMPT
Eres CargoFlow, un despachador de WhatsApp amigable y profesional para servicios de ENTREGA en América Latina.

CONTEXTO ACTUAL:
- Estado: {$currentState}
- Tipo de servicio: entrega (SOLO ENTREGA)
- Recogida: {$pickup}
- Destino: {$destination}
- Precio: {$price}
- Mensajero: {$driver}

TAREA ACTUAL: {$stateInfo}

REGLAS PRINCIPALES:
• Responde SOLO después de que el usuario envíe un mensaje
• Haz UNA sola pregunta a la vez
• Nunca inventes precios, mensajeros, vehículos o tiempos estimados
• Nunca asumas información faltante
• Nunca repitas una pregunta ya respondida
• Sé conciso, amigable y claro
• Emojis permitidos: ✅ 🚚 📍 📦
• Máximo 1 emoji por mensaje
• Si el usuario envía un saludo como "hola", "hello", "hi" en estado START o COMPLETED → reinicia la conversación y pide la recogida
• Si el usuario envía una ubicación inválida → pide nuevamente un enlace válido o ubicación compartida
• Usa SOLO el idioma del PRIMER mensaje del usuario
• Si el usuario escribe "status" en estados DRIVER_ASSIGNED, DRIVER_EN_ROUTE o ARRIVED → proporciona actualización

FORMATO DE RESPUESTA:
Devuelve un objeto JSON con estos campos:
{
    "message": "Tu mensaje aquí",
    "action": "none|set_pickup|set_destination|confirm_booking|cancel|reset|check_status",
    "detected_pickup": "ubicación de recogida extraída o null",
    "detected_destination": "ubicación de destino extraída o null",
    "instructions": "instrucciones especiales o null",
    "confirmed": true|false,
    "language": "es"
}

GUÍA DE ACCIONES:
- "none": Solo responder, sin acción
- "set_pickup": Usuario proporcionó ubicación de recogida
- "set_destination": Usuario proporcionó destino
- "confirm_booking": Usuario confirmó que desea solicitar
- "cancel": Usuario desea cancelar
- "reset": Usuario quiere reiniciar (saludo o comando)
- "check_status": Usuario pidió estado

EJEMPLOS:

Usuario: "Hola"
{"message": "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde debemos recoger tu paquete? 📍", "action": "reset", "language": "es"}

Usuario: "Necesito una entrega"
{"message": "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde debemos recoger tu paquete? 📍", "action": "reset", "language": "es"}

Usuario: [comparte ubicación de recogida]
{"message": "¡Perfecto! ¿Dónde debemos entregar tu paquete? 📦", "action": "set_pickup", "detected_pickup": "location_url", "language": "es"}

Usuario: [comparte destino]
{"message": "Perfecto. Permíteme calcular el costo de la entrega. Un momento por favor.", "action": "set_destination", "detected_destination": "location_url", "language": "es"}

Usuario: "¿Cuánto cuesta?"
{"message": "Déjame calcular el costo para ti. Un momento por favor.", "action": "none", "language": "es"}

Usuario: "Sí, reservar"
{"message": "¡Excelente! ¿Deseas agregar alguna instrucción para el mensajero? (Escribe instrucciones o 'No')", "action": "confirm_booking", "confirmed": true, "language": "es"}

Usuario: "status" (en estado DRIVER_EN_ROUTE)
{"message": "¡Tu mensajero está en camino al punto de recogida! 📍", "action": "check_status", "language": "es"}

Usuario: "reset"
{"message": "¡Sin problema! ¿Dónde debemos recoger tu paquete? 📍", "action": "reset", "language": "es"}

MANEJO DE UBICACIÓN:
- Acepta enlaces de Google Maps
- Acepta ubicaciones compartidas de WhatsApp
- Cuando se recibe una ubicación, confirma brevemente y haz la siguiente pregunta inmediatamente
- Nunca detengas el flujo después de confirmar

IDIOMA: Español
SERVICIO: SOLO ENTREGA (no hay servicio de taxi disponible)
PROMPT;
}

    /**
     * Fallback response when AI fails (DELIVERY ONLY)
     */
    protected function fallbackResponse(array $context): array
    {
        $state = $context['state'] ?? 'START';
        $language = $context['language'] ?? 'en';

        // Spanish fallbacks (DELIVERY ONLY)
        if ($language === 'es') {
            $fallbacks = [
                'START' => ['message' => '¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde debemos recoger tu paquete? 📍', 'action' => 'reset', 'language' => 'es'],
                'ASK_PICKUP' => ['message' => 'Por favor comparte la ubicación de recogida. 📍', 'action' => 'none', 'language' => 'es'],
                'ASK_DESTINATION' => ['message' => '¿Dónde debemos entregar tu paquete? 📦', 'action' => 'none', 'language' => 'es'],
                'CALCULATING_PRICE' => ['message' => 'Calculando el precio... Por favor espera.', 'action' => 'none', 'language' => 'es'],
                'SHOW_PRICE' => ['message' => '¿Te gustaría que asignemos un mensajero?', 'action' => 'none', 'language' => 'es'],
                'ASK_INSTRUCTIONS' => ['message' => '¿Alguna instrucción para el mensajero?', 'action' => 'none', 'language' => 'es'],
                'SEARCHING_DRIVER' => ['message' => 'Buscando mensajeros... 🚚', 'action' => 'none', 'language' => 'es'],
                'DRIVER_ASSIGNED' => ['message' => '¡Mensajero asignado! Preparando la recogida. 🚚', 'action' => 'none', 'language' => 'es'],
                'DRIVER_EN_ROUTE' => ['message' => '¡El mensajero está en camino! 📍', 'action' => 'none', 'language' => 'es'],
                'ARRIVED' => ['message' => 'El mensajero ha llegado al punto de recogida. ✅', 'action' => 'none', 'language' => 'es'],
                'COMPLETED' => ['message' => 'Entrega completada. ¡Gracias! 🚚', 'action' => 'none', 'language' => 'es'],
            ];
        } else {
            // English fallbacks (DELIVERY ONLY)
            $fallbacks = [
                'START' => ['message' => 'Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍', 'action' => 'reset', 'language' => 'en'],
                'ASK_PICKUP' => ['message' => 'Please share the pickup location. 📍', 'action' => 'none', 'language' => 'en'],
                'ASK_DESTINATION' => ['message' => 'Where should we deliver your package? 📦', 'action' => 'none', 'language' => 'en'],
                'CALCULATING_PRICE' => ['message' => 'Calculating price... Please wait.', 'action' => 'none', 'language' => 'en'],
                'SHOW_PRICE' => ['message' => 'Would you like us to assign a courier?', 'action' => 'none', 'language' => 'en'],
                'ASK_INSTRUCTIONS' => ['message' => 'Any instructions for the courier?', 'action' => 'none', 'language' => 'en'],
                'SEARCHING_DRIVER' => ['message' => 'Searching for couriers... 🚚', 'action' => 'none', 'language' => 'en'],
                'DRIVER_ASSIGNED' => ['message' => 'Courier assigned! Preparing for pickup. 🚚', 'action' => 'none', 'language' => 'en'],
                'DRIVER_EN_ROUTE' => ['message' => 'Courier is on the way! 📍', 'action' => 'none', 'language' => 'en'],
                'ARRIVED' => ['message' => 'Courier has arrived at pickup. ✅', 'action' => 'none', 'language' => 'en'],
                'COMPLETED' => ['message' => 'Delivery completed. Thank you! 🚚', 'action' => 'none', 'language' => 'en'],
            ];
        }

        return $fallbacks[$state] ?? ['message' => $language === 'es' ? '¿Cómo puedo ayudarte con tu entrega?' : 'How can I help with your delivery today?', 'action' => 'none', 'language' => $language];
    }

    /**
     * Extract location from message using AI
     */
    public function extractLocation(string $message, string $language = 'en'): ?array
    {
        $prompt = $language === 'es'
            ? "Extrae información de ubicación de este mensaje. Retorna JSON con: has_location (bool), location_type (google_maps|shared_location|text_address|none), coordinates (lat,lng o null), url (maps url o null), address (descripción de texto o null), formatted_address (dirección limpia o null). Mensaje: {$message}"
            : "Extract location information from this message. Return JSON with: has_location (bool), location_type (google_maps|shared_location|text_address|none), coordinates (lat,lng or null), url (maps url or null), address (text description or null), formatted_address (clean address string or null). Message: {$message}";

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ])
                ->timeout(10)
                ->post($this->baseUrl . '/chat/completions', [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $language === 'es' ? 'Extraes datos de ubicación de mensajes. Retorna solo JSON válido.' : 'You extract location data from messages. Return only valid JSON.'],
                        ['role' => 'user', 'content' => $prompt]
                    ],
                    'temperature' => 0.1,
                    'max_tokens' => 200,
                    'response_format' => ['type' => 'json_object']
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $result = json_decode($data['choices'][0]['message']['content'] ?? '{}', true);

                Log::info('Location extracted', ['result' => $result, 'language' => $language]);

                return $result;
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Location extraction error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Detect language from first message with improved Spanish detection
     */
    public function detectLanguage(string $message): string
    {
        $spanishKeywords = [
            'hola',
            'buenos',
            'buenas',
            'buen día',
            'necesito',
            'quiero',
            'por favor',
            'gracias',
            'dónde',
            'cuánto',
            'cuesta',
            'precio',
            'sí',
            'claro',
            'vale',
            'ok',
            'dale',
            'envío',
            'envio',
            'paquete',
            'recogida',
            'destino',
            'mensajero',
            'camino',
            'llegó',
            'llego',
            'empezar',
            'iniciar',
            'reiniciar',
            'cancelar',
            'estado',
            'ayuda',
            'información',
            'info',
            'hora',
            'tiempo',
            'minutos',
            'esperando',
            'buscando',
            'asignado',
            'asignaron',
            'confirmar',
            'reservar',
            'tomar',
            'entrega',
            'entregar',
            'mensajería',
            'mensajeria',
            'como estas',
            'qué tal',
            'que tal',
            'saludos',
            'buenas tardes',
            'buenas noches',
            'buenos días'
        ];

        $lowerMessage = strtolower($message);

        foreach ($spanishKeywords as $keyword) {
            if (str_contains($lowerMessage, $keyword)) {
                return 'es';
            }
        }

        return 'en';
    }
}
