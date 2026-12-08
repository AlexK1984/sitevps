<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'actor_id',
    'order_id',
    'type',
    'amount_kopecks',
    'balance_after_kopecks',
    'reason',
    'idempotency_key',
])]
class WalletTransaction extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function amountLabel(): string
    {
        $amount = number_format(abs($this->amount_kopecks) / 100, 2, ',', ' ');

        return ($this->amount_kopecks > 0 ? '+' : '−').$amount.' ₽';
    }
}
