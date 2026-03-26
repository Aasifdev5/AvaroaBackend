<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\PricingQuote;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TripFlowService
{
    protected const AVERAGE_SPEED_KMH = 25;
    protected const FARE_PER_MINUTE = 1.20;
    protected const MINIMUM_PRICE = 15.00;
    protected const MINIMUM_DISTANCE_KM = 0.5;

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
     * MAIN COST CALCULATION
     */
    public function calculateCost(Trip $trip): float
    {
        try {
            // ✅ FIX: Always refresh first
            $trip->refresh();

            if (!$trip->origin_url || !$trip->destination_url) {
                throw new \Exception('Pickup and destination required');
            }

            Log::info('Calculating cost with coords', [
                'trip_id' => $trip->id,
                'origin_lat' => $trip->origin_lat,
                'origin_lng' => $trip->origin_lng,
                'dest_lat' => $trip->destination_lat,
                'dest_lng' => $trip->destination_lng,
            ]);

            $distanceKm = $this->calculateDistance(
                $trip->origin_url,
                $trip->destination_url,
                $trip->origin_lat,
                $trip->origin_lng,
                $trip->destination_lat,
                $trip->destination_lng
            );

            // ✅ FIX: Hard safety check
            if (!$distanceKm || $distanceKm <= 0) {
                Log::warning('Distance invalid, applying minimum', [
                    'trip_id' => $trip->id,
                    'distance' => $distanceKm
                ]);
                $distanceKm = self::MINIMUM_DISTANCE_KM;
            }

            if ($distanceKm < self::MINIMUM_DISTANCE_KM) {
                $distanceKm = self::MINIMUM_DISTANCE_KM;
            }

            $minutes = $this->estimateTime($distanceKm);

            if ($minutes < 12.5) {
                $minutes = 12.5;
            }

            $price = round($minutes * self::FARE_PER_MINUTE, 2);

            // ✅ FIX: Save EVERYTHING in one go
            $trip->update([
                'price' => $price,
                'status' => 'priced',
                'distance' => round($distanceKm, 2), // 🔥 CRITICAL
                'eta' => (int) ceil($minutes)
            ]);

            // ✅ FIX: Refresh again so caller gets updated values
            $trip->refresh();

            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => $trip->distance, // ✅ use saved value
                'duration' => $minutes,
                'per_minute_rate' => self::FARE_PER_MINUTE,
                'total_fare' => $price,
                'base_fare' => self::MINIMUM_PRICE,
                'calculation_method' => $this->getCalculationMethod(),
            ]);

            Log::info('Price calculated successfully', [
                'trip_id' => $trip->id,
                'distance' => $trip->distance, // ✅ FIX
                'price' => $price
            ]);

            return $price;
        } catch (\Exception $e) {
            Log::error('Calculation failed', [
                'trip_id' => $trip->id,
                'error' => $e->getMessage(),
            ]);

            return $this->applyMinimumPrice($trip);
        }
    }

    /**
     * FIXED DISTANCE CALCULATION
     */
    protected function calculateDistance(
        string $origin,
        string $destination,
        ?float $originLat = null,
        ?float $originLng = null,
        ?float $destLat = null,
        ?float $destLng = null
    ): float {
        $apiKey = config('services.google.maps_api_key');

        // ✅ PRIORITY: WhatsApp lat/lng - Check if we have all 4 coordinates
        if ($originLat !== null && $originLng !== null && $destLat !== null && $destLng !== null) {
            $originCoords = "{$originLat},{$originLng}";
            $destCoords   = "{$destLat},{$destLng}";
            Log::info('Using WhatsApp coordinates directly', [
                'origin' => $originCoords,
                'dest' => $destCoords
            ]);
        } else {
            $originCoords = $this->extractCoords($origin);
            $destCoords   = $this->extractCoords($destination);
            Log::info('Using extracted coordinates from URL', [
                'origin' => $originCoords,
                'dest' => $destCoords
            ]);
        }

        // ✅ Google Maps API
        if ($apiKey && $originCoords && $destCoords) {
            try {
                $res = Http::get('https://maps.googleapis.com/maps/api/distancematrix/json', [
                    'origins' => $originCoords,
                    'destinations' => $destCoords,
                    'key' => $apiKey,
                    'mode' => 'driving'
                ]);

                if ($res->successful()) {
                    $data = $res->json();

                    if (isset($data['rows'][0]['elements'][0]['distance']['value'])) {
                        $distance = $data['rows'][0]['elements'][0]['distance']['value'] / 1000;
                        Log::info('Google API distance', ['distance_km' => $distance]);
                        return max($distance, self::MINIMUM_DISTANCE_KM);
                    } else {
                        Log::warning('Google API no distance in response', ['response' => $data]);
                    }
                }
            } catch (\Exception $e) {
                Log::error('Google API failed', ['error' => $e->getMessage()]);
            }
        }

        // ✅ Fallback: Haversine
        if ($originCoords && $destCoords) {
            $km = $this->calculateHaversineDistance($originCoords, $destCoords) * 1.4;
            Log::info('Haversine distance calculated', ['distance_km' => $km]);
            return max($km, self::MINIMUM_DISTANCE_KM);
        }

        throw new \Exception('Invalid coordinates - could not extract from either lat/lng or URLs');
    }

    protected function extractCoords(string $str): ?string
    {
        $str = trim($str);

        // ✅ generic lat,lng detection
        if (preg_match('/(-?\d+\.\d+)[,\s]+(-?\d+\.\d+)/', $str, $m)) {
            return "{$m[1]},{$m[2]}";
        }

        // Google maps ?q=
        if (preg_match('/[?&]q=(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $m)) {
            return "{$m[1]},{$m[2]}";
        }

        // @lat,lng
        if (preg_match('/@(-?\d+\.?\d*),(-?\d+\.?\d*)/', $str, $m)) {
            return "{$m[1]},{$m[2]}";
        }

        return null;
    }

    protected function calculateHaversineDistance(string $o, string $d): float
    {
        [$lat1, $lng1] = array_map('floatval', explode(',', $o));
        [$lat2, $lng2] = array_map('floatval', explode(',', $d));

        $R = 6371;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2 +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLng / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        $distance = $R * $c;

        Log::info('Haversine calculation', [
            'point1' => $o,
            'point2' => $d,
            'result_km' => round($distance, 2)
        ]);

        return round($distance, 2);
    }

    protected function estimateTime(float $km): float
    {
        return ($km / self::AVERAGE_SPEED_KMH) * 60;
    }

    protected function applyMinimumPrice(Trip $trip): float
    {
        Log::info('Applying minimum price fallback', ['trip_id' => $trip->id]);

        $trip->update([
            'price' => self::MINIMUM_PRICE,
            'status' => 'priced',
            'distance' => 5,
            'eta' => 13
        ]);

        // ✅ Also create pricing quote for consistency
        try {
            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => 5,
                'duration' => 12.5,
                'per_minute_rate' => self::FARE_PER_MINUTE,
                'total_fare' => self::MINIMUM_PRICE,
                'base_fare' => self::MINIMUM_PRICE,
                'calculation_method' => 'fallback_minimum',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to create fallback pricing quote', ['error' => $e->getMessage()]);
        }

        return self::MINIMUM_PRICE;
    }

    protected function getCalculationMethod(): string
    {
        return config('services.google.maps_api_key')
            ? 'google_maps_api'
            : 'haversine';
    }

    /**
     * SAVE PICKUP (WhatsApp compatible)
     */
    public function savePickup(Trip $trip, array $loc): void
    {
        $trip->update([
            'origin_url' => $loc['raw'] ?? 'whatsapp_location',
            'origin_lat' => $loc['latitude'] ?? null,
            'origin_lng' => $loc['longitude'] ?? null,
            'status' => 'pickup_set'
        ]);

        Log::info('Pickup saved with coordinates', [
            'trip_id' => $trip->id,
            'lat' => $loc['latitude'] ?? null,
            'lng' => $loc['longitude'] ?? null
        ]);
    }

    /**
     * SAVE DESTINATION (WhatsApp compatible)
     */
    public function saveDestination(Trip $trip, array $loc): void
    {
        $trip->update([
            'destination_url' => $loc['raw'] ?? 'whatsapp_location',
            'destination_lat' => $loc['latitude'] ?? null,
            'destination_lng' => $loc['longitude'] ?? null,
            'status' => 'destination_set'
        ]);

        Log::info('Destination saved with coordinates', [
            'trip_id' => $trip->id,
            'lat' => $loc['latitude'] ?? null,
            'lng' => $loc['longitude'] ?? null
        ]);
    }

    public function getTripSummary(Trip $trip): array
    {
        return [
            'pickup' => $trip->origin_url,
            'destination' => $trip->destination_url,
            'price' => $trip->price,
            'distance' => $trip->distance,
            'eta' => $trip->eta,
        ];
    }
}
