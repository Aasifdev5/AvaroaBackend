<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    /**
     * Create a new draft trip
     */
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

    /**
     * Calculate trip cost with distance estimation
     */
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

            // Calculate distance
            $distance = $this->calculateDistance($trip->origin_url, $trip->destination_url);

            // Pricing logic: Base fare + per km rate
            $baseFare = 15.00;
            $perKmRate = 5.00;
            $estimatedPrice = $baseFare + ($distance * $perKmRate);

            // Round to 2 decimal places
            $finalPrice = round($estimatedPrice, 2);

            // Update trip with price and distance
            $trip->update([
                'price' => $finalPrice,
                'status' => 'priced',
                'distance' => round($distance, 2),
                'eta' => $this->estimateTime($distance)
            ]);

            // Create pricing quote record
            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => round($distance, 2),
                'duration' => round($distance * 2.5), // Rough estimate: 2.5 min per km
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

    /**
     * Save pickup location with coordinates
     */
    public function savePickup(Trip $trip, array $loc): void
    {
        $trip->update([
            'origin_url' => $loc['raw'],
            'origin_lat' => $loc['latitude'] ?? null,
            'origin_lng' => $loc['longitude'] ?? null,
            'status' => 'pickup_set'
        ]);

        Log::info('Pickup saved', [
            'trip_id' => $trip->id,
            'url' => $loc['raw'],
            'coords' => ($loc['latitude'] ?? null) . ',' . ($loc['longitude'] ?? null)
        ]);
    }

    /**
     * Save destination location with coordinates
     */
    public function saveDestination(Trip $trip, array $loc): void
    {
        $trip->update([
            'destination_url' => $loc['raw'],
            'destination_lat' => $loc['latitude'] ?? null,
            'destination_lng' => $loc['longitude'] ?? null,
            'status' => 'destination_set'
        ]);

        Log::info('Destination saved', [
            'trip_id' => $trip->id,
            'url' => $loc['raw'],
            'coords' => ($loc['latitude'] ?? null) . ',' . ($loc['longitude'] ?? null)
        ]);
    }

    /**
     * Calculate distance between origin and destination
     */
    protected function calculateDistance(string $origin, string $destination): float
    {
        // Try Google Maps API first
        $apiKey = config('services.google.maps_api_key') ?? env('GOOGLE_MAPS_API_KEY');

        $originCoords = $this->extractCoords($origin);
        $destCoords = $this->extractCoords($destination);

        if ($apiKey && $originCoords && $destCoords) {
            try {
                $response = Http::get('https://maps.googleapis.com/maps/api/distancematrix/json', [
                    'origins' => $originCoords,
                    'destinations' => $destCoords,
                    'key' => $apiKey,
                    'mode' => 'driving'
                ]);

                if ($response->successful()) {
                    $data = $response->json();

                    if (isset($data['rows'][0]['elements'][0]['distance']['value'])) {
                        $meters = $data['rows'][0]['elements'][0]['distance']['value'];
                        $distance = $meters / 1000; // Convert to km

                        Log::info('Google Maps distance calculated', [
                            'origin' => $originCoords,
                            'destination' => $destCoords,
                            'distance_km' => $distance
                        ]);

                        return $distance;
                    }

                    if (isset($data['rows'][0]['elements'][0]['status'])) {
                        Log::warning('Google Maps API element status', [
                            'status' => $data['rows'][0]['elements'][0]['status']
                        ]);
                    }
                }
            } catch (\Exception $e) {
                Log::error('Google Maps API failed', ['error' => $e->getMessage()]);
            }
        }

        // Fallback: Haversine formula for straight-line distance
        if ($originCoords && $destCoords) {
            $distance = $this->calculateHaversineDistance($originCoords, $destCoords);

            // Add 30% for actual road distance
            $adjustedDistance = $distance * 1.3;

            Log::info('Haversine distance calculated', [
                'straight_line' => $distance,
                'adjusted' => $adjustedDistance
            ]);

            return $adjustedDistance;
        }

        // Final fallback: mock distance
        $mockDistance = mt_rand(30, 250) / 10; // 3.0 to 25.0 km

        Log::info('Using mock distance', ['distance' => $mockDistance]);

        return $mockDistance;
    }

    /**
     * Extract coordinates from various location formats
     */
    protected function extractCoords(string $str): ?string
    {
        $str = trim($str);

        // Direct coordinates: "40.7128,-74.0060"
        if (preg_match('/^(-?\d+\.?\d*),\s*(-?\d+\.?\d*)$/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with q parameter: maps.google.com?q=40.7128,-74.0060
        if (preg_match('/[?&]q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with ll parameter: maps.google.com?ll=40.7128,-74.0060
        if (preg_match('/[?&]ll=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with @lat,lng: google.com/maps/@40.7128,-74.0060
        if (preg_match('/@(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Short URL or place name - can't extract coordinates
        return null;
    }

    /**
     * Calculate haversine distance between two coordinates
     */
    protected function calculateHaversineDistance(string $origin, string $destination): float
    {
        list($lat1, $lng1) = array_map('floatval', explode(',', $origin));
        list($lat2, $lng2) = array_map('floatval', explode(',', $destination));

        $earthRadius = 6371; // km

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }

    /**
     * Check if string contains valid coordinates
     */
    protected function isValidCoordinate(string $str): bool
    {
        return preg_match('/^[-+]?([1-8]?\d(\.\d+)?|90(\.0+)?),\s*[-+]?(180(\.0+)?|((1[0-7]\d)|([1-9]?\d))(\.\d+)?)$/', $str) ||
               preg_match('/q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str) ||
               preg_match('/ll=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str) ||
               preg_match('/@(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str);
    }

    /**
     * Estimate trip time in minutes
     */
    protected function estimateTime(float $distance): int
    {
        // Average speed 25km/h in city traffic + 5 min buffer
        return ceil(($distance / 25) * 60) + 5;
    }

    /**
     * Get trip summary for completion message
     */
    public function getTripSummary(Trip $trip): array
    {
        return [
            'pickup' => $trip->origin_url,
            'destination' => $trip->destination_url,
            'price' => $trip->price,
            'distance' => $trip->distance ?? ($trip->pricingQuote?->distance ?? null),
            'eta' => $trip->eta,
        ];
    }
}
