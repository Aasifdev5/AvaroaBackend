<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;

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
            'cargo_details' => $trip->update([
                'cargo_type' => $data
            ]),
            default => false,
        };
    }

    public function geocodeAddress(string $address): array
    {
        $response = Http::get(
            'https://maps.googleapis.com/maps/api/geocode/json',
            [
                'address' => $address,
                'key'     => env('GOOGLE_MAPS_API_KEY')
            ]
        );

        $json = $response->json();

        return [
            'lat'  => $json['results'][0]['geometry']['location']['lat'] ?? 0,
            'lng'  => $json['results'][0]['geometry']['location']['lng'] ?? 0,
            'text' => $json['results'][0]['formatted_address'] ?? $address,
        ];
    }

    public function reverseGeocode(float $lat, float $lng): array
    {
        $response = Http::get(
            'https://maps.googleapis.com/maps/api/geocode/json',
            [
                'latlng' => "$lat,$lng",
                'key'    => env('GOOGLE_MAPS_API_KEY')
            ]
        );

        $json = $response->json();

        return [
            'lat'  => $lat,
            'lng'  => $lng,
            'text' => $json['results'][0]['formatted_address'] ?? 'Pinned location',
        ];
    }

    public function generateQuote($tripId)
    {
        $trip = Trip::findOrFail($tripId);

        $distance = $this->calculateDistance(
            $trip->origin_lat,
            $trip->origin_long,
            $trip->destination_lat,
            $trip->destination_long
        );

        $distance = max($distance, 5);

        $quote = PricingQuote::create([
            'trip_id'    => $trip->id,
            'distance'   => round($distance, 2),
            'duration'   => round($distance * 2.5),
            'base_fare'  => 100,
            'total_fare' => round(100 + ($distance * 15)),
        ]);

        $trip->update([
            'quote_id' => $quote->id,
            'status'   => 'QUOTED'
        ]);

        return $quote;
    }

    public function getTripSummary($tripId): string
    {
        $trip = Trip::with('quote')->findOrFail($tripId);

        return
            "Your trip quote: Bs{$trip->quote->total_fare}\n" .
            "Pickup: {$trip->origin_text}\n" .
            "Drop-off: {$trip->destination_text}\n" .
            "Cargo: {$trip->cargo_type}\n" .
            "Time: {$trip->type}\n" .
            "Payment: {$trip->payment_method}\n" .
            "❓ Please reply YES to confirm";
    }

    protected function calculateDistance($lat1, $lon1, $lat2, $lon2): float
    {
        $r = 6371;
        $p = pi() / 180;

        $a = 0.5 -
            cos(($lat2 - $lat1) * $p) / 2 +
            cos($lat1 * $p) *
            cos($lat2 * $p) *
            (1 - cos(($lon2 - $lon1) * $p)) / 2;

        return 2 * $r * asin(sqrt($a));
    }
}
