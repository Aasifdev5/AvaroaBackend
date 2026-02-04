<?php

namespace App\Services;

use App\Models\User;
use App\Models\ConversationSession;
use App\Models\Trip;
use App\Models\Message;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    protected TripFlowService $flow;
    protected array $allowedWhen = ['now', 'today', 'tomorrow', 'schedule'];

    public function __construct(TripFlowService $flow)
    {
        $this->flow = $flow;
    }

    public function handleWebhook(array $payload)
    {
        $from  = $payload['chat_id'] ?? null;
        $raw   = $payload['user_message'] ?? null;
        $phone = preg_replace('/[^0-9]/', '', $from);

        if (!$phone || !$raw) return;

        $text = trim($raw);
        if ($this->isBotEcho($text)) return;

        try {
            DB::transaction(function () use ($phone, $text) {
                $customer = User::firstOrCreate(
                    ['whatsapp_number' => $phone],
                    ['name' => 'Customer ' . substr($phone, -4), 'account_type' => 'customer']
                );

                $conversation = ConversationSession::firstOrCreate(
                    ['customer_id' => $customer->id],
                    ['state' => 'NEW']
                );

                // ✅ LOG INCOMING MESSAGE
                $this->logMessage($conversation, 'customer', $customer->id, $text);

                if (strtolower($text) === 'reset') {
                    $conversation->update(['state' => 'NEW', 'trip_id' => null]);
                    $this->sendMessage($phone, "🔄 Session reset. Type *Hi* to start.", $conversation);
                    return;
                }

                $triggers = ['hi', 'hello', 'hola', 'start'];
                if (in_array(strtolower($text), $triggers) && $conversation->state === 'NEW') {
                    if (!$conversation->trip_id) {
                        $trip = $this->flow->createDraftTrip($customer->id, $conversation->id);
                        $conversation->update(['trip_id' => $trip->id]);
                    }
                    $conversation->update(['state' => 'COLLECTING_PICKUP']);
                    $this->sendMessage($phone, config('whatsapp.messages.ask_pickup'), $conversation);
                    return;
                }

                $reply = $this->processState($conversation, $text);
                if ($reply) {
                    $this->sendMessage($phone, $reply, $conversation);
                }
            });
        } catch (\Exception $e) {
            Log::error("WhatsApp Error: " . $e->getMessage());
        }
    }

    protected function isBotEcho(string $text): bool
    {
        $text = strtolower($text);
        // Dashboard AI Agent phrases
        $botPhrases = ["i'm here to help", "how can i assist", "please let me know", "what is your pickup"];
        foreach ($botPhrases as $phrase) {
            if (str_contains($text, $phrase)) return true;
        }
        return false;
    }

    protected function processState(ConversationSession $c, string $text): ?string
    {
        $trip = Trip::find($c->trip_id);
        if (!$trip) return "Please type *Hi* to start.";

        switch ($c->state) {
            case 'COLLECTING_PICKUP':
                $geo = $this->flow->geocodeAddress($text);
                $this->flow->saveTripData($trip->id, 'pickup', $geo);
                $c->update(['state' => 'COLLECTING_DELIVERY']);
                return config('whatsapp.messages.ask_delivery');

            case 'COLLECTING_DELIVERY':
                $geo = $this->flow->geocodeAddress($text);
                $this->flow->saveTripData($trip->id, 'delivery', $geo);
                $c->update(['state' => 'COLLECTING_CARGO']);
                return config('whatsapp.messages.ask_cargo');

            case 'COLLECTING_CARGO':
                $this->flow->saveTripData($trip->id, 'cargo_details', $text);
                $c->update(['state' => 'COLLECTING_WHEN']);
                return config('whatsapp.messages.ask_when');

            case 'COLLECTING_WHEN':
                $val = strtolower($text);
                if (!in_array($val, $this->allowedWhen)) return "⏰ Choose: now, today, or tomorrow.";
                $trip->update(['type' => $val]);
                $c->update(['state' => 'COLLECTING_PAYMENT']);
                return config('whatsapp.messages.ask_payment');

            case 'COLLECTING_PAYMENT':
                $trip->update(['payment_method' => strtolower($text)]);
                $this->flow->generateQuote($trip->id); // ✅ Transaction now finishes!
                $c->update(['state' => 'CONFIRM_SUMMARY']);
                return $this->flow->getTripSummary($trip->id);

            case 'CONFIRM_SUMMARY':
                if (str_contains(strtolower($text), 'yes')) {
                    $this->flow->confirmTrip($c);
                    $c->update(['state' => 'CONFIRMED']);
                    return "✅ Booking confirmed! Trip ID: {$trip->id}";
                }
                return "Reply *YES* to confirm.";
        }
        return null;
    }

    protected function sendMessage(string $phone, string $message, ConversationSession $c): void
    {
        $this->logMessage($c, 'system', 0, $message); // Log outbound
        Http::withToken(config('whatsapp.whatchimp.api_key'))
            ->asForm()
            ->post(config('whatsapp.whatchimp.base_url') . '/whatsapp/send', [
                'phone_number_id' => '325804',
                'phone_number'    => $phone,
                'message'         => $message,
            ]);
    }

    protected function logMessage($c, $type, $id, $text)
    {
        Message::create([
            'conversation_id' => $c->id,
            'trip_id'         => $c->trip_id,
            'sender_type'     => $type,
            'sender_id'       => $id,
            'content'         => $text,
            'type'            => 'text',
            'status'          => 'sent'
        ]);
    }
}
