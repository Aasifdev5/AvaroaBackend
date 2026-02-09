<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class WhatChimpService
{
    protected ?string $apiKey = null;
    protected string $baseUrl;
    protected bool $configured = false;

    public function __construct()
    {
        $this->apiKey = config('whatsapp.whatchimp.api_key') ?? config('services.whatchimp.api_key');
        $this->baseUrl = rtrim(config('whatsapp.whatchimp.base_url', 'https://app.whatchimp.com/api/v1'), '/');

        if (!empty($this->apiKey)) {
            $this->configured = true;
        } else {
            Log::error('WhatChimp API key not configured');
        }
    }

    /**
     * Send regular session message (requires 24h window)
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

                // Check if actually sent or queued
                if (isset($data['status']) && in_array($data['status'], ['sent', 'queued', 'delivered'])) {
                    Log::info('Session message sent', ['phone' => $phoneNumber]);
                    $this->cacheSentMessage($phoneNumber, $message);
                    return true;
                }

                // Check for 24h window error
                if (isset($data['error']) && $this->is24HourError($data['error'])) {
                    Log::warning('Outside 24h window', ['phone' => $phoneNumber]);
                    return false; // Will trigger template fallback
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
     * Send template message (works outside 24h window)
     */
    public function sendTemplateMessage(string $phoneNumber, string $templateName, array $variables = []): bool
    {
        if (!$this->configured) {
            Log::error('WhatChimp not configured');
            return false;
        }

        try {
            $phoneNumber = $this->formatPhoneNumber($phoneNumber);

            $payload = [
                'phone_number' => $phoneNumber,
                'type' => 'template',
                'template_name' => $templateName,
                'language' => 'en_US',
            ];

            // Add variables if provided
            if (!empty($variables)) {
                $payload['components'] = json_encode([
                    [
                        'type' => 'body',
                        'parameters' => array_map(function($key, $value) {
                            return [
                                'type' => 'text',
                                'text' => (string) $value
                            ];
                        }, array_keys($variables), $variables)
                    ]
                ]);
            }

            $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json'
                ])
                ->timeout(30)
                ->post($this->baseUrl . '/whatsapp/send', $payload);

            if ($response->successful()) {
                $data = $response->json();
                Log::info('Template message sent', [
                    'phone' => $phoneNumber,
                    'template' => $templateName,
                    'status' => $data['status'] ?? 'unknown'
                ]);
                return true;
            }

            Log::error('Template message failed', [
                'phone' => $phoneNumber,
                'template' => $templateName,
                'response' => $response->body()
            ]);
            return false;

        } catch (\Exception $e) {
            Log::error('Template message exception', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Send simple template with just body text (fallback)
     */
    public function sendSimpleTemplate(string $phoneNumber, string $templateName, string $bodyText): bool
    {
        return $this->sendTemplateMessage($phoneNumber, $templateName, ['body' => $bodyText]);
    }

    /**
     * Check if error is related to 24-hour window
     */
    protected function is24HourError(string $error): bool
    {
        $patterns = [
            '24 hour',
            '24-hour',
            '24h',
            'outside window',
            'session expired',
            'not in allowed window'
        ];

        $lowerError = strtolower($error);
        foreach ($patterns as $pattern) {
            if (str_contains($lowerError, $pattern)) {
                return true;
            }
        }
        return false;
    }

    protected function cacheSentMessage(string $phoneNumber, string $message): void
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));

        Cache::put($key . '_' . $hash, true, 60);

        $sentMessages = Cache::get($key, []);
        $sentMessages[] = [
            'hash' => $hash,
            'time' => now()->timestamp,
            'preview' => substr($message, 0, 100)
        ];

        $sentMessages = array_slice($sentMessages, -10);
        Cache::put($key, $sentMessages, 60);

        Log::debug('Cached sent message', ['phone' => $phoneNumber, 'hash' => $hash]);
    }

    public function isEchoMessage(string $phoneNumber, string $message): bool
    {
        $key = 'bot_sent_' . $phoneNumber;
        $hash = md5(strtolower(trim($message)));

        if (Cache::has($key . '_' . $hash)) {
            Log::info('Detected echo message (hash match)', ['phone' => $phoneNumber]);
            return true;
        }

        $sentMessages = Cache::get($key, []);
        foreach ($sentMessages as $sent) {
            if ($sent['hash'] === $hash) {
                Log::info('Detected echo message (list match)', ['phone' => $phoneNumber]);
                return true;
            }
        }

        // Fallback: Check for bot message patterns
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
            '/^your driver is on the way/i',
            '/^🚗 your driver has left/i',
            '/^📍 your driver is on the way/i',
            '/^✅ you have arrived/i',
            '/^🚚 service completed/i',
            '/^thank you for trusting us/i',
            '/^📢 new request/i',
        ];

        $lowerText = strtolower($text);
        foreach ($botPatterns as $pattern) {
            if (preg_match($pattern, $lowerText)) {
                Log::info('Detected bot message pattern', ['pattern' => $pattern, 'text' => substr($text, 0, 50)]);
                return true;
            }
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
