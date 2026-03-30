<?php

use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
*/

// Driver private channel - for individual driver notifications
Broadcast::channel('driver.{driverId}', function (User $user, int $driverId) {
    return $user->driver && $user->driver->id === $driverId;
});

// Customer private channel
Broadcast::channel('customer.{customerId}', function ($user, int $customerId) {
    return $user->id === $customerId || $user->isAdmin();
});

// Trip tracking channel
Broadcast::channel('trip.{tripId}.tracking', function ($user, int $tripId) {
    $trip = Trip::find($tripId);
    if (!$trip) return false;

    return $user->id === $trip->customer_id ||
           ($user->driver && $user->driver->id === $trip->driver_id) ||
           $user->isAdmin();
});

// Admin channels
Broadcast::channel('admin.drivers', function (User $user) {
    return $user->isAdmin() || $user->role === 'dispatcher';
});

Broadcast::channel('admin.deliveries', function (User $user) {
    return $user->isAdmin() || $user->role === 'dispatcher';
});

// Presence channel for online drivers - tracks who's online
Broadcast::channel('drivers.online', function (User $user) {
    if ($user->driver && $user->driver->is_online) {
        return [
            'id' => $user->driver->id,
            'user_id' => $user->id,
            'name' => $user->name,
            'vehicle_type' => $user->driver->vehicle_type ?? 'pickup',
            'lat' => $user->driver->current_lat,
            'lng' => $user->driver->current_lng,
        ];
    }
    return false;
});

// PUBLIC channel for ALL delivery requests - ALL online drivers can listen
Broadcast::channel('delivery.requests.all', function (User $user) {
    // Any authenticated driver can listen to new jobs
    return $user->driver !== null;
});

// PRIVATE channel for specific trip updates (accepted/rejected)
Broadcast::channel('delivery.trip.{tripId}', function (User $user, int $tripId) {
    // Only drivers who received this trip can listen for updates
    $trip = Trip::find($tripId);
    if (!$trip) return false;

    // Driver who accepted, or any driver who was notified (check driver_requests table)
    return \App\Models\DriverRequest::where('trip_id', $tripId)
        ->where('driver_id', $user->driver?->id)
        ->exists() || $trip->driver_id === $user->driver?->id;
});
