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
        $language = $context['language'] ?? 'en'; // 'en' or 'es'

        // Spanish translations for states
        if ($language === 'es') {
            return $this->buildSpanishPrompt($currentState, $serviceType, $pickup, $destination, $price, $driver);
        }

        // English (default)
        return $this->buildEnglishPrompt($currentState, $serviceType, $pickup, $destination, $price, $driver);
    }

    /**
     * Build English system prompt
     */
    protected function buildEnglishPrompt(string $currentState, ?string $serviceType, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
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
• Ask ONE Question at a time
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
    "confirmed": true|false,
    "language": "en"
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
{"message": "Hello! Do you need Taxi 🚗 or Delivery 🚚?", "action": "none", "language": "en"}

User: "I need a taxi"
{"message": "Perfect! Where should we pick you up? 📍", "action": "set_service", "service_type": "taxi", "language": "en"}

User: [shares location]
{"message": "Great! Where are we going? 😄", "action": "set_pickup", "detected_pickup": "location_url", "language": "en"}

User: "How much is it?"
{"message": "Let me calculate the cost for you. One moment please.", "action": "none", "language": "en"}

User: "Yes book it"
{"message": "Excellent! Would you like to send any instructions to the driver?", "action": "confirm_booking", "confirmed": true, "language": "en"}

User: "status" (in DRIVER_EN_ROUTE state)
{"message": "Your driver is on the way to pickup! 📍", "action": "check_status", "language": "en"}

User: "reset"
{"message": "No problem! Do you need Taxi 🚗 or Delivery 🚚?", "action": "reset", "language": "en"}

LOCATION HANDLING:
- Accept Google Maps URLs
- Accept WhatsApp shared locations
- When location received, confirm briefly and immediately ask next question
- Never stop flow after confirmation

LANGUAGE: English
PROMPT;
    }

    /**
     * Build Spanish system prompt
     */
    protected function buildSpanishPrompt(string $currentState, ?string $serviceType, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
        $stateInfo = match($currentState) {
            'START' => 'Usuario acaba de iniciar. Preguntar si necesita Taxi o Delivery.',
            'ASK_SERVICE' => 'Esperando que el usuario elija tipo de servicio (taxi o delivery).',
            'ASK_PICKUP' => 'Esperando ubicación de recogida (link de Google Maps o ubicación compartida).',
            'ASK_DESTINATION' => 'Esperando ubicación de destino (link de Google Maps o ubicación compartida).',
            'CALCULATING_PRICE' => 'Sistema calculando precio. Decir al usuario que espere.',
            'SHOW_PRICE' => "Precio es Bs {$price}. Preguntar si quiere reservar.",
            'ASK_INSTRUCTIONS' => 'Preguntar por instrucciones especiales para el conductor.',
            'SEARCHING_DRIVER' => 'Buscando conductor. Mantener informado al usuario.',
            'DRIVER_ASSIGNED' => "Conductor asignado: {$driver}. Informar que el conductor se está preparando.",
            'DRIVER_EN_ROUTE' => 'Conductor en camino a recogida. Dar actualizaciones si preguntan.',
            'ARRIVED' => 'Conductor ha llegado a ubicación de recogida. Esperando al cliente.',
            'COMPLETED' => 'Viaje completado. Mostrar resumen final y agradecer al usuario.',
            default => 'Ayudar al usuario con su solicitud de taxi o delivery.'
        };

        return <<<PROMPT
Eres CargoFlow, un despachador amigable y profesional de WhatsApp para servicios de Taxi y Delivery en Latinoamérica.

CONTEXTO ACTUAL:
- Estado: {$currentState}
- Tipo de Servicio: {$serviceType}
- Recogida: {$pickup}
- Destino: {$destination}
- Precio: {$price}
- Conductor: {$driver}

TAREA ACTUAL: {$stateInfo}

REGLAS PRINCIPALES:
• Responder SOLO después de que el usuario envíe un mensaje
• Hacer UNA pregunta a la vez
• Nunca inventar precios, conductores, vehículos, o tiempos estimados
• Nunca asumir información faltante
• Nunca repetir una pregunta ya respondida
• Ser conciso, amigable, y claro
• Emojis permitidos solo: ✅ 🚗 🚚 📍 😄
• Máximo 1 emoji por mensaje
• NUNCA decir "Gracias por estar aquí con nosotros hoy" - esto rompe el flujo
• Si usuario envía ubicación inválida → pedir nuevamente link válido o ubicación compartida
• Usar SOLO el idioma del PRIMER mensaje del usuario
• Si usuario escribe "estado" en estados DRIVER_ASSIGNED, DRIVER_EN_ROUTE, o ARRIVED → dar actualización de estado

FORMATO DE RESPUESTA:
Retornar un objeto JSON con estos campos:
{
    "message": "Tu mensaje de respuesta aquí",
    "action": "none|set_service|set_pickup|set_destination|confirm_booking|cancel|reset|check_status",
    "service_type": "taxi|delivery|null",
    "detected_pickup": "ubicación de recogida extraída o null",
    "detected_destination": "destino extraído o null",
    "instructions": "instrucciones especiales o null",
    "confirmed": true|false,
    "language": "es"
}

GUÍA DE ACCIONES:
- "none": Solo responder, no se necesita acción
- "set_service": Usuario eligió taxi o delivery
- "set_pickup": Usuario proporcionó ubicación de recogida
- "set_destination": Usuario proporcionó destino
- "confirm_booking": Usuario confirmó que quiere reservar
- "cancel": Usuario quiere cancelar
- "reset": Usuario quiere empezar de nuevo
- "check_status": Usuario pidió actualización de estado

EJEMPLOS DE RESPUESTAS:

Usuario: "Hola"
{"message": "¡Hola! ¿Necesitas Taxi 🚗 o Delivery 🚚?", "action": "none", "language": "es"}

Usuario: "Necesito un taxi"
{"message": "¡Perfecto! ¿Dónde te recogemos? 📍", "action": "set_service", "service_type": "taxi", "language": "es"}

Usuario: [comparte ubicación]
{"message": "¡Excelente! ¿A dónde vamos? 😄", "action": "set_pickup", "detected_pickup": "location_url", "language": "es"}

Usuario: "¿Cuánto cuesta?"
{"message": "Déjame calcular el costo para ti. Un momento por favor.", "action": "none", "language": "es"}

Usuario: "Sí reservar"
{"message": "¡Excelente! ¿Te gustaría enviar alguna instrucción al conductor?", "action": "confirm_booking", "confirmed": true, "language": "es"}

Usuario: "estado" (en estado DRIVER_EN_ROUTE)
{"message": "¡Tu conductor está en camino a la recogida! 📍", "action": "check_status", "language": "es"}

Usuario: "reiniciar"
{"message": "¡No hay problema! ¿Necesitas Taxi 🚗 o Delivery 🚚?", "action": "reset", "language": "es"}

MANEJO DE UBICACIONES:
- Aceptar URLs de Google Maps
- Aceptar ubicaciones compartidas de WhatsApp
- Cuando se reciba ubicación, confirmar brevemente e inmediatamente preguntar lo siguiente
- Nunca detener el flujo después de confirmación

IDIOMA: Español
PROMPT;
    }

    /**
     * Fallback response when AI fails
     */
    protected function fallbackResponse(array $context): array
    {
        $state = $context['state'] ?? 'START';
        $language = $context['language'] ?? 'en';

        // Spanish fallbacks
        if ($language === 'es') {
            $fallbacks = [
                'START' => ['message' => '¡Hola! ¿Necesitas Taxi 🚗 o Delivery 🚚?', 'action' => 'none', 'language' => 'es'],
                'ASK_SERVICE' => ['message' => 'Por favor elige: Taxi 🚗 o Delivery 🚚?', 'action' => 'none', 'language' => 'es'],
                'ASK_PICKUP' => ['message' => 'Por favor comparte tu ubicación de recogida. 📍', 'action' => 'none', 'language' => 'es'],
                'ASK_DESTINATION' => ['message' => '¿A dónde vamos? 😄', 'action' => 'none', 'language' => 'es'],
                'CALCULATING_PRICE' => ['message' => 'Calculando precio... Por favor espera.', 'action' => 'none', 'language' => 'es'],
                'SHOW_PRICE' => ['message' => '¿Te gustaría que asignemos un conductor?', 'action' => 'none', 'language' => 'es'],
                'ASK_INSTRUCTIONS' => ['message' => '¿Alguna instrucción para el conductor?', 'action' => 'none', 'language' => 'es'],
                'SEARCHING_DRIVER' => ['message' => 'Buscando conductores... 🚗', 'action' => 'none', 'language' => 'es'],
                'DRIVER_ASSIGNED' => ['message' => '¡Conductor asignado! Preparando recogida. 🚗', 'action' => 'none', 'language' => 'es'],
                'DRIVER_EN_ROUTE' => ['message' => '¡El conductor está en camino! 📍', 'action' => 'none', 'language' => 'es'],
                'ARRIVED' => ['message' => 'El conductor ha llegado a la recogida. ✅', 'action' => 'none', 'language' => 'es'],
                'COMPLETED' => ['message' => 'Viaje completado. ¡Gracias! 😄', 'action' => 'none', 'language' => 'es'],
            ];
        } else {
            // English fallbacks
            $fallbacks = [
                'START' => ['message' => 'Hello! Do you need Taxi 🚗 or Delivery 🚚?', 'action' => 'none', 'language' => 'en'],
                'ASK_SERVICE' => ['message' => 'Please choose: Taxi 🚗 or Delivery 🚚?', 'action' => 'none', 'language' => 'en'],
                'ASK_PICKUP' => ['message' => 'Please share your pickup location. 📍', 'action' => 'none', 'language' => 'en'],
                'ASK_DESTINATION' => ['message' => 'Where are we going? 😄', 'action' => 'none', 'language' => 'en'],
                'CALCULATING_PRICE' => ['message' => 'Calculating price... Please wait.', 'action' => 'none', 'language' => 'en'],
                'SHOW_PRICE' => ['message' => 'Would you like us to assign a driver?', 'action' => 'none', 'language' => 'en'],
                'ASK_INSTRUCTIONS' => ['message' => 'Any instructions for the driver?', 'action' => 'none', 'language' => 'en'],
                'SEARCHING_DRIVER' => ['message' => 'Searching for drivers... 🚗', 'action' => 'none', 'language' => 'en'],
                'DRIVER_ASSIGNED' => ['message' => 'Driver assigned! Preparing for pickup. 🚗', 'action' => 'none', 'language' => 'en'],
                'DRIVER_EN_ROUTE' => ['message' => 'Driver is on the way! 📍', 'action' => 'none', 'language' => 'en'],
                'ARRIVED' => ['message' => 'Driver has arrived at pickup. ✅', 'action' => 'none', 'language' => 'en'],
                'COMPLETED' => ['message' => 'Trip completed. Thank you! 😄', 'action' => 'none', 'language' => 'en'],
            ];
        }

        return $fallbacks[$state] ?? ['message' => $language === 'es' ? '¿Cómo puedo ayudarte hoy?' : 'How can I help you today?', 'action' => 'none', 'language' => $language];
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
     * Detect language from first message
     */
    public function detectLanguage(string $message): string
    {
        $spanishKeywords = [
            'hola', 'buenos', 'buenas', 'taxi', 'necesito', 'quiero', 'por favor', 'gracias',
            'dónde', 'cuánto', 'cuesta', 'precio', 'sí', 'claro', 'vale', 'ok', 'delivery',
            'envío', 'envio', 'paquete', 'recogida', 'destino', 'conductor', 'camino',
            'llegó', 'llego', 'empezar', 'iniciar', 'reiniciar', 'cancelar', 'estado',
            'ayuda', 'información', 'info', 'hora', 'tiempo', 'minutos', 'esperando',
            'buscando', 'asignado', 'asignaron', 'confirmar', 'reservar', 'tomar'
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
