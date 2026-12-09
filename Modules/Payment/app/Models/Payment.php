<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Tenant\Models\Tenant;
use Modules\Webhook\Models\WebhookDelivery;

class Payment extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'payment_gateway_id',
        'environment',
        'reference_id',
        'external_order_id',
        'idempotency_key',
        'idempotency_hash',
        'checkout_token',
        'amount',
        'currency',
        'description',
        'status',
        'anomaly_flag',
        'customer_name',
        'customer_email',
        'customer_phone',
        'metadata',
        'redirect_url',
        'expires_at',
        'paid_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'environment' => Environment::class,
            'amount' => 'integer',
            'status' => PaymentStatus::class,
            'anomaly_flag' => PaymentAnomalyFlag::class,
            'metadata' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }

    public function latestAttempt(): HasOne
    {
        return $this->hasOne(PaymentAttempt::class)->latestOfMany();
    }

    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
