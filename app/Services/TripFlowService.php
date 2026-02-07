<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    public function createDraftTrip(int $userId, int $convId, string $type): Trip
    {
        return Trip::create([
            'customer_id' => $userId,
            'conversation_id' => $convId,
            'service_type' => $type,
            'status' => 'NEW',
            'payment_method' => 'cash',
            'num_passengers' => 1,
            'trunk_required' => false
        ]);
    }

    public function calculateCost(Trip $trip): float
    {
        try {
            // Ensure trip has locations
            if (!$trip->origin_url || !$trip->destination_url) {
                Log::error('Missing locations for price calculation', [
                    'trip_id' => $trip->id,
                    'origin' => $trip->origin_url,
                    'destination' => $trip->destination_url
                ]);
                throw new \Exception('Missing pickup or destination');
            }

            // Calculate distance (mock or real API)
            $distance = $this->calculateDistance($trip->origin_url, $trip->destination_url);

            // Pricing logic: Base fare + per km rate
            $baseFare = 15.00;
            $perKmRate = 5.00;
            $estimatedPrice = $baseFare + ($distance * $perKmRate);

            // Round to 2 decimal places
            $finalPrice = round($estimatedPrice, 2);

            // Update trip with price
            $trip->update([
                'price' => $finalPrice,
                'status' => 'priced',
                'eta' => $this->estimateTime($distance)
            ]);

            // Create pricing quote record
            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => round($distance, 2),
                'duration' => round($distance * 2.5),
                'base_fare' => $baseFare,
                'total_fare' => $finalPrice,
            ]);

            Log::info('Price calculated successfully', [
                'trip_id' => $trip->id,
                'distance' => $distance,
                'price' => $finalPrice
            ]);

            return $finalPrice;

        } catch (\Exception $e) {
            Log::error('Price calculation failed', [
                'trip_id' => $trip->id,
                'error' => $e->getMessage()
            ]);

            // Fallback price
            $fallbackPrice = 50.00;
            $trip->update([
                'price' => $fallbackPrice,
                'status' => 'priced'
            ]);

            return $fallbackPrice;
        }
    }

    public function savePickup(Trip $trip, array $loc): void
    {
        $trip->update([
            'origin_url' => $loc['raw'],
            'status' => 'pickup_set'
        ]);
    }

    public function saveDestination(Trip $trip, array $loc): void
    {
        $trip->update([
            'destination_url' => $loc['raw'],
            'status' => 'destination_set'
        ]);
    }

    protected function calculateDistance(string $origin, string $destination): float
    {
        // Try to use Google Maps API if key is available
        $apiKey = env('GOOGLE_MAPS_API_KEY');

        if ($apiKey && $this->isValidCoordinate($origin) && $this->isValidCoordinate($destination)) {
            try {
                $response = Http::get('https://maps.googleapis.com/maps/api/distancematrix/json', [
                    'origins' => $origin,
                    'destinations' => $destination,
                    'key' => $apiKey,
                    'mode' => 'driving'
                ]);

                if ($response->successful()) {
                    $data = $response->json();
                    if (isset($data['rows'][0]['elements'][0]['distance']['value'])) {
                        $meters = $data['rows'][0]['elements'][0]['distance']['value'];
                        return $meters / 1000; // Convert to km
                    }
                }
            } catch (\Exception $e) {
                Log::error('Google Maps API failed', ['error' => $e->getMessage()]);
            }
        }

        // Fallback: Calculate based on string difference (mock)
        $diff = abs(strlen($origin) - strlen($destination));
        $distance = min(max($diff * 0.5, 3), 25); // Between 3-25km

        Log::info('Using mock distance calculation', ['distance' => $distance]);

        return $distance;
    }

    protected function isValidCoordinate(string $str): bool
    {
        // Check if it's coordinates (lat,lng) or URL
        return preg_match('/^[-+]?([1-8]?\d(\.\d+)?|90(\.0+)?),\s*[-+]?(180(\.0+)?|((1[0-7]\d)|([1-9]?\d))(\.\d+)?)$/', $str) ||
               str_contains($str, 'http');
    }

    protected function estimateTime(float $distance): int
    {
        // Average speed 30km/h in city + 5 min buffer
        return ceil(($distance / 30) * 60) + 5;
    }
}
