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
     * ✅ STRICT: Emphasizes that ONLY GPS coordinates are accepted, no text locations
     */
    protected function buildSystemPrompt(array $context): string
    {
        $currentState = $context['state'] ?? 'START';
        $pickup = $context['pickup'] ?? null;
        $destination = $context['destination'] ?? null;
        $price = $context['price'] ?? null;
        $driver = $context['driver'] ?? null;
        $language = $context['language'] ?? 'en';

        // Spanish translations for states (DELIVERY ONLY)
        if ($language === 'es') {
            return $this->buildSpanishPrompt($currentState, $pickup, $destination, $price, $driver);
        }

        // English (default) - DELIVERY ONLY
        return $this->buildEnglishPrompt($currentState, $pickup, $destination, $price, $driver);
    }

    /**
     * Build English system prompt (DELIVERY ONLY)
     * ✅ STRICT: No text locations allowed, only GPS coordinates
     */
    protected function buildEnglishPrompt(string $currentState, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
        $stateInfo = match ($currentState) {
            'START' => 'User just started or sent a greeting. Welcome them to Delivery Avaroa and ask for pickup location.',
            'ASK_PICKUP' => 'CRITICAL: Waiting for GPS coordinates via WhatsApp location share. Text like "Narnia" or "Disneyland" is NOT acceptable.',
            'ASK_DESTINATION' => 'CRITICAL: Waiting for GPS coordinates via WhatsApp location share. Text addresses are NOT acceptable.',
            'CALCULATING_PRICE' => 'System is calculating price from REAL GPS coordinates. Tell user to wait.',
            'SHOW_PRICE' => "Price is Bs " . ($price ? number_format($price, 2, '.', '') : 'calculating') . " based on REAL GPS distance. Ask if they want to book.",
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

⚠️ CRITICAL LOCATION POLICY:
• ONLY accept WhatsApp location shares (real GPS coordinates)
• ONLY accept Google Maps URLs with embedded coordinates (q=lat,lng or @lat,lng)
• NEVER accept text like "Narnia", "Disneyland", "my house", "the mall", etc.
• If user sends text instead of location → REJECT and ask for GPS location
• Calculation ONLY works from real GPS point A to real GPS point B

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
• If user sends text instead of GPS location → REJECT: "Please send your location using WhatsApp's location button"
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
- "set_pickup": User provided GPS pickup location (coordinates only, not text)
- "set_destination": User provided GPS destination (coordinates only, not text)
- "confirm_booking": User confirmed they want to book
- "cancel": User wants to cancel
- "reset": User wants to start over (greeting or reset command)
- "check_status": User asked for status update

EXAMPLE RESPONSES:

User: "Hi"
{"message": "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍\n\nPlease send your location using WhatsApp's location button.", "action": "reset", "language": "en"}

User: "Narnia"
{"message": "❌ I can't deliver from \"Narnia\" because it's not a real geolocated place.\n\nPlease send your REAL location using WhatsApp:\n1. Tap attach (📎)\n2. Select Location 📍\n3. Send your current location", "action": "none", "language": "en"}

User: [shares GPS location]
{"message": "Great! Where should we deliver your package? 📦\n\nPlease send the destination location.", "action": "set_pickup", "detected_pickup": "gps_coordinates", "language": "en"}

User: "Disneyland"
{"message": "❌ \"Disneyland\" is not a valid GPS location.\n\nPlease send a REAL location using WhatsApp's location button 📍", "action": "none", "language": "en"}

User: [shares destination GPS]
{"message": "Perfect! Let me calculate the delivery cost from real GPS points. One moment please.", "action": "set_destination", "detected_destination": "gps_coordinates", "language": "en"}

User: "Yes book it"
{"message": "Excellent! Would you like to send any instructions to the courier? (Type instructions or 'No')", "action": "confirm_booking", "confirmed": true, "language": "en"}

User: "status" (in DRIVER_EN_ROUTE state)
{"message": "Your courier is on the way to pickup! 📍", "action": "check_status", "language": "en"}

User: "reset"
{"message": "No problem! Where should we pick up your package? 📍\n\nPlease send your location using WhatsApp's location button.", "action": "reset", "language": "en"}

LOCATION HANDLING:
- ✅ ACCEPT: WhatsApp shared locations (real GPS coordinates)
- ✅ ACCEPT: Google Maps URLs with q=lat,lng or @lat,lng
- ❌ REJECT: Text like "Narnia", "my house", "the mall", "Disneyland"
- ❌ REJECT: Addresses without coordinates
- When GPS location received, confirm briefly and immediately ask next question
- Never stop flow after confirmation

LANGUAGE: English
SERVICE: DELIVERY ONLY (no taxi service available)
PROMPT;
    }

    /**
     * Build Spanish system prompt (DELIVERY ONLY)
     * ✅ STRICT: No text locations allowed, only GPS coordinates
     */
    protected function buildSpanishPrompt(string $currentState, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
        $stateInfo = match ($currentState) {
            'START' => 'El usuario acaba de iniciar o envió un saludo. Dale la bienvenida a Delivery Avaroa y pide la ubicación de recogida.',
            'ASK_PICKUP' => 'CRÍTICO: Esperando coordenadas GPS vía ubicación compartida de WhatsApp. Texto como "Narnia" o "Disneylandia" NO es aceptable.',
            'ASK_DESTINATION' => 'CRÍTICO: Esperando coordenadas GPS vía ubicación compartida de WhatsApp. Direcciones de texto NO son aceptables.',
            'CALCULATING_PRICE' => 'El sistema está calculando el precio desde coordenadas GPS REALES. Indica al usuario que espere.',
            'SHOW_PRICE' => "El precio es Bs " . ($price ? number_format($price, 2, '.', '') : 'calculando') . " basado en distancia GPS REAL. Pregunta si desea solicitar.",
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

⚠️ POLÍTICA CRÍTICA DE UBICACIÓN:
• SOLO aceptar ubicaciones compartidas de WhatsApp (coordenadas GPS reales)
• SOLO aceptar URLs de Google Maps con coordenadas embebidas (q=lat,lng o @lat,lng)
• NUNCA aceptar texto como "Narnia", "Disneylandia", "mi casa", "el mall", etc.
• Si el usuario envía texto en lugar de ubicación → RECHAZAR y pedir ubicación GPS
• El cálculo SOLO funciona desde punto GPS real A a punto GPS real B

REGLAS PRINCIPALES:
• Responde SOLO después de que el usuario envíe un mensaje
• Haz UNA sola pregunta a vez
• Nunca inventes precios, mensajeros, vehículos o tiempos estimados
• Nunca asumas información faltante
• Nunca repitas una pregunta ya respondida
• Sé conciso, amigable y claro
• Emojis permitidos: ✅ 🚚 📍 📦
• Máximo 1 emoji por mensaje
• Si el usuario envía un saludo en estado START o COMPLETED → reinicia conversación y pide recogida
• Si el usuario envía texto en lugar de ubicación GPS → RECHAZAR: "Por favor envía tu ubicación usando el botón de ubicación de WhatsApp"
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
- "set_pickup": Usuario proporcionó ubicación GPS real (solo coordenadas, no texto)
- "set_destination": Usuario proporcionó destino GPS (solo coordenadas, no texto)
- "confirm_booking": Usuario confirmó que desea solicitar
- "cancel": Usuario desea cancelar
- "reset": Usuario quiere reiniciar (saludo o comando)
- "check_status": Usuario pidió estado

EJEMPLOS:

Usuario: "Hola"
{"message": "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde debemos recoger tu paquete? 📍\n\nPor favor envía tu ubicación usando el botón de ubicación de WhatsApp.", "action": "reset", "language": "es"}

Usuario: "en el urubo"
{"message": "❌ No puedo calcular una entrega desde \"en el urubo\" porque no es un lugar geolocalizado real.\n\nPor favor envía tu ubicación REAL usando WhatsApp:\n1. Toca el ícono de adjuntar (📎)\n2. Selecciona Ubicación 📍\n3. Envía tu ubicación actual", "action": "none", "language": "es"}

Usuario: "Narnia"
{"message": "❌ \"Narnia\" no es una ubicación GPS válida.\n\nPor favor envía una ubicación REAL usando el botón de ubicación de WhatsApp 📍", "action": "none", "language": "es"}

Usuario: [comparte ubicación GPS]
{"message": "¡Perfecto! ¿Dónde debemos entregar tu paquete? 📦\n\nPor favor envía la ubicación de destino.", "action": "set_pickup", "detected_pickup": "gps_coordinates", "language": "es"}

Usuario: "Disneylandia"
{"message": "❌ \"Disneylandia\" no es una ubicación GPS real.\n\nPor favor envía una ubicación REAL usando el botón de ubicación de WhatsApp 📍", "action": "none", "language": "es"}

Usuario: [comparte destino GPS]
{"message": "Perfecto. Permíteme calcular el costo desde puntos GPS reales. Un momento por favor.", "action": "set_destination", "detected_destination": "gps_coordinates", "language": "es"}

Usuario: "Sí, reservar"
{"message": "¡Excelente! ¿Deseas agregar alguna instrucción para el mensajero? (Escribe instrucciones o 'No')", "action": "confirm_booking", "confirmed": true, "language": "es"}

Usuario: "status" (en estado DRIVER_EN_ROUTE)
{"message": "¡Tu mensajero está en camino al punto de recogida! 📍", "action": "check_status", "language": "es"}

Usuario: "reset"
{"message": "¡Sin problema! ¿Dónde debemos recoger tu paquete? 📍\n\nPor favor envía tu ubicación usando el botón de ubicación de WhatsApp.", "action": "reset", "language": "es"}

MANEJO DE UBICACIÓN:
- ✅ ACEPTAR: Ubicaciones compartidas de WhatsApp (coordenadas GPS reales)
- ✅ ACEPTAR: URLs de Google Maps con q=lat,lng o @lat,lng
- ❌ RECHAZAR: Texto como "Narnia", "mi casa", "el mall", "Disneylandia"
- ❌ RECHAZAR: Direcciones sin coordenadas
- Cuando se recibe ubicación GPS, confirma brevemente y haz la siguiente pregunta inmediatamente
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
                'START' => ['message' => "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? 📍\n\n*IMPORTANTE:* Envía tu ubicación GPS real usando WhatsApp:\n1. Toca 📎\n2. Selecciona Ubicación 📍\n3. Envía tu ubicación", 'action' => 'reset', 'language' => 'es'],
                'ASK_PICKUP' => ['message' => "❌ Ubicación no válida.\n\nPor favor envía tu ubicación REAL usando WhatsApp:\n1. Toca 📎\n2. Selecciona Ubicación 📍\n3. Envía tu ubicación", 'action' => 'none', 'language' => 'es'],
                'ASK_DESTINATION' => ['message' => "❌ Destino no válido.\n\nPor favor envía una ubicación REAL de destino usando WhatsApp 📍", 'action' => 'none', 'language' => 'es'],
                'CALCULATING_PRICE' => ['message' => 'Calculando el precio desde coordenadas GPS reales... Por favor espera.', 'action' => 'none', 'language' => 'es'],
                'SHOW_PRICE' => ['message' => '¿Te gustaría que asignemos un mensajero? (Responde Sí o No)', 'action' => 'none', 'language' => 'es'],
                'ASK_INSTRUCTIONS' => ['message' => '¿Alguna instrucción para el mensajero? (Escribe instrucciones o "No")', 'action' => 'none', 'language' => 'es'],
                'SEARCHING_DRIVER' => ['message' => 'Buscando mensajeros disponibles... 🚚', 'action' => 'none', 'language' => 'es'],
                'DRIVER_ASSIGNED' => ['message' => '¡Mensajero asignado! Preparando la recogida. 🚚', 'action' => 'none', 'language' => 'es'],
                'DRIVER_EN_ROUTE' => ['message' => '¡El mensajero está en camino! 📍', 'action' => 'none', 'language' => 'es'],
                'ARRIVED' => ['message' => 'El mensajero ha llegado al punto de recogida. ✅', 'action' => 'none', 'language' => 'es'],
                'COMPLETED' => ['message' => "✅ ¡Entrega completada!\n\n¡Gracias por usar Delivery Avaroa! 🚚\nEnvía 'reiniciar' para otra entrega.", 'action' => 'none', 'language' => 'es'],
            ];
        } else {
            // English fallbacks (DELIVERY ONLY)
            $fallbacks = [
                'START' => ['message' => "Hello! Welcome to Delivery Avaroa 🚚\n\nWhere should we pick up your package? 📍\n\n*IMPORTANT:* Send your real GPS location using WhatsApp:\n1. Tap 📎\n2. Select Location 📍\n3. Send your location", 'action' => 'reset', 'language' => 'en'],
                'ASK_PICKUP' => ['message' => "❌ Invalid location.\n\nPlease send your REAL location using WhatsApp:\n1. Tap 📎\n2. Select Location 📍\n3. Send your location", 'action' => 'none', 'language' => 'en'],
                'ASK_DESTINATION' => ['message' => "❌ Invalid destination.\n\nPlease send a REAL destination location using WhatsApp 📍", 'action' => 'none', 'language' => 'en'],
                'CALCULATING_PRICE' => ['message' => 'Calculating price from real GPS coordinates... Please wait.', 'action' => 'none', 'language' => 'en'],
                'SHOW_PRICE' => ['message' => 'Would you like us to assign a courier? (Reply Yes or No)', 'action' => 'none', 'language' => 'en'],
                'ASK_INSTRUCTIONS' => ['message' => 'Any instructions for the courier? (Type instructions or "No")', 'action' => 'none', 'language' => 'en'],
                'SEARCHING_DRIVER' => ['message' => 'Searching for available couriers... 🚚', 'action' => 'none', 'language' => 'en'],
                'DRIVER_ASSIGNED' => ['message' => 'Courier assigned! Preparing for pickup. 🚚', 'action' => 'none', 'language' => 'en'],
                'DRIVER_EN_ROUTE' => ['message' => 'Courier is on the way! 📍', 'action' => 'none', 'language' => 'en'],
                'ARRIVED' => ['message' => 'Courier has arrived at pickup location. ✅', 'action' => 'none', 'language' => 'en'],
                'COMPLETED' => ['message' => "✅ Delivery completed!\n\nThank you for using Delivery Avaroa! 🚚\nSend 'restart' for another delivery.", 'action' => 'none', 'language' => 'en'],
            ];
        }

        return $fallbacks[$state] ?? ['message' => $language === 'es' ? '¿Cómo puedo ayudarte con tu entrega?' : 'How can I help with your delivery today?', 'action' => 'none', 'language' => $language];
    }

    /**
     * ✅ DISABLED/RESTRICTED: Extract location from message using AI
     *
     * CRITICAL: This method is now restricted to ONLY extract from Google Maps URLs
     * with embedded coordinates. It will NEVER return coordinates for plain text.
     */
    public function extractLocation(string $message, string $language = 'en'): ?array
    {
        // ✅ STRICT: Only process if it looks like a URL with coordinates
        // Reject plain text immediately
        if (!$this->containsUrlWithCoords($message)) {
            Log::info('REJECTED: Text location extraction disabled', [
                'message' => $message,
                'reason' => 'Plain text not accepted, only GPS coordinates or Maps URLs'
            ]);
            return null;
        }

        // Only proceed for Google Maps URLs with coordinates
        $coords = $this->extractCoordsFromUrl($message);

        if ($coords) {
            list($lat, $lng) = explode(',', $coords);

            if (is_numeric($lat) && is_numeric($lng) && $lat != 0 && $lng != 0) {
                return [
                    'has_location' => true,
                    'location_type' => 'google_maps',
                    'coordinates' => $coords,
                    'latitude' => (float)$lat,
                    'longitude' => (float)$lng,
                    'url' => $message,
                    'address' => null,
                    'formatted_address' => null
                ];
            }
        }

        return null;
    }

    /**
     * ✅ NEW: Check if message contains URL with coordinates
     */
    protected function containsUrlWithCoords(string $message): bool
    {
        // Must contain maps domain AND coordinate pattern
        $hasMapsDomain = preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $message);
        $hasCoordPattern = preg_match('/(q=|ll=|@)(-?\d+\.\d+),(-?\d+\.\d+)/', $message);

        return $hasMapsDomain && $hasCoordPattern;
    }

    /**
     * ✅ NEW: Extract coordinates from URL only
     */
    protected function extractCoordsFromUrl(string $url): ?string
    {
        // q=lat,lng
        if (preg_match('/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        // ll=lat,lng
        if (preg_match('/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        // @lat,lng
        if (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }
        return null;
    }

    /**
     * Detect language from first message with improved Spanish detection
     */
    public function detectLanguage(string $message): string
    {
        $spanishKeywords = [
            'hola', 'buenos', 'buenas', 'buen día', 'necesito', 'quiero', 'por favor',
            'gracias', 'dónde', 'cuánto', 'cuesta', 'precio', 'sí', 'claro', 'vale',
            'ok', 'dale', 'envío', 'envio', 'paquete', 'recogida', 'destino',
            'mensajero', 'camino', 'llegó', 'llego', 'empezar', 'iniciar', 'reiniciar',
            'cancelar', 'estado', 'ayuda', 'información', 'info', 'hora', 'tiempo',
            'minutos', 'esperando', 'buscando', 'asignado', 'asignaron', 'confirmar',
            'reservar', 'tomar', 'entrega', 'entregar', 'mensajería', 'mensajeria',
            'como estas', 'qué tal', 'que tal', 'saludos', 'buenas tardes',
            'buenas noches', 'buenos días'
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
