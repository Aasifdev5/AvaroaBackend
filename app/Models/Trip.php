<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Trip extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'conversation_id',
        'customer_id',
        'driver_id',
        'vehicle_id',
        'origin_text',
        'origin_lat',
        'origin_long',
        'destination_text',
        'destination_lat',
        'destination_long',
        'type', // now, scheduled
        'scheduled_time',
        'payment_method', // cash, QR, card, etc.
        'num_passengers',
        'trunk_required',
        'stops', // json array
        'cargo_type',
        'weight',
        'volume',
        'photos', // json urls
        'notes',
        'status', // NEW, COLLECTING_DATA, QUOTED, CONFIRMED, DISPATCHING, ASSIGNED, PICKUP, IN_TRIP, COMPLETED, CANCELLED, FAILED
        'eta',
        'actual_time_to_pickup',
        'cancellation_reason',
        'quote_id',
        'payment_id',
        'pod_id', // proof of delivery
    ];

    // Relationships
    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function driver()
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function quote()
    {
        return $this->belongsTo(PricingQuote::class, 'quote_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function pod()
    {
        return $this->belongsTo(ProofOfDelivery::class, 'pod_id');
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function conversation()
    {
        return $this->hasOne(ConversationSession::class, 'trip_id'); // ✅ CORRECT
    }

    public function statusHistories()
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class);
    }
}
