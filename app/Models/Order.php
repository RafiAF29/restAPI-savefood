<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'order_number',
        'customer_id',
        'merchant_id',
        'status',
        'total_amount',
        'payment_method',
        'payment_status',
        'payment_proof',
        'payment_submitted_at',
        'notes',
        'rejection_reason',
        'pickup_time',
        'pickup_code',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'pickup_time' => 'datetime',
            'payment_submitted_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merchant_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public static function generateOrderNumber(): string
    {
        return 'SF-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
    }

    public static function generatePickupCode(): string
    {
        return 'PU-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }
}
