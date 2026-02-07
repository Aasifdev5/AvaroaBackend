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
            'timestamp' => $payload['timestamp'] ?? null,
            'all_keys' => array_keys($payload)
        ]);

        $chatId = $payload['chat_id'] ?? null;
        $text = trim($payload['user_message'] ?? '');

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
}
