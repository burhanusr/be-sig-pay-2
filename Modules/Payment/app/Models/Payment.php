<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Webhook\Models\WebhookDelivery;

class Payment extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id',
        'environment',
        'reference_id',
        'external_order_id',
        'idempotency_key',
        'checkout_token',
        'amount',
        'currency',
        'status',
        'anomaly_flag',
        'payment_channel_code',
        'customer_name',
        'customer_email',
        'customer_phone',
        'description',
        'redirect_url',
        'metadata',
        'expires_at',
        'paid_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'environment' => VendorEnvironment::class,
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
