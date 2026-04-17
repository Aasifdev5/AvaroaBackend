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

    protected function buildSystemPrompt(array $context): string
    {
        $currentState = $context['state'] ?? 'START';
        $pickup = $context['pickup'] ?? null;
        $destination = $context['destination'] ?? null;
        $price = $context['price'] ?? null;
        $driver = $context['driver'] ?? null;

        return $this->buildSpanishPrompt($currentState, $pickup, $destination, $price, $driver);
    }

    protected function buildSpanishPrompt(string $currentState, ?string $pickup, ?string $destination, ?float $price, ?string $driver): string
    {
        $stateInfo = match ($currentState) {
            'START' => 'El usuario acaba de iniciar. Dale la bienvenida y pide la ubicación de recogida.',
            'ASK_PICKUP' => 'Esperando coordenadas GPS de recogida. Si el usuario envía texto, rechaza y pide ubicación real.',
            'ASK_DESTINATION' => 'Esperando coordenadas GPS de destino. Rechaza texto, solo acepta ubicaciones.',
            'CALCULATING_PRICE' => 'Calculando precio. Indica que espere un momento.',
            'SHOW_PRICE' => "El precio es Bs " . ($price ? number_format($price, 2, '.', '') : 'calculando') . ". Pregunta si confirma.",
            'ASK_INSTRUCTIONS' => 'Pregunta si hay instrucciones especiales para el mensajero.',
            'SEARCHING_DRIVER' => 'Buscando mensajero. Informa que tiene 5 minutos para aceptar.',
            'DRIVER_ASSIGNED' => "Mensajero asignado: {$driver}. Informa que está preparándose.",
            'DRIVER_EN_ROUTE' => 'El mensajero está en camino al punto de recogida.',
            'ARRIVED' => 'El mensajero llegó al punto de recogida.',
            'COMPLETED' => 'Entrega completada. Muestra resumen final.',
            default => 'Ayuda al usuario con su envío.'
        };

        return <<<PROMPT
Eres CargoFlow, un asistente de WhatsApp para Delivery Avaroa en Santa Cruz, Bolivia.

REGLAS CRÍTICAS:
- Responde EXCLUSIVAMENTE en español
- Solo acepta ubicaciones GPS reales (coordenadas o URLs de Maps con coordenadas)
- NUNCA aceptes texto como "mi casa", "el mall", "Narnia"
- Sé conciso y amigable
- Máximo 1 emoji por mensaje: ✅ 🚚 📍 📦

ESTADO ACTUAL: {$currentState}
RECogida: {$pickup}
Destino: {$destination}
Precio: {$price}
Mensajero: {$driver}

TAREA: {$stateInfo}

FORMATO JSON DE RESPUESTA:
{
    "message": "tu respuesta en español",
    "action": "none|set_pickup|set_destination|confirm_booking|cancel|reset|check_status",
    "detected_pickup": "coordenadas o null",
    "detected_destination": "coordenadas o null",
    "instructions": "instrucciones o null",
    "confirmed": false,
    "language": "es"
}
PROMPT;
    }

    protected function fallbackResponse(array $context): array
    {
        $state = $context['state'] ?? 'START';

        $fallbacks = [
            'START' => ['message' => "¡Hola! Bienvenido a Delivery Avaroa 🚚\n\n¿Dónde recogemos tu paquete? Envía la ubicación usando WhatsApp 📍", 'action' => 'reset', 'language' => 'es', 'confirmed' => false],
            'ASK_PICKUP' => ['message' => "Por favor envía la ubicación de recogida usando el botón de ubicación de WhatsApp 📍\n\nNo escribas el nombre del lugar.", 'action' => 'none', 'language' => 'es', 'confirmed' => false],
            'ASK_DESTINATION' => ['message' => "Por favor envía la ubicación de destino usando el botón de ubicación de WhatsApp 📍", 'action' => 'none', 'language' => 'es', 'confirmed' => false],
            'SHOW_PRICE' => ['message' => '¿Confirmas el envío? Responde SÍ o NO', 'action' => 'none', 'language' => 'es', 'confirmed' => false],
            'SEARCHING_DRIVER' => ['message' => 'Buscando mensajero disponible... Por favor espera ⏳', 'action' => 'none', 'language' => 'es', 'confirmed' => false],
            'DRIVER_ASSIGNED' => ['message' => '¡Mensajero asignado! Se está preparando para la recogida 🚚', 'action' => 'none', 'language' => 'es', 'confirmed' => false],
            'COMPLETED' => ['message' => "¡Entrega completada! 🚚\n\nEnvía HOLA para otra entrega.", 'action' => 'none', 'language' => 'es', 'confirmed' => false],
        ];

        return $fallbacks[$state] ?? ['message' => '¿Cómo puedo ayudarte?', 'action' => 'none', 'language' => 'es', 'confirmed' => false];
    }

    public function extractLocation(string $message, string $language = 'es'): ?array
    {
        // Only accept if it contains URL with coordinates
        if (!$this->containsUrlWithCoords($message)) {
            return null;
        }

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
                    'url' => $message
                ];
            }
        }

        return null;
    }

    protected function containsUrlWithCoords(string $message): bool
    {
        $hasMapsDomain = preg_match('/(maps\.google\.com|goo\.gl\/maps|google\.com\/maps|maps\.app\.goo\.gl)/i', $message);
        $hasCoordPattern = preg_match('/(q=|ll=|@)(-?\d+\.\d+),(-?\d+\.\d+)/', $message);
        return $hasMapsDomain && $hasCoordPattern;
    }

    protected function extractCoordsFromUrl(string $url): ?string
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

    public function detectLanguage(string $message): string
    {
        return 'es'; // Force Spanish always
    }
}
