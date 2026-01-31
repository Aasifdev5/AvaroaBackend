<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ConversationSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'state', // e.g., collecting_origin, collecting_destination, etc.
        'missing_data', // json
        'trip_id',
        'last_message_at',
        'escalated_to_human', // bool
    ];

    // Relationships
    public function customer()
    {
        return $this->belongsTo(User::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class, 'conversation_id');
    }

    public function trip()
    {
        return $this->hasOne(Trip::class);
    }
}

