<?php

namespace App\Services;

use App\Models\User;
use App\Models\ConversationSession;
use App\Models\Trip;
use App\Models\Payment;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    protected TripFlowService $flow;

    public function __construct(TripFlowService $flow)
    {
        $this->flow = $flow;
    }

    public function handleWebhook(array $payload): void
    {
        $from = $payload['chat_id'] ?? null;
        $raw  = $payload['user_message'] ?? null;

        if (!$from || !$raw) return;

        $phone = preg_replace('/[^0-9]/', '', $from);

        $message = $this->normalizeIncomingMessage($raw);
        if (!$message) return;

        // ❌ Never respond to our own messages
        if ($this->isBotEcho($message)) return;

        try {
            DB::transaction(function () use ($phone, $message) {

                $customer = User::firstOrCreate(
                    ['whatsapp_number' => $phone],
                    ['account_type' => 'customer']
                );

                $conversation = ConversationSession::firstOrCreate(
                    ['customer_id' => $customer->id],
                    ['state' => 'NEW']
                );

                // RESET
                if (
                    $message['type'] === 'text' &&
                    in_array(strtolower($message['text']), ['reset', 'reiniciar'])
                ) {
                    $conversation->update(['state' => 'NEW', 'trip_id' => null]);

                    $this->sendMessage(
                        $phone,
                        "Where should we pick up the cargo?",
                        $conversation
                    );
                    return;
                }

                $reply = $this->processState($conversation, $message);

                if ($reply) {
                    $this->sendMessage($phone, $reply, $conversation);
                }
            });
        } catch (\Throwable $e) {
            Log::error("WhatsApp Error: " . $e->getMessage());
        }
    }

    // =======================
    // STATE MACHINE
    // =======================

    protected function processState(ConversationSession $c, array $msg): ?string
    {
        // STEP 1 – Greeting
        if ($c->state === 'NEW') {
            $trip = $this->flow->createDraftTrip($c->customer_id, $c->id);

            $c->update([
                'state'   => 'COLLECTING_PICKUP',
                'trip_id' => $trip->id
            ]);

            return "Hi! 🚚 Welcome to CargoFlow. Where should we pick up the cargo?";
        }

        $trip = Trip::find($c->trip_id);
        if (!$trip) {
            return "Hi! 🚚 Where should we pick up the cargo?";
        }

        switch ($c->state) {

            case 'COLLECTING_PICKUP':
                $geo = $this->resolveLocation($msg);
                if (!$geo) return "Sorry, can you please clarify?";

                $this->flow->saveTripData($trip->id, 'pickup', $geo);
                $c->update(['state' => 'COLLECTING_DELIVERY']);

                return "Where should we deliver it?";

            case 'COLLECTING_DELIVERY':
                $geo = $this->resolveLocation($msg);
                if (!$geo) return "Sorry, can you please clarify?";

                $this->flow->saveTripData($trip->id, 'delivery', $geo);
                $c->update(['state' => 'COLLECTING_CARGO']);

                return "What is the cargo? Approximate weight? Is it fragile?";

            case 'COLLECTING_CARGO':
                if ($msg['type'] !== 'text') {
                    return "Sorry, can you please clarify?";
                }

                $this->flow->saveTripData($trip->id, 'cargo_details', $msg['text']);
                $c->update(['state' => 'COLLECTING_WHEN']);

                return "When do you need it? Now / today / tomorrow / specific time?";

            case 'COLLECTING_WHEN':
                if ($msg['type'] !== 'text') {
                    return "Sorry, can you please clarify?";
                }

                $trip->update(['type' => strtolower(trim($msg['text']))]);
                $c->update(['state' => 'COLLECTING_PAYMENT']);

                return "How will you pay? Cash / UPI / Card";

            case 'COLLECTING_PAYMENT':
                if ($msg['type'] !== 'text') {
                    return "Please choose a payment method: Cash / UPI / Card";
                }

                $method = strtolower(trim($msg['text']));

                // ✅ STRICT validation
                if (!in_array($method, ['cash', 'upi', 'card'])) {
                    return "❌ Invalid payment method. Please reply with Cash, UPI, or Card.";
                }

                $trip->update(['payment_method' => $method]);

                // ✅ Always generate quote AFTER valid payment
                $this->flow->generateQuote($trip->id);

                $c->update(['state' => 'CONFIRM_SUMMARY']);

                return $this->flow->getTripSummary($trip->id);

            case 'CONFIRM_SUMMARY':
                if (
                    $msg['type'] === 'text' &&
                    in_array(strtolower(trim($msg['text'])), ['yes', 'sí', 'si'])
                ) {
                    $trip = Trip::with('quote')->findOrFail($trip->id);

                    // ✅ SAFETY NET
                    $safeMethod = in_array($trip->payment_method, ['cash', 'upi', 'card'])
                        ? $trip->payment_method
                        : 'cash';

                    $payment = Payment::create([
                        'trip_id' => $trip->id,
                        'user_id' => $c->customer_id,
                        'amount'  => $trip->quote->total_fare,
                        'method'  => $safeMethod,
                        'status'  => 'pending'
                    ]);

                    $trip->update([
                        'payment_id' => $payment->id,
                        'status'     => 'CONFIRMED'
                    ]);

                    $c->update(['state' => 'CONFIRMED']);

                    return "✅ Booking confirmed!\nAssigning the nearest available driver.\nThank you!";
                }

                return "❓ Please reply YES to confirm.";
        }

        return null;
    }

    // =======================
    // HELPERS
    // =======================

    protected function normalizeIncomingMessage($raw): ?array
    {
        if (is_string($raw)) {
            return [
                'type' => 'text',
                'text' => trim($raw)
            ];
        }

        if (is_array($raw) && ($raw['type'] ?? null) === 'location') {
            return [
                'type' => 'location',
                'lat'  => $raw['latitude'],
                'lng'  => $raw['longitude'],
                'text' => $raw['address'] ?? 'Pinned location'
            ];
        }

        return null;
    }

    protected function resolveLocation(array $msg): ?array
    {
        if ($msg['type'] === 'location') {
            return $this->flow->reverseGeocode($msg['lat'], $msg['lng']);
        }

        if ($msg['type'] === 'text') {
            return $this->flow->geocodeAddress($msg['text']);
        }

        return null;
    }

    protected function isBotEcho(array $msg): bool
    {
        if ($msg['type'] !== 'text') return false;

        $t = strtolower($msg['text']);

        return str_contains($t, 'welcome to cargoflow')
            || str_contains($t, 'where should we')
            || str_contains($t, 'please reply yes')
            || str_contains($t, 'booking confirmed');
    }

    protected function sendMessage(string $phone, string $message, ConversationSession $c): void
    {
        // ✅ KEEP MESSAGE LOGGING
        Message::create([
            'conversation_id' => $c->id,
            'trip_id'         => $c->trip_id,
            'sender_type'     => 'system',
            'sender_id'       => 0,
            'content'         => $message,
            'type'            => 'text',
            'status'          => 'sent'
        ]);

        Http::withToken(config('whatsapp.whatchimp.api_key'))
            ->asForm()
            ->post(config('whatsapp.whatchimp.base_url') . '/whatsapp/send', [
                'phone_number_id' => '325804',
                'phone_number'    => $phone,
                'message'         => $message,
            ]);
    }
}
