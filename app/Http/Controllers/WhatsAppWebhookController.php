<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class WhatsAppWebhookController extends Controller
{
    public function handle(Request $request, WhatsAppService $service)
    {
        // 1. Log the full payload for debugging
        Log::info('Raw WhatChimp Request:', $request->all());

        // 2. Simple Validation
        if (!$request->has('chat_id') && !$request->has('from')) {
            return response()->json(['error' => 'Missing chat identifier'], 400);
        }

        // 3. Map the payload with extra metadata for your AuditLogs
        $payload = [
            'chat_id'      => $request->input('chat_id') ?? $request->input('from'),
            'user_message' => $request->input('user_message') ?? $request->input('message'),
            'first_name'   => $request->input('first_name'),
            'wa_message_id'=> $request->input('wa_message_id'),
        ];

        // 4. Pass to Service
        $service->handleWebhook($payload);

        // 5. Always return 200 OK to WhatChimp immediately to prevent retries
        return response()->json(['status' => 'ok'], 200);
    }
}
