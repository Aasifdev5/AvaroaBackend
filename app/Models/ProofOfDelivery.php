<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProofOfDelivery extends Model
{
    use HasFactory;

    protected $table = 'proof_of_deliveries';

    protected $fillable = [
        'trip_id',
        'photo_url',      // Legacy single photo (keep for compat)
        'photo_urls',     // JSON array of multiple photos
        'signature',
        'receiver_name',
        'timestamp',
        'geolocation_lat',
        'geolocation_long',
        'notes',
    ];

    protected $casts = [
        'photo_urls' => 'array',
        'timestamp' => 'datetime',
        'geolocation_lat' => 'decimal:8',
        'geolocation_long' => 'decimal:8',
    ];

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }
}
