<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    // Average speed for time estimation (km/h) - Urban delivery average
    protected const AVERAGE_SPEED_KMH = 25;

    // Time-based fare rate (Bs per minute) - CLIENT REQUIREMENT: 1.20 Bs per minute
    protected const FARE_PER_MINUTE = 1.20;

    // Minimum price in Bs (12.5 minutes × 1.20 Bs/min = 15 Bs)
    protected const MINIMUM_PRICE = 15.00;

    // Minimum distance to charge (km) - prevents abuse
    protected const MINIMUM_DISTANCE_KM = 0.5;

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
     * NO RANDOM FALLBACKS - Always uses real calculations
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
                throw new \Exception('Pickup and destination locations are required');
            }

            // Calculate real distance using Google Maps or Haversine
            $distanceKm = $this->calculateDistance($trip->origin_url, $trip->destination_url);

            // Validate distance is reasonable
            if ($distanceKm <= 0) {
                Log::error('Invalid distance calculated', [
                    'trip_id' => $trip->id,
                    'distance_km' => $distanceKm
                ]);
                throw new \Exception('Could not calculate valid distance between locations');
            }

            // Ensure minimum distance
            if ($distanceKm < self::MINIMUM_DISTANCE_KM) {
                $distanceKm = self::MINIMUM_DISTANCE_KM;
                Log::info('Applied minimum distance', ['trip_id' => $trip->id, 'distance_km' => $distanceKm]);
            }

            // Calculate estimated time in minutes based on distance and average speed
            $estimatedMinutes = $this->estimateTime($distanceKm);

            // Ensure minimum time of 12.5 minutes (15 Bs / 1.20 Bs per minute)
            if ($estimatedMinutes < 12.5) {
                $estimatedMinutes = 12.5;
                Log::info('Applied minimum time for pricing', ['trip_id' => $trip->id, 'minutes' => $estimatedMinutes]);
            }

            // Calculate fare: minutes × 1.20 Bs - CLIENT REQUIREMENT
            $fareRaw = $estimatedMinutes * self::FARE_PER_MINUTE;

            // Round to 2 decimal places
            $finalPrice = round($fareRaw, 2);

            // Update trip with price, distance, and time
            $trip->update([
                'price' => $finalPrice,
                'status' => 'priced',
                'distance' => round($distanceKm, 2),
                'eta' => (int) ceil($estimatedMinutes)
            ]);

            // Create pricing quote record for transparency
            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => round($distanceKm, 2),
                'duration' => $estimatedMinutes,
                'base_fare' => 0,
                'per_minute_rate' => self::FARE_PER_MINUTE,
                'total_fare' => $finalPrice,
                'calculation_method' => $this->getCalculationMethod(),
            ]);

            Log::info('Time-based fare calculated successfully', [
                'trip_id' => $trip->id,
                'distance_km' => $distanceKm,
                'estimated_minutes' => $estimatedMinutes,
                'fare_per_minute' => self::FARE_PER_MINUTE,
                'calculated_fare' => $fareRaw,
                'final_price' => $finalPrice
            ]);

            return $finalPrice;

        } catch (\Exception $e) {
            Log::error('Price calculation failed - using minimum', [
                'trip_id' => $trip->id,
                'error' => $e->getMessage()
            ]);

            // ONLY use minimum price (15 Bs) when calculation completely fails
            // This represents 12.5 minutes of service
            return $this->applyMinimumPrice($trip);
        }
    }

    /**
     * Apply minimum price when calculation fails
     */
    protected function applyMinimumPrice(Trip $trip): float
    {
        $minimumPrice = self::MINIMUM_PRICE;
        $minimumMinutes = 12.5; // 15 Bs / 1.20 Bs per minute

        $trip->update([
            'price' => $minimumPrice,
            'status' => 'priced',
            'distance' => 5.0, // Assume 5km as reasonable minimum
            'eta' => (int) ceil($minimumMinutes)
        ]);

        PricingQuote::create([
            'trip_id' => $trip->id,
            'distance' => 5.0,
            'duration' => $minimumMinutes,
            'base_fare' => 0,
            'per_minute_rate' => self::FARE_PER_MINUTE,
            'total_fare' => $minimumPrice,
            'calculation_method' => 'minimum_fallback',
        ]);

        Log::info('Applied minimum price due to calculation failure', [
            'trip_id' => $trip->id,
            'price' => $minimumPrice,
            'equivalent_minutes' => $minimumMinutes
        ]);

        return $minimumPrice;
    }

    /**
     * Calculate distance between origin and destination
     * Uses Google Maps Distance Matrix API first, falls back to Haversine
     * NO RANDOM MOCK DISTANCE - Always calculates real distance
     */
    protected function calculateDistance(string $origin, string $destination): float
    {
        $apiKey = config('services.google.maps_api_key') ?? env('GOOGLE_MAPS_API_KEY');

        $originCoords = $this->extractCoords($origin);
        $destCoords = $this->extractCoords($destination);

        // Try Google Maps Distance Matrix API first for real driving distance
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
                            'distance_km' => $distance,
                            'method' => 'google_maps_api'
                        ]);

                        return max($distance, self::MINIMUM_DISTANCE_KM);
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
                'adjusted_km' => $adjustedDistance,
                'method' => 'haversine_formula'
            ]);

            return max($adjustedDistance, self::MINIMUM_DISTANCE_KM);
        }

        // If we cannot extract coordinates, throw exception
        // NO RANDOM MOCK DISTANCE ALLOWED
        Log::error('Could not extract coordinates from locations', [
            'origin' => $origin,
            'destination' => $destination,
            'origin_coords' => $originCoords,
            'dest_coords' => $destCoords
        ]);

        throw new \Exception('Unable to extract valid coordinates from pickup or destination locations');
    }

    /**
     * Get the calculation method used for logging
     */
    protected function getCalculationMethod(): string
    {
        $apiKey = config('services.google.maps_api_key') ?? env('GOOGLE_MAPS_API_KEY');
        return $apiKey ? 'google_maps_api' : 'haversine_formula';
    }

    /**
     * Extract coordinates from various location formats
     */
    protected function extractCoords(string $str): ?string
    {
        $str = trim($str);

        // Direct coordinates: "-17.7833,-63.1833"
        if (preg_match('/^(-?\d+\.?\d*),\s*(-?\d+\.?\d*)$/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with q parameter: maps.google.com?q=-17.7833,-63.1833
        if (preg_match('/[?&]q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with ll parameter: maps.google.com?ll=-17.7833,-63.1833
        if (preg_match('/[?&]ll=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $matches)) {
            return "{$matches[1]},{$matches[2]}";
        }

        // Google Maps URL with @lat,lng: google.com/maps/@-17.7833,-63.1833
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
     * Then convert to minutes
     */
    protected function estimateTime(float $distance): float
    {
        // Calculate time in hours: distance / speed
        $timeHours = $distance / self::AVERAGE_SPEED_KMH;

        // Convert to minutes
        $timeMinutes = $timeHours * 60;

        Log::info('Time estimated from distance', [
            'distance_km' => $distance,
            'average_speed_kmh' => self::AVERAGE_SPEED_KMH,
            'time_hours' => $timeHours,
            'time_minutes' => $timeMinutes
        ]);

        return $timeMinutes;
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
