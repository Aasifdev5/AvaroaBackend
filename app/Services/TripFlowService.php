<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    /**
     * Step 1: Create the initial draft trip record
     */
    public function createDraftTrip($customerId, $conversationId)
    {
        return Trip::create([
            'customer_id'     => $customerId,
            'conversation_id' => $conversationId,
            'status'          => 'NEW',
            'type'            => 'now',
            'payment_method'  => 'cash',
        ]);
    }

    /**
     * Step 2: Save data points
     */
    public function saveTripData($tripId, $field, $data)
    {
        $trip = Trip::find($tripId);
        if (!$trip) return false;

        return match ($field) {
            'pickup' => $trip->update([
                'origin_text' => $data['text'],
                'origin_lat'  => $data['lat'],
                'origin_long' => $data['lng'],
            ]),
            'delivery' => $trip->update([
                'destination_text' => $data['text'],
                'destination_lat'  => $data['lat'],
                'destination_long' => $data['lng'],
            ]),
            'cargo_details' => $trip->update([
                'cargo_type' => $data,
                'notes'      => $data,
            ]),
            default => false,
        };
    }

    /**
     * Step 3: MOCK Geocoding (No API Key Required)
     */
    public function geocodeAddress($address)
    {
        Log::info("Mocking Geocode for: " . $address);

        // If it's a real WhatsApp pin, we still parse it
        if (str_starts_with($address, 'LOC:')) {
            $coords = explode(',', str_replace('LOC:', '', $address));
            return [
                'lat'  => $coords[0],
                'lng'  => $coords[1],
                'text' => 'WhatsApp Shared Location'
            ];
        }

        // MOCK DATA: Returns Indore Railway Station for Pickup
        // and Rajwada for Delivery based on simple logic
        static $mockToggle = true;

        if ($mockToggle) {
            $mockToggle = false;
            return [
                'lat'  => 22.7177,
                'lng'  => 75.8690,
                'text' => $address . " (Mocked: Indore Station)"
            ];
        } else {
            $mockToggle = true;
            return [
                'lat'  => 22.7155,
                'lng'  => 75.8537,
                'text' => $address . " (Mocked: Rajwada)"
            ];
        }
    }

    /**
     * Step 4: Generate Quote
     */
    public function generateQuote($tripId)
    {
        $trip = Trip::find($tripId);
        if (!$trip || !$trip->origin_lat) return null;

        $dist = $this->calculateDistance(
            $trip->origin_lat, $trip->origin_long,
            $trip->destination_lat, $trip->destination_long
        );

        // Ensure at least some distance for the mock
        if ($dist == 0) $dist = 5.5;

        $totalFare = 80 + ($dist * 18);

        $quote = PricingQuote::create([
            'trip_id'    => $trip->id,
            'distance'   => round($dist, 2),
            'duration'   => round($dist * 2),
            'base_fare'  => 80,
            'total_fare' => round($totalFare),
            'inputs'     => json_encode(['cargo' => $trip->cargo_type]),
        ]);

        $trip->update(['quote_id' => $quote->id, 'status' => 'QUOTED']);
        $this->logStatusChange($trip->id, 'QUOTED', "Mock Quote Generated");

        return $quote;
    }

    /**
     * Step 5: Confirm
     */
    public function confirmTrip($conversation)
    {
        $trip = Trip::find($conversation->trip_id);
        if ($trip) {
            $trip->update(['status' => 'CONFIRMED']);
            $this->logStatusChange($trip->id, 'CONFIRMED', "Confirmed via Mock Flow");
        }
        return $trip;
    }

    public function getTripSummary($tripId)
    {
        $trip = Trip::with('quote')->find($tripId);
        if (!$trip || !$trip->quote) return "⚠️ Summary unavailable.";

        return "📋 *Booking Summary (TEST MODE)*\n\n"
            . "📍 *From:* {$trip->origin_text}\n"
            . "📍 *To:* {$trip->destination_text}\n"
            . "📦 *Cargo:* {$trip->cargo_type}\n"
            . "💰 *Total Fare:* ₹{$trip->quote->total_fare}\n\n"
            . "Reply *YES* to confirm!";
    }

    protected function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $r = 6371;
        $p = pi() / 180;
        $a = 0.5 - cos(($lat2 - $lat1) * $p)/2 + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p))/2;
        return 2 * $r * asin(sqrt($a));
    }

    protected function logStatusChange($tripId, $status, $notes = null)
    {
        OrderStatusHistory::create([
            'trip_id' => $tripId,
            'status' => $status,
            'changed_by' => 1,
            'notes' => $notes
        ]);
    }
}
