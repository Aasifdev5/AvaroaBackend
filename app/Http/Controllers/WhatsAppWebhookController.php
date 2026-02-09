<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppService;
use App\Services\WhatChimpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    protected WhatsAppService $whatsappService;
    protected WhatChimpService $whatChimp;

    public function __construct(
        WhatsAppService $whatsappService,
        WhatChimpService $whatChimp
    ) {
        $this->whatsappService = $whatsappService;
        $this->whatChimp = $whatChimp;
    }

    public function handle(Request $request)
    {
        $payload = $request->all();

        // Debug: Log full payload
        Log::info('WEBHOOK RECEIVED', [
            'chat_id' => $payload['chat_id'] ?? null,
            'message' => $payload['user_message'] ?? null,
            'first_name' => $payload['first_name'] ?? null,
            'all_keys' => array_keys($payload)
        ]);

        $chatId = $payload['chat_id'] ?? null;

        // ✅ CRITICAL FIX: Extract location from WhatChimp Input Flow or any format
        $payload = $this->extractLocationData($payload);

        // Handle array messages
        $rawMessage = $payload['user_message'] ?? '';
        if (is_array($rawMessage)) {
            $text = json_encode($rawMessage);
            $payload['user_message'] = $text;
        } else {
            $text = trim($rawMessage);
        }

        if (!$chatId) {
            return response()->json(['status' => 'error', 'message' => 'Missing chat_id'], 400);
        }

        // Check if this is an echo of our own message
        if ($this->whatChimp->isEchoMessage($chatId, $text)) {
            Log::info('Ignoring echo message', ['chat_id' => $chatId]);
            return response()->json(['status' => 'ignored', 'reason' => 'echo']);
        }

        try {
            $result = $this->whatsappService->processMessage($payload);
            return response()->json(['status' => 'processed', 'result' => $result]);
        } catch (\Exception $e) {
            Log::error('Webhook Error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * ✅ NEW: Extract location data from various WhatChimp formats
     */
    protected function extractLocationData(array $payload): array
    {
        // Check for WhatChimp Input Flow data
        if (isset($payload['input_flow_data']) && is_array($payload['input_flow_data'])) {
            Log::info('Processing Input Flow data', ['data' => $payload['input_flow_data']]);

            foreach ($payload['input_flow_data'] as $key => $value) {
                // Look for location data in the flow
                if (is_array($value)) {
                    if (isset($value['latitude']) && isset($value['longitude'])) {
                        $payload['latitude'] = $value['latitude'];
                        $payload['longitude'] = $value['longitude'];
                        $payload['location_address'] = $value['address'] ?? $value['name'] ?? 'Shared location';

                        Log::info('Location found in Input Flow', [
                            'lat' => $value['latitude'],
                            'lng' => $value['longitude']
                        ]);
                        break;
                    }
                }
            }
        }

        // Check for nested location object (some WhatChimp versions)
        if (isset($payload['location']) && is_array($payload['location'])) {
            $loc = $payload['location'];
            if (isset($loc['latitude']) && isset($loc['longitude'])) {
                $payload['latitude'] = $loc['latitude'];
                $payload['longitude'] = $loc['longitude'];
            }
        }

        // Check for direct lat/lng fields
        if (isset($payload['latitude']) && isset($payload['longitude'])) {
            // Already have coordinates, ensure they're floats
            $payload['latitude'] = (float) $payload['latitude'];
            $payload['longitude'] = (float) $payload['longitude'];
        }

        return $payload;
    }
}
