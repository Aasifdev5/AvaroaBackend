<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    use HasFactory;

    protected $fillable = [
        'driver_id',
        'plate_number',
        'type', // van, truck, car, etc.
        'capacity_weight',
        'capacity_volume',
        'documents', // json or comma-separated
        'expiration_date',
    ];

    // Relationships
    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }
}
