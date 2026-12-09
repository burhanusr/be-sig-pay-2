<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Gateway\Models\PaymentChannel;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\PaymentAttemptStatus;

class PaymentAttempt extends Model
{
    use HasUuids;

    protected $fillable = [
        'payment_id',
        'payment_gateway_id',
        'payment_channel_id',
        'gateway_order_id',
        'gateway_reference_id',
        'channel_code',
        'amount',
        'currency',
        'status',
        'instruction_type',
        'instruction_payload',
        'raw_gateway_response',
        'expires_at',
        'paid_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => PaymentAttemptStatus::class,
            'instruction_payload' => 'array',
            'raw_gateway_response' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    public function paymentChannel(): BelongsTo
    {
        return $this->belongsTo(PaymentChannel::class, 'payment_channel_id');
    }

    public function gatewayWebhooks(): HasMany
    {
        return $this->hasMany(GatewayWebhook::class);
    }
}
