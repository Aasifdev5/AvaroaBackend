<?php

namespace App\Services;

use App\Models\User;
use App\Models\ConversationSession;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class WhatsAppService
{
    protected $tripFlow;

    public function __construct(TripFlowService $tripFlow)
    {
        $this->tripFlow = $tripFlow;
    }

    public function handleWebhook(array $payload)
    {
        $from  = $payload['chat_id'] ?? null;
        $text  = $payload['user_message'] ?? '';
        $msgId = $payload['wa_message_id'] ?? null;

        if (!$from) return ['status' => 'ignored'];

        $phone = substr(preg_replace('/[^0-9]/', '', $from), -10);

        return DB::transaction(function () use ($phone, $text, $msgId) {
            $customer = User::firstOrCreate(
                ['whatsapp_number' => $phone],
                ['name' => 'Customer ' . substr($phone, -4), 'account_type' => 'customer']
            );

            $conversation = ConversationSession::firstOrCreate(
                ['customer_id' => $customer->id],
                ['state' => 'NEW']
            );

            Message::create([
                'conversation_id' => $conversation->id,
                'sender_type'     => 'customer',
                'sender_id'       => $customer->id,
                'content'         => $text,
                'status'          => 'sent',
                'whatsapp_id'     => $msgId
            ]);

            $reply = $this->processAIConversation($conversation, $text, $customer);

            if ($reply) {
                $this->sendMessage($phone, $reply);
            }

            return ['status' => 'ok'];
        });
    }

    protected function processAIConversation($conversation, $text, $customer)
    {
        // 1. Send input to OpenAI for Entity Extraction [cite: 48]
        $aiResponse = Http::withToken(env('OPENAI_API_KEY'))
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => 'gpt-4o-mini',
                'messages' => [
                    ['role' => 'system', 'content' => "Extract: origin, destination, cargo_type, trip_type (now/scheduled). Return JSON only."],
                    ['role' => 'user', 'content' => $text]
                ],
                'response_format' => ['type' => 'json_object']
            ])->json();

        $data = json_decode($aiResponse['choices'][0]['message']['content'], true);

        // 2. State Machine Logic [cite: 67, 68]
        if (strtolower($text) == 'hi' || $conversation->state == 'NEW') {
            $conversation->update(['state' => 'COLLECTING_PICKUP']);
            return "Namaste! 👋 Welcome to *CargoFlow*. Where should we pick up your cargo? [cite: 9, 10]";
        }

        switch ($conversation->state) {
            case 'COLLECTING_PICKUP':
                if (!empty($data['origin'])) {
                    $this->tripFlow->saveTripData($conversation->trip_id, 'pickup', ['text' => $data['origin']]);
                    $conversation->update(['state' => 'COLLECTING_DELIVERY']);
                    return "Got it. And the destination? [cite: 11]";
                }
                return "I couldn't catch the pickup location. Please type the address.";

            case 'COLLECTING_DELIVERY':
                if (!empty($data['destination'])) {
                    $this->tripFlow->saveTripData($conversation->trip_id, 'delivery', ['text' => $data['destination']]);
                    $conversation->update(['state' => 'CONFIRM_SUMMARY']);
                    return $this->tripFlow->getTripSummary($conversation->trip_id); // [cite: 15, 16]
                }
                return "Please provide a clear destination address.";

            case 'CONFIRM_SUMMARY':
                if (str_contains(strtolower($text), 'yes')) {
                    $this->tripFlow->confirmTrip($conversation);
                    $conversation->update(['state' => 'COMPLETED']);
                    return "🎉 Booking confirmed! We are assigning a driver now. [cite: 17, 27]";
                }
                return "Reply *YES* to confirm or *NO* to cancel.";
        }
        return null;
    }

    public function sendMessage($to, $message)
    {
        // Remove all non-numeric characters but KEEP the leading country code
        // The user could be anywhere, so we don't hardcode '91' anymore.
        $phone = preg_replace('/[^0-9]/', '', $to);

        // According to your WhatChimp documentation:
        // "Must start with country code and only numeric characters are allowed"
        return Http::asForm()->post('https://app.whatchimp.com/api/v1/whatsapp/send', [
            'apiToken'        => env('WHATCHIMP_API_KEY'),
            'phone_number_id' => '325804', // Your bot instance ID
            'message'         => $message,
            'phone_number'    => $phone,
        ])->successful();
    }
}
