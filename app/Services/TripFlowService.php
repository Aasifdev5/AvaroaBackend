<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    public function createDraftTrip($customerId, $conversationId)
    {
        return Trip::create([
            'customer_id'     => $customerId,
            'conversation_id' => $conversationId,
            'status'          => 'NEW',
        ]);
    }

    public function saveTripData($tripId, $field, $data)
    {
        $trip = Trip::find($tripId);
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
        Log::info("Geocoding address: " . $address);

        try {
            $response = Http::get("https://maps.googleapis.com/maps/api/geocode/json", [
                'address' => $address,
                'key'     => env('GOOGLE_MAPS_API_KEY'),
            ]);

            $data = $response->json();

            if (isset($data['status']) && $data['status'] === 'OK') {
                $location = $data['results'][0]['geometry']['location'];
                $formattedAddress = $data['results'][0]['formatted_address'];

                return [
                    'lat'  => $location['lat'],
                    'lng'  => $location['lng'],
                    'text' => $formattedAddress // Uses Google's cleaned address
                ];
            }

            Log::warning("Geocoding failed for: {$address}. Status: " . ($data['status'] ?? 'Unknown'));
        } catch (\Exception $e) {
            Log::error("Google Geocoding Exception: " . $e->getMessage());
        }

        // Fallback to coordinates in Central Indore if API fails
        return [
            'lat'  => 22.7196,
            'lng'  => 75.8577,
            'text' => $address
        ];
    }

    public function generateQuote($tripId)
    {
        $trip = Trip::find($tripId);
        $dist = $this->calculateDistance(
            $trip->origin_lat,
            $trip->origin_long,
            $trip->destination_lat,
            $trip->destination_long
        );

        $dist = ($dist == 0) ? 5.0 : $dist;
        $totalFare = 80 + ($dist * 18);

        $quote = PricingQuote::create([
            'trip_id'    => $trip->id,
            'distance'   => round($dist, 2),
            'duration'   => round($dist * 2.5),
            'base_fare'  => 80,
            'total_fare' => round($totalFare),
        ]);

        $trip->update(['quote_id' => $quote->id, 'status' => 'QUOTED']);
        return $quote;
    }

    public function getTripSummary($tripId)
    {
        $trip = Trip::with('quote')->find($tripId);
        return "📋 *Official Trip Quote*\n\n"
            . "📍 *From:* {$trip->origin_text}\n"
            . "📍 *To:* {$trip->destination_text}\n"
            . "💰 *Total Fare:* ₹{$trip->quote->total_fare}\n\n"
            . "Reply *YES* to confirm ✅";
    }

    public function confirmTrip($conversation)
    {
        $trip = Trip::find($conversation->trip_id);
        $trip->update(['status' => 'CONFIRMED']);
        return $trip;
    }

    protected function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $r = 6371;
        $p = pi() / 180;
        $a = 0.5 - cos(($lat2 - $lat1) * $p) / 2 + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p)) / 2;
        return 2 * $r * asin(sqrt($a));
    }
}
