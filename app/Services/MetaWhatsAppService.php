<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class MetaWhatsAppService
{
    protected ?string $accessToken = null;
    protected ?string $phoneNumberId = null;
    protected string $apiVersion = 'v22.0';
    protected bool $configured = false;

    public function __construct()
    {
        $this->accessToken = config('services.meta.whatsapp.access_token');
        $this->phoneNumberId = config('services.meta.whatsapp.phone_number_id');
        $this->apiVersion = config('services.meta.whatsapp.api_version', 'v22.0');

        if (!empty($this->accessToken) && !empty($this->phoneNumberId)) {
            $this->configured = true;
        } else {
            Log::error('Meta WhatsApp not configured', [
                'has_token' => !empty($this->accessToken),
                'has_phone_id' => !empty($this->phoneNumberId)
            ]);
        }
    }

    /**
     * Send regular text message (requires 24h window)
     */
    public function sendMessage(string $phoneNumber, string $message): bool
    {
        if (!$this->configured) {
            Log::error('Meta WhatsApp not configured');
            return false;
        }

        try {
            $phoneNumber = $this->formatPhoneNumber($phoneNumber);

            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $phoneNumber,
                'type' => 'text',
                'text' => ['body' => $message]
            ];

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages", $payload);

            if ($response->successful()) {
                $data = $response->json();

                if (isset($data['messages'][0]['id'])) {
                    Log::info('Message sent successfully', [
                        'phone' => $phoneNumber,
                        'wamid' => $data['messages'][0]['id']
                    ]);
                    $this->cacheSentMessage($phoneNumber, $message);
                    return true;
                }
            }

            Log::error('Failed to send message', [
                'phone' => $phoneNumber,
                'response' => $response->body(),
                'status' => $response->status()
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('Message send exception', [
                'error' => $e->getMessage(),
                'phone' => $phoneNumber
            ]);
            return false;
        }
    }

    /**
     * Send template message (for outside 24h window)
     */
    public function sendTemplateMessage(string $phoneNumber, string $templateName, array $parameters = []): bool
    {
        if (!$this->configured) {
            Log::error('Meta WhatsApp not configured');
            return false;
        }

        try {
            $phoneNumber = $this->formatPhoneNumber($phoneNumber);

            // Build template parameters in Meta API format
            $templateParams = [];
            foreach ($parameters as $key => $value) {
                $templateParams[] = [
                    'type' => 'text',
                    'text' => (string) $value
                ];
            }

            $payload = [
                'messaging_product' => 'whatsapp',
                'to' => $phoneNumber,
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => ['code' => $this->getTemplateLanguage($templateName)],
                    'components' => [
                        [
                            'type' => 'body',
                            'parameters' => $templateParams
                        ]
                    ]
                ]
            ];

            Log::info('Sending template message', [
                'phone' => $phoneNumber,
                'template' => $templateName,
                'params' => $parameters
            ]);

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages", $payload);

            $responseBody = $response->body();
            $responseData = $response->json();

            if ($response->successful() && isset($responseData['messages'][0]['id'])) {
                Log::info('Template sent successfully', [
                    'phone' => $phoneNumber,
                    'template' => $templateName,
                    'wamid' => $responseData['messages'][0]['id']
                ]);
                return true;
            }

            Log::error('Template message failed', [
                'phone' => $phoneNumber,
                'template' => $templateName,
                'response' => $responseBody,
                'status' => $response->status()
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('Template send exception', [
                'error' => $e->getMessage(),
                'template' => $templateName,
                'phone' => $phoneNumber
            ]);
            return false;
        }
    }

    /**
     * ✅ DELIVERY ONLY: Send courier assigned notification
     */
    public function sendAssignedNotification(string $phoneNumber, string $serviceType, array $tripDetails, string $language = 'en'): bool
    {
        // DELIVERY ONLY - Always use courier template
        Log::info('Sending courier assigned notification', [
            'phone' => $phoneNumber,
            'language' => $language
        ]);

        $templateName = $language === 'es' ? 'courier_assigned_sp' : 'courier_assigned';

        // Variables: {{1}}=couriername, {{2}}=vehicletype, {{3}}=pickup, {{4}}=destination, {{5}}=price
        $parameters = [
            $tripDetails['driver_name'] ?? $tripDetails['couriername'] ?? ($language === 'es' ? 'Mensajero' : 'Courier'),
            $tripDetails['vehicle_type'] ?? $tripDetails['vehicletype'] ?? ($language === 'es' ? 'Vehículo' : 'Vehicle'),
            $tripDetails['origin'] ?? $tripDetails['pickup'] ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
            $tripDetails['destination'] ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
            $tripDetails['price'] ?? '0',
        ];

        return $this->sendTemplateMessage($phoneNumber, $templateName, $parameters);
    }

    /**
     * ✅ DELIVERY ONLY: Send delivery completed notification
     */
    public function sendCompletedNotification(string $phoneNumber, string $serviceType, array $tripDetails, string $language = 'en'): bool
    {
        // DELIVERY ONLY
        Log::info('Sending delivery completed notification', [
            'phone' => $phoneNumber,
            'language' => $language
        ]);

        $templateName = $language === 'es' ? 'delivery_completed_sp' : 'delivery_completed';

        // Variables: {{1}}=pickup, {{2}}=destination, {{3}}=couriername, {{4}}=price
        $parameters = [
            $tripDetails['pickup'] ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
            $tripDetails['destination'] ?? ($language === 'es' ? 'No especificado' : 'Not specified'),
            $tripDetails['drivername'] ?? $tripDetails['couriername'] ?? ($language === 'es' ? 'Mensajero' : 'Courier'),
            $tripDetails['price'] ?? '0',
        ];

        return $this->sendTemplateMessage($phoneNumber, $templateName, $parameters);
    }

    /**
     * Send courier request template to courier (always in local language - Spanish for Latin America)
     */
    public function sendDriverRequestTemplate(string $phoneNumber, array $rideDetails): bool
    {
        $parameters = [
            $rideDetails['name'] ?? 'Customer',
            'Delivery', // DELIVERY ONLY
            $rideDetails['pickup'] ?? 'Not specified',
            $rideDetails['destination'] ?? 'Not specified',
            $rideDetails['price'] ?? '0',
            $rideDetails['instructions'] ?: 'None'
        ];

        // Clean parameters
        $parameters = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $parameters);

        // DELIVERY ONLY - Use courier template
        return $this->sendTemplateMessage($phoneNumber, 'driver_latest_request_sp', $parameters);
    }

    /**
     * Send delivery cost confirmation to customer with language support
     */
    public function sendTripCostConfirmation(string $phoneNumber, array $tripDetails, string $templateName = 'trip_cost_confirmation_sp'): bool
    {
        $parameters = [
            $tripDetails['price'] ?? '0',
            $tripDetails['pickup'] ?? 'Not specified',
            $tripDetails['destination'] ?? 'Not specified',
        ];

        return $this->sendTemplateMessage($phoneNumber, $templateName, $parameters);
    }

    /**
     * Send message with fallback to template if regular message fails
     */
    public function sendToUser(string $phoneNumber, string $message, ?string $fallbackTemplate = null, array $templateParams = []): bool
    {
        // Try regular message first (within 24h window)
        $sent = $this->sendMessage($phoneNumber, $message);

        // Fallback to template if available
        if (!$sent && $fallbackTemplate) {
            Log::info('Falling back to template message', [
                'phone' => $phoneNumber,
                'template' => $fallbackTemplate
            ]);
            $sent = $this->sendTemplateMessage($phoneNumber, $fallbackTemplate, $templateParams);
        }

        return $sent;
    }

    /**
     * Verify webhook signature from Meta
     */
    public function verifyWebhook(string $mode, string $token, string $challenge): ?string
    {
        $verifyToken = config('services.meta.whatsapp.verify_token');

        if ($mode === 'subscribe' && $token === $verifyToken) {
            Log::info('Webhook verified successfully');
            return $challenge;
        }

        Log::error('Webhook verification failed', [
            'mode' => $mode,
            'token_matches' => $token === $verifyToken
        ]);
        return null;
    }

    /**
     * Process incoming webhook payload from Meta
     */
    public function processWebhook(array $payload): ?array
    {
        try {
            if (empty($payload['entry'])) {
                return null;
            }

            $entry = $payload['entry'][0];
            $changes = $entry['changes'][0] ?? null;

            if (!$changes || $changes['field'] !== 'messages') {
                return null;
            }

            $value = $changes['value'] ?? [];

            /**
             * ✅ NEW: Handle STATUS updates (sent, delivered, read)
             */
            if (!empty($value['statuses'])) {
                $status = $value['statuses'][0];

                Log::info('Message status update', $status);

                return [
                    'type' => 'status',
                    'status' => $status['status'] ?? null,
                    'message_id' => $status['id'] ?? null,
                    'recipient' => $status['recipient_id'] ?? null,
                ];
            }

            /**
             * ⛔ KEEP YOUR ORIGINAL LOGIC BELOW (UNCHANGED)
             */
            $messages = $value['messages'] ?? [];

            if (empty($messages)) {
                return null;
            }

            $message = $messages[0];
            $contacts = $value['contacts'] ?? [];
            $contact = $contacts[0] ?? [];

            $phoneNumber = $contact['wa_id'] ?? $message['from'] ?? null;
            $profileName = $contact['profile']['name'] ?? 'Guest';

            if (!$phoneNumber) {
                Log::error('No phone number in webhook payload');
                return null;
            }

            $phoneNumber = $this->formatIncomingPhoneNumber($phoneNumber);

            $messageData = $this->extractMessageContent($message);

            return [
                'type' => 'message', // ✅ added (safe, won't break anything)
                'chat_id' => $phoneNumber,
                'first_name' => $profileName,
                'user_message' => $messageData['text'] ?? '',
                'message_type' => $messageData['type'],
                'latitude' => $messageData['latitude'] ?? null,
                'longitude' => $messageData['longitude'] ?? null,
                'location_name' => $messageData['location_name'] ?? null,
                'address' => $messageData['address'] ?? null,
                'raw_payload' => $message
            ];
        } catch (\Exception $e) {
            Log::error('Webhook processing error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Extract message content from Meta webhook format
     */
    protected function extractMessageContent(array $message): array
    {
        $type = $message['type'] ?? 'text';

        $result = [
            'type' => $type,
            'text' => '',
            'latitude' => null,
            'longitude' => null,
            'location_name' => null,
            'address' => null
        ];

        switch ($type) {
            case 'text':
                $result['text'] = $message['text']['body'] ?? '';
                break;

            case 'location':
                $location = $message['location'] ?? [];
                $result['latitude'] = $location['latitude'] ?? null;
                $result['longitude'] = $location['longitude'] ?? null;
                $result['location_name'] = $location['name'] ?? null;
                $result['address'] = $location['address'] ?? null;
                $result['text'] = "#ATTACHMENT:location#" . ($location['name'] ?? 'Shared location') . "#" . ($location['latitude'] ?? '') . "#" . ($location['longitude'] ?? '');
                break;

            case 'interactive':
                // Handle button replies or list replies
                if (isset($message['interactive']['button_reply'])) {
                    $result['text'] = $message['interactive']['button_reply']['title'] ?? '';
                } elseif (isset($message['interactive']['list_reply'])) {
                    $result['text'] = $message['interactive']['list_reply']['title'] ?? '';
                }
                break;

            default:
                $result['text'] = "[{$type} message]";
        }

        return $result;
    }

    /**
     * Echo detection using cache
     */
    public function isEchoMessage(string $phoneNumber, string $message): bool
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));

        if (Cache::has($key . '_' . $hash)) {
            return true;
        }

        return $this->isLikelyBotMessage($message);
    }

    protected function isLikelyBotMessage(string $text): bool
    {
        $botPatterns = [
            // English patterns - DELIVERY ONLY
            '/^hello! welcome to delivery avaroa/i',
            '/^where should we pick up your package/i',
            '/^great! where should we deliver your package/i',
            '/^the delivery service costs bs/i',
            '/^would you like us to assign a courier/i',
            '/^searching for a courier/i',
            '/^✅ courier assigned/i',
            '/^your courier is on the way/i',
            '/^your courier has arrived/i',
            '/^🚚 delivery completed/i',
            '/^thank you for choosing our service/i',
            '/^📢 new delivery request/i',
            '/^a new delivery request is available/i',
            // Spanish patterns - DELIVERY ONLY
            '/^¡hola! bienvenido a cargoflow delivery/i',
            '/^¿dónde recogemos tu paquete/i',
            '/^¡excelente! ¿a dónde entregamos tu paquete/i',
            '/^el servicio de entrega cuesta bs/i',
            '/^¿te gustaría que asignemos un mensajero/i',
            '/^buscando un mensajero/i',
            '/^buscando mensajeros disponibles/i',
            '/^✅ mensajero asignado/i',
            '/^tu mensajero está en camino/i',
            '/^tu mensajero ha llegado/i',
            '/^🚚 entrega completada/i',
            '/^gracias por elegir nuestro servicio/i',
            '/^📢 nueva solicitud de entrega/i',
            '/^hay una nueva solicitud de entrega/i',
        ];

        $lowerText = strtolower($text);
        foreach ($botPatterns as $pattern) {
            if (preg_match($pattern, $lowerText)) return true;
        }
        return false;
    }

    protected function cacheSentMessage(string $phoneNumber, string $message): void
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));
        Cache::put($key . '_' . $hash, true, 60);
    }

    /**
     * Format phone number for outgoing messages (to Meta API format)
     */
    protected function formatPhoneNumber(string $phone): string
    {
        // Remove all non-numeric characters
        $phone = preg_replace('/[^0-9]/', '', $phone);

        // Remove leading zeros
        $phone = ltrim($phone, '0');

        // Ensure it has country code (assume India +91 if no country code)
        if (strlen($phone) <= 10) {
            $phone = '91' . $phone;
        }

        return $phone;
    }

    /**
     * Format incoming phone number from Meta webhook
     */
    protected function formatIncomingPhoneNumber(string $phone): string
    {
        // Meta sends numbers with country code, we keep as is for internal use
        // But ensure no + prefix and no leading zeros
        $phone = preg_replace('/[^0-9]/', '', $phone);
        return ltrim($phone, '0');
    }

    /**
     * Get template language code
     */
    protected function getTemplateLanguage(string $templateName): string
    {
        // Check if Spanish version (ends with _sp)
        if (str_ends_with($templateName, '_sp')) {
            return 'es';
        }

        // Default to English
        return 'en_US';
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function getTemplates(): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
            ])->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/message_templates");

            return $response->json()['data'] ?? [];
        } catch (\Exception $e) {
            Log::error('Get templates failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function getPhoneNumberStatus(): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
            ])->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}");

            return $response->json();
        } catch (\Exception $e) {
            Log::error('Phone status failed', ['error' => $e->getMessage()]);
            return [];
        }
    }
    protected function handleIncomingMessages(array $value): ?array
    {
        $messages = $value['messages'] ?? [];
        $statuses = $value['statuses'] ?? [];
        $contacts = $value['contacts'] ?? [];

        /**
         * ✅ DELIVERY STATUS (sent, delivered, read)
         */
        if (!empty($statuses)) {
            $status = $statuses[0];

            Log::info('Message status update', $status);

            return [
                'type' => 'status',
                'status' => $status['status'] ?? null,
                'message_id' => $status['id'] ?? null,
                'recipient' => $status['recipient_id'] ?? null,
            ];
        }

        /**
         * ✅ INCOMING USER MESSAGE
         */
        if (empty($messages)) {
            return null;
        }

        $message = $messages[0];
        $contact = $contacts[0] ?? [];

        $phoneNumber = $contact['wa_id'] ?? $message['from'] ?? null;
        $profileName = $contact['profile']['name'] ?? 'Guest';

        if (!$phoneNumber) {
            Log::error('No phone number in webhook payload');
            return null;
        }

        $phoneNumber = $this->formatIncomingPhoneNumber($phoneNumber);

        $messageData = $this->extractMessageContent($message);

        return [
            'type' => 'message',
            'chat_id' => $phoneNumber,
            'first_name' => $profileName,
            'user_message' => $messageData['text'] ?? '',
            'message_type' => $messageData['type'],
            'latitude' => $messageData['latitude'] ?? null,
            'longitude' => $messageData['longitude'] ?? null,
            'location_name' => $messageData['location_name'] ?? null,
            'address' => $messageData['address'] ?? null,
            'message_id' => $message['id'] ?? null, // ✅ IMPORTANT
            'raw_payload' => $message
        ];
    }
    public function markAsRead(string $messageId): bool
    {
        if (!$this->configured || !$messageId) return false;

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
                'Content-Type' => 'application/json',
            ])->post("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'status' => 'read',
                'message_id' => $messageId
            ]);

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('Mark as read failed', ['error' => $e->getMessage()]);
            return false;
        }
    }
}
