<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProofOfDelivery extends Model
{
    use HasFactory;

    protected $fillable = [
        'trip_id',
        'photo_url',
        'signature', // url or data
        'receiver_name',
        'timestamp',
        'geolocation_lat',
        'geolocation_long',
    ];

    // Relationships
    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }
}
