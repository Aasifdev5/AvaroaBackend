<?php

namespace App\Services;

use App\Models\User;
use App\Models\ConversationSession;
use App\Models\Trip;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class WhatsAppService
{
    protected $flow;

    public function __construct(TripFlowService $flow)
    {
        $this->flow = $flow;
    }

    public function handleWebhook(array $payload)
    {
        $from = $payload['chat_id'] ?? null;
        $text = trim($payload['user_message'] ?? '');
        $phone = preg_replace('/[^0-9]/', '', $from);

        if (!$phone || $text === '') return;

        try {
            DB::transaction(function () use ($phone, $text) {
                $customer = User::firstOrCreate(
                    ['whatsapp_number' => $phone],
                    ['name' => 'Customer ' . substr($phone, -4), 'account_type' => 'customer']
                );

                $conversation = ConversationSession::firstOrCreate(
                    ['customer_id' => $customer->id],
                    ['state' => 'NEW', 'missing_data' => []]
                );

                // Start / Reset Trigger
                $triggers = ['hi', 'hello', 'start', 'hola'];
                if (in_array(strtolower($text), $triggers)) {
                    $trip = $this->flow->createDraftTrip($customer->id, $conversation->id);

                    $conversation->update([
                        'state' => 'COLLECTING_PICKUP',
                        'trip_id' => $trip->id,
                        'missing_data' => []
                    ]);

                    $this->sendMessage($phone, config('whatsapp.messages.welcome'));
                    return;
                }

                $reply = $this->processAIState($conversation, $text);
                if ($reply) $this->sendMessage($phone, $reply);
            });
        } catch (\Exception $e) {
            Log::error("Bot Transaction Error: " . $e->getMessage());
        }
    }

    protected function processAIState(ConversationSession $c, string $text): ?string
    {
        switch ($c->state) {
            case 'COLLECTING_PICKUP':
                $extracted = $this->extractEntity($text, 'pickup address');
                $geo = $this->flow->geocodeAddress($extracted);
                $this->flow->saveTripData($c->trip_id, 'pickup', $geo);
                $c->update(['state' => 'COLLECTING_DELIVERY']);
                return config('whatsapp.messages.ask_delivery');

            case 'COLLECTING_DELIVERY':
                $extracted = $this->extractEntity($text, 'delivery address');
                $geo = $this->flow->geocodeAddress($extracted);
                $this->flow->saveTripData($c->trip_id, 'delivery', $geo);
                $c->update(['state' => 'COLLECTING_CARGO']);
                return config('whatsapp.messages.ask_cargo');

            case 'COLLECTING_CARGO':
                $this->flow->saveTripData($c->trip_id, 'cargo_details', $text);
                $c->update(['state' => 'COLLECTING_WHEN']);
                return config('whatsapp.messages.ask_when');

            case 'COLLECTING_WHEN':
                Trip::find($c->trip_id)->update(['type' => strtolower($text)]);
                $c->update(['state' => 'COLLECTING_PAYMENT']);
                return config('whatsapp.messages.ask_payment');

            case 'COLLECTING_PAYMENT':
                $trip = Trip::find($c->trip_id);
                $trip->update(['payment_method' => strtolower($text)]);
                $this->flow->generateQuote($trip->id);
                $c->update(['state' => 'CONFIRM_SUMMARY']);
                return $this->flow->getTripSummary($trip->id);

            case 'CONFIRM_SUMMARY':
                if (str_contains(strtolower($text), 'yes')) {
                    $trip = $this->flow->confirmTrip($c);

                    // Create Payment Record
                    Payment::create([
                        'trip_id' => $trip->id,
                        'user_id' => $c->customer_id,
                        'amount'  => $trip->quote->total_fare,
                        'method'  => $trip->payment_method,
                        'status'  => 'pending'
                    ]);

                    $c->update(['state' => 'CONFIRMED']);
                    return str_replace('{{trip_id}}', $trip->id, config('whatsapp.messages.confirmed'));
                }
                return config('whatsapp.messages.confirm_prompt');

            default:
                return "Type *hi* to start a new booking.";
        }
    }

    protected function extractEntity(string $text, string $entity): string
    {
        try {
            $response = Http::withToken(env('OPENAI_API_KEY'))
                ->timeout(15)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o-mini',
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => "Extract ONLY the $entity. Respond with ONLY the address string. If not found, return 'NONE'."
                        ],
                        ['role' => 'user', 'content' => $text]
                    ]
                ]);

            $resBody = $response->json();
            if (isset($resBody['choices'][0]['message']['content'])) {
                $extracted = trim($resBody['choices'][0]['message']['content']);
                return ($extracted !== 'NONE') ? $extracted : $text;
            }
            return $text;
        } catch (\Exception $e) {
            Log::error("AI Extraction Exception: " . $e->getMessage());
            return $text;
        }
    }

    protected function sendMessage(string $phone, string $message): void
    {
        $apiKey = config('whatsapp.whatchimp.api_key');
        $baseUrl = config('whatsapp.whatchimp.base_url');

        Http::withToken($apiKey)
            ->asForm()
            ->withHeaders(['Accept' => 'application/json'])
            ->post($baseUrl . '/whatsapp/send', [
                'phone_number_id' => '325804',
                'phone_number'    => $phone,
                'message'         => $message,
            ]);
    }
}
