<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class WhatChimpService
{
    protected ?string $apiKey = null;
    protected ?string $phoneNumberId = null;
    protected string $baseUrl;
    protected bool $configured = false;

    public function __construct()
    {
        $this->apiKey = config('whatsapp.whatchimp.api_key') ?? config('services.whatchimp.api_key');
        $this->phoneNumberId = config('whatsapp.whatchimp.phone_number_id') ?? config('services.whatchimp.phone_number_id');
        $this->baseUrl = rtrim(config('whatsapp.whatchimp.base_url', 'https://app.whatchimp.com/api/v1'), '/');

        if (!empty($this->apiKey) && !empty($this->phoneNumberId)) {
            $this->configured = true;
        } else {
            Log::error('WhatChimp not configured', [
                'has_api_key' => !empty($this->apiKey),
                'has_phone_id' => !empty($this->phoneNumberId)
            ]);
        }
    }

    /**
     * Send regular session message (requires 24h window)
     * Uses /whatsapp/send endpoint
     */
    public function sendMessage(string $phoneNumber, string $message): bool
    {
        if (!$this->configured) {
            Log::error('WhatChimp not configured');
            return false;
        }

        try {
            $phoneNumber = $this->formatPhoneNumber($phoneNumber);

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept' => 'application/json',
            ])
                ->asForm()
                ->timeout(30)
                ->post($this->baseUrl . '/whatsapp/send', [
                    'phone_number' => $phoneNumber,
                    'message' => $message
                ]);

            if ($response->successful()) {
                $data = $response->json();

                if (isset($data['status']) && in_array($data['status'], ['sent', 'queued', 'delivered', '1'])) {
                    Log::info('Session message sent', ['phone' => $phoneNumber]);
                    $this->cacheSentMessage($phoneNumber, $message);
                    return true;
                }

                if (isset($data['error']) && $this->is24HourError($data['error'])) {
                    Log::warning('Outside 24h window', ['phone' => $phoneNumber]);
                    return false;
                }
            }

            Log::debug('Session message failed', [
                'phone' => $phoneNumber,
                'response' => $response->body()
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('Session message exception', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * CRITICAL FIX: Use correct WhatChimp template endpoint and parameter format
     * Endpoint: /whatsapp/send/template
     * Format: templateVariable-{name}-{number}
     */
    public function sendTemplateMessage(string $phoneNumber, string $templateName, array $variables = []): bool
    {
        if (!$this->configured) {
            Log::error('WhatChimp not configured');
            return false;
        }

        try {
            $phoneNumber = $this->formatPhoneNumber($phoneNumber);

            // Map template name to ID (you should store these in config or database)
            $templateId = $this->getTemplateId($templateName);

            if (!$templateId) {
                Log::error('Template ID not found', ['template_name' => $templateName]);
                return false;
            }

            // Build payload with WhatChimp specific format
            $payload = [
                'apiToken' => $this->apiKey,
                'phone_number_id' => $this->phoneNumberId,
                'template_id' => $templateId,
                'phone_number' => $phoneNumber,
            ];

            // Add variables in format: templateVariable-{name}-{number}
            // Based on your example: templateVariable-name-1, templateVariable-servicetype-2, etc.
            $index = 1;
            foreach ($variables as $key => $value) {
                $paramName = "templateVariable-{$key}-{$index}";
                $payload[$paramName] = (string) $value;
                $index++;
            }

            Log::info('Sending WhatChimp template', [
                'phone' => $phoneNumber,
                'template_name' => $templateName,
                'template_id' => $templateId,
                'variables' => array_keys($variables),
                'endpoint' => $this->baseUrl . '/whatsapp/send/template'
            ]);

            $response = Http::asForm()
                ->timeout(30)
                ->post($this->baseUrl . '/whatsapp/send/template', $payload);

            $responseBody = $response->body();
            $responseData = $response->json() ?? [];

            Log::info('WhatChimp template response', [
                'status_code' => $response->status(),
                'response' => $responseBody
            ]);

            // Check for success
            if ($response->successful()) {
                if (isset($responseData['status']) && in_array($responseData['status'], ['sent', 'queued', 'delivered', 'accepted', '1', 'success'])) {
                    Log::info('Template sent successfully', [
                        'phone' => $phoneNumber,
                        'template' => $templateName
                    ]);
                    return true;
                }

                if (isset($responseData['success']) && $responseData['success'] === true) {
                    return true;
                }
            }

            Log::error('Template message failed', [
                'phone' => $phoneNumber,
                'template' => $templateName,
                'response' => $responseBody
            ]);
            return false;
        } catch (\Exception $e) {
            Log::error('Template message exception', [
                'error' => $e->getMessage(),
                'template' => $templateName
            ]);
            return false;
        }
    }

    /**
     * ✅ SMART: Send driver/courier assigned notification based on service type
     * Automatically selects taxi (driver_assign) or cargo (courier_assigned) template
     *
     * @param string $phoneNumber Customer phone number
     * @param string $serviceType 'taxi', 'delivery', 'cargo', etc.
     * @param array $tripDetails Driver/courier and trip details
     * @return bool Success status
     */
    public function sendAssignedNotification(string $phoneNumber, string $serviceType, array $tripDetails): bool
    {
        $isCargo = in_array(strtolower(trim($serviceType)), ['delivery', 'cargo', 'logistics', 'courier']);

        Log::info('Sending assigned notification', [
            'phone' => $phoneNumber,
            'service_type' => $serviceType,
            'is_cargo' => $isCargo
        ]);

        if ($isCargo) {
            // Use courier template for cargo/delivery (ID: 322291)
            // Variables: couriername, vehicletype, pickup, destination, price
            $variables = [
                'couriername' => $tripDetails['driver_name'] ?? $tripDetails['couriername'] ?? 'Courier',
                'vehicletype' => $tripDetails['vehicle_type'] ?? $tripDetails['vehicletype'] ?? 'Vehicle',
                'pickup' => $tripDetails['origin'] ?? $tripDetails['pickup'] ?? 'Not specified',
                'destination' => $tripDetails['destination'] ?? 'Not specified',
                'price' => $tripDetails['price'] ?? '0',
            ];

            Log::info('Using courier_assigned template', ['variables' => array_keys($variables)]);
            return $this->sendTemplateMessage($phoneNumber, 'courier_assigned', $variables);
        } else {
            // Use driver template for taxi (ID: 322288)
            // Variables: driver_name, vehicle_type, plate_number, origin, destination, price
            $variables = [
                'driver_name' => $tripDetails['driver_name'] ?? 'Driver',
                'vehicle_type' => $tripDetails['vehicle_type'] ?? 'Car',
                'plate_number' => $tripDetails['plate_number'] ?? 'N/A',
                'origin' => $tripDetails['origin'] ?? 'Not specified',
                'destination' => $tripDetails['destination'] ?? 'Not specified',
                'price' => $tripDetails['price'] ?? '0',
            ];

            Log::info('Using driver_assign template', ['variables' => array_keys($variables)]);
            return $this->sendTemplateMessage($phoneNumber, 'driver_assign', $variables);
        }
    }

    /**
     * ✅ SMART: Send service completed notification based on service type
     * Automatically selects taxi (service_completed) or cargo (delivery_completed) template
     *
     * @param string $phoneNumber Customer phone number
     * @param string $serviceType 'taxi', 'delivery', 'cargo', etc.
     * @param array $tripDetails Trip completion details
     * @return bool Success status
     */
   public function sendCompletedNotification(string $phoneNumber, string $serviceType, array $tripDetails): bool
{
    $isCargo = in_array(strtolower(trim($serviceType)), ['delivery', 'cargo', 'logistics', 'courier']);

    Log::info('Sending completed notification', [
        'phone' => $phoneNumber,
        'service_type' => $serviceType,
        'is_cargo' => $isCargo,
        'trip_details' => $tripDetails // Add this to see what you're sending
    ]);

    if ($isCargo) {
        $variables = [
            'pickup' => $tripDetails['pickup'] ?? 'Not specified',
            'destination' => $tripDetails['destination'] ?? 'Not specified',
            'couriername' => $tripDetails['drivername'] ?? $tripDetails['couriername'] ?? 'Courier',
            'price' => $tripDetails['price'] ?? '0',
        ];

        Log::info('Using delivery_completed template', [
            'template_id' => '322642',
            'variables' => $variables
        ]);

        $result = $this->sendTemplateMessage($phoneNumber, 'delivery_completed', $variables);

        Log::info('Template result', ['success' => $result]); // Add this

        return $result;
    } else {
        $variables = [
            'pickup' => $tripDetails['pickup'] ?? 'Not specified',
            'destination' => $tripDetails['destination'] ?? 'Not specified',
            'price' => $tripDetails['price'] ?? '0',
            'drivername' => $tripDetails['drivername'] ?? 'Driver',
        ];

        Log::info('Using service_completed template', [
            'template_id' => '322290',
            'variables' => $variables
        ]);

        $result = $this->sendTemplateMessage($phoneNumber, 'service_completed', $variables);

        Log::info('Template result', ['success' => $result]); // Add this

        return $result;
    }
}

    /**
     * Send driver request using the approved driver_latest_request template
     * Template ID: 322728
     * Variables: name, servicetype, pickup, destination, price, instructions
     */
    public function sendDriverRequestTemplate(string $phoneNumber, array $rideDetails): bool
    {
        // Map to WhatChimp variable names based on your example
        $variables = [
            'name' => $rideDetails['name'] ?? 'Customer',           // templateVariable-name-1
            'servicetype' => $rideDetails['service_type'] ?? 'Taxi', // templateVariable-servicetype-2
            'pickup' => $rideDetails['pickup'] ?? 'Not specified',   // templateVariable-pickup-3
            'destination' => $rideDetails['destination'] ?? 'Not specified', // templateVariable-destination-4
            'price' => $rideDetails['price'] ?? '0',                 // templateVariable-price-5
            'instructions' => $rideDetails['instructions'] ?? 'None' // templateVariable-instructions-6
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'driver_latest_request', $variables);
    }

    /**
     * Send simple template (fallback)
     */
    public function sendSimpleTemplate(string $phoneNumber, string $templateName, string $bodyText): bool
    {
        return $this->sendTemplateMessage($phoneNumber, $templateName, ['body' => $bodyText]);
    }

    /**
     * Map template names to IDs
     * Add all your approved templates here
     */
    protected function getTemplateId(string $templateName): ?string
    {
        $templates = [
            'driver_latest_request' => '322728',    // Driver notification (name, servicetype, pickup, destination, price, instructions)
            'trip_cost_confirmation' => '322286',   // Customer price confirmation (price, pickup, destination)

            // Taxi templates
            'driver_assign' => '322288',            // Taxi: Driver assigned (driver_name, vehicle_type, plate_number, origin, destination, price)
            'service_completed' => '322290',        // Taxi: Service completed (pickup, destination, price, drivername)

            // Cargo/Delivery templates
            'courier_assigned' => '322291',         // Cargo: Courier assigned (couriername, vehicletype, pickup, destination, price)
            'delivery_completed' => '322642',       // Cargo: Delivery completed (pickup, destination, couriername, price)
        ];

        return $templates[$templateName] ?? null;
    }

    /**
     * Send trip cost confirmation to customer
     * Template ID: 322286
     * Variables: price, pickup, destination
     */
    public function sendTripCostConfirmation(string $phoneNumber, array $tripDetails): bool
    {
        $variables = [
            'price' => $tripDetails['price'] ?? '0',           // templateVariable-price-1
            'pickup' => $tripDetails['pickup'] ?? 'Not specified',     // templateVariable-pickup-2
            'destination' => $tripDetails['destination'] ?? 'Not specified', // templateVariable-destination-3
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'trip_cost_confirmation', $variables);
    }

    /**
     * Send driver assignment notification to customer (LEGACY - use sendAssignedNotification instead)
     * Template ID: 322288
     * Variables: driver_name, vehicle_type, plate_number, origin, destination, price
     *
     * @deprecated Use sendAssignedNotification() for automatic service type detection
     */
    public function sendDriverAssignNotification(string $phoneNumber, array $tripDetails): bool
    {
        Log::warning('Using deprecated sendDriverAssignNotification - consider using sendAssignedNotification');

        $variables = [
            'driver_name' => $tripDetails['driver_name'] ?? 'Driver',      // templateVariable-driver_name-1
            'vehicle_type' => $tripDetails['vehicle_type'] ?? 'Car',       // templateVariable-vehicle_type-2
            'plate_number' => $tripDetails['plate_number'] ?? 'N/A',       // templateVariable-plate_number-3
            'origin' => $tripDetails['origin'] ?? 'Not specified',         // templateVariable-origin-4
            'destination' => $tripDetails['destination'] ?? 'Not specified', // templateVariable-destination-5
            'price' => $tripDetails['price'] ?? '0',                       // templateVariable-price-6
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'driver_assign', $variables);
    }

    /**
     * Send courier assigned notification to customer (LEGACY - use sendAssignedNotification instead)
     * Template ID: 322291
     * Variables: couriername, vehicletype, pickup, destination, price
     *
     * @deprecated Use sendAssignedNotification() for automatic service type detection
     */
    public function sendCourierAssignedNotification(string $phoneNumber, array $tripDetails): bool
    {
        Log::warning('Using deprecated sendCourierAssignedNotification - consider using sendAssignedNotification');

        $variables = [
            'couriername' => $tripDetails['couriername'] ?? $tripDetails['driver_name'] ?? 'Driver',  // #!couriername!#
            'vehicletype' => $tripDetails['vehicletype'] ?? $tripDetails['vehicle_type'] ?? 'Car',      // #!vehicletype!#
            'pickup' => $tripDetails['pickup'] ?? $tripDetails['origin'] ?? 'Not specified',           // #!pickup!#
            'destination' => $tripDetails['destination'] ?? 'Not specified',                         // #!destination!#
            'price' => $tripDetails['price'] ?? '0',                                                 // #!price!#
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'courier_assigned', $variables);
    }

    /**
     * Send delivery completed notification to customer (LEGACY - use sendCompletedNotification instead)
     * Template ID: 322642
     * Variables: pickup, destination, couriername, price
     *
     * @deprecated Use sendCompletedNotification() for automatic service type detection
     */
    public function sendDeliveryCompletedNotification(string $phoneNumber, array $tripDetails): bool
    {
        Log::warning('Using deprecated sendDeliveryCompletedNotification - consider using sendCompletedNotification');

        $variables = [
            'pickup' => $tripDetails['pickup'] ?? 'Not specified',              // #!pickup!#
            'destination' => $tripDetails['destination'] ?? 'Not specified',  // #!destination!#
            'couriername' => $tripDetails['couriername'] ?? $tripDetails['drivername'] ?? 'Driver', // #!couriername!#
            'price' => $tripDetails['price'] ?? '0',                          // #!price!#
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'delivery_completed', $variables);
    }

    /**
     * Send service completed notification to customer (LEGACY - use sendCompletedNotification instead)
     * Template ID: 322290
     * Variables: pickup, destination, price, drivername
     *
     * @deprecated Use sendCompletedNotification() for automatic service type detection
     */
    public function sendServiceCompletedNotification(string $phoneNumber, array $tripDetails): bool
    {
        Log::warning('Using deprecated sendServiceCompletedNotification - consider using sendCompletedNotification');

        $variables = [
            'pickup' => $tripDetails['pickup'] ?? 'Not specified',           // templateVariable-pickup-1
            'destination' => $tripDetails['destination'] ?? 'Not specified', // templateVariable-destination-2
            'price' => $tripDetails['price'] ?? '0',                         // templateVariable-price-3
            'drivername' => $tripDetails['drivername'] ?? 'Driver',          // templateVariable-drivername-4
        ];

        // Clean variables
        $variables = array_map(function ($v) {
            return empty($v) ? 'Not provided' : substr((string)$v, 0, 1024);
        }, $variables);

        return $this->sendTemplateMessage($phoneNumber, 'service_completed', $variables);
    }

    protected function is24HourError(string $error): bool
    {
        $patterns = ['24 hour', '24-hour', '24h', 'outside window', 'session expired', 'not in allowed window'];
        $lowerError = strtolower($error);
        foreach ($patterns as $pattern) {
            if (str_contains($lowerError, $pattern)) return true;
        }
        return false;
    }

    protected function cacheSentMessage(string $phoneNumber, string $message): void
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));
        Cache::put($key . '_' . $hash, true, 60);
    }

    public function isEchoMessage(string $phoneNumber, string $message): bool
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));
        if (Cache::has($key . '_' . $hash)) return true;

        $sentMessages = Cache::get($key, []);
        foreach ($sentMessages as $sent) {
            if (isset($sent['hash']) && $sent['hash'] === $hash) return true;
        }

        return $this->isLikelyBotMessage($message);
    }

    protected function isLikelyBotMessage(string $text): bool
    {
        $botPatterns = [
            '/^do you need taxi/i',
            '/^perfect ✅/i',
            '/^great 😄/i',
            '/^the service costs bs/i',
            '/^would you like us to assign/i',
            '/^searching for a driver/i',
            '/^✅ driver assigned/i',
            '/^✅ courier assigned/i',
            '/^your driver is on the way/i',
            '/^your courier is on the way/i',
            '/^🚗 your driver has left/i',
            '/^📍 your driver is on the way/i',
            '/^📍 your courier is on the way/i',
            '/^✅ you have arrived/i',
            '/^🚚 service completed/i',
            '/^🚚 delivery completed/i',
            '/^thank you for trusting us/i',
            '/^📢 new request/i',
            '/^a new ride request is available/i',
        ];

        $lowerText = strtolower($text);
        foreach ($botPatterns as $pattern) {
            if (preg_match($pattern, $lowerText)) return true;
        }
        return false;
    }

    protected function formatPhoneNumber(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        $phone = ltrim($phone, '0');

        if (strlen($phone) <= 10) {
            $phone = '91' . $phone;
        }

        return $phone;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }
}
