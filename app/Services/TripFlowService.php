<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    public function createDraftTrip($customerId, $conversationId)
    {
        return Trip::create([
            'customer_id'     => $customerId,
            'conversation_id' => $conversationId,
            'status'          => 'NEW',
            'payment_method'  => 'pending',
            'type'            => 'now',
        ]);
    }

    public function saveTripData($tripId, $field, $data)
    {
        $trip = Trip::findOrFail($tripId);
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
            'cargo_details' => $trip->update(['cargo_type' => $data]),
            default => false,
        };
    }

    public function geocodeAddress($address)
    {
        try {
            $response = Http::get("https://maps.googleapis.com/maps/api/geocode/json", [
                'address' => $address,
                'key'     => env('GOOGLE_MAPS_API_KEY'),
            ]);
            $data = $response->json();
            if (($data['status'] ?? '') === 'OK') {
                return [
                    'lat'  => $data['results'][0]['geometry']['location']['lat'],
                    'lng'  => $data['results'][0]['geometry']['location']['lng'],
                    'text' => $data['results'][0]['formatted_address']
                ];
            }
        } catch (\Exception $e) {
            Log::error("Geocoding error: " . $e->getMessage());
        }
        return ['lat' => 22.7196, 'lng' => 75.8577, 'text' => $address]; // Fallback coordinates
    }

    // Inside TripFlowService.php
    public function generateQuote($tripId)
    {
        $trip = Trip::findOrFail($tripId);

        $dist = $this->calculateDistance(
            $trip->origin_lat,
            $trip->origin_long,
            $trip->destination_lat,
            $trip->destination_long
        );

        $dist = ($dist == 0) ? 5.0 : $dist;
        $totalFare = 80 + ($dist * 18);

        // ✅ FIXED: Added 'duration' to resolve SQL error 1364
        $quote = PricingQuote::create([
            'trip_id'    => $trip->id,
            'distance'   => round($dist, 2),
            'duration'   => round($dist * 2.5), // Estimate: 2.5 mins per km
            'base_fare'  => 80,
            'total_fare' => round($totalFare),
        ]);

        $trip->update(['quote_id' => $quote->id, 'status' => 'QUOTED']);
        return $quote;
    }

    // ✅ REQUIRED: Haversine formula for distance calculation
    protected function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $r = 6371; // Earth's radius in km
        $p = pi() / 180;
        $a = 0.5 - cos(($lat2 - $lat1) * $p) / 2 +
            cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p)) / 2;
        return 2 * $r * asin(sqrt($a));
    }

    public function getTripSummary($tripId)
    {
        $trip = Trip::with('quote')->findOrFail($tripId);
        return "📋 *Official Trip Quote*\n\n"
            . "📍 *From:* {$trip->origin_text}\n"
            . "📍 *To:* {$trip->destination_text}\n"
            . "💰 *Total Fare:* ₹{$trip->quote->total_fare}\n\n"
            . "Reply *YES* to confirm ✅";
    }

    public function confirmTrip($conversation)
    {
        return Trip::where('id', $conversation->trip_id)->update(['status' => 'CONFIRMED']);
    }
}
