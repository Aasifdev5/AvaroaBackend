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
    protected const MINIMUM_PRICE = 7.00;
    protected const MINIMUM_DISTANCE_KM = 0.5;

    /**
     * ✅ STRICT: Only create trip if location has real GPS coordinates
     */
    public function createDraftTrip(int $userId, int $convId, string $type, ?array $locationData = null): ?Trip
    {
        // If location provided, validate it has real coordinates
        if ($locationData !== null) {
            if (!$this->hasValidGpsCoordinates($locationData)) {
                Log::error('Attempted to create trip without valid GPS coordinates', [
                    'user_id' => $userId,
                    'location_data' => $locationData
                ]);
                return null;
            }
        }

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
     * ✅ MAIN COST CALCULATION - STRICT VERSION
     * Only calculates if REAL GPS coordinates exist
     */
    public function calculateCost(Trip $trip): ?float
    {
        try {
            // ✅ FIX: Always refresh first
            $trip->refresh();

            // ✅ CRITICAL: Validate we have REAL GPS coordinates, not just URLs
            if (!$this->tripHasValidCoordinates($trip)) {
                Log::error('CRITICAL: Attempted to calculate cost without valid GPS coordinates', [
                    'trip_id' => $trip->id,
                    'origin_lat' => $trip->origin_lat,
                    'origin_lng' => $trip->origin_lng,
                    'dest_lat' => $trip->destination_lat,
                    'dest_lng' => $trip->destination_lng,
                ]);

                throw new \Exception('REAL_GPS_COORDINATES_REQUIRED: Cannot calculate from imaginary places like Narnia or Disneyland. User must send WhatsApp location share.');
            }

            Log::info('✅ Calculating cost with REAL GPS coords', [
                'trip_id' => $trip->id,
                'origin' => "{$trip->origin_lat},{$trip->origin_lng}",
                'destination' => "{$trip->destination_lat},{$trip->destination_lng}",
            ]);

            $distanceKm = $this->calculateDistance(
                $trip->origin_url,
                $trip->destination_url,
                $trip->origin_lat,
                $trip->origin_lng,
                $trip->destination_lat,
                $trip->destination_lng
            );

            // ✅ Validate distance is reasonable (not negative, not absurdly large)
            if (!$distanceKm || $distanceKm <= 0 || $distanceKm > 500) {
                Log::warning('Distance calculation suspicious', [
                    'trip_id' => $trip->id,
                    'distance' => $distanceKm,
                    'origin' => "{$trip->origin_lat},{$trip->origin_lng}",
                    'dest' => "{$trip->destination_lat},{$trip->destination_lng}"
                ]);
                throw new \Exception('INVALID_DISTANCE_CALCULATION');
            }

            if ($distanceKm < self::MINIMUM_DISTANCE_KM) {
                $distanceKm = self::MINIMUM_DISTANCE_KM;
            }

            $minutes = $this->estimateTime($distanceKm);

            if ($minutes < 12.5) {
                $minutes = 12.5;
            }

            $price = round($minutes * self::FARE_PER_MINUTE, 2);

            // ✅ Save EVERYTHING in one go
            $trip->update([
                'price' => $price,
                'status' => 'priced',
                'distance' => round($distanceKm, 2),
                'eta' => (int) ceil($minutes)
            ]);

            // ✅ Refresh again so caller gets updated values
            $trip->refresh();

            PricingQuote::create([
                'trip_id' => $trip->id,
                'distance' => $trip->distance,
                'duration' => $minutes,
                'per_minute_rate' => self::FARE_PER_MINUTE,
                'total_fare' => $price,
                'base_fare' => self::MINIMUM_PRICE,
                'calculation_method' => $this->getCalculationMethod(),
            ]);

            Log::info('✅ Price calculated successfully from REAL locations', [
                'trip_id' => $trip->id,
                'origin' => "{$trip->origin_lat},{$trip->origin_lng}",
                'destination' => "{$trip->destination_lat},{$trip->destination_lng}",
                'distance' => $trip->distance,
                'price' => $price
            ]);

            return $price;

        } catch (\Exception $e) {
            Log::error('Calculation failed - REAL coordinates required', [
                'trip_id' => $trip->id,
                'error' => $e->getMessage(),
            ]);

            // ✅ DO NOT apply minimum price - this would allow fake calculations
            // Return null to indicate failure - caller must handle this
            return null;
        }
    }

    /**
     * ✅ NEW: Strict validation that trip has real GPS coordinates
     */
    protected function tripHasValidCoordinates(Trip $trip): bool
    {
        // All four must be present and valid numbers
        if ($trip->origin_lat === null || $trip->origin_lng === null ||
            $trip->destination_lat === null || $trip->destination_lng === null) {
            return false;
        }

        // Must be numeric and non-zero (except for actual 0,0 which is in the ocean)
        if (!is_numeric($trip->origin_lat) || !is_numeric($trip->origin_lng) ||
            !is_numeric($trip->destination_lat) || !is_numeric($trip->destination_lng)) {
            return false;
        }

        // Validate coordinate ranges (Earth bounds)
        $validOriginLat = $trip->origin_lat >= -90 && $trip->origin_lat <= 90;
        $validOriginLng = $trip->origin_lng >= -180 && $trip->origin_lng <= 180;
        $validDestLat = $trip->destination_lat >= -90 && $trip->destination_lat <= 90;
        $validDestLng = $trip->destination_lng >= -180 && $trip->destination_lng <= 180;

        if (!$validOriginLat || !$validOriginLng || !$validDestLat || !$validDestLng) {
            return false;
        }

        // Check for suspicious values (0,0 is valid but unlikely for delivery)
        if (($trip->origin_lat == 0 && $trip->origin_lng == 0) ||
            ($trip->destination_lat == 0 && $trip->destination_lng == 0)) {
            Log::warning('Suspicious 0,0 coordinates detected');
            return false;
        }

        return true;
    }

    /**
     * ✅ NEW: Validate location data has GPS coordinates
     */
    protected function hasValidGpsCoordinates(array $locationData): bool
    {
        return isset($locationData['latitude']) &&
               isset($locationData['longitude']) &&
               is_numeric($locationData['latitude']) &&
               is_numeric($locationData['longitude']) &&
               $locationData['latitude'] != 0 &&
               $locationData['longitude'] != 0;
    }

    /**
     * ✅ FIXED DISTANCE CALCULATION - Prioritizes lat/lng fields over URL parsing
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

        // ✅ PRIORITY 1: Use explicit lat/lng from database (from WhatsApp location share)
        if ($originLat !== null && $originLng !== null && $destLat !== null && $destLng !== null) {
            $originCoords = "{$originLat},{$originLng}";
            $destCoords   = "{$destLat},{$destLng}";
            Log::info('✅ Using WhatsApp GPS coordinates directly', [
                'origin' => $originCoords,
                'dest' => $destCoords
            ]);
        } else {
            // ✅ PRIORITY 2: Try to extract from URL (fallback only)
            Log::warning('Falling back to URL extraction - should not happen with strict validation');
            $originCoords = $this->extractCoords($origin);
            $destCoords   = $this->extractCoords($destination);

            if (!$originCoords || !$destCoords) {
                throw new \Exception('NO_COORDINATES_FOUND: Cannot calculate without GPS coordinates');
            }
        }

        // ✅ Google Maps API with REAL coordinates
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
                        Log::info('✅ Google API distance from REAL coords', ['distance_km' => $distance]);
                        return max($distance, self::MINIMUM_DISTANCE_KM);
                    } else {
                        Log::warning('Google API no distance in response', ['response' => $data]);
                    }
                }
            } catch (\Exception $e) {
                Log::error('Google API failed', ['error' => $e->getMessage()]);
            }
        }

        // ✅ Fallback: Haversine formula with REAL coordinates
        if ($originCoords && $destCoords) {
            $km = $this->calculateHaversineDistance($originCoords, $destCoords) * 1.4;
            Log::info('✅ Haversine distance from REAL coords', ['distance_km' => $km]);
            return max($km, self::MINIMUM_DISTANCE_KM);
        }

        throw new \Exception('UNCALCULABLE: No valid coordinates available for distance calculation');
    }

    /**
     * ✅ FIXED: Stricter coordinate extraction from URLs
     * Only extracts if REAL coordinate pattern found
     */
    protected function extractCoords(string $str): ?string
    {
        $str = trim($str);

        // Must match proper decimal coordinate format
        // Latitude: -90 to 90, Longitude: -180 to 180

        // Pattern: lat,lng (with decimal points)
        if (preg_match('/^(-?\d{1,2}\.\d+)[,\s]+(-?\d{1,3}\.\d+)$/', $str, $m)) {
            $lat = (float)$m[1];
            $lng = (float)$m[2];

            if ($this->isValidCoordinateRange($lat, $lng)) {
                return "{$lat},{$lng}";
            }
        }

        // Google maps ?q=lat,lng
        if (preg_match('/[?&]q=(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/', $str, $m)) {
            $lat = (float)$m[1];
            $lng = (float)$m[2];

            if ($this->isValidCoordinateRange($lat, $lng)) {
                return "{$lat},{$lng}";
            }
        }

        // @lat,lng in URL
        if (preg_match('/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/', $str, $m)) {
            $lat = (float)$m[1];
            $lng = (float)$m[2];

            if ($this->isValidCoordinateRange($lat, $lng)) {
                return "{$lat},{$lng}";
            }
        }

        return null;
    }

    /**
     * ✅ NEW: Validate coordinates are in valid Earth ranges
     */
    protected function isValidCoordinateRange(float $lat, float $lng): bool
    {
        return ($lat >= -90 && $lat <= 90) && ($lng >= -180 && $lng <= 180);
    }

    protected function calculateHaversineDistance(string $o, string $d): float
    {
        [$lat1, $lng1] = array_map('floatval', explode(',', $o));
        [$lat2, $lng2] = array_map('floatval', explode(',', $d));

        $R = 6371; // Earth's radius in km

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

    /**
     * ✅ REMOVED: applyMinimumPrice() fallback
     *
     * This method previously allowed fake calculations by applying
     * arbitrary 5km/13min values when real calculation failed.
     *
     * NOW: Calculation either succeeds with real coordinates or fails completely.
     */

    protected function getCalculationMethod(): string
    {
        return config('services.google.maps_api_key')
            ? 'google_maps_api_real_coords'
            : 'haversine_real_coords';
    }

    /**
     * ✅ STRICT: Save Pickup - ONLY with GPS coordinates
     */
    public function savePickup(Trip $trip, array $loc): bool
    {
        // Validate coordinates exist
        if (!isset($loc['latitude']) || !isset($loc['longitude']) ||
            !is_numeric($loc['latitude']) || !is_numeric($loc['longitude'])) {
            Log::error('REJECTED: Attempted to save pickup without GPS coordinates', [
                'trip_id' => $trip->id,
                'location_data' => $loc
            ]);
            return false;
        }

        $trip->update([
            'origin_url' => $loc['raw'] ?? 'whatsapp_location',
            'origin_lat' => (float)$loc['latitude'],
            'origin_lng' => (float)$loc['longitude'],
            'status' => 'pickup_set'
        ]);

        Log::info('✅ Pickup saved with REAL GPS coordinates', [
            'trip_id' => $trip->id,
            'lat' => $loc['latitude'],
            'lng' => $loc['longitude']
        ]);

        return true;
    }

    /**
     * ✅ STRICT: Save Destination - ONLY with GPS coordinates
     */
    public function saveDestination(Trip $trip, array $loc): bool
    {
        // Validate coordinates exist
        if (!isset($loc['latitude']) || !isset($loc['longitude']) ||
            !is_numeric($loc['latitude']) || !is_numeric($loc['longitude'])) {
            Log::error('REJECTED: Attempted to save destination without GPS coordinates', [
                'trip_id' => $trip->id,
                'location_data' => $loc
            ]);
            return false;
        }

        $trip->update([
            'destination_url' => $loc['raw'] ?? 'whatsapp_location',
            'destination_lat' => (float)$loc['latitude'],
            'destination_lng' => (float)$loc['longitude'],
            'status' => 'destination_set'
        ]);

        Log::info('✅ Destination saved with REAL GPS coordinates', [
            'trip_id' => $trip->id,
            'lat' => $loc['latitude'],
            'lng' => $loc['longitude']
        ]);

        return true;
    }

    /**
     * ✅ NEW: Check if trip is ready for calculation (has real coordinates)
     */
    public function isReadyForCalculation(Trip $trip): bool
    {
        return $this->tripHasValidCoordinates($trip);
    }

    public function getTripSummary(Trip $trip): array
    {
        return [
            'pickup' => $trip->origin_url,
            'destination' => $trip->destination_url,
            'pickup_coords' => $trip->origin_lat && $trip->origin_lng
                ? "{$trip->origin_lat},{$trip->origin_lng}"
                : 'NO_COORDINATES',
            'destination_coords' => $trip->destination_lat && $trip->destination_lng
                ? "{$trip->destination_lat},{$trip->destination_lng}"
                : 'NO_COORDINATES',
            'price' => $trip->price,
            'distance' => $trip->distance,
            'eta' => $trip->eta,
            'has_real_coordinates' => $this->tripHasValidCoordinates($trip)
        ];
    }
}
