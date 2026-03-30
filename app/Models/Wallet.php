<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Wallet extends Model
{
    protected $fillable = [
        'driver_id',
        'balance',
        'currency',
        'is_blocked',
        'blocked_reason',
        'blocked_at',
    ];

    protected $casts = [
        'is_blocked' => 'boolean',
        'blocked_at' => 'datetime',
    ];

    // 🔗 Relationships
    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function transactions()
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function topUps()
    {
        return $this->hasMany(TopUpRequest::class);
    }

    // 🔥 Business Logic
    public function credit(int $amount, string $type = 'topup')
    {
        $this->increment('balance', $amount);

        return $this->transactions()->create([
            'type' => $type,
            'amount' => $amount,
            'direction' => 'CREDIT',
        ]);
    }

    public function debit(int $amount, string $type = 'commission_debit')
    {
        if ($this->balance < $amount) {
            throw new \Exception('Insufficient balance');
        }

        $this->decrement('balance', $amount);

        return $this->transactions()->create([
            'type' => $type,
            'amount' => $amount,
            'direction' => 'DEBIT',
        ]);
    }
}
