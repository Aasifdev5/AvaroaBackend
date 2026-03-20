<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Driver extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'is_online',
        'license_number',
        'profile_photo',
        'status', // available, busy, offline
        'current_lat',
        'current_long',
        'score',
        'penalties',
        'acceptance_rate',
        'cooldown_end', // for penalties
        'online_since',
        'utilization_rate', // calculated
    ];

    // Relationships
    // User relationship
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function vehicles()
    {
        return $this->hasMany(Vehicle::class, 'driver_id');
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class, 'driver_id', 'user_id');
    }
    public function driverRequests(): HasMany
    {
        return $this->hasMany(DriverRequest::class, 'driver_id');
    }
}
