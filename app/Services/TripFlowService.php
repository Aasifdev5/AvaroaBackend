<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    // Average speed for time estimation (km/h)
    protected const AVERAGE_SPEED_KMH = 25;

    // Time-based fare rate (Bs per minute)
    protected const FARE_PER_MINUTE = 1.20;

    // Minimum price in Bs
    protected const MINIMUM_PRICE = 15.00;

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
     * Calculate trip cost with time-based fare (1.20 Bs per minute)
     * Uses real distance to estimate time, then calculates fare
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
                // Don't throw exception, use fallback with warning
                return $this->getFallbackPrice($trip);
            }

            // Calculate real distance using Google Maps or Haversine
            $distanceKm = $this->calculateDistance($trip->origin_url, $trip->destination_url);

            // Validate distance is reasonable
            if ($distanceKm <= 0) {
                Log::warning('Invalid distance calculated', [
                    'trip_id' => $trip->id,
                    'distance_km' => $distanceKm
                ]);
                return $this->getFallbackPrice($trip);
            }

            // Calculate estimated time in minutes based on distance and average speed
            $estimatedMinutes = $this->estimateTime($distanceKm);

            // Ensure minimum time of 5 minutes
            if ($estimatedMinutes < 5) {
                $estimatedMinutes = 5;
                Log::info('Adjusted minimum time', ['trip_id' => $trip->id, 'minutes' => $estimatedMinutes]);
            }

            // Calculate fare: minutes * 1.20 Bs
            $fareRaw = $estimatedMinutes * self::FARE_PER_MINUTE;

            // Ensure minimum price
            if ($fareRaw < self::MINIMUM_PRICE) {
                $fareRaw = self::MINIMUM_PRICE;
                Log::info('Applied minimum price', ['trip_id' => $trip->id, 'min_price' => self::MINIMUM_PRICE]);
            }

            $finalPrice = round($fareRaw, 2); // Round to 2 decimal places

            // Update trip with price, distance, and time
            $trip->update([
                'price' => $finalPrice,
                'status' => 'priced',
                'distance' => round($distanceKm, 2),
                'eta' => $estimatedMinutes
            ]);

            // Create pricing quote record
            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => round($distanceKm, 2),
                'duration' => $estimatedMinutes,
                'base_fare' => 0, // No base fare in time-based system
                'per_minute_rate' => self::FARE_PER_MINUTE,
                'total_fare' => $finalPrice,
            ]);

            Log::info('Time-based fare calculated successfully', [
                'trip_id' => $trip->id,
                'distance_km' => $distanceKm,
                'estimated_minutes' => $estimatedMinutes,
                'fare_raw' => $fareRaw,
                'fare_rounded' => $finalPrice
            ]);

            return $finalPrice;

        } catch (\Exception $e) {
            Log::error('Price calculation failed', [
                'trip_id' => $trip->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $this->getFallbackPrice($trip);
        }
    }

    /**
     * Get fallback price when calculation fails
     */
    protected function getFallbackPrice(Trip $trip): float
    {
        $fallbackPrice = self::MINIMUM_PRICE;

        $trip->update([
            'price' => $fallbackPrice,
            'status' => 'priced',
            'eta' => 10 // Default 10 minutes
        ]);

        Log::info('Using fallback price', [
            'trip_id' => $trip->id,
            'price' => $fallbackPrice
        ]);

        return $fallbackPrice;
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
     * Uses Google Maps Distance Matrix API first, falls back to Haversine
     */
    protected function calculateDistance(string $origin, string $destination): float
    {
        // Try Google Maps Distance Matrix API first for real driving distance
        $apiKey = config('services.google.maps_api_key') ?? env('GOOGLE_MAPS_API_KEY');

        $originCoords = $this->extractCoords($origin);
        $destCoords = $this->extractCoords($destination);

        if ($apiKey && $originCoords && $destCoords) {
            try {
                $response = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/distancematrix/json', [
                    'origins' => $originCoords,
                    'destinations' => $destCoords,
                    'key' => $apiKey,
                    'mode' => 'driving'
                ]);

                if ($response->successful()) {
                    $data = $response->json();

                    // Check if we got valid distance data
                    if (isset($data['rows'][0]['elements'][0]['distance']['value'])) {
                        $meters = $data['rows'][0]['elements'][0]['distance']['value'];
                        $distance = $meters / 1000; // Convert to km

                        Log::info('Google Maps distance calculated', [
                            'origin' => $originCoords,
                            'destination' => $destCoords,
                            'distance_km' => $distance
                        ]);

                        return max($distance, 0.5); // Minimum 0.5 km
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
            $straightLineDistance = $this->calculateHaversineDistance($originCoords, $destCoords);

            // Add 40% for actual road distance (more realistic than straight line)
            $adjustedDistance = $straightLineDistance * 1.4;

            Log::info('Haversine distance calculated', [
                'straight_line_km' => $straightLineDistance,
                'adjusted_km' => $adjustedDistance
            ]);

            return max($adjustedDistance, 0.5);
        }

        // Final fallback: mock distance based on typical urban trip (3-8 km)
        $mockDistance = mt_rand(30, 80) / 10; // 3.0 to 8.0 km

        Log::info('Using mock distance fallback', ['distance_km' => $mockDistance]);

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
     * Estimate trip time in minutes based on distance and average speed
     * Formula: time (hours) = distance (km) / speed (km/h)
     * Then convert to minutes and round up
     */
    protected function estimateTime(float $distance): int
    {
        // Calculate time in hours: distance / speed
        $timeHours = $distance / self::AVERAGE_SPEED_KMH;

        // Convert to minutes
        $timeMinutes = $timeHours * 60;

        // Round up to nearest integer (ceil)
        $estimatedMinutes = (int) ceil($timeMinutes);

        // Ensure minimum of 5 minutes
        if ($estimatedMinutes < 5) {
            $estimatedMinutes = 5;
        }

        Log::info('Time estimated from distance', [
            'distance_km' => $distance,
            'average_speed_kmh' => self::AVERAGE_SPEED_KMH,
            'time_hours' => $timeHours,
            'time_minutes_raw' => $timeMinutes,
            'time_minutes_rounded' => $estimatedMinutes
        ]);

        return $estimatedMinutes;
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
